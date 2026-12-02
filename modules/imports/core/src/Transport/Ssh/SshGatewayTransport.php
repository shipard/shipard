<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport\Ssh;

use Shipard\Core\Server\FileOwnership;
use Shipard\Module\Imports\Core\Raw\ByteSize;
use Shipard\Module\Imports\Core\Transport\FetchContext;
use Shipard\Module\Imports\Core\Transport\FetchedPackage;
use Shipard\Module\Imports\Core\Transport\FetchProgress;
use Shipard\Module\Imports\Core\Transport\ImportTransport;
use Shipard\Module\Imports\Core\Transport\TransportCheck;
use Shipard\Module\Imports\Core\Transport\TransportFailed;

/**
 * Přenos `sshGateway` (#185 D50, D52, task U6): klient brány
 * `shpd-raw-export` na zdrojovém serveru. Přes SSH identitu serveru nechá
 * bránu vyrobit balík, stáhne ho `rsync`, uklidí ho na zdroji a stáhne
 * přílohy. Protokol je v `docs/raw-layer.md` kap. 12.
 *
 * - **Nabídka konektoru** nese `profile` — absolutní cestu k profilu
 *   baliče (konektor ji staví ze svého adresáře).
 * - **Nastavení párování** nese `remote` — jméno zdrojového serveru
 *   v `/etc/shipard/ssh/config`.
 *
 * Třída vzniká bez argumentů (registr přenosů); identitu a náhradu `ssh`
 * berou jen testy.
 */
final class SshGatewayTransport implements ImportTransport
{
    public const TYPE = 'sshGateway';

    /** Klíče profilu, které přijme brána (`PROFILE_KEYS` v `shpd-raw-export.py`). */
    public const PROFILE_KEYS = ['name', 'excludeTables', 'excludeTablePatterns', 'redactColumns', 'configFiles'];
    /** Největší profil, který brána přijme na stdin. */
    public const PROFILE_MAX_BYTES = 1_048_576;

    /**
     * Verze brány a baličů v tomto checkoutu (`scripts/raw-pack/`). Jiná
     * verze na zdrojovém serveru je jen informace — kopie v cizím repu
     * může být starší (D53); kompatibilitu říká verze protokolu.
     */
    public const SHIPPED_GATEWAY = '1.1.0';
    public const SHIPPED_PACKERS = ['mysql' => '1.1.0'];
    /**
     * První verze brány, která přijme profil s `configFiles` (D74). Starší
     * brána takový profil odmítne celý — na rozdíl od ostatních rozdílů
     * verzí je to chyba, ne informace.
     */
    public const CONFIG_FILES_SINCE = '1.1.0';

    private readonly GatewayClient $client;

    /**
     * @param SshIdentity|null $identity jiný adresář identity než `/etc/shipard/ssh` (testy)
     * @param list<string> $sshPrefix co se pouští místo `ssh` (testy bez sshd)
     */
    public function __construct(?SshIdentity $identity = null, array $sshPrefix = ['ssh'])
    {
        $this->client = new GatewayClient(new SshCommand($identity ?? new SshIdentity(), $sshPrefix));
    }

    public function checkOffer(array $params): array
    {
        $problems = [];
        foreach (array_diff(array_keys($params), ['profile']) as $unknown) {
            $problems[] = "unknown parameter '{$unknown}'";
        }

        $profile = $params['profile'] ?? null;
        if (!is_string($profile) || !str_starts_with($profile, '/')) {
            $problems[] = "parameter 'profile' must be the absolute path of the packer profile";
            return $problems;
        }
        if (!is_file($profile) || !is_readable($profile)) {
            $problems[] = "the packer profile {$profile} does not exist or cannot be read";
            return $problems;
        }
        if ((int) @filesize($profile) > self::PROFILE_MAX_BYTES) {
            $problems[] = "the packer profile {$profile} is larger than 1 MiB";
            return $problems;
        }
        $data = json_decode((string) @file_get_contents($profile), true);
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            $problems[] = "the packer profile {$profile} is not a JSON object";
            return $problems;
        }
        $unknown = array_values(array_diff(array_map('strval', array_keys($data)), self::PROFILE_KEYS));
        if ($unknown !== []) {
            $problems[] = "the packer profile {$profile} has keys the gateway does not accept: " . implode(', ', $unknown);
        }
        return $problems;
    }

    public function checkSettings(array $settings): array
    {
        $problems = [];
        $remote = $settings['remote'] ?? null;
        if (!is_string($remote) || $remote === '') {
            $problems[] = "setting 'remote' is missing — the name of the source server in the ssh config of this server (--setting=remote=<alias>)";
        } elseif (!SshCommand::isAlias($remote)) {
            $problems[] = "setting 'remote' must be a name from the ssh config: letters, digits and . _ -, starting with a letter or digit";
        }
        foreach (array_diff(array_keys($settings), ['remote']) as $unknown) {
            $problems[] = "unknown setting '{$unknown}' — sshGateway knows only 'remote'";
        }
        return $problems;
    }

    public function check(FetchContext $context): TransportCheck
    {
        $alias = (string) $context->settings['remote'];
        $code = $context->source;

        $missing = $this->client->ssh()->identity()->missing();
        if ($missing !== []) {
            return new TransportCheck($missing);
        }
        try {
            $hello = $this->client->hello($alias);
        } catch (TransportFailed $e) {
            return new TransportCheck([$e->getMessage()]);
        }

        $info = ["gateway on '{$alias}': version {$hello->gateway}, this server is its client '{$hello->client}'"];
        if ($hello->gateway !== self::SHIPPED_GATEWAY) {
            $info[] = "the gateway is version {$hello->gateway}, this server ships " . self::SHIPPED_GATEWAY;
        }
        foreach ($hello->packers as $engine => $version) {
            $shipped = self::SHIPPED_PACKERS[$engine] ?? null;
            if ($version === null) {
                $info[] = "the packer of engine '{$engine}' is missing or does not answer on the source server";
            } elseif ($shipped !== null && $version !== $shipped) {
                $info[] = "the packer of engine '{$engine}' is version {$version}, this server ships {$shipped}";
            }
        }

        if (!$hello->speaksProtocol()) {
            return new TransportCheck(
                ["the gateway on '{$alias}' speaks protocol '{$hello->protocol}', this server needs '" . GatewayClient::PROTOCOL
                    . "' — update the gateway on the source server"],
                $info,
            );
        }

        $wanted = self::profileConfigFiles($context->params['profile'] ?? null);
        if ($wanted !== [] && !self::acceptsConfigFiles($hello->gateway)) {
            return new TransportCheck(
                ["the gateway on '{$alias}' is version {$hello->gateway} and refuses a profile with 'configFiles' (needs "
                    . self::CONFIG_FILES_SINCE . ' or newer) — update the gateway and the packer on the source server'],
                $info,
            );
        }

        $source = $hello->source($code);
        if ($source === null) {
            return new TransportCheck(
                ["source {$code} is not allowed on '{$alias}' for the client '{$hello->client}'"
                    . " — on the source server: shpd-raw-export allow {$code} {$hello->client}"],
                $info,
            );
        }

        $problems = [];
        if ($context->expectsAttachments && !$source['hasAttachments']) {
            $problems[] = "the snapshot of source {$code} lists attachments, but the gateway on '{$alias}' offers none for it"
                . " — on the source server set the attachments directory of the source (shpd-raw-export source set {$code} … --attachments-dir=<path>)";
        }
        // O tom, co smí ze zdroje ven, rozhoduje registr brány (D74): soubor
        // profilu, který zdroj nepovoluje, balík ponese jako chybějící.
        $notProvided = array_values(array_diff($wanted, $source['configFiles']));
        if ($notProvided !== []) {
            $info[] = "source {$code} on '{$alias}' will not provide these config files of the profile: "
                . implode(', ', $notProvided) . ' — they will be recorded as missing'
                . " (on the source server: shpd-raw-export source set {$code} … --config-root=<path> --config-file=<path>…)";
        }
        return new TransportCheck($problems, $info, $source['synthetic']);
    }

    /**
     * Konfigurační soubory zdroje, které profil baliče chce. Nečitelný
     * profil hlásí `checkOffer()`, tvar cest balič.
     *
     * @return list<string>
     */
    private static function profileConfigFiles(mixed $profile): array
    {
        if (!is_string($profile) || !is_file($profile)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($profile), true);
        $files = is_array($data) && is_array($data['configFiles'] ?? null) ? $data['configFiles'] : [];
        return array_values(array_unique(array_filter($files, is_string(...))));
    }

    private static function acceptsConfigFiles(string $gatewayVersion): bool
    {
        return preg_match('/^\d+(\.\d+){0,2}\z/', $gatewayVersion) === 1
            && version_compare($gatewayVersion, self::CONFIG_FILES_SINCE, '>=');
    }

    public function fetchPackage(FetchContext $context, string $targetDir, FetchProgress $progress): FetchedPackage
    {
        $alias = (string) $context->settings['remote'];
        $code = $context->source;

        $progress->message("Asking the gateway on '{$alias}' to pack source {$code}");
        $packed = $this->client->pack($alias, $code, (string) $context->params['profile'], self::indented($progress));
        $packageId = $packed['package'];

        // Balík na zdroji už existuje — cokoli se teď nepovede, uklidí se i tam.
        try {
            $dir = rtrim($targetDir, '/') . '/' . $packageId;
            if (!@mkdir($dir, 0700) && !is_dir($dir)) {
                throw new TransportFailed("cannot create the local package directory {$dir}");
            }
            @chmod($dir, 0700);

            $progress->message("Downloading package {$packageId} ({$packed['files']} files, " . ByteSize::format($packed['bytes']) . ')');
            // Celek průběhu dává odpověď `pack`.
            $total = $packed['bytes'] > 0 ? $packed['bytes'] : null;
            $this->client->downloadPackage(
                $alias,
                $code,
                $packageId,
                $dir,
                self::indented($progress),
                static fn (int $bytes) => $progress->bytes($bytes, $total),
            );

            // Balík nese tajemství (D39) — soubory jen pro vlastníka, ať je
            // na zdroji měly jakkoli. I konfigurační soubory v `config/`.
            self::restrict($dir);
        } catch (\Throwable $e) {
            try {
                $this->client->clean($alias, $code, $packageId);
            } catch (\Throwable) {
                // Původní chyba je důležitější; balík na zdroji smaže brána po 24 hodinách.
            }
            throw $e instanceof TransportFailed ? $e : new TransportFailed($e->getMessage(), 0, $e);
        }

        return new FetchedPackage($packageId, $dir, $packed['files'], $packed['bytes']);
    }

    public function cleanupPackage(FetchContext $context, FetchedPackage $package): void
    {
        $this->client->clean((string) $context->settings['remote'], $context->source, $package->remoteId);
    }

    public function syncAttachments(FetchContext $context, string $attDir, FetchProgress $progress): void
    {
        $alias = (string) $context->settings['remote'];
        $progress->message("Downloading attachments of source {$context->source} from '{$alias}'");
        // Celek průběhu je součet ze seznamu příloh snímku.
        $total = $context->attachmentsBytes !== null && $context->attachmentsBytes > 0 ? $context->attachmentsBytes : null;
        $this->client->downloadAttachments(
            $alias,
            $context->source,
            $attDir,
            $this->ownerForRoot($context->dsConfig->getDataSourceDir()),
            self::indented($progress),
            static fn (int $bytes) => $progress->bytes($bytes, $total),
        );
    }

    /**
     * Pod rootem dostanou stažené soubory vlastníka zdroje dat (`--chown`)
     * — jinak by je PHP-FPM ani cron nepřečetly a `doctor` by je hlásil.
     * Běh pod shipard-userem `--chown` nepotřebuje.
     */
    private function ownerForRoot(string $dataSourceDir): ?string
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return null;
        }
        $stat = @stat(FileOwnership::dataSourceReference($dataSourceDir));
        if ($stat === false) {
            throw new TransportFailed("cannot determine the owner of the data source {$dataSourceDir}");
        }
        return FileOwnership::ownerSpec((int) $stat['uid'], (int) $stat['gid']);
    }

    /** Soubory 0600 a adresáře 0700 v celém staženém balíku; symlinky se nenásledují. */
    private static function restrict(string $dir): void
    {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $name) {
            $path = $dir . '/' . $name;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                @chmod($path, 0700);
                self::restrict($path);
            } elseif (is_file($path)) {
                @chmod($path, 0600);
            }
        }
    }

    /** @return callable(string $line): void */
    private static function indented(FetchProgress $progress): callable
    {
        return static function (string $line) use ($progress): void {
            $progress->message('  ' . $line);
        };
    }
}
