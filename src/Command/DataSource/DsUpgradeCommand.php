<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Ai\AiFunctionRegistry;
use Shipard\Core\Ai\ModelCatalog;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Config\ProvisioningLanguage;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\ExtensionDefinition;
use Shipard\Core\Database\LineageSchemaCleanup;
use Shipard\Core\Database\SchemaComparator;
use Shipard\Core\Database\SchemaValidator;
use Shipard\Core\Database\SqlGenerator;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Database\TableMerger;
use Shipard\Core\Module\ModuleChangeLog;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Core\Module\ModuleProvisioner;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Core\Server\DataSourceSecretsMigrator;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Server\FileOwnership;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Shipard\Core\Server\PermissionSpec;
use Shipard\Core\Settings\AccountChartParameters;
use Shipard\Core\Settings\LayerCParameters;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Core\Version;
use Shipard\Module\Base\Places\PlaceKindsProvisioner;
use Shipard\Module\Base\Places\PlaceTypes;
use Shipard\Module\Core\Ai\AiFunctionProvisioner;
use Shipard\Module\Core\Mail\MailAiProvisioner;
use Shipard\Module\Core\Mail\MailRouterProvisioner;
use Shipard\Module\Core\Mail\Preprocess\PreprocessRulesProvisioner;
use Shipard\Module\Core\Units\UnitCodeBackfill;
use Shipard\Module\Core\Units\UnitsProvisioner;
use Shipard\Module\Docs\Core\BoundNumberSeriesProvisioner;
use Shipard\Module\Core\Prints\PrintTextDocument;
use Shipard\Module\Core\Prints\Upgrade\PrintTextsMarkdownConversion;
use Shipard\Module\Docs\Core\NumberSeriesCodeBackfill;
use Shipard\Module\Economy\WorkOrders\Upgrade\LegacyInvoicingAlertsCleanup;
use Shipard\Module\Docs\Core\NumberSeriesProvisioner;
use Shipard\Module\Economy\Accbal\BalancesProvisioner;
use Shipard\Module\Economy\Accbal\ClearingInfrastructureProvisioner;
use Shipard\Module\Economy\Accounting\AccountChartProvisioner;
use Shipard\Module\Economy\Accounting\OffBalanceAccountsProvisioner;
use Shipard\Module\Economy\Accounting\TransitAccountsProvisioner;
use Shipard\Module\Economy\Assets\AccountingGroupsProvisioner;
use Shipard\Module\Economy\Assets\Posting\AssetPostingSeries;
use Shipard\Module\Economy\Assets\Posting\AssetPostingSeriesProvisioner;
use Shipard\Module\Economy\Codebooks\FiscalYearsProvisioning;
use Shipard\Module\Economy\Codebooks\VatRegistrationCodeBackfill;
use Shipard\Module\Economy\Items\ItemKindCodeBackfill;
use Shipard\Module\Economy\Items\ItemKindsProvisioner;
use Shipard\Module\Economy\Vat\Accounting\VatReturnAccountingService;
use Shipard\Module\Economy\Vat\ReportPeriodsProvisioner;
use Shipard\Module\Economy\Vat\VatOutputsMapping;
use Shipard\Module\Tasks\Core\Upgrade\TasksRebuildConversion;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class DsUpgradeCommand extends Command
{
    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
        private readonly ?ServerConfig $serverConfig = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ds-upgrade')
             ->setDescription('Upgrade the data source schema and configuration');
    }

    protected function getDataSourceDir(): string
    {
        return getcwd();
    }

    protected function getModulePathResolver(): ModulePathResolver
    {
        $cfg = $this->serverConfig;
        if ($cfg === null) {
            $cfg = new ServerConfig();
            $cfg->load();
        }
        return ModulePathResolver::fromServerConfig($cfg, dirname(__DIR__, 3) . '/modules');
    }

    /** Server mode; 'development' when server.json is missing (production always has it). */
    protected function getServerMode(): string
    {
        try {
            $cfg = $this->serverConfig;
            if ($cfg === null) {
                $cfg = new ServerConfig();
                $cfg->load();
            }
            return $cfg->getMode();
        } catch (\Throwable) {
            return 'development';
        }
    }

    /** Šev pro testy (vlastník `main.json` bez roota). */
    protected function createSecretsMigrator(): DataSourceSecretsMigrator
    {
        return new DataSourceSecretsMigrator();
    }

    /**
     * Krok 0 režimu zdroje dat: `"conversion": true` bez `operatingMode`
     * přepíše na nový klíč ({@see MainConfigPatcher::withLegacyConversionMigrated()}).
     * Soubor se přepisuje jen tehdy, když je co převést; chybějící nebo
     * nečitelný `main.json` tu chybou není — ohlásí ho `DataSourceConfig`.
     *
     * @return bool `true` = klíč byl přepsán
     * @throws \RuntimeException zápis se nepovedl, původní soubor zůstává
     */
    protected function migrateLegacyConversionKey(string $dsDir): bool
    {
        $content = @file_get_contents(MainConfigFile::path($dsDir));
        $raw = $content === false ? null : json_decode($content, true);
        if (!is_array($raw)) {
            return false;
        }
        $changedAt = DataSourceState::formatUtc(new \DateTimeImmutable());
        if (MainConfigPatcher::withLegacyConversionMigrated($raw, $changedAt) === $raw) {
            return false;
        }
        MainConfigFile::patch(
            $dsDir,
            static fn (array $config): array => MainConfigPatcher::withLegacyConversionMigrated($config, $changedAt),
            $this->mainConfigOwnership(),
        );
        return true;
    }

    /** Šev pro testy (vlastník `main.json` bez roota); `null` = skutečný vlastník. */
    protected function mainConfigOwnership(): ?FileOwnership
    {
        return null;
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
     * Celý upgrade běží pod zámkem zdroje dat (#178 D5, U2): dva upgrady,
     * ani upgrade a změna modulů z aplikace, se v jednom zdroji dat
     * nepotkají a dispatcher cronu zdroj dat po dobu upgradu přeskočí. Zámek
     * je v procesu znovu vstupitelný — `ds-module` ho drží a volá `ds-upgrade`
     * ve stejném procesu. Bez zámku se neběží: nejde-li soubor otevřít nebo
     * se na zámek nedočká, příkaz končí chybou a nic nemění.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();

        try {
            $lock = $this->createUpgradeLock($dsDir);
            $acquired = $lock->acquire($this->lockTimeoutSeconds(), static function () use ($output): void {
                $output->writeln('Waiting for another upgrade or module change of this data source to finish...');
            });
        } catch (\RuntimeException $e) {
            $output->writeln('<error>  [ERROR] Cannot take the data source upgrade lock: ' . $e->getMessage() . '</error>');
            $output->writeln('<error>          Check the run directory: shpd-server fix-permissions</error>');
            return Command::FAILURE;
        }
        if (!$acquired) {
            $output->writeln(sprintf(
                '<error>  [ERROR] Another upgrade or module change of this data source is still running (lock %s).</error>',
                $lock->path(),
            ));
            $output->writeln('<error>          Nothing was upgraded. Wait for it to finish and run: shpd-ds ds-upgrade</error>');
            return Command::FAILURE;
        }

        try {
            return $this->runUpgradeSteps($dsDir, $output);
        } finally {
            $lock->release();
        }
    }

    private function runUpgradeSteps(string $dsDir, OutputInterface $output): int
    {
        $modulePathResolver = $this->getModulePathResolver();

        // Step 0: tajemství z config/main.json do secrets/ (#126 D4) — jen
        // soubory, před sestavením DataSourceConfig; výpis i bez -v. Chyba
        // = konfigurace zůstává, jak byla. Migrátor zůstává natrvalo (obnova
        // starší zálohy přinese starý main.json).
        try {
            $migration = $this->createSecretsMigrator()->migrate($dsDir);
        } catch (\RuntimeException $e) {
            $output->writeln('<error>  [ERROR] Secrets migration failed: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        if ($migration->moved !== []) {
            $output->writeln(sprintf(
                '  [INFO] Moved %d secret(s) from config/main.json to secrets/: %s',
                count($migration->moved),
                implode(', ', $migration->moved),
            ));
        }
        foreach ($migration->warnings as $warning) {
            $output->writeln('<comment>  [WARN] ' . $warning . '</comment>');
        }

        // Step 0b: starší zápis režimu převodu `"conversion": true` přepsat
        // na `operatingMode` (#56 D11, U3) — jen soubor, před sestavením
        // DataSourceConfig. Druhý běh nic nemění; krok zůstává natrvalo
        // (obnova starší zálohy přinese starý main.json).
        try {
            if ($this->migrateLegacyConversionKey($dsDir)) {
                $output->writeln('  [INFO] config/main.json: "conversion": true rewritten to "operatingMode": "conversion"');
            }
        } catch (\RuntimeException $e) {
            $output->writeln('<error>  [ERROR] Operating mode migration failed: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $dsConfig = $this->dsConfig ?? new DataSourceConfig($dsDir);
        $dsConnection = $this->dsConnection ?? new DataSourceConnection($dsConfig);

        $output->writeln('<info>Shipard Data Source Upgrade v' . Version::VERSION . '</info>', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Data source: ' . $dsConfig->getName() . ' (' . $dsConfig->getId() . ')', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);

        // Ensure writable directories exist (att, branding, cache) with the
        // PermissionSpec mode; the chmod converges dirs created by older
        // versions.
        foreach (['att', 'branding', 'cache', 'cache/thumbnails', 'cache/oidc'] as $subdir) {
            $dirPath = $dsDir . '/' . $subdir;
            PermissionSpec::ensureDsDir($dirPath);
            @chmod($dirPath, PermissionSpec::DS_DIR_MODE);
        }

        // Step 1.5: Ensure per-DS secrets key exists (generated for legacy DS
        // upgraded from before encrypted_text was introduced).
        $secretsKeyFile = DsSecretCipher::keyFilePath($dsDir);
        if (!is_file($secretsKeyFile)) {
            try {
                $warnings = DsSecretCipher::generateKey($dsDir);
                $output->writeln('  [INFO] Created secrets/secrets.key — no data migration needed');
                $output->writeln('         (no encrypted columns existed in this DS yet).');
                foreach ($warnings as $warning) {
                    $output->writeln('<comment>  [WARN] ' . $warning . '</comment>');
                }
            } catch (\RuntimeException $e) {
                $output->writeln('<error>Failed to initialise secrets key: ' . $e->getMessage() . '</error>');
                return Command::FAILURE;
            }
        }

        // Step 2: Resolve modules
        $output->writeln('Resolving modules...', OutputInterface::VERBOSITY_VERBOSE);
        $allModules = ModuleLoader::loadAllModules($modulePathResolver);
        $errors = [];
        $resolvedModules = ModuleResolver::resolve($allModules, $dsConfig->getModules(), $errors);

        foreach ($errors as $error) {
            $output->writeln('<error>' . $error . '</error>');
        }

        $directCount = count($dsConfig->getModules());
        $totalCount = count($resolvedModules);
        $depCount = $totalCount - $directCount;
        $output->writeln('  Active modules: ' . $totalCount . ' (' . $directCount . ' direct + ' . $depCount . ' dependencies)', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('  Module order: ' . implode(', ', array_map(fn($m) => $m->id, $resolvedModules)), OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);

        // Step 3: Load table definitions and apply extensions
        $rawTables = [];
        $tableDefs = [];

        foreach ($resolvedModules as $module) {
            $modulePath = $modulePathResolver->getPath($module->id);
            if ($modulePath === null) continue;

            foreach ($module->tables as $tableFile) {
                $filePath = $modulePath . '/tables/' . $tableFile . '.jsonc';
                $raw = JsoncParser::parseFile($filePath);
                $rawTables[$tableFile] = $raw;
                $tableDefs[$tableFile] = TableDefinition::fromArray($raw);
            }
        }

        foreach ($resolvedModules as $module) {
            $modulePath = $modulePathResolver->getPath($module->id);
            if ($modulePath === null) continue;

            foreach ($module->extensions as $extFile) {
                $filePath = $modulePath . '/extensions/' . $extFile . '.jsonc';
                $extData = JsoncParser::parseFile($filePath);
                $ext = ExtensionDefinition::fromArray($extData);

                if (isset($tableDefs[$ext->table])) {
                    $tableDefs[$ext->table] = TableMerger::merge($tableDefs[$ext->table], $ext);
                }
            }
        }

        // Step 4: Validate
        $validation = SchemaValidator::validate(array_values($rawTables));
        if (!empty($validation['errors'])) {
            foreach ($validation['errors'] as $error) {
                $output->writeln('<error>' . $error . '</error>');
            }
            return Command::FAILURE;
        }
        foreach ($validation['warnings'] as $warning) {
            $output->writeln('<comment>' . $warning . '</comment>');
        }

        // Step 5: Compile configuration
        $output->writeln('Compiling configuration...', OutputInterface::VERBOSITY_VERBOSE);
        $languages = ConfigCompiler::languages($resolvedModules, $modulePathResolver);
        $outputPath = $dsDir . '/config/configuration';

        // Schémata strukturovaných polí (#74) sbíráme z UŽ MERGNUTÝCH definic —
        // sloupec se `schema` může přijít i z extension (profil podatele).
        $structuredSchemas = [];
        foreach ($tableDefs as $tableName => $tableDef) {
            foreach ($tableDef->getStructuredColumns() as $colId => $cfgId) {
                $structuredSchemas[$cfgId] = $tableName . '.' . $colId;
            }
        }

        // Vzory popisků tabulek pro dimenze deníku (journalDimensions).
        // Sloupce tabulek pro kontrolu podmínek pravidel účtování (#197 U10)
        // — z už mergnutých definic, sloupec podmínky přidává extension.
        $tableDisplayPatterns = [];
        $tableColumns = [];
        foreach ($tableDefs as $tableName => $tableDef) {
            $tableDisplayPatterns[$tableName] = $tableDef->displayPattern;
            $tableColumns[$tableName] = array_map(static fn ($c) => $c->id, $tableDef->columns);
        }

        try {
            ConfigCompiler::compile(
                $resolvedModules, $modulePathResolver, $languages, $outputPath, $structuredSchemas,
                $tableDisplayPatterns, $tableColumns,
            );
        } catch (\RuntimeException $e) {
            // Nevalidní schéma = upgrade se zastaví s cestou k chybě; bez
            // validace by se sloupec ukládal bez kontroly hodnot.
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $configItemCount = 0;
        foreach ($resolvedModules as $module) {
            $configItemCount += count($module->config);
        }

        $output->writeln('  Config items: ' . $configItemCount, OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('  Languages: ' . implode(', ', $languages), OutputInterface::VERBOSITY_VERBOSE);
        foreach ($languages as $lang) {
            $output->writeln('  Written to: config/configuration/compiled.' . $lang . '.json', OutputInterface::VERBOSITY_VERBOSE);
        }
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);

        // Step 5.5: jednorázový úklid schématu po sjednocení původu záznamu
        // (#185 D70) — přejmenování a zrušené sloupce, které srovnání
        // schématu neumí. SMAZAT PO RESETU VŠECH ZDROJŮ DAT (D77).
        foreach (LineageSchemaCleanup::run($dsConnection) as $statement) {
            $output->writeln('  [CLEANUP] ' . $statement);
        }

        // Step 6: Sync database schema
        $output->writeln('Checking database...', OutputInterface::VERBOSITY_VERBOSE);
        $created = 0;
        $altered = 0;
        $unchanged = 0;

        foreach ($tableDefs as $tableName => $tableDef) {
            $existingColumns = $dsConnection->getTableColumns($tableName);
            $existingIndexes = $dsConnection->getTableIndexes($tableName);
            $existingNullability = $dsConnection->getTableColumnsNullability($tableName);
            $existingUniqueIndexes = $dsConnection->getTableUniqueIndexes($tableName);
            $ops = SchemaComparator::compare($tableDef, $existingColumns, $existingIndexes, $existingNullability, $existingUniqueIndexes);

            if (empty($ops)) {
                $output->writeln('  [OK]     ' . $tableName, OutputInterface::VERBOSITY_VERBOSE);
                $unchanged++;
                continue;
            }

            $hasCreate = false;
            foreach ($ops as $op) {
                if ($op['op'] === 'create_table') {
                    $hasCreate = true;
                    break;
                }
            }

            if ($hasCreate) {
                $sql = SqlGenerator::generateCreateTable($tableName, $tableDef);
                $dsConnection->executeSQL($sql);

                foreach ($tableDef->indexes as $index) {
                    $idxSql = SqlGenerator::generateCreateIndex($tableName, $index);
                    $dsConnection->executeSQL($idxSql);
                }

                $output->writeln('  [CREATE] ' . $tableName);
                foreach ($tableDef->columns as $col) {
                    if ($col->type === 'encrypted_text') {
                        $this->logEncryptedColumnAdded($output, $tableName, $col->id);
                    }
                }
                $created++;
            } else {
                $changes = [];
                $newEncryptedColumns = [];
                foreach ($ops as $op) {
                    if ($op['op'] === 'add_column') {
                        $sql = SqlGenerator::generateAddColumn($tableName, $op['column']);
                        $dsConnection->executeSQL($sql);
                        $changes[] = 'added column: ' . $op['column']->id . ' (' . $op['column']->type . ')';
                        if ($op['column']->type === 'encrypted_text') {
                            $newEncryptedColumns[] = $op['column']->id;
                        }
                    } elseif ($op['op'] === 'modify_column') {
                        $sql = SqlGenerator::generateModifyColumn($tableName, $op['column']);
                        $dsConnection->executeSQL($sql);
                        $changes[] = 'modified column: ' . $op['column']->id;
                    } elseif ($op['op'] === 'create_index') {
                        $sql = SqlGenerator::generateCreateIndex($tableName, $op['index']);
                        $dsConnection->executeSQL($sql);
                        $changes[] = 'added index: ' . $op['index']->id;
                    } elseif ($op['op'] === 'relax_index') {
                        $sql = SqlGenerator::generateRelaxIndex($tableName, $op['index']);
                        $dsConnection->executeSQL($sql);
                        $changes[] = 'relaxed index: ' . $op['index']->id;
                    }
                }
                $output->writeln('  [ALTER]  ' . $tableName . ' — ' . implode(', ', $changes));
                foreach ($newEncryptedColumns as $columnId) {
                    $this->logEncryptedColumnAdded($output, $tableName, $columnId);
                }
                $altered++;
            }
        }

        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Upgrade complete. ' . $created . ' tables created, ' . $altered . ' tables altered, ' . $unchanged . ' tables unchanged.');

        // Backfill doc_state_changed_at for rows that pre-date the column.
        // Idempotent: after first run no NULL rows remain, second run is no-op.
        // Without it, StaleInRepairCheck would silently ignore those rows forever.
        if ($this->isModuleActive($resolvedModules, 'docs.core')) {
            $dsConnection->execute(
                'UPDATE docs_core_heads SET doc_state_changed_at = %s WHERE doc_state_changed_at IS NULL',
                date('Y-m-d H:i:s'),
            );

            // #63: mód 2 (matematicky na 0,01) sloučen do 0 (na haléře) — byly
            // totožné, viz RoundingModes. Idempotentní: po prvním běhu žádný
            // řádek s 2 nezbývá, druhý běh je no-op.
            $dsConnection->executeSQL('UPDATE docs_core_heads SET total_rounding_mode = 0 WHERE total_rounding_mode = 2');
            $dsConnection->executeSQL('UPDATE docs_core_heads SET vat_rounding_mode = 0 WHERE vat_rounding_mode = 2');
        }

        // Režim převodu (#185 D65): jen schéma a systémové věci. Účty zakládané
        // natvrdo, vázané řady a saldokonta — výjimky importu 1:1, které pod
        // skipProvisioning běží vždy — v něm nevznikají; založí je oblasti
        // převodu.
        $mode = $dsConfig->provisioningMode();
        $conversion = $mode === ProvisioningMode::Conversion;

        if (!$conversion) {
            // Clearing infrastruktura (261200/261300 + saldo skupina unmatched_payments)
            // se zajišťuje i pod skipProvisioning. Není to migrovaná
            // data, ale enginový kontrakt modulů bank/accbal. Bez ní bankovní engine
            // spadne na account_not_found a matcher úhrad najde nula kandidátů.
            // Idempotentní; na normálním DS no-op (full provisionery níže pak
            // skupinu/účty přeskočí dle number/code).
            $this->provisionClearingInfrastructure($resolvedModules, $dsConnection, $output);

            // Tranzitní účty 261100 (převody) / 261400 (karty) + syntetika 261 —
            // i pod skipProvisioning (#59 Task E): předpis na ně
            // míří pevnou maskou, migrovaný rozvrh je nemá (staré 261001/261002)
            // a AccountChartProvisioner pod skipProvisioning neběží. Idempotentní.
            $this->provisionTransitAccounts($resolvedModules, $dsConnection, $output);

            // Podrozvahové účty 756100 / 799100 + syntetiky 75/756/79/799 a oprava
            // povahy 75–79 (kind 0 → 6) — i pod skipProvisioning
            // (#79 D2): předpis zálohové faktury vydané míří pevnou maskou,
            // migrovaný rozvrh má jen syntetiky 75 a 79 bez analytik. Idempotentní.
            $this->provisionOffBalanceAccounts($resolvedModules, $dsConnection, $output);
        }

        // AI analýza pošty (backend, profil + version sync ze šablony,
        // deaktivace zrušeného uživatele _ai_analyzer) se zajišťuje
        // BEZPODMÍNEČNĚ — i pod skipProvisioning. Není to migrovaná data, ale
        // systémový kontrakt modulů core.mail/core.ai. Idempotentní; klíč
        // backendu přežívá ds-reset přes keepOnReset, takže po resetu není
        // potřeba žádná ruční akce.
        // AI funkce (tasks/ai-functions.md D38) — BEZPODMÍNEČNĚ: jeden řádek
        // nastavení na každou funkci deklarovanou aktivním modulem. Před AI
        // poštou — převod ladění backendů do řádků funkcí je potřebuje.
        $this->provisionAiFunctions($resolvedModules, $dsDir, $dsConfig, $dsConnection, $output);

        $this->provisionMailAi($resolvedModules, $dsDir, $dsConfig, $dsConnection, $output);

        // Značka hotového převodu ladění backendů (D41, D46) — až po obou
        // provisionerech, které staré sloupce čtou. Po prvním běhu nic.
        $this->finishAiLegacyConversion($resolvedModules, $dsDir, $dsConfig, $dsConnection, $output);

        // Systémová pravidla předzpracování pošty (tasks/mail-preprocess.md
        // §2) — BEZPODMÍNEČNĚ, i pod skipProvisioning: import-mode DS
        // přijímá poštu stejně. Idempotentní upsert dle rule_id,
        // archivované se nekřísí.
        $this->provisionPreprocessRules($resolvedModules, $dsConnection, $output);

        // Řady vázané na pokladnu/sklad (docTypes[].series_binding) —
        // i pod skipProvisioning: import dokladů ze starého
        // systému dohledává řadu podle (typ, kód pokladny), takže řady musí
        // existovat před importem (#59 D12). Idempotentní, per aktivní entita.
        // V režimu převodu ne — číselné řady zakládá převod.
        if (!$conversion) {
            $this->provisionDocCoreBoundNumberSeries($resolvedModules, $dsDir, $dsConnection, $output);
        }

        // Druhy míst (#169 D19) — BEZPODMÍNEČNĚ, i pod skipProvisioning: místa
        // se ze starého systému nepřevádějí, takže to nejsou migrovaná data,
        // a bez druhu nejde založit žádné místo. Idempotentní podle
        // system_code, existující druhy se nepřepisují ani nevrací z archivu.
        $this->provisionPlaceKinds($resolvedModules, $dsDir, $dsConfig, $dsConnection, $output);

        // Provisionery deklarované moduly (`provisioners` v module.jsonc,
        // #174 D28) — BEZPODMÍNEČNĚ, i pod skipProvisioning: výchozí data,
        // bez kterých modul nejde používat, ne migrovaná data. Jádro tu
        // žádný modul nejmenuje; tak zakládá svá data doplněk.
        $this->provisionModules($resolvedModules, $dsDir, $dsConfig, $dsConnection, $output);

        // Parametry vrstvy C (docs/ds-setup.md §5.2) — jedna instance kvůli
        // request-level cache; provisionery jen čtou, žádný set se tu neděje.
        $settings = new SettingsStore($dsConnection);

        // Druh osnovy a doplňování výchozí osnovy jako dva parametry (#185
        // D90) — BEZPODMÍNEČNĚ, i v režimu převodu a pod skipProvisioning:
        // jsou to nastavení, ne výchozí data. Před provisionerem osnovy, ať
        // rozhoduje už podle převedených hodnot.
        $this->convertAccountChartSettings($settings, $output);

        if ($conversion) {
            $output->writeln('');
            $output->writeln('<comment>[CONVERSION] Data source is in conversion mode (operatingMode conversion).</comment>');
            $output->writeln('<comment>             Reference data are created by the conversion, not by ds-upgrade:</comment>');
            $output->writeln('<comment>             no units, item kinds, account chart (incl. system accounts),</comment>');
            $output->writeln('<comment>             balance groups, fiscal years, VAT report periods, number series</comment>');
            $output->writeln('<comment>             or mail router were generated.</comment>');
            $output->writeln('<comment>             End the mode with: shpd-ds ds-conversion off</comment>');
            if ($dsConfig->hasSkipProvisioningFlag()) {
                $output->writeln('<comment>  [WARN] main.json has both conversion and skipProvisioning — '
                    . 'the conversion mode applies, skipProvisioning has no effect.</comment>');
            }
        } elseif ($mode === ProvisioningMode::LegacyImport) {
            $output->writeln('');
            $output->writeln("<comment>[SKIP] Provisioning disabled via config (skipProvisioning=true).</comment>");
            $output->writeln("<comment>       No reference data (units, item kinds, fiscal years, VAT report periods,</comment>");
            $output->writeln("<comment>       number series, mail router) was generated.</comment>");
            $output->writeln("<comment>       Set skipProvisioning=false in config/main.json and re-run</comment>");
            $output->writeln("<comment>       ds-upgrade once the import is complete.</comment>");
            // Saldokontní skupiny vznikají i pod skipProvisioning, ve variantě
            // legacy (#69 D18/D20): bez sign-pravidel dobropisů a s částkami
            // Všechny — chování starého systému, import nastavení se zrušil.
            // Existující skupiny dostanou jen chybějící účty seedu (#72 D6:
            // 315 v Pohledávkách je enginový kontrakt), do legacy skupiny
            // creditNoteRule řádky nikdy.
            $this->provisionAccbalBalances($resolvedModules, $dsConnection, $output, legacy: true);
        } else {
            $this->provisionUnits($resolvedModules, $dsConnection, $output);
            $this->provisionItemKinds($resolvedModules, $dsConnection, $output);
            $this->provisionAccountChart($resolvedModules, $settings, $dsConnection, $output);
            $this->provisionAssetAccountingGroups($resolvedModules, $dsConnection, $output);
            $this->provisionAccbalBalances($resolvedModules, $dsConnection, $output);
            $this->provisionFiscalYears($resolvedModules, $dsDir, $dsConfig, $settings, $dsConnection, $output);
            $this->provisionVatPeriods($resolvedModules, $dsDir, $dsConnection, $output);
            $this->provisionDocCoreNumberSeries($resolvedModules, $dsDir, $dsConnection, $output);
            // Až po výchozích řadách: NumberSeriesProvisioner zakládá řadu
            // typu jen když žádná neexistuje — řada „Majetek“ před ním by
            // novému zdroji sebrala výchozí řadu účetních dokladů.
            $this->provisionAssetPostingSeries($resolvedModules, $dsConnection, $output);
            $this->provisionMailRouter($resolvedModules, $dsConfig, $dsConnection, $output);
        }

        // Kód číselných řad dokladů, registrací DPH (#166 D16, D17), druhů
        // položek (#185 D105) a jednotek (#185 D138) —
        // BEZPODMÍNEČNĚ, i pod skipProvisioning, a až po provisionerech řad:
        // přirozený klíč je infrastruktura jako vázané řady. Doplní ho řádkům
        // z doby před zavedením sloupce a řádkům z importu přes generické
        // CRUD. Idempotentní — druhý běh nic nenajde.
        $this->backfillRecordCodes($resolvedModules, $dsConnection, $output);

        // Osiřelé alerty po přejmenování checků periodické fakturace (#175):
        // `economy.workorders.*` už žádný check nevrací a reconciler je sám
        // neuzavře. BEZPODMÍNEČNĚ jako doplnění kódů; idempotentní.
        $this->closeLegacyInvoicingAlerts($resolvedModules, $dsConnection, $output);

        // Texty na tiscích z doby před editorem Markdownu (#192 D15): slot
        // Text e-mailu byl prostý text a bez převodu by se začal číst jako
        // Markdown. BEZPODMÍNEČNĚ; převedené řádky značí sloupec text_format,
        // druhý běh nic nenajde.
        $this->convertPrintTextsToMarkdown($resolvedModules, $dsConnection, $output);

        // Úkoly z doby před přestavbou na úkoly s časovou osou (#199 D11):
        // očíslování, převod stavů a popisu na Markdown. BEZPODMÍNEČNĚ;
        // nepřevedený řádek značí prázdné číslo, druhý běh nic nenajde.
        $this->convertLegacyTasks($resolvedModules, $dsConnection, $output);

        $secretsWarnings = DsSecretCipher::healthCheck($dsConfig);
        foreach ($secretsWarnings as $warning) {
            $output->writeln('<comment>  [WARN] ' . $warning . '</comment>');
        }

        // Zaniklý příznak serverového AI (#126 D9, U8): bez explicitní třídy
        // dat se zdroj bere jako realCopy a serverové připojení ztratil — jen
        // varování, klíč neodebíráme a třídu nenastavujeme (příznak mohl mít
        // i cíl importu); zmizí s prvním zápisem třídy. V produkci nic.
        if ($this->getServerMode() === 'development'
            && $dsConfig->hasLegacyServerAiFlag()
            && !$dsConfig->hasExplicitDataClass()) {
            $output->writeln('<comment>  [WARN] main.json ai.useServerConnection is no longer used — '
                . 'without a data class this data source counts as realCopy (no server AI). '
                . 'If it holds no real data: shpd-ds ds-class set free</comment>');
        }

        // Warning, ne chyba — ds-upgrade musí na DS založených před
        // ds-setup Task 01 dál projít (fallback zanikne po reimportu, D9).
        if (!$dsConfig->hasCountry()) {
            $output->writeln('<comment>  [WARN] main.json neobsahuje `country` — '
                . 'používá se přechodný fallback \'cz\'. Doplň hodnotu ručně nebo '
                . 'reimportem (docs/ds-setup.md D9).</comment>');
        }

        // Nerozhodnuté parametry vrstvy C — [TODO], ne [WARN]: není to
        // porucha, je to nedokončené nastavení (D2/D6). Na nastaveném DS ticho.
        $undecided = [];
        foreach (LayerCParameters::SPECS as $paramKey => $spec) {
            if (!$this->isModuleActive($resolvedModules, $spec['module']) || LayerCParameters::isOptional($paramKey)) {
                continue;
            }
            if ($settings->get($paramKey) === null) {
                $undecided[$paramKey] = $spec['example'];
            }
        }
        if ($undecided !== []) {
            $output->writeln('<comment>  [TODO] Nerozhodnuté parametry (docs/ds-setup.md §5.2):</comment>');
            foreach ($undecided as $paramKey => $example) {
                $output->writeln(sprintf(
                    '<comment>         %-29s bin/shpd-ds ds-setting set %s %s</comment>',
                    $paramKey,
                    $paramKey,
                    $example,
                ));
            }
        }

        $this->closeIncompleteModuleChanges($dsConnection, $output);

        return Command::SUCCESS;
    }

    /**
     * Úspěšný upgrade — jakkoli spuštěný, i při nasazení — uzavře
     * nedokončené změny modulů (#178 U3): stránka Doplňky pak neukazuje
     * starou chybu. Změnu, kterou právě dělá `ds-module` v tomto procesu,
     * vynechá. Evidence je vedlejší — její chyba upgrade neshodí.
     */
    private function closeIncompleteModuleChanges(DataSourceConnection $dsConnection, OutputInterface $output): void
    {
        try {
            $log = new ModuleChangeLog($dsConnection);
            if (!$log->available()) {
                return;
            }
            $closed = $log->closeIncomplete();
        } catch (\Throwable $e) {
            $output->writeln('<comment>  [WARN] Unfinished module changes could not be closed: ' . $e->getMessage() . '</comment>');
            return;
        }
        if ($closed > 0) {
            $output->writeln(sprintf('  [INFO] Closed %d unfinished module change(s) — the upgrade completed them.', $closed));
        }
    }

    private function logEncryptedColumnAdded(OutputInterface $output, string $table, string $column): void
    {
        $output->writeln(sprintf("  [INFO] Adding encrypted_text column '%s.%s'.", $table, $column));
        $output->writeln('         Application layer must use DsSecretCipher for read/write.');
        $output->writeln('         Plaintext values will not be readable from DB directly.');
    }

    /**
     * @param array{created: int, existing: int} $stats
     */
    private function logProvisioningResult(
        OutputInterface $output,
        string $label,
        array $stats,
    ): void {
        if ($stats['created'] > 0) {
            $output->writeln(sprintf(
                '  [CREATE] %s — created: %d, existing: %d',
                $label,
                $stats['created'],
                $stats['existing'],
            ));
        } else {
            $output->writeln(sprintf(
                '  [OK]     %s — created: 0, existing: %d',
                $label,
                $stats['existing'],
            ), OutputInterface::VERBOSITY_VERBOSE);
        }
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionMailRouter(
        array $resolvedModules,
        DataSourceConfig $dsConfig,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning mail router...', OutputInterface::VERBOSITY_VERBOSE);

        // Bez core.mail neexistuje core_mail_mailboxes — DS bez mail modulu
        // (např. install.hosting) by tu spadl.
        if (!$this->isModuleActive($resolvedModules, 'core.mail')) {
            $output->writeln('  <comment>[SKIP] core.mail module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        $provisioner = new MailRouterProvisioner($dsConnection);
        $result = $provisioner->provision($dsConfig->getId());

        $user = $result['user'];
        $mailbox = $result['mailbox'];

        if ($user['created']) {
            $output->writeln("  [CREATE] user '_mail_router' (id={$user['id']})");
        } else {
            $output->writeln("  [OK]     user '_mail_router' (id={$user['id']})", OutputInterface::VERBOSITY_VERBOSE);
        }

        if ($mailbox['created']) {
            $output->writeln("  [CREATE] mailbox 'default' (id={$mailbox['id']})");
        } elseif (isset($mailbox['skipped_reason'])) {
            $output->writeln("  <comment>[SKIP]   mailbox 'default' — {$mailbox['skipped_reason']}</comment>");
        } else {
            $output->writeln("  [OK]     mailbox 'default' (id={$mailbox['id']})", OutputInterface::VERBOSITY_VERBOSE);
        }
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionPreprocessRules(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        if (!$this->isModuleActive($resolvedModules, 'core.mail')) {
            return;
        }

        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning mail preprocess rules...', OutputInterface::VERBOSITY_VERBOSE);

        $result = new PreprocessRulesProvisioner($dsConnection)->provision();

        foreach ($result['created'] as $ruleId) {
            $output->writeln("  [CREATE] preprocess rule '{$ruleId}'");
        }
        foreach ($result['activated'] as $ruleId) {
            $output->writeln("  [ACTIVATE] preprocess rule '{$ruleId}' (catalog phase reached — unarchived)");
        }
        foreach ($result['updated'] as $ruleId) {
            $output->writeln("  [UPDATE] preprocess rule '{$ruleId}'");
        }
        foreach ($result['skipped'] as $ruleId) {
            $output->writeln("  [SKIP]   preprocess rule '{$ruleId}' (not in confirmed state — left as is)", OutputInterface::VERBOSITY_VERBOSE);
        }
        foreach ($result['unchanged'] as $ruleId) {
            $output->writeln("  [OK]     preprocess rule '{$ruleId}'", OutputInterface::VERBOSITY_VERBOSE);
        }
    }

    /**
     * Katalog modelů z právě zkompilovaného configu (#85 D33, D34) — zdroj
     * výchozího modelu backendu a náhrad vyřazených modelů. Bez compiled
     * configu prázdný katalog: provisioner pak backend nezaloží a nic
     * nepřepíše (hlásí se jako [WARN] / [SKIP], nikdy odhadem). Seam pro
     * testy (fixture moduly nemají katalog).
     */
    protected function loadModelCatalog(string $dsDir, DataSourceConfig $dsConfig): ModelCatalog
    {
        try {
            return ModelCatalog::fromConfig(ConfigRuntime::load($dsDir, $dsConfig->getDefaultLanguage()));
        } catch (\Throwable) {
            return ModelCatalog::empty();
        }
    }

    /**
     * Registr AI funkcí z právě zkompilovaného configu (#85 D36). Bez
     * compiled configu prázdný registr — řádky funkcí se nezakládají
     * ([WARN]). Seam pro testy (fixture moduly funkce nedeklarují).
     */
    protected function loadAiFunctionRegistry(string $dsDir, DataSourceConfig $dsConfig): AiFunctionRegistry
    {
        try {
            return AiFunctionRegistry::fromConfig(ConfigRuntime::load($dsDir, $dsConfig->getDefaultLanguage()));
        } catch (\Throwable) {
            return AiFunctionRegistry::empty();
        }
    }

    private function provisionAiFunctions(
        array $resolvedModules,
        string $dsDir,
        DataSourceConfig $dsConfig,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning AI functions...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'core.ai')) {
            $output->writeln('  <comment>[SKIP] core.ai module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        $registry = $this->loadAiFunctionRegistry($dsDir, $dsConfig);
        $result = $this->createAiFunctionProvisioner($dsConnection, $registry, $this->loadModelCatalog($dsDir, $dsConfig))->provision();
        $functions = $result['functions'];

        if (isset($functions['skipped_reason'])) {
            $output->writeln("  <comment>[WARN]   {$functions['skipped_reason']} — function settings skipped</comment>");
            return;
        }
        foreach ($functions['created'] as $functionId) {
            $output->writeln("  [CREATE] AI function '{$functionId}'");
        }
        if ($functions['created'] === []) {
            $output->writeln("  [OK]     {$functions['existing']} AI function(s)", OutputInterface::VERBOSITY_VERBOSE);
        }
        // Převod dřívějšího nastavení (D41, pravidla 2 a 3) — jen při změně.
        foreach ($result['converted'] as $entry) {
            $output->writeln("  [CONVERT] AI function '{$entry['function_id']}': " . implode('; ', $entry['changes']));
        }
        foreach ($result['retired'] as $retired) {
            $output->writeln("  [MODEL]  AI function '{$retired['function_id']}': {$retired['from']} → {$retired['to']} (retired model)");
        }
    }

    /** Seam pro testy (nastavení jde přes SettingsStore nad DS připojením). */
    protected function createAiFunctionProvisioner(
        DataSourceConnection $dsConnection,
        AiFunctionRegistry $registry,
        ModelCatalog $catalog,
    ): AiFunctionProvisioner {
        return new AiFunctionProvisioner($dsConnection, $registry, $catalog, new SettingsStore($dsConnection));
    }

    private function finishAiLegacyConversion(
        array $resolvedModules,
        string $dsDir,
        DataSourceConfig $dsConfig,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        if (!$this->isModuleActive($resolvedModules, 'core.ai')) {
            return;
        }
        $registry = $this->loadAiFunctionRegistry($dsDir, $dsConfig);
        if ($registry->isEmpty()) {
            // Bez deklarací funkcí řádky nevznikly a převod neproběhl —
            // značku nechat, převod doběhne po kompilaci configu.
            return;
        }
        $cleared = $this->createAiFunctionProvisioner($dsConnection, $registry, $this->loadModelCatalog($dsDir, $dsConfig))
            ->finishLegacyConversion();
        foreach ($cleared as $code) {
            $output->writeln("  [CONVERT] connection '{$code}': legacy model and tuning cleared (set per AI function now)");
        }
    }

    private function provisionMailAi(
        array $resolvedModules,
        string $dsDir,
        DataSourceConfig $dsConfig,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning mail AI (connection, profile)...', OutputInterface::VERBOSITY_VERBOSE);

        // core.mail deklaruje dependency na core.ai — druhá podmínka je
        // defenzivní. Bez guardu by bezpodmínečné volání na DS bez mail
        // modulu spadlo na chybějících tabulkách.
        if (!$this->isModuleActive($resolvedModules, 'core.mail')
            || !$this->isModuleActive($resolvedModules, 'core.ai')
        ) {
            $output->writeln('  <comment>[SKIP] core.mail / core.ai module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        $catalog = $this->loadModelCatalog($dsDir, $dsConfig);
        if ($catalog->isEmpty()) {
            $output->writeln('  <comment>[WARN]   model catalog unavailable (cfgItem ' . ModelCatalog::CFG_ITEM
                . ') — retired-model rewrite skipped</comment>');
        }

        $provisioner = new MailAiProvisioner($dsConnection, $catalog);
        $result = $provisioner->provision();

        $backend = $result['backend'];
        $profile = $result['profile'];

        if ($backend['created']) {
            $output->writeln("  [CREATE] connection 'default' (id={$backend['id']})");
            $output->writeln("           <comment>API key not set — run 'bin/shpd-ds ai-backend-set-key' to enable.</comment>");
        } elseif (isset($backend['skipped_reason'])) {
            $output->writeln("  <comment>[SKIP]   connection 'default' — {$backend['skipped_reason']}</comment>");
        } else {
            $output->writeln("  [OK]     connection 'default' (id={$backend['id']})", OutputInterface::VERBOSITY_VERBOSE);
        }

        // Převod ladění backendu do profilů (D41, pravidlo 1) — jen při změně.
        foreach ($result['converted'] ?? [] as $entry) {
            if ($entry['changes'] !== []) {
                $output->writeln("  [CONVERT] profile '{$entry['profile_id']}': " . implode('; ', $entry['changes']));
            }
            foreach ($entry['notes'] as $note) {
                $output->writeln("  <comment>[NOTE]   profile '{$entry['profile_id']}': {$note}</comment>");
            }
        }

        // Jednorázový přepis vyřazených modelů podle katalogu
        // (lifecycle.replacedBy, #85 D33) — po prvním běhu prázdný seznam.
        foreach ($result['retired'] ?? [] as $retired) {
            $output->writeln("  [MODEL]  profile '{$retired['profile_id']}' (id={$retired['id']}): {$retired['from']} → {$retired['to']} (retired model)");
        }

        // Jednorázový rename legacy profilu (czech_invoices → czech_general),
        // po prvním běhu 0 řádků = žádný výpis (viz MailAiProvisioner).
        $renamed = $result['profile_rename']['renamed'] ?? 0;
        if ($renamed > 0) {
            $output->writeln("  [RENAME] profile 'czech_invoices' → '{$profile['profile_id']}'");
        }

        if ($profile['created']) {
            $output->writeln("  [CREATE] profile '{$profile['profile_id']}' (id={$profile['id']})");
        } elseif (isset($profile['skipped_reason'])) {
            $output->writeln("  <comment>[SKIP]   profile '{$profile['profile_id']}' — {$profile['skipped_reason']}</comment>");
        } else {
            $output->writeln("  [OK]     profile '{$profile['profile_id']}' (id={$profile['id']})", OutputInterface::VERBOSITY_VERBOSE);
        }

        // Datová oprava nafrontovaných archivních zpráv — idempotentní,
        // po prvním běhu no-op (viz MailAiProvisioner).
        $queueFixed = $result['queue_fix']['fixed'] ?? 0;
        if ($queueFixed > 0) {
            $output->writeln("  [FIX]    analysis_state 10 → 0 for {$queueFixed} archived/trashed message(s)");
        } else {
            $output->writeln('  [OK]     no queued archived messages', OutputInterface::VERBOSITY_VERBOSE);
        }

        // Zrušený externí analyzer (tasks/ai-analyzer-removal.md D21): účet
        // _ai_analyzer se deaktivuje a jeho klíče zneplatní — jen při změně,
        // po prvním běhu bez výpisu. Účet se nemaže (created_by starých běhů).
        $legacy = $result['legacy_analyzer'] ?? ['users' => 0, 'keys' => 0];
        if (($legacy['users'] ?? 0) > 0 || ($legacy['keys'] ?? 0) > 0) {
            $output->writeln(sprintf(
                "  [DEACTIVATE] user '%s' (%d user, %d API key(s)) — external analyzer retired",
                MailAiProvisioner::LEGACY_ANALYZER_LOGIN,
                (int) $legacy['users'],
                (int) $legacy['keys'],
            ));
        }

        // Sync obsahových polí profilu ze šablony v repu — upgrade-only,
        // nikdy downgrade (na ten je 'ai-profile-reload --force'). Rozbitá
        // šablona nesmí shodit celý ds-upgrade.
        try {
            $sync = $provisioner->syncProfileFromTemplate();
        } catch (\RuntimeException $e) {
            $output->writeln("  <comment>[WARN]   profile template — {$e->getMessage()}</comment>");
            return;
        }

        match ($sync['status']) {
            'updated' => $output->writeln(
                "  [UPDATE] profile '{$sync['profile_id']}': {$sync['old_version']} → {$sync['new_version']}",
            ),
            'up_to_date' => $output->writeln(
                "  [OK]     profile '{$sync['profile_id']}' at {$sync['old_version']}",
                OutputInterface::VERBOSITY_VERBOSE,
            ),
            'db_newer' => $output->writeln(
                "  <comment>[WARN]   profile '{$sync['profile_id']}': DB version {$sync['old_version']} is newer than template {$sync['new_version']} — not downgrading. Use 'ai-profile-reload --force' if intended.</comment>",
            ),
            'not_found' => null,
        };
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionUnits(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning units...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'core.units')) {
            $output->writeln('  <comment>[SKIP] core.units module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        $seedFile = $this->getModulePathResolver()->getPath('core.units') . '/config/unitsSeed.jsonc';
        $provisioner = new UnitsProvisioner($dsConnection, $seedFile);
        $result = $provisioner->provision();

        $this->logProvisioningResult($output, 'units', $result['units']);
    }

    /**
     * Seed druhů míst (#169 D14): jeden druh na typ z cfgItem
     * `base.places.types`, název v jazyce zdroje dat. Existující druh
     * (podle `system_code`, v jakémkoli stavu) se nepřepisuje ani nevrací.
     * Běží mimo skipProvisioning gate (D19), viz komentář u volání v execute().
     *
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionPlaceKinds(
        array $resolvedModules,
        string $dsDir,
        DataSourceConfig $dsConfig,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning place kinds...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'base.places')) {
            $output->writeln('  <comment>[SKIP] base.places module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        $types = $this->loadPlaceTypes($dsDir, $dsConfig);
        if ($types === []) {
            $output->writeln('  <comment>[WARN]   place types unavailable (cfgItem ' . PlaceTypes::CFG_ITEM
                . ') — place kinds not seeded</comment>');
            return;
        }

        $result = new PlaceKindsProvisioner($dsConnection, $types)->provision();

        $this->logProvisioningResult($output, 'place kinds', $result['kinds']);
    }

    /**
     * Provisionery modulů (#174 D28): třídy z `provisioners` aktivních
     * modulů v pořadí resolvovaných modulů (závislost před závislým)
     * a `order` v modulu. Běží mimo skipProvisioning gate — viz komentář
     * u volání v execute(). Výjimka provisioneru ukončí `ds-upgrade` chybou
     * se jménem modulu a třídy; tiché přeskočení by nechalo modul bez dat.
     *
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionModules(
        array $resolvedModules,
        string $dsDir,
        DataSourceConfig $dsConfig,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $declared = [];
        foreach ($resolvedModules as $module) {
            $provisioners = $module->provisioners;
            usort($provisioners, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);
            foreach ($provisioners as $provisioner) {
                $declared[] = [$module->id, $provisioner['class']];
            }
        }
        if ($declared === []) {
            return;
        }

        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning module data...', OutputInterface::VERBOSITY_VERBOSE);

        $context = new ModuleProvisionContext($dsConnection, $dsConfig, $this->loadModuleConfig($dsDir, $dsConfig));

        foreach ($declared as [$moduleId, $class]) {
            $where = "Module '{$moduleId}': provisioner '{$class}'";
            if (!is_subclass_of($class, ModuleProvisioner::class)) {
                throw new \RuntimeException("{$where} does not implement " . ModuleProvisioner::class);
            }
            try {
                $result = new $class()->provision($context);
            } catch (\Throwable $e) {
                throw new \RuntimeException("{$where} failed: " . $e->getMessage(), 0, $e);
            }
            foreach ($result as $label => $stats) {
                $this->logProvisioningResult($output, (string) $label, $stats);
            }
        }
    }

    /**
     * Zkompilovaná konfigurace pro provisionery modulů v jazyce výchozích dat
     * zdroje dat ({@see ProvisioningLanguage} — `defaultLanguage`, bez klíče
     * jazyk země, #223 U28). Bez kompilátu `null` — provisioner pak nic
     * nezakládá odhadem. Seam pro testy (fixture moduly kompilát nemají).
     */
    protected function loadModuleConfig(string $dsDir, DataSourceConfig $dsConfig): ?ConfigRuntime
    {
        try {
            return ConfigRuntime::load($dsDir, ProvisioningLanguage::forDataSource($dsConfig, $dsDir));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Typy míst z právě zkompilovaného configu v jazyce výchozích dat zdroje
     * dat ({@see ProvisioningLanguage}) — názvy typů jsou názvy seedových
     * druhů míst. Bez compiled configu prázdné — seed se pak nezakládá
     * ([WARN]), nikdy odhadem. Seam pro testy (fixture moduly typy nemají).
     *
     * @return array<string, array<string, mixed>>
     */
    protected function loadPlaceTypes(string $dsDir, DataSourceConfig $dsConfig): array
    {
        try {
            return new PlaceTypes(ConfigRuntime::load($dsDir, ProvisioningLanguage::forDataSource($dsConfig, $dsDir)))->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionItemKinds(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning economy.items kinds...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'economy.items')) {
            $output->writeln('  <comment>[SKIP] economy.items module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        $seedFile = $this->getModulePathResolver()->getPath('economy.items') . '/config/itemKindsSeed.jsonc';
        $provisioner = new ItemKindsProvisioner($dsConnection, $seedFile);
        $result = $provisioner->provision();

        $this->logProvisioningResult($output, 'item kinds', $result['kinds']);
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionAccountChart(
        array $resolvedModules,
        SettingsStore $settings,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning economy.accounting chart of accounts...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'economy.accounting')) {
            $output->writeln('  <comment>[SKIP] economy.accounting module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        // Absence klíče = nerozhodnuto (D2) — bez rozhodnutí se neseeduje (D6).
        // Vypisuje se vždy (ne jen verbose): na čerstvém DS to chce vidět každý.
        // Druh a doplňování jsou dva parametry (#185 D90), chybět nesmí žádný.
        $kind = AccountChartParameters::kind($settings);
        if ($kind === null) {
            $stored = $settings->get(AccountChartParameters::KIND);
            if ($stored !== null) {
                // Hodnotu validuje ds-setting při zápisu — neznámý druh je
                // porucha, ne stav k tichému dorovnání na default.
                $output->writeln('  <comment>[WARN] Unknown economy.accountChart value '
                    . json_encode($stored) . ' — nothing seeded.</comment>');
                return;
            }
            $output->writeln('  <comment>[SKIP] economy.accountChart není rozhodnuto '
                . '— osnova se neseeduje (docs/ds-setup.md D6).</comment>');
            return;
        }

        $seed = AccountChartParameters::seed($settings);
        if ($seed === null) {
            $output->writeln('  <comment>[SKIP] economy.accountChartSeed není rozhodnuto '
                . '— osnova se neseeduje (docs/ds-setup.md D6).</comment>');
            return;
        }
        if ($seed === false) {
            $output->writeln(
                '  <comment>[SKIP] economy.accountChartSeed=false — výchozí osnova se nedoplňuje.</comment>',
                OutputInterface::VERBOSITY_VERBOSE,
            );
            return;
        }

        // Který soubor patří kterému druhu, ví jen provisioner (#185 D90).
        $provisioner = AccountChartProvisioner::forKind($dsConnection, $kind);
        if ($provisioner === null) {
            $output->writeln("  <comment>[SKIP] Account chart seed file not found for the kind '{$kind}'.</comment>");
            return;
        }
        $result = $provisioner->provision();

        $this->logProvisioningResult($output, 'account chart', $result['accountChart']);
    }

    /**
     * Převod hodnot `economy.accountChart` z doby před rozdělením na druh
     * a doplňování (#185 D90). Řádek jen tehdy, když se něco změnilo.
     */
    private function convertAccountChartSettings(SettingsStore $settings, OutputInterface $output): void
    {
        $changes = AccountChartParameters::convertStored($settings);
        if ($changes === []) {
            return;
        }
        $parts = [];
        foreach ($changes as $key => $value) {
            $parts[] = $key . ' = ' . (is_bool($value) ? ($value ? 'true' : 'false') : $value);
        }
        $output->writeln('  [CONVERT] account chart settings: ' . implode(', ', $parts));
    }

    /**
     * Řada účetních dokladů „Majetek“ + nastavení na ni (docs/assets.md
     * D54). Jen ve větvi bez skipProvisioning — migrovaný DS převezme řadu
     * importem (Fáze 6); vyplněné nastavení se nepřepisuje.
     *
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionAssetPostingSeries(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning economy.assets accounting series...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'economy.assets')
            || !$this->isModuleActive($resolvedModules, 'docs.core')
        ) {
            $output->writeln('  <comment>[SKIP] economy.assets module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        $settings = new SettingsStore($dsConnection);
        $result = (new AssetPostingSeriesProvisioner($dsConnection, $settings))->provision();

        $this->logProvisioningResult($output, 'asset accounting series', $result);

        // Zaúčtování přiznání DPH si bez nastavení bere jedinou aktivní řadu
        // cmnbkp. Nová řada „Majetek“ by z jediné udělala dvě a přiznání by
        // přestalo jít zaúčtovat — proto tu dosavadní jedinou řadu rovnou
        // zafixujeme do nastavení DPH. Jen ve chvíli, kdy řadu zakládá
        // systém; vyplněné nastavení ani víc řad se nepřepisují.
        if ($result['created'] === 1
            && $this->isModuleActive($resolvedModules, 'economy.vat')
            && $settings->get(VatReturnAccountingService::SETTING_SERIES) === null
        ) {
            $others = $dsConnection->fetchAll(
                'SELECT `id` FROM `docs_core_number_series` WHERE `doc_type` = %s AND `docState` IN %in AND `id` <> %i',
                AssetPostingSeries::DOC_TYPE,
                AssetPostingSeries::ACTIVE_STATES,
                (int) $result['seriesId'],
            );
            if (count($others) === 1) {
                $settings->set(VatReturnAccountingService::SETTING_SERIES, (string) (int) $others[0]['id']);
                $output->writeln(sprintf(
                    '  [SET]    %s = %d (dosavadní jediná řada účetních dokladů)',
                    VatReturnAccountingService::SETTING_SERIES,
                    (int) $others[0]['id'],
                ));
            }
        }
    }

    /**
     * Účetní skupiny majetku (docs/assets.md D24) — až po osnově, protože
     * seed odkazuje na účty číslem; skupinu s chybějícím účtem provisioner
     * přeskočí a vypíše pod -v. Jen ve větvi bez skipProvisioning —
     * migrované DS dostanou skupiny importem (Fáze 6).
     *
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionAssetAccountingGroups(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning economy.assets accounting groups...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'economy.assets')) {
            $output->writeln('  <comment>[SKIP] economy.assets module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        $seedFile = $this->getModulePathResolver()->getPath('economy.assets') . '/config/accountingGroups.jsonc';
        if (!is_file($seedFile)) {
            $output->writeln('  <comment>[SKIP] Asset accounting groups seed file not found</comment>');
            return;
        }

        $result = new AccountingGroupsProvisioner($dsConnection, $seedFile)->provision();
        $stats  = $result['accountingGroups'];

        $this->logProvisioningResult($output, 'asset accounting groups', $stats);
        foreach ($stats['skipped'] as $skipped) {
            $output->writeln(sprintf(
                '  [SKIP]   asset accounting group %s — missing accounts: %s',
                $skipped['code'],
                implode(', ', $skipped['missing']),
            ), OutputInterface::VERBOSITY_VERBOSE);
        }
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionClearingInfrastructure(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning clearing infrastructure...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'economy.accbal')
            || !$this->isModuleActive($resolvedModules, 'economy.accounting')
        ) {
            $output->writeln(
                '  <comment>[SKIP] economy.accbal / economy.accounting module not active</comment>',
                OutputInterface::VERBOSITY_VERBOSE,
            );
            return;
        }

        $provisioner = new ClearingInfrastructureProvisioner($dsConnection);
        $result = $provisioner->provision();

        $this->logProvisioningResult($output, 'clearing accounts', $result['accounts']);
        $this->logProvisioningResult($output, 'clearing balance group', $result['group']);
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionTransitAccounts(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning transit accounts (261100)...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'economy.accounting')) {
            $output->writeln(
                '  <comment>[SKIP] economy.accounting module not active</comment>',
                OutputInterface::VERBOSITY_VERBOSE,
            );
            return;
        }

        $result = (new TransitAccountsProvisioner($dsConnection))->provision();

        $this->logProvisioningResult($output, 'transit accounts', $result);
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionOffBalanceAccounts(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning off-balance accounts (756100/799100)...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'economy.accounting')) {
            $output->writeln(
                '  <comment>[SKIP] economy.accounting module not active</comment>',
                OutputInterface::VERBOSITY_VERBOSE,
            );
            return;
        }

        $result = (new OffBalanceAccountsProvisioner($dsConnection))->provision();

        $this->logProvisioningResult($output, 'off-balance accounts', $result);
        if ($result['kindFixed'] > 0) {
            $output->writeln(sprintf(
                '  [UPDATE] off-balance account kinds — fixed (0 → 6): %d',
                $result['kindFixed'],
            ));
        } else {
            $output->writeln('  [OK]     off-balance account kinds — nothing to fix', OutputInterface::VERBOSITY_VERBOSE);
        }
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionAccbalBalances(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
        bool $legacy = false,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning economy.accbal balances...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'economy.accbal')) {
            $output->writeln('  <comment>[SKIP] economy.accbal module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        // Cestu k výchozímu seedu drží provisioner — stejnou bere plnič převodu.
        $provisioner = BalancesProvisioner::forDefaultSeed($dsConnection);
        if ($provisioner === null) {
            $output->writeln('  <comment>[SKIP] Balances seed file not found: balancesDefault.cz.jsonc</comment>');
            return;
        }

        $result = $provisioner->provision(legacy: $legacy);

        $this->logProvisioningResult($output, $legacy ? 'accbal balances (legacy)' : 'accbal balances', $result['balances']);
        if (($result['accounts']['added'] ?? 0) > 0) {
            $output->writeln(sprintf(
                '  [CREATE] accbal balance accounts — added to existing groups: %d',
                $result['accounts']['added'],
            ));
        }
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionFiscalYears(
        array $resolvedModules,
        string $dsDir,
        DataSourceConfig $dsConfig,
        SettingsStore $settings,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning economy.codebooks fiscal years...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'economy.codebooks')) {
            $output->writeln('  <comment>[SKIP] economy.codebooks module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        $compiledFile = $dsDir . '/config/configuration/compiled.cs.json';
        if (!is_file($compiledFile)) {
            $output->writeln('  <comment>[SKIP] config not compiled yet</comment>');
            return;
        }

        // Podmínka je na jednom místě (FiscalYearsProvisioning) — čte ji i
        // průvodce nastavením a denní úloha fiscal-years-ensure. Sem se běh
        // dostane jen v běžném režimu; nerozhodnutý první měsíc nebo domácí
        // měna (D2, D6) se vypisuje vždy, ne jen verbose.
        $decision = FiscalYearsProvisioning::decide($dsConfig->provisioningMode(), $settings);
        if (!$decision->allowed()) {
            $reason = $decision->skip === FiscalYearsProvisioning::SKIP_UNDECIDED
                ? implode(', ', $decision->missingKeys) . ' není rozhodnuto'
                : 'zakládání výchozích dat je vypnuté';
            $output->writeln('  <comment>[SKIP] ' . $reason
                . ' — fiskální roky se neseedují (docs/ds-setup.md D6).</comment>');
            return;
        }

        $config = ConfigRuntime::load($dsDir, 'cs');
        $result = $decision->provisioner($dsConnection, $config)->provision();

        foreach ($result['overlapping'] as $year) {
            $output->writeln(sprintf(
                '  <comment>[WARN] fiscal year %s (%s – %s) not created — it overlaps an existing '
                . 'fiscal year with different boundaries.</comment>',
                $year['name'],
                $year['dateBegin'],
                $year['dateEnd'],
            ));
        }
        $this->logProvisioningResult($output, 'fiscal years', $result['fiscalYears']);
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionVatPeriods(
        array $resolvedModules,
        string $dsDir,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning economy.vat report periods...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'economy.vat')) {
            $output->writeln('  <comment>[SKIP] economy.vat module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        // Instance tvrzení pokrývající dnešek a zítřek pro aktivní registrace
        // (D9) — stejná logika jako denní cron vat-periods-ensure. Zákonné
        // počátky výstupů (#58) z právě zkompilovaného configu.
        $validFrom = VatOutputsMapping::fromConfig(ConfigRuntime::load($dsDir, 'cs'))?->validFromByType() ?? [];
        $result = (new ReportPeriodsProvisioner($dsConnection, $validFrom))->ensureAll();

        $this->logProvisioningResult($output, 'vat report periods', $result);
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionDocCoreNumberSeries(
        array $resolvedModules,
        string $dsDir,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning docs.core number series...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'docs.core')) {
            $output->writeln('  <comment>[SKIP] docs.core module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        $compiledFile = $dsDir . '/config/configuration/compiled.cs.json';
        if (!is_file($compiledFile)) {
            $output->writeln('  <comment>[SKIP] config not compiled yet</comment>');
            return;
        }

        $config = ConfigRuntime::load($dsDir, 'cs');
        $provisioner = new NumberSeriesProvisioner($dsConnection, $config);
        $result = $provisioner->provision();

        $this->logProvisioningResult($output, 'number series', $result['numberSeries']);
    }

    /**
     * Řady vázané na entitu (pokladna/sklad) — běží mimo skipProvisioning gate,
     * viz komentář u volání v execute().
     *
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function provisionDocCoreBoundNumberSeries(
        array $resolvedModules,
        string $dsDir,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $output->writeln('', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('Provisioning docs.core bound number series...', OutputInterface::VERBOSITY_VERBOSE);

        if (!$this->isModuleActive($resolvedModules, 'docs.core')) {
            $output->writeln('  <comment>[SKIP] docs.core module not active</comment>', OutputInterface::VERBOSITY_VERBOSE);
            return;
        }

        if (!is_file($dsDir . '/config/configuration/compiled.cs.json')) {
            $output->writeln('  <comment>[SKIP] config not compiled yet</comment>');
            return;
        }

        $config = ConfigRuntime::load($dsDir, 'cs');
        $result = (new BoundNumberSeriesProvisioner($dsConnection, $config))->provision();

        $this->logProvisioningResult($output, 'bound number series', $result);
    }

    /**
     * Doplnění kódů (přirozených klíčů) záznamům bez kódu — běží mimo
     * skipProvisioning gate, viz komentář u volání v execute(). Řádek výpisu
     * jen když se něco doplnilo.
     *
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function backfillRecordCodes(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        $db = $dsConnection->getDibiConnection();
        $filled = [];
        if ($this->isModuleActive($resolvedModules, 'docs.core')) {
            $filled['number series codes'] = (new NumberSeriesCodeBackfill($db))->run();
        }
        if ($this->isModuleActive($resolvedModules, 'economy.codebooks')) {
            $filled['VAT registration codes'] = (new VatRegistrationCodeBackfill($db))->run();
        }
        if ($this->isModuleActive($resolvedModules, 'economy.items')) {
            $filled['item kind codes'] = (new ItemKindCodeBackfill($db))->run();
        }
        if ($this->isModuleActive($resolvedModules, 'core.units')) {
            $filled['unit codes'] = (new UnitCodeBackfill($db))->run();
        }
        foreach ($filled as $label => $count) {
            if ($count > 0) {
                $output->writeln(sprintf('  [FILL]   %s — filled: %d', $label, $count));
            }
        }
    }

    /**
     * Uzavře otevřené alerty se starým id checků periodické fakturace
     * (`economy.workorders.*`, #175) — viz komentář u volání v execute().
     * Řádek výpisu jen když se něco uzavřelo.
     *
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function closeLegacyInvoicingAlerts(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        if (!$this->isModuleActive($resolvedModules, 'core.alerts')
            || !$this->isModuleActive($resolvedModules, 'economy.workOrders')
        ) {
            return;
        }
        $resolved = (new LegacyInvoicingAlertsCleanup($dsConnection->getDibiConnection()))->run();
        if ($resolved > 0) {
            $output->writeln(sprintf('  [FIX]    legacy periodic invoicing alerts (economy.workorders.*) — resolved: %d', $resolved));
        }
    }

    /**
     * Převede texty na tiscích bez zapsaného formátu na Markdown (#192 D15)
     * — viz komentář u volání v execute(). Řádek výpisu jen když se nějaký
     * text e-mailu převedl.
     *
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function convertPrintTextsToMarkdown(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        if (!$this->isModuleActive($resolvedModules, 'core.prints')) {
            return;
        }
        // Bez sloupce není co převádět (tabulka zatím nevznikla).
        $columns = $dsConnection->getTableColumns(PrintTextDocument::TABLE);
        if (!isset($columns[PrintTextsMarkdownConversion::FORMAT_COLUMN])) {
            return;
        }
        $converted = (new PrintTextsMarkdownConversion($dsConnection->getDibiConnection()))->run();
        if ($converted > 0) {
            $output->writeln(sprintf('  [CONVERT] texts on prints: %d e-mail bodies converted to Markdown', $converted));
        }
    }

    /**
     * Převod úkolů z doby před přestavbou (#199 D11, D15) — viz komentář
     * u volání v execute(). Řádek výpisu jen když se nějaký úkol převedl.
     *
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function convertLegacyTasks(
        array $resolvedModules,
        DataSourceConnection $dsConnection,
        OutputInterface $output,
    ): void {
        if (!$this->isModuleActive($resolvedModules, 'tasks.core')) {
            return;
        }
        // Bez sloupce čísla není co převádět (tabulka zatím nevznikla).
        $columns = $dsConnection->getTableColumns(TasksRebuildConversion::TABLE);
        if (!isset($columns[TasksRebuildConversion::MARKER_COLUMN])) {
            return;
        }
        $converted = (new TasksRebuildConversion($dsConnection->getDibiConnection()))->run();
        if ($converted > 0) {
            $output->writeln(sprintf('  [CONVERT] tasks: %d tasks numbered', $converted));
        }
    }

    /**
     * @param list<\Shipard\Core\Module\ModuleDefinition> $resolvedModules
     */
    private function isModuleActive(array $resolvedModules, string $moduleId): bool
    {
        foreach ($resolvedModules as $module) {
            if ($module->id === $moduleId) {
                return true;
            }
        }
        return false;
    }
}
