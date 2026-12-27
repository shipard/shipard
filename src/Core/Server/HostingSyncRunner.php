<?php

declare(strict_types=1);

namespace Shipard\Core\Server;

use Shipard\Core\Auth\AuthPolicy;
use Shipard\Core\Auth\OidcProviderConfig;
use Shipard\Core\Config\DataSourceSecrets;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Security\SecretsFileWriter;
use Shipard\Core\Utils\IdGenerator;
use Shipard\Core\Version;

/**
 * Jeden běh pull agenta hosting-sync (D3, docs/hosting.md §5.2):
 *
 *   1. Reconcile — POST inventura lokálních DS (id, name, modules) + verze.
 *   2. Queue — GET fronta požadavků; pro každý postupně (chyba jednoho
 *      nezastaví další): ds-create --ds-id --language --country --trial
 *      (nový zdroj dat z hostingu vzniká jako zkušební, #56 D11 U6;
 *      existující adresář se přeskočí a režim se mu nemění) →
 *      ds-upgrade → domain-add →
 *      merge auth.providers do main.json → user-create ownera
 *      s předpropojenou identitou → mail-router-setup --json (D4, jen
 *      s aktivním core.mail; token jde do confirm body jako mail_token)
 *      → ai-backend-set-key --base-url (D5, jen s `ai` sekcí payloadu
 *      a aktivním core.ai) → confirm ok/failed.
 *      Požadavek se sekcí `conversion` (#191 D36, D37, §5.3d) zakládá
 *      zdroj dat pro převod: ds-create navíc s --conversion --no-cron →
 *      `ds-mode conversion --yes` (vždy, i nad existujícím adresářem) →
 *      ds-upgrade → `ds-module enable` per modul sekce → `raw-source set`
 *      (párování zdroje převodu) → dál jako běžný požadavek. Frontu agent
 *      stahuje s `capabilities=conversion` — bez toho mu hosting takový
 *      požadavek nevydá.
 *   3. Stats push (D7) — jen když reconcile response nese
 *      stats_wanted=true (nebo ruční --stats): `hosting-stats --json`
 *      per lokální DS, nasbírané počty jedním POST …/stats. Selhání
 *      jednoho DS krok nezastaví; prázdný sběr se neposílá.
 *   4. Snímky identit (#44 D12) — `hosting-identities --json` per lokální
 *      DS a jeden POST …/ds-users (po dávkách): hosting podle nich srovná
 *      vazby portálu. Všechny DS, když reconcile response nese
 *      users_wanted=true (nebo ruční --users); jinak jen DS se značkou
 *      změny `tmp/hosting-identities.changed`. Selhání sběru = DS se
 *      nepošle (nikdy prázdný snímek za chybu) a značka zůstává; značka se
 *      maže až po úspěšném odeslání, a jen když se mezitím nezměnila.
 *      Hosting bez klíče users_wanted v odpovědi snímky neumí — krok
 *      neběží. Dry-run krok provede s `dryRun: true` a vypíše plán.
 *      Před snímky agent provede požadavky na odpojení z portálu (D14,
 *      `leave` v reconcile response): `user-identity-unlink --issuer
 *      --subject --via=portal --yes --json` ve zdroji dat, výsledky jdou
 *      jako `leaveResults` v tomtéž POST. Odpojení posune značku změny,
 *      takže zdroj dat pošle čerstvý snímek hned.
 *
 * Idempotence: existující adresář DS = ds-create se přeskočí, ostatní
 * kroky jsou idempotentní samy (ds-upgrade, domain-add no-op na stejný
 * host→DS, merge providera dle id, user-create --if-not-exists).
 *
 * HTTP jen https (http pro localhost dev — stejné pravidlo jako OIDC RP);
 * subprocesy přes argv pole (žádný shell). `performHttpRequest`
 * a `runProcess` jsou protected seams pro testy.
 */
class HostingSyncRunner
{
    private const HTTP_TIMEOUT_SECONDS = 10;
    private const HTTP_CONNECT_TIMEOUT_SECONDS = 5;
    private const STEP_TIMEOUT_SECONDS = 600;

    /** Kolik posledních bajtů výstupu kroku se drží pro confirm failed. */
    private const OUTPUT_TAIL_BYTES = 4096;

    /**
     * Strop celého stdout kroku (strojový výstup — snímek identit). Výstup
     * nad strop je chyba kroku, ne oříznutý JSON.
     */
    private const STDOUT_MAX_BYTES = 4 * 1024 * 1024;

    /** Kolik zdrojů dat nese jeden POST …/ds-users (limit těla na hostingu). */
    private const USERS_BATCH_SIZE = 50;

    private \Closure $log;

    private FileOwnership $ownership;

    /**
     * @param FileOwnership|null $ownership šev pro testy bez roota; výchozí
     *   implementace volá chown/chgrp (tasks/hosting-sync-main-json-owner.md)
     */
    public function __construct(
        private readonly HostingConfig $hosting,
        private readonly string $dataSourcesDir,
        private readonly string $shpdServerPath,
        private readonly string $shpdDsPath,
        ?\Closure $log = null,
        ?FileOwnership $ownership = null,
    ) {
        $this->log = $log ?? static function (string $message): void {};
        $this->ownership = $ownership ?? new FileOwnership();
    }

    public function run(bool $dryRun = false, bool $forceStats = false, bool $forceUsers = false): bool
    {
        if (!OidcProviderConfig::isAllowedIssuerUrl($this->hosting->url)) {
            $this->logLine('<error>hosting.url must be https (http only for localhost): ' . $this->hosting->url . '</error>');
            return false;
        }

        // 1. Reconcile — když neprojde, nemá smysl pokračovat (spojení
        // nefunguje) a hosting by neměl aktuální last_seen kontext.
        $inventory = $this->buildInventory();
        $this->logLine(sprintf('Reconcile: %d data source(s), version %s', count($inventory), Version::VERSION));
        $reconcile = $this->callHosting('POST', 'reconcile', [
            'version' => Version::VERSION,
            'dataSources' => $inventory,
        ]);
        if ($reconcile === null) {
            return false;
        }

        // 2. Queue — dry-run přes peek=1: hosting frontu nepřeklápí na
        // creating a payload neobsahuje client_secret.
        // capabilities: co agent umí — požadavek s převodem hosting vydá
        // jen agentovi, který to o sobě řekne (#191 D37).
        $capabilities = 'capabilities=' . ConversionRequest::CAPABILITY;
        $queueAction = $dryRun ? 'queue?peek=1&' . $capabilities : 'queue?' . $capabilities;
        $queue = $this->callHosting('GET', $queueAction, null);
        if ($queue === null) {
            return false;
        }
        $requests = is_array($queue['requests'] ?? null) ? $queue['requests'] : [];
        $this->logLine(sprintf('Queue: %d request(s)', count($requests)));

        if ($dryRun) {
            foreach ($requests as $item) {
                $conversion = is_array($item) && is_array($item['conversion'] ?? null)
                    ? ', conversion of ' . (string) ($item['conversion']['source'] ?? '?')
                    : '';
                $this->logLine(sprintf(
                    '  [dry-run] #%d %s "%s" (%s%s)',
                    (int) ($item['request_id'] ?? 0),
                    (string) ($item['ds_id'] ?? '?'),
                    (string) ($item['name'] ?? ''),
                    (string) ($item['install_module'] ?? ''),
                    $conversion,
                ));
            }
            // Snímky identit nanečisto: hosting nic nezapíše a vrátí plán.
            return $this->pushUsers($inventory, $reconcile, true, true);
        }

        $allOk = true;
        foreach ($requests as $item) {
            if (!is_array($item)) {
                continue;
            }
            $requestId = (int) ($item['request_id'] ?? 0);
            $dsId = (string) ($item['ds_id'] ?? '');
            $this->logLine(sprintf('Provisioning #%d %s "%s"…', $requestId, $dsId, (string) ($item['name'] ?? '')));

            $result = $this->provisionRequest($item);
            $error = $result['error'];

            $confirmBody = ['request_id' => $requestId, 'ds_id' => $dsId, 'status' => $error === null ? 'ok' : 'failed'];
            if ($error !== null) {
                $confirmBody['error'] = mb_substr($error, 0, self::OUTPUT_TAIL_BYTES);
                $this->logLine('<error>  failed: ' . $error . '</error>');
                $allOk = false;
            } else {
                // D4: mail token jde hostingu jen při úspěchu kroku f.;
                // bez core.mail confirm token nenese.
                if ($result['mailToken'] !== null) {
                    $confirmBody['mail_token'] = $result['mailToken'];
                }
                $this->logLine('  done.');
            }
            if ($this->callHosting('POST', 'confirm', $confirmBody) === null) {
                $allOk = false;
            }
        }

        // 3. Stats push (D7) — kadenci řídí hosting přes stats_wanted,
        // agent je stateless; --stats krok vynutí ručně.
        if ($forceStats || (bool) ($reconcile['stats_wanted'] ?? false)) {
            if (!$this->pushStats($inventory)) {
                $allOk = false;
            }
        }

        // 4. Snímky identit (#44 D12) — vazby portálu podle identit
        // hostingu ve zdrojích dat. Nejdřív odpojení, o která uživatelé
        // požádali na portálu (D14): snímek pak už nese stav po nich.
        $leaveResults = $this->processLeaveRequests($inventory, $reconcile);
        if (!$this->pushUsers($inventory, $reconcile, false, $forceUsers, $leaveResults)) {
            $allOk = false;
        }

        return $allOk;
    }

    // -------------------------------------------------------------------------
    // Snímky identit (#44 D12)
    // -------------------------------------------------------------------------

    /**
     * `hosting-identities --json` v adresáři lokálních DS a POST …/ds-users.
     *
     * Bez `$all` (a bez users_wanted od hostingu) se sbírají jen DS se
     * značkou změny. DS, jehož sběr selhal nebo nedal platný snímek, se
     * neposílá — prázdný snímek by na hostingu smazal vazby.
     *
     * @param list<array{ds_id: string, name: string, modules: list<string>}> $inventory
     * @param array<string, mixed> $reconcile data odpovědi reconcile
     * @param list<array<string, string>> $leaveResults výsledky odpojení
     *   z {@see processLeaveRequests()} — jdou s první dávkou, i bez snímků
     */
    private function pushUsers(array $inventory, array $reconcile, bool $dryRun, bool $all, array $leaveResults = []): bool
    {
        // Starší hosting endpoint nemá (404) — pozná se podle odpovědi.
        if (!array_key_exists('users_wanted', $reconcile)) {
            if ($all) {
                $this->logLine('Users: hosting does not accept identity snapshots — step skipped.');
            }
            return true;
        }
        $all = $all || (bool) $reconcile['users_wanted'];

        $snapshots = [];
        /** @var array<string, array{0: HostingIdentitiesMarker, 1: ?int}> $markers */
        $markers = [];
        foreach ($inventory as $item) {
            $dsId = $item['ds_id'];
            $dsDir = $this->dataSourcesDir . '/' . $dsId;
            $marker = new HostingIdentitiesMarker($dsDir, $this->ownership);
            // Čas značky před sběrem: změna během běhu značku posune
            // a ta pak přežije do příštího běhu.
            $seenAt = $marker->modifiedAt();
            if (!$all && $seenAt === null) {
                continue;
            }

            $result = $this->runProcess([$this->shpdDsPath, 'hosting-identities', '--json'], $dsDir);
            if ($result['exitCode'] !== 0) {
                $this->logLine(sprintf(
                    '<error>  %s: hosting-identities failed (exit %d) — not sent</error>',
                    $dsId,
                    $result['exitCode'],
                ));
                continue;
            }
            $snapshot = $this->parseIdentitiesOutput((string) ($result['stdout'] ?? $result['output']));
            if ($snapshot === null) {
                $this->logLine(sprintf('<error>  %s: hosting-identities returned no valid snapshot — not sent</error>', $dsId));
                continue;
            }
            $snapshots[] = ['ds_id' => $dsId] + $snapshot;
            $markers[$dsId] = [$marker, $seenAt];
        }

        if ($snapshots === [] && $leaveResults === []) {
            return true;
        }
        if ($snapshots !== []) {
            $this->logLine(sprintf('Users: sending %d identity snapshot(s)%s…', count($snapshots), $dryRun ? ' [dry-run]' : ''));
        }

        $ok = true;
        $totals = ['accepted' => 0, 'added' => 0, 'updated' => 0, 'removed' => 0];
        $planOnly = $dryRun;
        // Výsledky odpojení musí odejít, i když není co zrcadlit.
        $batches = $snapshots === [] ? [[]] : array_chunk($snapshots, self::USERS_BATCH_SIZE);
        foreach ($batches as $index => $batch) {
            $body = ['dataSources' => $batch];
            if ($dryRun) {
                $body['dryRun'] = true;
            }
            if ($index === 0 && $leaveResults !== []) {
                $body['leaveResults'] = $leaveResults;
            }
            $response = $this->callHosting('POST', 'ds-users', $body);
            if ($response === null) {
                // Značky dávky zůstávají — příští běh ji pošle znovu.
                $ok = false;
                continue;
            }
            foreach (array_keys($totals) as $key) {
                $totals[$key] += (int) ($response[$key] ?? 0);
            }
            $planOnly = $planOnly || (bool) ($response['dryRun'] ?? false);
            if ($dryRun) {
                $this->logPlan($response['plan'] ?? null);
                continue;
            }
            // Odesláno: značku smazat, pokud ji mezitím nic neposunulo.
            // Platí i pro hosting s vypnutým zrcadlením — po zapnutí si
            // řekne o snímky všech zdrojů dat (users_wanted).
            foreach ($batch as $sent) {
                [$marker, $seenAt] = $markers[$sent['ds_id']];
                $marker->clearIfUnchanged($seenAt);
            }
        }

        if ($leaveResults !== [] && $snapshots === []) {
            $this->logLine('Users: leave results reported.');
            return $ok;
        }
        $this->logLine(sprintf(
            'Users: hosting accepted %d snapshot(s) — %d added, %d updated, %d removed%s.',
            $totals['accepted'],
            $totals['added'],
            $totals['updated'],
            $totals['removed'],
            $planOnly ? ' (plan only, nothing written)' : '',
        ));
        if ($planOnly && !$dryRun) {
            $this->logLine('Users: the hosting has the mirror turned off — links were not changed.');
        }

        return $ok;
    }

    /**
     * Požadavky na odpojení z portálu (#44 D14): pro každou položku `leave`
     * z reconcile response `user-identity-unlink --issuer --subject
     * --via=portal --yes --json` v adresáři zdroje dat. Vrací výsledky pro
     * hosting (`ok`, `notLinked`, `refused` + důvod).
     *
     * Položka neplatného tvaru, zdroj dat, který na serveru není, a běh bez
     * čitelného výsledku se přeskočí — požadavek na hostingu čeká dál
     * a příští běh ho zkusí znovu (odpojení je idempotentní: podruhé
     * `notLinked`).
     *
     * @param list<array{ds_id: string, name: string, modules: list<string>}> $inventory
     * @param array<string, mixed> $reconcile data odpovědi reconcile
     * @return list<array<string, string>>
     */
    private function processLeaveRequests(array $inventory, array $reconcile): array
    {
        $requests = is_array($reconcile['leave'] ?? null) ? $reconcile['leave'] : [];
        if ($requests === []) {
            return [];
        }
        $local = array_fill_keys(array_column($inventory, 'ds_id'), true);
        $this->logLine(sprintf('Leave: %d request(s) from the portal', count($requests)));

        $results = [];
        foreach ($requests as $request) {
            $dsId = is_array($request) && is_string($request['ds_id'] ?? null) ? $request['ds_id'] : '';
            $issuer = is_array($request) && is_string($request['issuer'] ?? null) ? $request['issuer'] : '';
            $sub = is_array($request) && is_string($request['sub'] ?? null) ? $request['sub'] : '';
            // Hodnoty jdou do cesty a argv — validovat dřív, než se čehokoli dotknou.
            if (!preg_match(IdGenerator::ID_PATTERN, $dsId)
                || $issuer === '' || !OidcProviderConfig::isAllowedIssuerUrl($issuer)
                || preg_match('/^[1-9][0-9]{0,9}\z/', $sub) !== 1
            ) {
                $this->logLine('<error>  invalid leave request in reconcile response — skipped</error>');
                continue;
            }
            if (!isset($local[$dsId])) {
                $this->logLine(sprintf('<error>  %s: leave requested for a data source missing on this server — skipped</error>', $dsId));
                continue;
            }

            $result = $this->runProcess([
                $this->shpdDsPath, 'user-identity-unlink',
                '--issuer=' . $issuer,
                '--subject=' . $sub,
                '--via=portal',
                '--yes',
                '--json',
            ], $this->dataSourcesDir . '/' . $dsId);
            $outcome = $this->parseUnlinkOutput((string) ($result['stdout'] ?? $result['output']));
            if ($outcome === null) {
                $this->logLine(sprintf(
                    '<error>  %s: user-identity-unlink gave no result (exit %d) — will retry</error>',
                    $dsId,
                    $result['exitCode'],
                ));
                continue;
            }
            $this->logLine(sprintf(
                '  %s user %s: %s%s',
                $dsId,
                $sub,
                $outcome['status'],
                isset($outcome['reason']) ? ' (' . $outcome['reason'] . ')' : '',
            ));
            $results[] = ['ds_id' => $dsId, 'sub' => $sub] + $outcome;
        }

        return $results;
    }

    /**
     * Výsledek `user-identity-unlink --json` z posledního neprázdného řádku
     * stdout: `{"status": "ok"|"notLinked"|"refused", "reason"?: "…"}`.
     *
     * @return array{status: string, reason?: string}|null
     */
    private function parseUnlinkOutput(string $stdout): ?array
    {
        $decoded = $this->lastJsonLine($stdout);
        $status = $decoded['status'] ?? null;
        if (!in_array($status, ['ok', 'notLinked', 'refused'], true)) {
            return null;
        }
        $outcome = ['status' => $status];
        if ($status === 'refused' && is_string($decoded['reason'] ?? null)) {
            $outcome['reason'] = $decoded['reason'];
        }

        return $outcome;
    }

    /** @return array<mixed>|null JSON objekt z posledního neprázdného řádku */
    private function lastJsonLine(string $stdout): ?array
    {
        $lines = array_values(array_filter(
            array_map('trim', explode("\n", $stdout)),
            static fn (string $line): bool => $line !== '',
        ));
        if ($lines === []) {
            return null;
        }
        $decoded = json_decode($lines[count($lines) - 1], true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Snímek z posledního neprázdného řádku stdout: `{"issuer": string|null,
     * "users": [{"sub", "role"}]}`. Cokoli jiného = žádný snímek (DS se
     * nepošle) — tvar položek hlídá hosting.
     *
     * @return array{issuer: ?string, users: list<mixed>}|null
     */
    private function parseIdentitiesOutput(string $stdout): ?array
    {
        $decoded = $this->lastJsonLine($stdout);
        if ($decoded === null
            || !array_key_exists('issuer', $decoded)
            || ($decoded['issuer'] !== null && !is_string($decoded['issuer']))
            || !is_array($decoded['users'] ?? null)
            || !array_is_list($decoded['users'])
        ) {
            return null;
        }

        return ['issuer' => $decoded['issuer'], 'users' => $decoded['users']];
    }

    /** Plán z odpovědi hostingu: zdroj dat, id uživatele hostingu, změna. */
    private function logPlan(mixed $plan): void
    {
        if (!is_array($plan) || $plan === []) {
            $this->logLine('  [dry-run] no link would change.');
            return;
        }
        foreach ($plan as $item) {
            if (!is_array($item)) {
                continue;
            }
            $this->logLine(sprintf(
                '  [dry-run] %s user %d: %s',
                (string) ($item['ds_id'] ?? '?'),
                (int) ($item['user'] ?? 0),
                (string) ($item['change'] ?? '?'),
            ));
        }
    }

    // -------------------------------------------------------------------------
    // Stats push (D7)
    // -------------------------------------------------------------------------

    /**
     * `hosting-stats --json` v adresáři každého lokálního DS z inventury;
     * selhání jednoho DS → skip + log (nesmí shodit běh). Nasbírané počty
     * jedním POST …/stats, prázdný sběr se neposílá.
     *
     * @param list<array{ds_id: string, name: string, modules: list<string>}> $inventory
     */
    private function pushStats(array $inventory): bool
    {
        $this->logLine(sprintf('Stats: collecting from %d data source(s)…', count($inventory)));

        $collected = [];
        foreach ($inventory as $item) {
            $dsId = $item['ds_id'];
            $dsDir = $this->dataSourcesDir . '/' . $dsId;
            $result = $this->runProcess([$this->shpdDsPath, 'hosting-stats', '--json'], $dsDir);
            if ($result['exitCode'] !== 0) {
                $this->logLine(sprintf(
                    '<error>  %s: hosting-stats failed (exit %d) — skipped</error>',
                    $dsId,
                    $result['exitCode'],
                ));
                continue;
            }
            $stats = $this->parseStatsOutput($result['output']);
            if ($stats === null) {
                $this->logLine(sprintf('<error>  %s: hosting-stats returned no parsable JSON — skipped</error>', $dsId));
                continue;
            }
            $collected[] = ['ds_id' => $dsId, 'alerts' => $stats['alerts'], 'mail' => $stats['mail']];
        }

        if ($collected === []) {
            $this->logLine('Stats: nothing collected, push skipped.');
            return true;
        }

        $response = $this->callHosting('POST', 'stats', ['stats' => $collected]);
        if ($response === null) {
            return false;
        }
        $this->logLine(sprintf(
            'Stats: pushed %d snapshot(s), hosting accepted %d.',
            count($collected),
            (int) ($response['accepted'] ?? 0),
        ));
        return true;
    }

    /**
     * Poslední flat JSON objekt s klíči alerts + mail z výstupu subprocesu
     * (stdout/stderr se prokládají — stejný přístup jako parseSetupOutput).
     *
     * @return array{alerts: int|null, mail: int|null}|null
     */
    private function parseStatsOutput(string $output): ?array
    {
        if (!preg_match_all('/\{[^{}]*\}/', $output, $matches)) {
            return null;
        }
        foreach (array_reverse($matches[0]) as $candidate) {
            $decoded = json_decode($candidate, true);
            if (!is_array($decoded)
                || !array_key_exists('alerts', $decoded)
                || !array_key_exists('mail', $decoded)
            ) {
                continue;
            }
            return [
                'alerts' => is_numeric($decoded['alerts']) ? (int) $decoded['alerts'] : null,
                'mail' => is_numeric($decoded['mail']) ? (int) $decoded['mail'] : null,
            ];
        }
        return null;
    }

    // -------------------------------------------------------------------------
    // Provisioning jednoho požadavku
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $item
     * @return array{error: ?string, mailToken: ?string}
     *     error = zpráva pro confirm failed (null = úspěch); mailToken =
     *     shpd_ak_ token z kroku f. pro confirm body (null = DS bez core.mail
     *     nebo chyba)
     */
    private function provisionRequest(array $item): array
    {
        $mailToken = null;
        $error = $this->provisionSteps($item, $mailToken);
        return ['error' => $error, 'mailToken' => $mailToken];
    }

    /**
     * @param array<string, mixed> $item
     * @return string|null chybová zpráva pro confirm failed, null = úspěch
     */
    private function provisionSteps(array $item, ?string &$mailToken): ?string
    {
        $dsId = (string) ($item['ds_id'] ?? '');
        $name = (string) ($item['name'] ?? '');
        $module = (string) ($item['install_module'] ?? '');
        $language = (string) ($item['language'] ?? '');
        $country = (string) ($item['country'] ?? '');
        $host = (string) ($item['host'] ?? '');
        $owner = is_array($item['owner'] ?? null) ? $item['owner'] : [];
        $oidc = is_array($item['oidc'] ?? null) ? $item['oidc'] : [];

        // Hodnoty jdou do cest a argv — validovat dřív, než se čehokoli dotknou.
        if (!preg_match(IdGenerator::ID_PATTERN, $dsId)) {
            return "Invalid ds_id in queue payload: '{$dsId}'";
        }
        if ($name === '' || $module === '') {
            return 'Queue payload is missing name or install_module';
        }
        // Vrstva A (ds-setup D1/D7) — hosting starší verze bez těchto polí
        // musí skončit hlasitě, ne založením DS s odhadnutou zemí.
        if ($language === '' || $country === '') {
            return 'Queue payload is missing language or country';
        }
        if (!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', $host)) {
            return "Invalid host in queue payload: '{$host}'";
        }
        $ownerEmail = (string) ($owner['email'] ?? '');
        $ownerName = (string) ($owner['name'] ?? '');
        $ownerSub = (string) ($owner['sub'] ?? '');
        if ($ownerEmail === '' || $ownerName === '' || $ownerSub === '') {
            return 'Queue payload is missing owner email/name/sub';
        }
        $issuer = rtrim((string) ($oidc['issuer'] ?? ''), '/');
        $clientSecret = (string) ($oidc['client_secret'] ?? '');
        if ($issuer === '' || $clientSecret === '') {
            return 'Queue payload is missing oidc issuer/client_secret';
        }

        // Sekce převodu (#191 D36): hodnoty jdou do argv — tvar se ověřuje
        // tady, ne až u kroku, který je použije.
        $conversion = null;
        if (array_key_exists('conversion', $item) && $item['conversion'] !== null) {
            try {
                $conversion = ConversionRequest::fromArray($item['conversion']);
            } catch (ConversionRequestException $e) {
                return 'Invalid conversion section in queue payload: ' . $e->getMessage();
            }
        }

        $dsDir = $this->dataSourcesDir . '/' . $dsId;

        // a. Založení DS — existující adresář = krok přeskočit (idempotence,
        //    dokončování po pádu agenta). Zdroj dat pro převod vzniká rovnou
        //    v režimu převodu a bez periodických úloh, každý jiný jako
        //    zkušební (#56 D11, U6) — existujícímu adresáři se režim nemění.
        if (!is_dir($dsDir)) {
            $argv = [
                $this->shpdServerPath, 'ds-create',
                '--ds-id', $dsId,
                '--name', $name,
                '--module', $module,
                '--language', $language,
                '--country', $country,
            ];
            if ($conversion !== null) {
                $argv[] = '--conversion';
                $argv[] = '--no-cron';
            } else {
                $argv[] = '--trial';
            }
            $error = $this->runStep('ds-create', $argv, null);
            if ($error !== null) {
                return $error;
            }
        } else {
            $this->logLine('  ds-create skipped — directory exists.');
        }

        // a2. Režim převodu vždy (idempotentní) — po pádu mezi kroky, nebo
        //     když adresář založil někdo jiný, musí platit dřív, než poběží
        //     ds-upgrade. Cron se při opakování nepřepíná.
        if ($conversion !== null) {
            $error = $this->runStep(
                'ds-mode',
                [$this->shpdDsPath, 'ds-mode', 'conversion', '--yes'],
                $dsDir,
            );
            if ($error !== null) {
                return $error;
            }
        }

        // b. Schéma + compiled config.
        $error = $this->runStep('ds-upgrade', [$this->shpdDsPath, 'ds-upgrade'], $dsDir);
        if ($error !== null) {
            return $error;
        }

        if ($conversion !== null) {
            $error = $this->prepareConversion($dsDir, $conversion);
            if ($error !== null) {
                return $error;
            }
        }

        // c. Doména (idempotentní: stejný host → stejný DS = no-op).
        $error = $this->runStep(
            'domain-add',
            [$this->shpdServerPath, 'domain-add', '--host', $host, '--ds', $dsId],
            null,
        );
        if ($error !== null) {
            return $error;
        }

        // d. auth.providers — OP hostingu (U2: autoLinkEmail false, identita
        //    se předpropojuje krokem e); clientSecret jde zvlášť do secrets/.
        $error = $this->patchAuthProvider($dsDir, [
            'id' => AuthPolicy::HOSTING_PROVIDER_ID,
            'label' => (string) ($oidc['label'] ?? 'Shipard'),
            'issuer' => $issuer,
            'clientId' => (string) ($oidc['client_id'] ?? $dsId),
            'autoLinkEmail' => false,
        ], $clientSecret);
        if ($error !== null) {
            return $error;
        }

        // e. Admin účet vlastníka bez hesla + předpropojená identita (U1+U2).
        $error = $this->runStep('user-create', [
            $this->shpdDsPath, 'user-create',
            '--login', $ownerEmail,
            '--email', $ownerEmail,
            '--name', $ownerName,
            '--admin',
            '--if-not-exists',
            '--identity-provider', AuthPolicy::HOSTING_PROVIDER_ID,
            '--identity-issuer', $issuer,
            '--identity-subject', $ownerSub,
        ], $dsDir);
        if ($error !== null) {
            return $error;
        }

        // f. Mail token pro mail-router (D4) — jen s aktivním core.mail.
        $error = $this->mintMailToken($dsDir, $mailToken);
        if ($error !== null) {
            return $error;
        }

        // g. AI gateway backend (D5) — jen s `ai` sekcí payloadu a aktivním
        //    core.ai. (Krok h., token pro externí AI analyzer, zanikl
        //    s registrem analyzerů — #85 D22.)
        return $this->setupAiBackend($dsDir, $item);
    }

    /**
     * Kroky b2. a b3. zdroje dat pro převod (#191 D37): zapnutí modulů sekce
     * v jejím pořadí (už zapnutý modul = úspěch; odmítnutí politikou serveru
     * skončí chybou s výstupem příkazu) a párování zdroje převodu. Oba kroky
     * jdou opakovat — stejné párování se jen zapíše znovu.
     *
     * @return string|null chybová zpráva, null = úspěch
     */
    private function prepareConversion(string $dsDir, ConversionRequest $conversion): ?string
    {
        foreach ($conversion->modules as $moduleId) {
            $error = $this->runStep(
                'ds-module enable ' . $moduleId,
                [$this->shpdDsPath, 'ds-module', 'enable', $moduleId],
                $dsDir,
            );
            if ($error !== null) {
                return $error;
            }
        }

        $argv = [
            $this->shpdDsPath, 'raw-source', 'set', $conversion->source,
            '--transport=' . $conversion->transport,
        ];
        foreach ($conversion->settings as $name => $value) {
            $argv[] = '--setting=' . $name . '=' . $value;
        }
        return $this->runStep('raw-source set', $argv, $dsDir);
    }

    /**
     * Krok f. — `mail-router-setup --json` v adresáři DS; token jde do
     * confirm body. Retry po pádu za tímto krokem: existující klíč shodí
     * běh bez --force, druhý pokus rotuje s --force (neškodné — token na
     * hostingu stejně přepíše tento confirm, DS ještě poštu nepřijímá).
     */
    private function mintMailToken(string $dsDir, ?string &$mailToken): ?string
    {
        if (!$this->isModuleActiveForDs($dsDir, 'core.mail')) {
            $this->logLine('  mail-router-setup skipped — core.mail not active.');
            return null;
        }

        $this->logLine('  mail-router-setup…');
        $result = $this->runProcess([$this->shpdDsPath, 'mail-router-setup', '--json'], $dsDir);
        if ($result['exitCode'] !== 0) {
            $this->logLine('  mail-router-setup retry with --force…');
            $result = $this->runProcess([$this->shpdDsPath, 'mail-router-setup', '--json', '--force'], $dsDir);
        }
        if ($result['exitCode'] !== 0) {
            $tail = trim($result['output']);
            return sprintf(
                'mail-router-setup failed (exit %d)%s',
                $result['exitCode'],
                $tail !== '' ? ': ' . $tail : '',
            );
        }

        $token = $this->parseSetupOutput($result['output']);
        if ($token === null) {
            return 'mail-router-setup returned no parsable api_key JSON';
        }
        $mailToken = $token;
        return null;
    }

    /**
     * Krok g. — `ai-backend-set-key --base-url` v adresáři DS zapíše
     * gateway backend (D5). Idempotentní (set-key je upsert nad default
     * backendem, který zakládá MailAiProvisioner při ds-upgrade).
     * api_key v argv je lokální root kontext (proc_open s argv polem, žádný
     * shell) — do logu ani confirm.error ale nesmí: failure tail se maskuje.
     *
     * @param array<string, mixed> $item
     */
    private function setupAiBackend(string $dsDir, array $item): ?string
    {
        $ai = is_array($item['ai'] ?? null) ? $item['ai'] : null;
        if ($ai === null) {
            return null;
        }
        $apiKey = (string) ($ai['api_key'] ?? '');
        $baseUrl = (string) ($ai['base_url'] ?? '');
        if ($apiKey === '' || $baseUrl === '') {
            return 'Queue payload ai section is missing api_key/base_url';
        }

        if (!$this->isModuleActiveForDs($dsDir, 'core.ai')) {
            $this->logLine('  ai-backend-set-key skipped — core.ai not active.');
            return null;
        }

        $this->logLine('  ai-backend-set-key…');
        $result = $this->runProcess([
            $this->shpdDsPath, 'ai-backend-set-key',
            '--backend', 'default',
            '--api-key', $apiKey,
            '--base-url', $baseUrl,
        ], $dsDir);
        if ($result['exitCode'] !== 0) {
            $tail = trim(str_replace($apiKey, '***', $result['output']));
            return sprintf(
                'ai-backend-set-key failed (exit %d)%s',
                $result['exitCode'],
                $tail !== '' ? ': ' . $tail : '',
            );
        }
        return null;
    }

    /**
     * Výstup setup subprocesu (mail-router-setup)
     * prokládá stdout a stderr — vzít poslední JSON objekt s validním
     * api_key, dekorace okolo ignorovat.
     */
    private function parseSetupOutput(string $output): ?string
    {
        if (!preg_match_all('/\{[^{}]*\}/', $output, $matches)) {
            return null;
        }
        foreach (array_reverse($matches[0]) as $candidate) {
            $decoded = json_decode($candidate, true);
            if (!is_array($decoded)) {
                continue;
            }
            $apiKey = (string) ($decoded['api_key'] ?? '');
            if (preg_match('/^shpd_ak_[0-9a-f]{32}$/', $apiKey)) {
                return $apiKey;
            }
        }
        return null;
    }

    /**
     * Aktivní modul DS vč. tranzitivních závislostí — main.json nese jen
     * přímé moduly (install.*, přes sdílený čtenář {@see DataSourceInventory},
     * #126 D10), rezoluce přes ModuleLoader/ModuleResolver (vzor
     * DsUpgradeCommand::isModuleActive). Protected seam pro testy.
     * Fallback bez server.json = jen repo modules (vzor bin/shpd-ds).
     */
    protected function isModuleActiveForDs(string $dsDir, string $moduleId): bool
    {
        $direct = (new DataSourceInventory($this->dataSourcesDir))->read($dsDir)?->modules ?? [];
        if ($direct === []) {
            return false;
        }
        if (in_array($moduleId, $direct, true)) {
            return true;
        }

        try {
            $sc = new ServerConfig();
            $sc->load();
            $resolver = ModulePathResolver::fromServerConfig($sc, dirname(__DIR__, 3) . '/modules');
        } catch (\Throwable) {
            $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        }

        try {
            $errors = [];
            $resolved = ModuleResolver::resolve(ModuleLoader::loadAllModules($resolver), $direct, $errors);
        } catch (\Throwable $e) {
            $this->logLine('<error>  module resolution failed: ' . $e->getMessage() . '</error>');
            return false;
        }
        foreach ($resolved as $module) {
            if ($module->id === $moduleId) {
                return true;
            }
        }
        return false;
    }

    /**
     * clientSecret do `secrets/oidc-<id>.client-secret` (#126 D1, D2) a potom
     * merge providera bez tajemství do main.json — čistou transformaci dělá
     * MainConfigPatcher, read-modify-write se správným vlastníkem
     * {@see MainConfigFile::patch()} (tasks/hosting-sync-main-json-owner.md).
     * Selhání kteréhokoli zápisu = krok failed, main.json zůstává; log nikdy
     * nenese hodnotu.
     *
     * @param array<string, mixed> $provider položka bez `clientSecret`
     */
    private function patchAuthProvider(string $dsDir, array $provider, #[\SensitiveParameter] string $clientSecret): ?string
    {
        $secretName = DataSourceSecrets::oidcClientSecret((string) $provider['id']);
        try {
            $warnings = SecretsFileWriter::write($dsDir, $secretName, $clientSecret);
        } catch (\RuntimeException $e) {
            return 'auth.providers: ' . $e->getMessage();
        }
        foreach ($warnings as $warning) {
            $this->logLine('  [WARN] ' . $warning);
        }

        try {
            MainConfigFile::patch(
                $dsDir,
                static fn (array $config): array => MainConfigPatcher::mergeAuthProvider($config, $provider),
                $this->ownership,
            );
        } catch (\RuntimeException $e) {
            return 'auth.providers: ' . $e->getMessage();
        }
        $this->logLine('  auth.providers merged (' . AuthPolicy::HOSTING_PROVIDER_ID . '), client secret in secrets/' . $secretName . '.');
        return null;
    }

    // -------------------------------------------------------------------------
    // Inventura
    // -------------------------------------------------------------------------

    /**
     * Inventura pro hosting přes sdílený čtenář (#126 D10): jen id, název
     * a přímé moduly; nečitelný `main.json` se vynechá jako dřív.
     *
     * @return list<array{ds_id: string, name: string, modules: list<string>}>
     */
    private function buildInventory(): array
    {
        $inventory = [];
        foreach ((new DataSourceInventory($this->dataSourcesDir))->scan() as $info) {
            if (!$info->readable) {
                continue;
            }
            $inventory[] = [
                'ds_id' => $info->id,
                'name' => $info->name,
                'modules' => $info->modules,
            ];
        }
        return $inventory;
    }

    // -------------------------------------------------------------------------
    // HTTP + subprocesy
    // -------------------------------------------------------------------------

    /**
     * Zavolá hosting endpoint a vrátí `data` ze success envelope; chyba
     * (síť, ne-200, nevalidní JSON) → log + null.
     *
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>|null
     */
    private function callHosting(string $method, string $action, ?array $body): ?array
    {
        $url = $this->hosting->url . '/api/v1/_hosting/server/' . $action;
        $result = $this->performHttpRequest($method, $url, $body);

        if ($result['error'] !== null || $result['statusCode'] !== 200) {
            $this->logLine(sprintf(
                '<error>Hosting call %s failed: HTTP %d%s</error>',
                $action,
                $result['statusCode'],
                $result['error'] !== null ? ' (' . $result['error'] . ')' : '',
            ));
            return null;
        }

        $decoded = json_decode($result['body'], true);
        if (!is_array($decoded) || ($decoded['success'] ?? false) !== true) {
            $this->logLine("<error>Hosting call {$action} returned unexpected payload</error>");
            return null;
        }
        $data = $decoded['data'] ?? [];
        return is_array($data) ? $data : [];
    }

    /**
     * Jeden HTTP request — protected seam pro testy. Bearer = klíč serveru.
     *
     * @param array<string, mixed>|null $body JSON body (POST), null = bez těla
     * @return array{statusCode: int, body: string, error: ?string}
     */
    protected function performHttpRequest(string $method, string $url, ?array $body): array
    {
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $this->hosting->apiKey,
        ];
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::HTTP_TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => self::HTTP_CONNECT_TIMEOUT_SECONDS,
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($body ?? [], JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
        }
        $options[CURLOPT_HTTPHEADER] = $headers;

        $ch = curl_init();
        curl_setopt_array($ch, $options);
        $responseBody = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = $errno !== 0 ? curl_error($ch) : null;
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return [
            'statusCode' => $statusCode,
            'body' => $responseBody === false ? '' : (string) $responseBody,
            'error' => $error,
        ];
    }

    /** Spustí krok a při neúspěchu vrátí zprávu pro confirm failed. */
    private function runStep(string $label, array $argv, ?string $cwd): ?string
    {
        $this->logLine('  ' . $label . '…');
        $result = $this->runProcess($argv, $cwd);
        if ($result['exitCode'] === 0) {
            return null;
        }
        $tail = trim($result['output']);
        return sprintf('%s failed (exit %d)%s', $label, $result['exitCode'], $tail !== '' ? ': ' . $tail : '');
    }

    /**
     * Subprocess přes argv pole (žádný shell) — protected seam pro testy.
     * Timeout: SIGTERM, 5 s grace, pak SIGKILL (vzor CronCommand::runJob).
     *
     * `output` = konec proloženého stdout a stderr (pro hlášení chyby),
     * `stdout` = celý stdout (strojový výstup kroku); stdout nad strop
     * {@see STDOUT_MAX_BYTES} končí chybou kroku.
     *
     * @param list<string> $argv
     * @return array{exitCode: int, output: string, stdout?: string}
     */
    protected function runProcess(array $argv, ?string $cwd): array
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($argv, $descriptors, $pipes, $cwd);
        if (!is_resource($process)) {
            return ['exitCode' => -1, 'output' => 'proc_open failed', 'stdout' => ''];
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $deadline = microtime(true) + self::STEP_TIMEOUT_SECONDS;
        $output = '';
        $stdout = '';
        $stdoutOverflow = false;
        $exitCode = -1;

        $drain = function () use (&$output, &$stdout, &$stdoutOverflow, $pipes): void {
            foreach ([1, 2] as $i) {
                $chunk = @stream_get_contents($pipes[$i]);
                if (is_string($chunk) && $chunk !== '') {
                    $output = substr($output . $chunk, -self::OUTPUT_TAIL_BYTES);
                    if ($i === 1 && !$stdoutOverflow) {
                        $stdout .= $chunk;
                        if (strlen($stdout) > self::STDOUT_MAX_BYTES) {
                            $stdoutOverflow = true;
                            $stdout = '';
                        }
                    }
                }
            }
        };

        while (true) {
            $drain();
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exitCode = $status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process, 15); // SIGTERM
                $grace = microtime(true) + 5.0;
                while (microtime(true) < $grace) {
                    usleep(100_000);
                    $status = proc_get_status($process);
                    if (!$status['running']) {
                        break;
                    }
                }
                if ($status['running']) {
                    proc_terminate($process, 9); // SIGKILL
                }
                $output = substr($output . "\n[timeout]", -self::OUTPUT_TAIL_BYTES);
                break;
            }
            usleep(100_000);
        }

        $drain();
        foreach ($pipes as $pipe) {
            @fclose($pipe);
        }
        proc_close($process);

        if ($stdoutOverflow) {
            return ['exitCode' => -1, 'output' => '[stdout over limit]', 'stdout' => ''];
        }

        return ['exitCode' => $exitCode, 'output' => $output, 'stdout' => $stdout];
    }

    private function logLine(string $message): void
    {
        ($this->log)($message);
    }
}
