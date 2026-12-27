<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

use Shipard\Core\Config\DataClass;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Server\DataSourceInventory;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;

/**
 * Přechod zdroje dat do ostrého provozu (#56 D13, U10–U17) — plán a jeho
 * provedení. Jedno místo pro `shpd-ds ds-mode live` i pro pozdější akci
 * v aplikaci: volající jen vypisuje a ptá se.
 *
 * **Plán** ({@see plan()}) nic nemění: řekne, odkud se přechází, co bude
 * s daty (tabulka U10), jaká pojistka pošty bude platit po přechodu a co
 * k němu říkají moduly ({@see GoLiveHandlers::check()}). Blokuje poškozený
 * `state.json`, jiný stav než `active` a údržba, kterou nezapnul přechod.
 *
 * **Provedení** ({@see execute()}) pod zámkem zdroje dat:
 *
 *  1. plán znovu — jiný než potvrzený, nebo s blokem = konec bez zápisu;
 *  2. údržba (`manual`, `changedBy: ds-mode`): od teď do zdroje dat nikdo
 *     nezapisuje, do front nic nepřibude (U13);
 *  3. moduly uzavřou, co patří režimu, který končí
 *     ({@see GoLiveHandlers::finishPrevious()}) — dvakrát po sobě: druhý
 *     průchod zachytí, co doběhlo z požadavků rozpracovaných před údržbou.
 *     Co zůstane, je blok (U14);
 *  4. s prázdným začátkem reset včetně nastavení firmy (U18);
 *  5. `main.json` jedním zápisem: režim pryč, na produkci třída dat
 *     `realCopy`, po ukázkové sadě bez sady a účelu;
 *  6. `ds-upgrade` — už v ostrém režimu, takže po převodu doplní výchozí data;
 *  7. `state.json` jedním zápisem: cron zapnout, údržbu vypnout.
 *
 * **Selhání před krokem 5** údržbu vypne a starý režim zůstává (U16).
 * **Od kroku 5 dál** údržba zůstává: zdroj dat je ostrý, ale nedokončený,
 * a nic neposílá; další spuštění nad ním dokončí kroky 6 a 7 (U17,
 * {@see GoLivePlan::RESUME}).
 */
final class GoLive
{
    /** Kdo zapsal `state.json` — podle něj přechod pozná svoji údržbu. */
    public const string CHANGED_BY = 'ds-mode';
    /** Důvod údržby, kterou přechod zapíná. */
    public const string MAINTENANCE_REASON = 'manual';
    /** Původ třídy dat zapsané přechodem na produkčním serveru. */
    public const string ORIGIN = 'ds-mode live';

    public const string STEP_LOCK = 'lock';
    public const string STEP_CHECK = 'check';
    public const string STEP_MAINTENANCE = 'maintenance';
    public const string STEP_FINISH = 'finishPrevious';
    public const string STEP_RESET = 'reset';
    public const string STEP_CONFIG = 'config';
    public const string STEP_UPGRADE = 'upgrade';
    public const string STEP_STATE = 'state';

    private readonly string $dsDir;

    public function __construct(string $dsDir, private readonly GoLiveEnvironment $env)
    {
        $this->dsDir = rtrim($dsDir, '/');
    }

    /**
     * Plán nad živým zdrojem dat — nic nemění.
     *
     * @param ?GoLiveData $data volba dat od uživatele; `null` = neřekl
     * @throws GoLiveRefusal volba dat, kterou pravidla nedovolí
     */
    public function plan(?GoLiveData $data = null): GoLivePlan
    {
        $config = new DataSourceConfig($this->dsDir);
        $state = DataSourceState::load($this->dsDir);
        $from = $config->operatingMode();
        $ownMaintenance = self::isOwnMaintenance($state);
        $safetyAfter = MailSafetyConfig::resolve($this->env->serverMailSafety(), $config->getMailSafetySection(), false);
        $provisioningAfter = $config->hasSkipProvisioningFlag() ? ProvisioningMode::LegacyImport : ProvisioningMode::Standard;
        $heldDataset = (new DataSourceInventory(dirname($this->dsDir)))->read($this->dsDir)?->heldDataset();

        if ($from === OperatingMode::Live) {
            // Ostrý zdroj dat: buď dokončit přerušený přechod (U17), nebo nic.
            return new GoLivePlan(
                action: $ownMaintenance && !$state->isCorrupted() ? GoLivePlan::RESUME : GoLivePlan::NOTHING,
                from: $from,
                production: $this->env->isProduction(),
                data: null,
                needsDataChoice: false,
                heldDataset: $heldDataset,
                reset: null,
                resetRows: null,
                provisioningAfter: $provisioningAfter,
                state: $state,
                ownMaintenance: $ownMaintenance,
                mailSafetyAfter: $safetyAfter,
            );
        }

        $data = self::resolveData($from, $heldDataset, $data);
        $findings = $this->stateFindings($state, $ownMaintenance);

        $reset = null;
        $resetRows = null;
        if ($data === GoLiveData::Empty) {
            try {
                $service = $this->env->reset($config);
                $reset = $service->plan(companySettings: true);
                $resetRows = $service->estimateRows($reset);
            } catch (\Throwable $e) {
                ErrorLogger::error('go-live: reset plan could not be computed', ['error' => $e->getMessage()]);
                $findings[] = GoLiveFinding::block($this->text(
                    'reset.unavailable',
                    'The reset of the data source could not be planned: {error}',
                    ['error' => $e->getMessage()],
                ));
            }
        }

        // Dokud volba dat chybí, kontroly modulů počítají s tím, že data zůstanou.
        try {
            $context = $this->env->context($config, $data === GoLiveData::Empty, $this->env->now());
            array_push($findings, ...GoLiveHandlers::check($this->env->modules($config), $context));
        } catch (\Throwable $e) {
            ErrorLogger::error('go-live: module checks could not be run', ['error' => $e->getMessage()]);
            $findings[] = GoLiveFinding::block($this->text(
                'checks.unavailable',
                'The checks of the modules could not be run: {error}',
                ['error' => $e->getMessage()],
            ));
        }

        return new GoLivePlan(
            action: GoLivePlan::TRANSITION,
            from: $from,
            production: $this->env->isProduction(),
            data: $data,
            needsDataChoice: $data === null,
            heldDataset: $heldDataset,
            reset: $reset,
            resetRows: $resetRows,
            provisioningAfter: $provisioningAfter,
            state: $state,
            ownMaintenance: $ownMaintenance,
            mailSafetyAfter: $safetyAfter,
            findings: $findings,
        );
    }

    /**
     * Provede potvrzený plán.
     *
     * @param \Closure(): int $upgrade `ds-upgrade` ve stejném procesu; vrací exit kód
     * @param ?\Closure(string): void $onStep volá se před každým krokem (`STEP_*`)
     * @param ?callable(): void $onWait volá se jednou, když se na zámek čeká
     */
    public function execute(
        GoLivePlan $confirmed,
        \Closure $upgrade,
        ?\Closure $onStep = null,
        int $lockTimeoutSeconds = DataSourceUpgradeLock::DEFAULT_TIMEOUT,
        ?callable $onWait = null,
    ): GoLiveResult {
        if ($confirmed->action === GoLivePlan::NOTHING) {
            return new GoLiveResult(GoLiveResult::NOTHING, plan: $confirmed);
        }
        if (!$confirmed->isExecutable()) {
            return new GoLiveResult(GoLiveResult::BLOCKED, self::STEP_CHECK, $confirmed->findings, plan: $confirmed);
        }
        $step = $onStep ?? static function (string $step): void {
        };

        $step(self::STEP_LOCK);
        try {
            $lock = $this->env->lock();
            if (!$lock->acquire($lockTimeoutSeconds, $onWait)) {
                return new GoLiveResult(GoLiveResult::BUSY, self::STEP_LOCK, error: $lock->path());
            }
        } catch (\RuntimeException $e) {
            return new GoLiveResult(GoLiveResult::FAILED, self::STEP_LOCK, error: $e->getMessage());
        }

        try {
            // 1. Pod zámkem znovu `main.json`, `state.json` a všechny kontroly.
            $step(self::STEP_CHECK);
            try {
                $plan = $this->plan($confirmed->data);
            } catch (GoLiveRefusal $e) {
                return new GoLiveResult(GoLiveResult::CHANGED, self::STEP_CHECK, error: $e->getMessage());
            }
            if ($plan->fingerprint() !== $confirmed->fingerprint()) {
                return new GoLiveResult(GoLiveResult::CHANGED, self::STEP_CHECK, plan: $plan);
            }
            if ($plan->hasBlock()) {
                return new GoLiveResult(GoLiveResult::BLOCKED, self::STEP_CHECK, $plan->findings, plan: $plan);
            }

            return $plan->action === GoLivePlan::RESUME
                ? $this->finish($plan, $upgrade, $step, dataDeleted: false)
                : $this->transition($plan, $upgrade, $step);
        } finally {
            $lock->release();
        }
    }

    /** Údržba, kterou zapnul přechod — a nikdo po něm `state.json` nepřepsal. */
    public static function isOwnMaintenance(DataSourceState $state): bool
    {
        return $state->getMaintenanceReason() === self::MAINTENANCE_REASON
            && $state->getChangedBy() === self::CHANGED_BY;
    }

    /**
     * Tabulka U10: co se s daty stane podle režimu, ukázkové sady a volby.
     * `null` = uživatel si musí vybrat (zkušební režim bez ukázkových dat).
     *
     * @throws GoLiveRefusal
     */
    private static function resolveData(OperatingMode $from, ?string $heldDataset, ?GoLiveData $data): ?GoLiveData
    {
        if ($from === OperatingMode::Conversion) {
            if ($data === GoLiveData::Empty) {
                throw new GoLiveRefusal(
                    GoLiveRefusal::EMPTY_IN_CONVERSION,
                    'A data source in the conversion mode goes live with its data — it cannot be emptied here. To throw the conversion away use the Start over action (shpd-ds import-start-over).',
                );
            }
            return GoLiveData::Keep;
        }
        if ($heldDataset !== null) {
            if ($data === GoLiveData::Keep) {
                throw new GoLiveRefusal(
                    GoLiveRefusal::KEEP_WITH_DATASET,
                    "This data source holds the sample dataset '{$heldDataset}' — it can go live only empty (--empty).",
                );
            }
            if ($data === null) {
                throw new GoLiveRefusal(
                    GoLiveRefusal::DATASET_NEEDS_EMPTY,
                    "This data source holds the sample dataset '{$heldDataset}' — it can go live only empty. Say so with --empty: all its records and the company settings are deleted.",
                );
            }
        }
        return $data;
    }

    /**
     * Stav zdroje dat, ze kterého přejít nejde.
     *
     * @return list<GoLiveFinding>
     */
    private function stateFindings(DataSourceState $state, bool $ownMaintenance): array
    {
        if ($state->isCorrupted()) {
            return [GoLiveFinding::block($this->text(
                'state.corrupted',
                'config/state.json is damaged — the data source is closed. Repair it first (shpd-ds ds-state).',
            ))];
        }

        $findings = [];
        if ($state->getState() !== DataSourceState::ACTIVE) {
            $findings[] = GoLiveFinding::block($this->text(
                'state.notActive',
                'The data source is in the state {state} — it can go live only from the state active (shpd-ds ds-state).',
                ['state' => $state->getState()],
            ));
        }
        if ($state->isMaintenanceActive() && !$ownMaintenance) {
            $findings[] = GoLiveFinding::block($this->text(
                'state.maintenance',
                'The data source is in maintenance ({reason}) that somebody else switched on — finish that work and switch it off first (shpd-ds ds-state maintenance --off).',
                ['reason' => (string) $state->getMaintenanceReason()],
            ));
        }
        return $findings;
    }

    /** Kroky 2–5; od úspěšného kroku 5 pokračuje {@see finish()}. */
    private function transition(GoLivePlan $plan, \Closure $upgrade, \Closure $step): GoLiveResult
    {
        $now = $this->env->now();
        $empty = $plan->data === GoLiveData::Empty;
        // Konfigurace v režimu, který končí — pod ní moduly uzavírají své fronty.
        $config = new DataSourceConfig($this->dsDir);
        $current = self::STEP_MAINTENANCE;
        $dataDeleted = false;

        try {
            // 2. Údržba (U13).
            $step($current);
            $state = DataSourceState::load($this->dsDir);
            if (!$state->isMaintenanceActive()) {
                $state->withMaintenance(self::MAINTENANCE_REASON, $now)->save($this->dsDir, self::CHANGED_BY, $now);
            }

            // 3. Moduly uzavřou, co patří starému režimu (U14) — dvakrát:
            // druhý průchod zachytí, co do front doběhlo z požadavků, které
            // začaly před údržbou a skončily během prvního průchodu.
            $current = self::STEP_FINISH;
            $step($current);
            $modules = $this->env->modules($config);
            $context = $this->env->context($config, $empty, $now);
            for ($pass = 0; $pass < 2; $pass++) {
                $left = GoLiveHandlers::finishPrevious($modules, $context);
                if (GoLiveHandlers::hasBlock($left)) {
                    return new GoLiveResult(
                        GoLiveResult::BLOCKED,
                        $current,
                        $left,
                        maintenanceOn: !$this->endOwnMaintenance(),
                        plan: $plan,
                    );
                }
            }

            // 4. Prázdný začátek: reset včetně nastavení firmy (U18).
            if ($empty) {
                $current = self::STEP_RESET;
                $step($current);
                $reset = $this->env->reset($config);
                $dataDeleted = true;
                $reset->execute($reset->plan(companySettings: true));
            }

            // 5. `main.json` jedním zápisem.
            $current = self::STEP_CONFIG;
            $step($current);
            $stamp = DataSourceState::formatUtc($now);
            $production = $this->env->isProduction();
            $heldDataset = $plan->heldDataset;
            MainConfigFile::patch($this->dsDir, static function (array $data) use ($stamp, $production, $empty, $heldDataset): array {
                $data = MainConfigPatcher::withOperatingMode($data, OperatingMode::Live, $stamp);
                if ($empty) {
                    $data = MainConfigPatcher::withDatasetForgotten($data);
                    if ($heldDataset !== null) {
                        $data = MainConfigPatcher::withPurpose($data, null);
                    }
                }
                if ($production) {
                    $data = MainConfigPatcher::withDataClass($data, DataClass::RealCopy, self::ORIGIN, $stamp);
                }
                return $data;
            });
        } catch (\Throwable $e) {
            // U16: režim se nezměnil — údržbu vypnout, ať zdroj dat běží dál
            // ve starém režimu. Po resetu je prázdný; co s tím, řekne volající.
            ErrorLogger::error('go-live failed before the mode was changed', ['step' => $current, 'error' => $e->getMessage()]);
            return new GoLiveResult(
                GoLiveResult::FAILED,
                $current,
                error: $e->getMessage(),
                maintenanceOn: !$this->endOwnMaintenance(),
                dataDeleted: $dataDeleted,
                plan: $plan,
            );
        }

        return $this->finish($plan, $upgrade, $step, $dataDeleted);
    }

    /**
     * Kroky 6 a 7 nad zdrojem dat, který už je ostrý a v údržbě. Selhání
     * údržbu nechává (U17) — zdroj dat nic neposílá, dokud přechod nedoběhne.
     */
    private function finish(GoLivePlan $plan, \Closure $upgrade, \Closure $step, bool $dataDeleted): GoLiveResult
    {
        $failed = static fn (string $at, string $error): GoLiveResult => new GoLiveResult(
            GoLiveResult::FAILED,
            $at,
            error: $error,
            modeChanged: true,
            maintenanceOn: true,
            dataDeleted: $dataDeleted,
            plan: $plan,
        );

        // 6. `ds-upgrade` — už v ostrém režimu.
        $step(self::STEP_UPGRADE);
        try {
            $exit = $upgrade();
        } catch (\Throwable $e) {
            ErrorLogger::error('go-live: ds-upgrade failed', ['error' => $e->getMessage()]);
            return $failed(self::STEP_UPGRADE, $e->getMessage());
        }
        if ($exit !== 0) {
            return $failed(self::STEP_UPGRADE, "ds-upgrade ended with exit code {$exit}");
        }

        // 7. `state.json` jedním zápisem: cron zapnout, údržbu vypnout.
        $step(self::STEP_STATE);
        try {
            $now = $this->env->now();
            DataSourceState::load($this->dsDir)
                ->withCron(true)
                ->withoutMaintenance()
                ->save($this->dsDir, self::CHANGED_BY, $now);
        } catch (\Throwable $e) {
            ErrorLogger::error('go-live: state.json could not be written', ['error' => $e->getMessage()]);
            return $failed(self::STEP_STATE, $e->getMessage());
        }

        return new GoLiveResult(GoLiveResult::DONE, modeChanged: true, dataDeleted: $dataDeleted, plan: $plan);
    }

    /**
     * Vypne údržbu, kterou zapnul přechod (U16). Cizí údržbu nechává.
     *
     * @return bool zdroj dat už v údržbě není
     */
    private function endOwnMaintenance(): bool
    {
        try {
            $state = DataSourceState::load($this->dsDir);
            if (!$state->isMaintenanceActive()) {
                return true;
            }
            if (!self::isOwnMaintenance($state)) {
                return false;
            }
            $state->withoutMaintenance()->save($this->dsDir, self::CHANGED_BY, $this->env->now());
            return true;
        } catch (\Throwable $e) {
            ErrorLogger::error('go-live: maintenance could not be switched off', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /** @param array<string, scalar> $params */
    private function text(string $key, string $fallback, array $params = []): string
    {
        $catalog = $this->env->config()?->cfgItem(GoLiveHandlers::TEXTS_CFG_ITEM);
        return CatalogText::resolve(is_array($catalog) ? ($catalog['texts'] ?? null) : null, $key, $fallback, $params);
    }
}
