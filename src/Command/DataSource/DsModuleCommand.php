<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Cli\TailOutput;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\AddonChannel;
use Shipard\Core\Module\AddonOffer;
use Shipard\Core\Module\AddonPlan;
use Shipard\Core\Module\AddonRuleException;
use Shipard\Core\Module\DataSourceAddons;
use Shipard\Core\Module\ModuleChange;
use Shipard\Core\Module\ModuleChangeLog;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Core\Module\ModuleDisableChecks;
use Shipard\Core\Module\ModuleDisableFinding;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModulePolicy;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Shipard\Core\Server\OsUser;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Moduly zdroje dat — přehled a zapínání doplňků (#170 D5, tasks/addon-modules.md).
 *
 *   ds-module [list] [--json]            přímé moduly, aktivní moduly s druhem,
 *                                        dostupné doplňky a moduly z dalších kořenů
 *   ds-module enable <id> [--no-upgrade]
 *   ds-module disable <id> [--no-upgrade] [--force]
 *   ds-module finish <id>                dokončí nedokončenou změnu (ds-upgrade)
 *
 * `enable` přijme jen doplněk (`kind: addon`) nebo modul z dalšího kořene
 * (`extraModulesPath`) — jádro přichází s instalačním modulem a ten se
 * nemění (U2). Modul z dalšího kořene a omezený doplněk navíc musí zdroji
 * dat povolit politika serveru (`shpd-server module-policy`, #201) — konzole
 * ji neobejde, žádný `--force` pro ni není. Doplněk do zdroje dat nepřináší
 * jádro: moduly hlavního repozitáře, na kterých závisí a které doplňky
 * nejsou, musí být aktivní už předtím (#216 D1, D2) — ani pro to `--force`
 * není. Modul s `"offer": "none"` (#216 D5) spravuje jen konzole: příkaz
 * spuštěný stránkou Doplňky (`--change`) ho odmítne, z konzole se zapíná,
 * vypíná i dokončuje jako každý jiný a `list` ho vypíše s poznámkou.
 * `disable` jen modul uvedený přímo v `modules`, mimo
 * `install.*`, který žádný jiný aktivní modul nepotřebuje. Tabulky vypnutého
 * modulu v databázi zůstávají (docs/modules.md §9).
 *
 * Po zápisu `config/main.json` běží `ds-upgrade` ve stejném procesu (U1):
 * jinak by `main.json` tvrdil aktivní modul bez tabulek a dispatcher cronu,
 * který aktivní moduly čte z `main.json`, by pouštěl jeho úlohy.
 * `--no-upgrade` je pro dávkové použití. Selže-li upgrade, `main.json`
 * zůstává změněný — opravit chybu a pustit `shpd-ds ds-upgrade`.
 *
 * Pravidla (co jde zapnout a vypnout) nejsou tady, ale ve službě
 * {@see DataSourceAddons} — volá ji i stránka Doplňky (#178 D3); příkaz jen
 * skládá anglické věty ke kódům pravidel a říká službě, kdo se ptá
 * ({@see AddonChannel}: s `--change` aplikace, jinak konzole). `enable` a `disable` drží
 * {@see DataSourceUpgradeLock} od kontroly pravidel po konec upgradu (D5).
 *
 * **Kontroly před vypnutím** (#178 D10): `disable` pustí kontroly, které
 * deklarují moduly, jež vypnutím přestanou být aktivní
 * ({@see ModuleDisableChecks}). Blokující nález = exit 1 a nic se nemění;
 * `--force` ho přebije a zapíše do evidence. Varování se jen vypíše —
 * příkaz je neinteraktivní. Texty nálezů jsou anglicky.
 *
 * **Evidence změn** (#178 D6, D11): každá změna se zapíše do
 * `core_system_module_changes` ({@see ModuleChangeLog}) — kdo, co, výsledek.
 * Změnu ze stránky Doplňky založí request a příkaz ji převezme volbou
 * `--change=<id>`. Selže-li upgrade (nebo s `--no-upgrade`), změna zůstává
 * **nedokončená**; `finish <id>` pustí `ds-upgrade` pod zámkem a zapíše ho
 * jako změnu `upgrade`. Zdroj dat, který tabulku ještě nemá (první upgrade
 * na verzi s evidencí), dostane jen varování a změna proběhne bez záznamu.
 *
 * Bez interaktivního potvrzení; zápis přes {@see MainConfigFile::patch}.
 */
class DsModuleCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('ds-module')
             ->setDescription('List modules of the data source and enable or disable add-ons: list [--json] | enable <id> | disable <id> [--no-upgrade] [--force] | finish <id>')
             ->addArgument('action', InputArgument::OPTIONAL, 'list | enable | disable | finish', 'list')
             ->addArgument('id', InputArgument::OPTIONAL, 'Module id for enable / disable / finish (<group>.<module>)')
             ->addOption('json', null, InputOption::VALUE_NONE, 'list: machine-readable output')
             ->addOption('no-upgrade', null, InputOption::VALUE_NONE, 'enable / disable: only write config/main.json, do not run ds-upgrade')
             ->addOption('force', null, InputOption::VALUE_NONE, 'disable: override blocking findings of the checks before disabling')
             ->addOption('change', null, InputOption::VALUE_REQUIRED, 'enable / disable / finish: take over the change record created by the application (id of a running change)');
    }

    /** Evidence změn zdroje dat a právě zapisovaná změna — jen po dobu jednoho běhu. */
    private ?ModuleChangeLog $changeLog = null;
    private ?ModuleChange $change = null;

    protected function getDataSourceDir(): string
    {
        return getcwd();
    }

    /** Kořeny modulů ze server.json; bez čitelného server.json jen hlavní strom (vzor bin/shpd-ds). */
    protected function getModulePathResolver(): ModulePathResolver
    {
        $mainModulesPath = dirname(__DIR__, 3) . '/modules';
        try {
            $cfg = new ServerConfig();
            $cfg->load();
        } catch (\Throwable) {
            return new ModulePathResolver([$mainModulesPath]);
        }
        return ModulePathResolver::fromServerConfig($cfg, $mainModulesPath);
    }

    /**
     * Politika modulů serveru (#201); bez čitelného server.json nic povoleno
     * — modul z dalšího kořene pak stejně není vidět. Šev pro testy.
     */
    protected function getModulePolicy(): ModulePolicy
    {
        try {
            $cfg = new ServerConfig();
            $cfg->load();
        } catch (\Throwable) {
            return ModulePolicy::none();
        }
        return ModulePolicy::fromServerConfig($cfg);
    }

    /** Zámek zdroje dat — šev pro testy (adresář běhu mimo `/opt/shipard/run`). */
    protected function createUpgradeLock(string $dsDir): DataSourceUpgradeLock
    {
        return DataSourceUpgradeLock::forDataSource($dsDir);
    }

    protected function lockTimeoutSeconds(): int
    {
        return DataSourceUpgradeLock::DEFAULT_TIMEOUT;
    }

    /**
     * Evidence změn zdroje dat; `null` = tabulka chybí nebo databáze není
     * dostupná (změna pak proběhne bez záznamu). Šev pro testy.
     */
    protected function createChangeLog(DataSourceConfig $config): ?ModuleChangeLog
    {
        try {
            $log = new ModuleChangeLog(new DataSourceConnection($config));
            return $log->available() ? $log : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Kontext kontrol před vypnutím: spojení zdroje dat a konfigurace
     * v angličtině (texty CLI). Šev pro testy.
     */
    protected function createDisableCheckContext(DataSourceConfig $config, string $dsDir): ModuleDisableCheckContext
    {
        try {
            $runtime = ConfigRuntime::load($dsDir, 'en');
        } catch (\Throwable) {
            $runtime = null;
        }
        return new ModuleDisableCheckContext(new DataSourceConnection($config), $config, $runtime, 'en');
    }

    /**
     * Log aplikace pro změnu modulů — příkaz běží i odpojený od requestu
     * stránky Doplňky, bez nastavení by psal bez ID zdroje dat. Šev pro testy.
     */
    protected function configureLogging(DataSourceConfig $config, string $context): void
    {
        try {
            $cfg = new ServerConfig();
            $cfg->load();
            ErrorLogger::setLogLevel($cfg->getLogLevel());
            ErrorLogger::setLogPath($cfg->getLogFile());
        } catch (\Throwable) {
            // Bez server.json zůstává výchozí cesta logu.
        }
        ErrorLogger::setRequestContext($context);
        ErrorLogger::setDsId($config->getId());
    }

    /** Run ds-upgrade in the same process. Separate method so tests can override. */
    protected function runUpgrade(OutputInterface $output): int
    {
        $app = $this->getApplication();
        if ($app === null) {
            $output->writeln('<error>Cannot run ds-upgrade: no application context</error>');
            return Command::FAILURE;
        }
        return $app->find('ds-upgrade')->run(new ArrayInput([]), $output);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();
        if (!file_exists($dsDir . '/config/main.json')) {
            $output->writeln('<error>Error: Not a Shipard data source directory</error>');
            return Command::FAILURE;
        }

        try {
            $config = new DataSourceConfig($dsDir);
        } catch (\RuntimeException $e) {
            return $this->fail($output, 'config/main.json is unusable: ' . $e->getMessage());
        }

        try {
            $resolver = $this->getModulePathResolver();
            $definitions = [];
            foreach (ModuleLoader::loadAllModules($resolver) as $definition) {
                $definitions[$definition->id] = $definition;
            }
        } catch (\Throwable $e) {
            return $this->fail($output, 'Module definitions cannot be loaded: ' . $e->getMessage());
        }

        $action = (string) $input->getArgument('action');
        if ($action === 'list') {
            return $this->runList(new DataSourceAddons($definitions, $config->getModules(), $resolver, $this->getModulePolicy(), $config->getId()), $input, $output);
        }
        if (!in_array($action, ['enable', 'disable', 'finish'], true)) {
            return $this->fail($output, "Unknown action '{$action}'. Use: list [--json] | enable <id> | disable <id> [--no-upgrade]");
        }

        $id = $input->getArgument('id');
        if (!is_string($id) || $id === '') {
            return $this->fail($output, $action === 'finish'
                ? 'Usage: ds-module finish <id>'
                : "Usage: ds-module {$action} <id> [--no-upgrade]");
        }
        $noUpgrade = (bool) $input->getOption('no-upgrade');
        $force = (bool) $input->getOption('force');

        $takeOver = $input->getOption('change');
        if ($takeOver !== null && (!is_string($takeOver) || !ctype_digit($takeOver) || (int) $takeOver < 1)) {
            return $this->fail($output, '--change expects the id of a running change (a positive number).');
        }
        $takeOverId = $takeOver === null ? null : (int) $takeOver;

        // Zámek od kontroly pravidel po konec upgradu (#178 D5): pravidla se
        // vyhodnocují nad `main.json` přečteným až pod zámkem — mezi prvním
        // čtením a zámkem mohla doběhnout jiná změna.
        try {
            $lock = $this->createUpgradeLock($dsDir);
            $acquired = $lock->acquire($this->lockTimeoutSeconds(), static function () use ($output): void {
                $output->writeln('Waiting for another upgrade or module change of this data source to finish...');
            });
        } catch (\RuntimeException $e) {
            return $this->fail($output, 'Cannot take the data source upgrade lock: ' . $e->getMessage() . ' — check the run directory (shpd-server fix-permissions).');
        }
        if (!$acquired) {
            return $this->fail($output, sprintf(
                'Another upgrade or module change of this data source is still running (lock %s) — nothing was changed. Try again when it finishes.',
                $lock->path(),
            ));
        }

        // Od zámku dál jde výpis přes obal, který si drží konec — důvod
        // selhání pro evidenci změn (`output_tail`).
        $output = new TailOutput($output);
        $this->changeLog = null;
        $this->change = null;

        try {
            try {
                $config = new DataSourceConfig($dsDir);
            } catch (\RuntimeException $e) {
                return $this->fail($output, 'config/main.json is unusable: ' . $e->getMessage());
            }
            $this->configureLogging($config, "cli: ds-module {$action} {$id}");

            $this->changeLog = $this->createChangeLog($config);
            if ($this->changeLog === null) {
                if ($takeOverId !== null) {
                    return $this->fail($output, "Cannot take over change {$takeOverId}: the change history is unavailable (table " . ModuleChangeLog::TABLE . ' is missing or the database cannot be reached).');
                }
                if ($action === 'finish') {
                    return $this->fail($output, 'The change history is unavailable (table ' . ModuleChangeLog::TABLE . ' is missing or the database cannot be reached) — run: shpd-ds ds-upgrade');
                }
                $output->writeln('<comment>  [WARN] The change history is unavailable (table ' . ModuleChangeLog::TABLE . ' is missing or the database cannot be reached) — this change will not be recorded.</comment>');
            }
            if ($takeOverId !== null) {
                try {
                    $this->change = $this->changeLog->takeOver(
                        $takeOverId,
                        $id,
                        $action === 'finish' ? ModuleChange::ACTION_UPGRADE : $action,
                    );
                    ModuleChangeLog::holdActive($this->change->id);
                } catch (\RuntimeException $e) {
                    return $this->fail($output, 'Cannot take over the change: ' . $e->getMessage() . '.');
                }
            }

            $addons = new DataSourceAddons($definitions, $config->getModules(), $resolver, $this->getModulePolicy(), $config->getId());
            // Změnu převzatou z aplikace zadal správce zdroje dat na stránce
            // Doplňky — platí pro ni pravidla aplikace (#216 D5).
            $channel = $takeOverId !== null ? AddonChannel::App : AddonChannel::Console;

            return match ($action) {
                'enable' => $this->runEnable($id, $addons, $channel, $dsDir, $noUpgrade, $output),
                'disable' => $this->runDisable($id, $addons, $channel, $config, $dsDir, $noUpgrade, $force, $output),
                default => $this->runFinish($id, $addons, $channel, $output),
            };
        } catch (\Throwable $e) {
            // Nečekaná chyba nesmí nechat změnu viset jako běžící.
            $this->endChange(
                $this->change?->configWritten ?? false ? ModuleChange::STATE_INCOMPLETE : ModuleChange::STATE_FAILED,
                $e->getMessage(),
                $output,
            );
            throw $e;
        } finally {
            ModuleChangeLog::holdActive(null);
            $this->changeLog = null;
            $this->change = null;
            $lock->release();
        }
    }

    /**
     * Začátek zapisované změny: z konzole založí řádek, u změny převzaté
     * z aplikace (`--change`) řádek už je.
     *
     * @param list<ModuleDisableFinding> $findings nálezy kontrol před vypnutím
     *     — zapisují se jen změně z konzole; změna z aplikace nese ty, které
     *     uživatel potvrdil v dialogu
     */
    private function beginChange(
        string $module,
        string $action,
        bool $configWritten = false,
        array $findings = [],
        bool $forced = false,
    ): void {
        if ($this->changeLog === null || $this->change !== null) {
            return;
        }
        $this->change = $this->changeLog->start(
            $module,
            $action,
            ModuleChange::SOURCE_CLI,
            osUser: OsUser::current(),
            findings: ModuleDisableChecks::toArrays($findings),
            forced: $forced,
            configWritten: $configWritten,
        );
        ModuleChangeLog::holdActive($this->change->id);
    }

    private function markConfigWritten(): void
    {
        if ($this->changeLog === null || $this->change === null) {
            return;
        }
        $this->changeLog->markConfigWritten($this->change->id);
        $this->change = $this->changeLog->get($this->change->id) ?? $this->change;
    }

    /**
     * Uzavře zapisovanou změnu (pokud nějaká je). Úspěšná změna konec
     * výpisu neukládá.
     */
    private function endChange(string $state, ?string $message, OutputInterface $output): void
    {
        if ($this->changeLog === null || $this->change === null) {
            return;
        }
        $change = $this->change;
        $this->change = null;
        ModuleChangeLog::holdActive(null);

        $tail = $state !== ModuleChange::STATE_DONE && $output instanceof TailOutput ? $output->tail() : null;
        try {
            $this->changeLog->close($change->id, $state, $message, $tail);
        } catch (\Throwable $e) {
            $output->writeln('<comment>  [WARN] The change record could not be closed: ' . $e->getMessage() . '</comment>');
        }
        // Do logu aplikace jen změna ze stránky Doplňky: běží odpojená,
        // nikdo se na její výpis nedívá. Změnu z konzole vidí ten, kdo ji
        // spustil (log jde v CLI i na stderr), a je v evidenci.
        if ($change->source === ModuleChange::SOURCE_APP) {
            ErrorLogger::info('module change finished', [
                'change' => $change->id,
                'module' => $change->module,
                'action' => $change->action,
                'user' => $change->user,
                'state' => $state,
                'message' => $message,
            ]);
        }
    }

    /** Chyba, která změnu ukončí dřív, než cokoli zapsala. */
    private function refuse(OutputInterface $output, string $message): int
    {
        $code = $this->fail($output, $message);
        $this->endChange(ModuleChange::STATE_FAILED, $message, $output);
        return $code;
    }

    private function runList(DataSourceAddons $service, InputInterface $input, OutputInterface $output): int
    {
        $snapshot = $service->snapshot(AddonChannel::Console);
        $direct = $snapshot['direct'];
        $activeRows = $snapshot['active'];
        $addons = $snapshot['availableAddons'];
        $extra = $snapshot['availableExtraModules'];
        $errors = $snapshot['errors'];

        if ($input->getOption('json')) {
            $output->writeln((string) json_encode([
                'direct' => $direct,
                'active' => $activeRows,
                'availableAddons' => $addons,
                'availableExtraModules' => $extra,
                'errors' => $errors,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return Command::SUCCESS;
        }

        foreach ($errors as $error) {
            $output->writeln("<comment>  [WARN] {$error}</comment>");
        }

        $output->writeln('<comment>Direct modules (config/main.json):</comment>');
        foreach ($direct as $id) {
            $output->writeln("  <info>{$id}</info>");
        }
        if ($direct === []) {
            $output->writeln('  (none)');
        }

        $output->writeln('');
        $output->writeln(sprintf('<comment>Active modules (%d):</comment>', count($activeRows)));
        foreach ($activeRows as $row) {
            $notes = array_filter([
                $row['direct'] ? 'direct' : null,
                $row['extraRoot'] ? 'extra root' : null,
                $service->definition($row['id'])?->offer === AddonOffer::None ? self::MANAGED_NOTE : null,
            ]);
            $output->writeln(rtrim(sprintf('  %-28s %-8s %s', $row['id'], $row['kind'], implode(', ', $notes))));
        }

        $output->writeln('');
        $output->writeln('<comment>Available add-ons:</comment>');
        $this->writeAvailable($output, $addons);

        $output->writeln('');
        $output->writeln('<comment>Available modules from extra roots:</comment>');
        $this->writeAvailable($output, $extra);

        if ($addons !== [] || $extra !== []) {
            $output->writeln('');
            $output->writeln('Enable with: shpd-ds ds-module enable <id>');
        }

        return Command::SUCCESS;
    }

    /** Poznámka textového `list` u modulu s `offer: none` (#216 D5). */
    private const string MANAGED_NOTE = 'managed by the server operator, not offered in the application';

    /** @param list<array{id: string, name: string, offer: string}> $rows */
    private function writeAvailable(OutputInterface $output, array $rows): void
    {
        if ($rows === []) {
            $output->writeln('  (none)');
            return;
        }
        foreach ($rows as $row) {
            $output->writeln(sprintf(
                '  <info>%-28s</info> %s%s',
                $row['id'],
                $row['name'],
                $row['offer'] === AddonOffer::None->value ? ' (' . self::MANAGED_NOTE . ')' : '',
            ));
        }
    }

    private function runEnable(
        string $id,
        DataSourceAddons $addons,
        AddonChannel $channel,
        string $dsDir,
        bool $noUpgrade,
        OutputInterface $output,
    ): int {
        try {
            $plan = $addons->planEnable($id, $channel);
        } catch (AddonRuleException $e) {
            if ($e->rule === AddonRuleException::ALREADY_ACTIVE) {
                $output->writeln(sprintf(
                    '<comment>unchanged</comment> — module %s is already %s.',
                    $id,
                    $e->direct ? 'enabled' : 'active as a dependency of another module',
                ));
                $this->endChange(ModuleChange::STATE_DONE, 'unchanged — the module is already active', $output);
                return Command::SUCCESS;
            }
            if ($e->rule === AddonRuleException::WOULD_NOT_RESOLVE) {
                $output->writeln("<error>Cannot enable '{$id}' — the module list would not resolve; config/main.json is unchanged:</error>");
                foreach ($e->messages as $error) {
                    $output->writeln("<error>  {$error}</error>");
                }
                $this->endChange(ModuleChange::STATE_FAILED, 'The module list would not resolve: ' . implode('; ', $e->messages), $output);
                return Command::FAILURE;
            }
            return $this->refuse($output, self::ruleMessage(AddonPlan::ENABLE, $e));
        }

        // Co resolver hlásí už nad současným seznamem, zapnutí nebrání.
        foreach ($plan->warnings as $error) {
            $output->writeln("<comment>  [WARN] {$error}</comment>");
        }

        $this->beginChange($id, ModuleChange::ACTION_ENABLE);
        try {
            MainConfigFile::patch($dsDir, static function (array $raw) use ($id): array {
                $modules = self::rawModules($raw);
                if (!in_array($id, $modules, true)) {
                    $modules[] = $id;
                }
                return MainConfigPatcher::withModules($raw, $modules);
            });
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return $this->refuse($output, $e->getMessage());
        }
        $this->markConfigWritten();

        $output->writeln("Module <info>{$id}</info> enabled (config/main.json).");
        return $this->upgrade($id, $noUpgrade, $output);
    }

    private function runDisable(
        string $id,
        DataSourceAddons $addons,
        AddonChannel $channel,
        DataSourceConfig $config,
        string $dsDir,
        bool $noUpgrade,
        bool $force,
        OutputInterface $output,
    ): int {
        try {
            $plan = $addons->planDisable($id, $channel);
        } catch (AddonRuleException $e) {
            return $this->refuse($output, self::ruleMessage(AddonPlan::DISABLE, $e));
        }

        // Kontroly modulů, které vypnutím přestanou být aktivní (#178 D10).
        $findings = $this->disableFindings($plan, $config, $dsDir);
        $blocked = ModuleDisableChecks::hasBlock($findings);
        if ($findings !== []) {
            $output->writeln('Checks before disabling:');
            foreach ($findings as $finding) {
                $output->writeln(sprintf(
                    '  %s %s (%s)',
                    $finding->isBlock() ? '<error>[BLOCK]</error>' : '<comment>[WARN] </comment>',
                    $finding->message,
                    (string) $finding->module,
                ));
            }
        }
        if ($blocked && !$force) {
            return $this->refuse($output, "Cannot disable '{$id}' — the checks above block it; config/main.json is unchanged. Resolve the findings, or override them with --force.");
        }
        if ($blocked) {
            $output->writeln('<comment>Blocking findings are overridden by --force.</comment>');
        }

        $this->beginChange($id, ModuleChange::ACTION_DISABLE, findings: $findings, forced: $blocked);
        try {
            MainConfigFile::patch($dsDir, static function (array $raw) use ($id): array {
                $modules = array_values(array_filter(self::rawModules($raw), static fn (mixed $m): bool => $m !== $id));
                return MainConfigPatcher::withModules($raw, $modules);
            });
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return $this->refuse($output, $e->getMessage());
        }
        $this->markConfigWritten();

        $output->writeln("Module <info>{$id}</info> disabled (config/main.json).");
        $output->writeln('Its database tables are kept — disabling a module never drops data (docs/modules.md §9).');
        return $this->upgrade($id, $noUpgrade, $output);
    }

    /**
     * Nálezy kontrol před vypnutím. Nejde-li kontext sestavit (konfigurace
     * spojení) a některý modul kontrolu má, je to blokující nález —
     * fail-closed jako výjimka z kontroly samotné.
     *
     * @return list<ModuleDisableFinding>
     */
    private function disableFindings(AddonPlan $plan, DataSourceConfig $config, string $dsDir): array
    {
        $withChecks = array_values(array_filter(
            $plan->deactivated,
            static fn ($module): bool => $module->disableChecks !== [],
        ));
        if ($withChecks === []) {
            return [];
        }

        try {
            $context = $this->createDisableCheckContext($config, $dsDir);
        } catch (\Throwable $e) {
            return array_map(
                static fn ($module): ModuleDisableFinding => ModuleDisableFinding::block(
                    "The check of add-on {$module->name} could not be run: " . $e->getMessage(),
                )->forModule($module->id),
                $withChecks,
            );
        }
        return ModuleDisableChecks::run($withChecks, $context);
    }

    /** Anglická věta CLI ke kódu pravidla ({@see AddonRuleException}). */
    private static function ruleMessage(string $action, AddonRuleException $e): string
    {
        $id = $e->moduleId;
        return match ($e->rule) {
            AddonRuleException::NOT_FOUND => "Module '{$id}' not found in any module root.",
            AddonRuleException::NOT_OFFERED => "Module '{$id}' is managed by the server operator — it cannot be changed from the application. Use the console: shpd-ds ds-module.",
            AddonRuleException::INSTALL_MODULE => $action === AddonPlan::ENABLE
                ? "'{$id}' is an install module — it defines the data source and cannot be enabled as an add-on."
                : "'{$id}' is an install module — it defines the data source and cannot be disabled.",
            AddonRuleException::CORE_MODULE => "'{$id}' is a core module — core modules come with the install module and are not enabled separately. Only add-ons (kind: addon) and modules from extra roots can be enabled.",
            AddonRuleException::NOT_ALLOWED => "Module '{$id}' is not allowed for this data source by the server module policy — ask the server administrator (shpd-server module-policy allow).",
            AddonRuleException::MISSING_PREREQUISITE => sprintf(
                "Module '%s' requires modules that this data source does not have: %s — add-ons cannot bring core modules in.",
                $id,
                implode(', ', $e->prerequisites),
            ),
            AddonRuleException::NOT_DIRECT => sprintf(
                "Module '%s' is not enabled directly — it is active as a dependency of %s and cannot be disabled.",
                $id,
                implode(', ', $e->requiredBy),
            ),
            AddonRuleException::NOT_ENABLED => "Module '{$id}' is not enabled in this data source (not listed in config/main.json modules).",
            AddonRuleException::REQUIRED_BY => sprintf(
                "Module '%s' cannot be disabled — it would stay active, it is required by: %s.",
                $id,
                implode(', ', $e->requiredBy),
            ),
            default => $e->getMessage(),
        };
    }

    private function upgrade(string $id, bool $noUpgrade, OutputInterface $output): int
    {
        if ($noUpgrade) {
            $output->writeln('<comment>Schema and configuration are not upgraded yet (--no-upgrade). Run: shpd-ds ds-upgrade</comment>');
            // `main.json` je změněný a upgrade neproběhl = nedokončená změna;
            // uzavře ji další úspěšný ds-upgrade (U3).
            $this->endChange(ModuleChange::STATE_INCOMPLETE, 'ds-upgrade was skipped (--no-upgrade)', $output);
            return Command::SUCCESS;
        }

        if ($this->runUpgrade($output) !== Command::SUCCESS) {
            $output->writeln("<error>ds-upgrade failed — config/main.json is already changed ('{$id}'). Fix the error above and run: shpd-ds ds-upgrade</error>");
            $this->endChange(ModuleChange::STATE_INCOMPLETE, 'ds-upgrade failed', $output);
            return Command::FAILURE;
        }
        $this->endChange(ModuleChange::STATE_DONE, null, $output);
        return Command::SUCCESS;
    }

    /**
     * `finish <id>` (#178 U3): dokončí nedokončenou změnu modulu — pustí
     * `ds-upgrade` pod zámkem a zapíše ho jako změnu `upgrade`. Jen když
     * poslední změna modulu je nedokončená; starou změnu uzavře úspěšný
     * upgrade sám ({@see ModuleChangeLog::closeIncomplete()}). Pravidla
     * dokončení nemá, jen kanál: změnu modulu s `offer: none` stránka
     * Doplňky nedokončí (#216 D5).
     */
    private function runFinish(string $id, DataSourceAddons $addons, AddonChannel $channel, OutputInterface $output): int
    {
        $log = $this->changeLog;
        if ($log === null) {
            return $this->fail($output, 'The change history is unavailable.');
        }

        try {
            $addons->planFinish($id, $channel);
        } catch (AddonRuleException $e) {
            return $this->refuse($output, self::ruleMessage(AddonPlan::FINISH, $e));
        }

        // Zámek držíme my — běžící řádek jiné změny je buď přerušený, nebo
        // čerstvě založený aplikací a čeká na svůj proces.
        $last = $log->lastOf($id, $this->change?->id);
        if ($last === null || !$last->isOpenIncomplete(false, $log->now())) {
            return $this->refuse($output, "Module '{$id}' has no unfinished change — nothing to finish.");
        }

        $this->beginChange($id, ModuleChange::ACTION_UPGRADE, configWritten: true);
        $this->markConfigWritten();

        $output->writeln("Finishing the unfinished change of <info>{$id}</info> (ds-upgrade).");
        if ($this->runUpgrade($output) !== Command::SUCCESS) {
            $output->writeln("<error>ds-upgrade failed — the change of '{$id}' stays unfinished. Fix the error above and run: shpd-ds ds-module finish {$id}</error>");
            $this->endChange(ModuleChange::STATE_INCOMPLETE, 'ds-upgrade failed', $output);
            return Command::FAILURE;
        }
        $this->endChange(ModuleChange::STATE_DONE, null, $output);
        return Command::SUCCESS;
    }

    /**
     * Seznam `modules` ze surového `main.json` v původním pořadí; opakované
     * ID se sloučí do prvního výskytu (jiný typ nechá odmítnout patcher).
     *
     * @param array<string, mixed> $raw
     * @return list<mixed>
     */
    private static function rawModules(array $raw): array
    {
        $modules = [];
        foreach (is_array($raw['modules'] ?? null) ? $raw['modules'] : [] as $moduleId) {
            if (!is_string($moduleId) || !in_array($moduleId, $modules, true)) {
                $modules[] = $moduleId;
            }
        }
        return $modules;
    }

    private function fail(OutputInterface $output, string $message): int
    {
        $output->writeln("<error>{$message}</error>");
        return Command::FAILURE;
    }
}
