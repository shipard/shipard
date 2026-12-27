<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Api\JournalEventHandlerLoader;
use Shipard\Api\TableLoader;
use Shipard\Core\Ai\ServerAiConnection;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataClass;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\DataSourceAddons;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModulePolicy;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Shipard\Module\Base\Registry\Dataset\RegistrySeeder;
use Shipard\Module\Base\Registry\RegistryApplier;
use Shipard\Module\Core\Attachments\AttachmentService;
use Shipard\Module\Core\Exchange\Dataset\DatasetAddons;
use Shipard\Module\Core\Exchange\Dataset\DatasetException;
use Shipard\Module\Core\Exchange\Dataset\DatasetPreflight;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;
use Shipard\Module\Core\Exchange\Dataset\DatasetSections;
use Shipard\Module\Core\Exchange\Dataset\DatasetSeeder;
use Shipard\Module\Core\Exchange\Dataset\SectionSeeder;
use Shipard\Module\Core\Exchange\Dataset\Seed\DocumentSeeder;
use Shipard\Module\Core\Exchange\Dataset\Seed\ItemSeeder;
use Shipard\Module\Core\Exchange\Dataset\Seed\PersonSeeder;
use Shipard\Module\Core\Exchange\Dataset\Seed\SetupSeeder;
use Shipard\Module\Core\Exchange\Dataset\SeedContext;
use Shipard\Module\Core\Exchange\Document\DocumentApplier;
use Shipard\Module\Core\Exchange\Item\ItemApplier;
use Shipard\Module\Core\Exchange\Person\PersonApplier;
use Shipard\Module\Core\Exchange\Resolve\ItemResolver;
use Shipard\Module\Core\Exchange\Resolve\PartyResolver;
use Shipard\Module\Core\Mail\Dataset\MailSeeder;
use Shipard\Module\Core\Mail\Eval\EvalRunStore;
use Shipard\Module\Core\Exchange\Bank\BankStatementApplier;
use Shipard\Module\Docs\Core\OwnCompanyResolver;
use Shipard\Module\Economy\Assets\AssetDocument;
use Shipard\Module\Economy\Assets\AssetEventDocument;
use Shipard\Module\Economy\Assets\Dataset\AssetEventsSeeder;
use Shipard\Module\Economy\Assets\Dataset\AssetSeeder;
use Shipard\Module\Economy\Bank\Dataset\BankStatementSeeder;
use Shipard\Module\Economy\Codebooks\Dataset\FiscalYearsSeeder;
use Shipard\Module\Economy\ExchangeRates\Dataset\ExchangeRatesSeeder;
use Shipard\Module\Economy\ExchangeRates\ExchangeRateListImporter;
use Shipard\Module\Economy\Items\AccountingItemsOffer;
use Shipard\Module\Economy\WorkOrders\Dataset\WorkOrderPeriodsSeeder;
use Shipard\Module\Economy\WorkOrders\Dataset\WorkOrderSeeder;
use Shipard\Module\Economy\WorkOrders\Import\WorkOrderImportApplier;
use Shipard\Module\Economy\WorkOrders\WorkOrderDocument;
use Shipard\Module\Economy\Items\Dataset\AccountingItemsSeeder;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * `shpd-ds dataset-seed <dir|zip>` — reset DS a naplnění obsahem datové sady
 * (tasks/dataset-phase1.md, #40).
 *
 * Průběh: otevření sady → preflight (schémata, validátory, přílohy, země
 * sady vs. DS, doplňky z manifestu — nic se ještě nemění) → potvrzení → na
 * čerstvém DS bez schématu `ds-upgrade` → zapnutí chybějících doplňků →
 * nastavení ze sady → `ds-reset` (delegace; `--no-reset` přeskočí a doplňuje
 * do existujícího DS — produkční pojistka níže platí pro obojí) → setup → fiskální
 * roky → účetní položky → persons → items → zakázky → karty majetku → docs →
 * evidence období → události majetku → banka → registry → mail → sekce
 * modulů. Nenulový exit code při jakékoli chybě záznamu. Testovatelné přes
 * podtřídu (seamy getDataSourceDir / buildResolver / runReset / runUpgrade /
 * hasSettingsTable / applySettingsBeforeReset / createContext /
 * createSeeders / createPreflight / createSections / activeSections /
 * createAddons / enableAddon / reloadConfig / getServerMode /
 * serverOffersAi / markFree / now / createUpgradeLock / lockTimeoutSeconds).
 *
 * Doplňky a sekce modulů (#224 U2, U3): manifest jmenuje doplňky v `addons`.
 * Chybějící doplněk zapne nahrání jen zdroji dat s třídou `free` — přes
 * `ds-module enable` ve stejném procesu (pravidla, zámek i evidence změn
 * jako z konzole): před resetem s `--no-upgrade` (schéma dokončí
 * `ds-upgrade` uvnitř resetu), s `--no-reset` běžně s upgradem. Jinde je to
 * chyba kontroly a nezmění se nic. Po zápisu `main.json` se konfigurace
 * zdroje dat načte znovu — jinak by seedery tabulky doplňku neviděly. Sekce
 * modulů (`datasetSections`) se nahrávají za všemi sekcemi jádra v pořadí
 * modulů; jádro žádnou nejmenuje. Nahrání doplněk nikdy nevypíná.
 *
 * Třída dat (#126 D7, U2, U4): po **úspěšném** resetu je zdroj dat `free`
 * s původem `dataset-seed <sada>` — reset reálná data odstranil dřív, než
 * se třída mění, proto přechod z `realCopy` nechce interaktivní potvrzení;
 * účel z titulku sady jen když zdroj dat žádný nemá. `--no-reset` třídu
 * ani účel nemění. Serverové AI připojení ve vývoji plyne z třídy (D9).
 *
 * Produkční server (#56 D13, U20): nahrání smí jen do zdroje dat ve zkušebním
 * režimu nebo v převodu — i s `--no-reset`, které reset (a jeho pojistku)
 * vůbec nevolá. Režim se ověří **před dotazem a před jakýmkoli zápisem**
 * (nastavení ze sady se jinak zapisuje ještě před resetem), pod zámkem
 * zdroje dat ({@see DataSourceUpgradeLock}), který příkaz drží do konce
 * nahrání: zdroj dat, který mezitím přešel do ostrého provozu, se nezmění.
 * `ds-upgrade`, `ds-module` i `ds-reset` uvnitř vezmou zámek znovu — je
 * v procesu znovu vstupitelný. Na vývojovém serveru se zámek nebere a nic
 * se nemění.
 *
 * Která sada ve zdroji dat je (#103 F6b D59): po úspěšném seedu s resetem
 * zapíše do `main.json` pole `dataset` `{name, hash, seededAt}` (hash =
 * `EvalRunStore::datasetHash()`, tentýž jako v souboru výsledků `ai-eval`)
 * — seam {@see markDataset()}. Na začátku resetu (v patchi `markFree`)
 * se stará hodnota smaže, aby po pádu seedu `main.json` netvrdil aktuální
 * sadu; `--no-reset` ji odebere — zdroj dat už není čistá kopie jedné sady.
 */
class DatasetSeedCommand extends Command
{
    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('dataset-seed')
            ->setDescription('Reset DS a naplnění obsahem datové sady (složka nebo zip)')
            ->addArgument('path', InputArgument::REQUIRED, 'Složka sady nebo .zip')
            ->addOption('no-reset', null, InputOption::VALUE_NONE, 'Nemazat DS — doplnit sadu do existujícího obsahu')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Bez potvrzení');
    }

    protected function getDataSourceDir(): string
    {
        return getcwd();
    }

    protected function buildResolver(): ModulePathResolver
    {
        try {
            $sc = new ServerConfig();
            $sc->load();
            return ModulePathResolver::fromServerConfig($sc, dirname(__DIR__, 3) . '/modules');
        } catch (\Throwable) {
            return new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        }
    }

    protected function createPreflight(): DatasetPreflight
    {
        return new DatasetPreflight();
    }

    /** Sekce modulů všech kořenů (`datasetSections`) — kontrola před nahráním. */
    protected function createSections(): DatasetSections
    {
        return DatasetSections::forTree($this->buildResolver());
    }

    /** Sekce modulů aktivních ve zdroji dat, v pořadí resolveru. */
    protected function activeSections(DataSourceConfig $dsConfig): DatasetSections
    {
        return DatasetSections::forDataSource($dsConfig, $this->buildResolver());
    }

    /** Politika modulů serveru; bez server.json nic povoleno (jako `ds-module`). */
    protected function getModulePolicy(): ModulePolicy
    {
        try {
            $sc = new ServerConfig();
            $sc->load();
        } catch (\Throwable) {
            return ModulePolicy::none();
        }
        return ModulePolicy::fromServerConfig($sc);
    }

    /**
     * Kontrola doplňků sady proti zdroji dat (#224 U2). Doplněk se zapíná
     * jen zdroji dat `free`; kde by následný reset server odmítl
     * (produkce mimo zkušební režim a režim převodu), nezapíná se ani tam —
     * jinak by nahrání skončilo se změněným `main.json` a bez dat.
     */
    protected function createAddons(string $dsDir, DataSourceConfig $dsConfig, DatasetSections $sections, bool $merge): DatasetAddons
    {
        $blocker = !$merge && $this->getServerMode() === 'production' && $dsConfig->productionResetReason() === null
            ? 'reset tohoto zdroje dat server v režimu production odmítne, nahrání je proto nezapne'
            : null;
        $resolver = $this->buildResolver();
        return new DatasetAddons(
            new DataSourceAddons(
                ModuleLoader::loadAllModules($resolver),
                $dsConfig->getModules(),
                $resolver,
                $this->getModulePolicy(),
                $dsConfig->getId(),
            ),
            $sections,
            $dsConfig->isFree(),
            $blocker,
        );
    }

    /**
     * `ds-module enable <id>` ve stejném procesu — pravidla, zámek zdroje
     * dat i evidence změn jako z konzole. `$noUpgrade`: jen zápis
     * `main.json`, schéma dokončí `ds-upgrade` uvnitř resetu.
     */
    protected function enableAddon(string $id, bool $noUpgrade, OutputInterface $output): int
    {
        $app = $this->getApplication();
        if ($app === null) {
            $output->writeln('<error>Cannot run ds-module: no application context</error>');
            return Command::FAILURE;
        }
        $arguments = ['action' => 'enable', 'id' => $id];
        if ($noUpgrade) {
            $arguments['--no-upgrade'] = true;
        }
        return $app->find('ds-module')->run(new ArrayInput($arguments), $output);
    }

    /** `main.json` po zapnutí doplňku — `DataSourceConfig` se sám znovu nenačte. */
    protected function reloadConfig(string $dsDir): DataSourceConfig
    {
        return new DataSourceConfig($dsDir);
    }

    /**
     * Seedery sekcí modulů aktivních ve zdroji dat — za všemi sekcemi jádra.
     *
     * @return list<SectionSeeder>
     */
    protected function createSectionSeeders(SeedContext $ctx): array
    {
        $sections = $this->activeSections($ctx->dsConfig);
        return array_map(
            static fn (string $id): SectionSeeder => $sections->seeder($id, $ctx),
            $sections->ids(),
        );
    }

    /** Režim serveru; `development` bez server.json (produkce ho má vždy). */
    protected function getServerMode(): string
    {
        try {
            $sc = new ServerConfig();
            $sc->load();
            return $sc->getMode();
        } catch (\Throwable) {
            return 'development';
        }
    }

    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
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

    /** Server nabízí serverové AI připojení (režim development + uložený klíč) — jen pro souhrn. */
    protected function serverOffersAi(): bool
    {
        return ServerAiConnection::detect() !== null;
    }

    /**
     * `main.json` → třída `free`, původ a čas (#126 D7); účel z titulku sady
     * jen když zdroj dat žádný nemá (U2). Atomicky, vlastník podle `config/`,
     * i pod rootem.
     *
     * @throws \RuntimeException
     */
    protected function markFree(string $dsDir, string $origin, ?string $purpose): void
    {
        $changedAt = DataSourceState::formatUtc($this->now());
        MainConfigFile::patch($dsDir, static function (array $config) use ($origin, $purpose, $changedAt): array {
            $config = MainConfigPatcher::withDataClass($config, DataClass::Free, $origin, $changedAt);
            $current = $config['purpose'] ?? null;
            if ($purpose !== null && (!is_string($current) || trim($current) === '')) {
                $config = MainConfigPatcher::withPurpose($config, $purpose);
            }
            // Stará sada pryč — po pádu seedu nesmí main.json tvrdit aktuální sadu (D59).
            return MainConfigPatcher::withDataset($config, null);
        });
    }

    /**
     * `main.json` → pole `dataset` (D59): null = odebrat (`--no-reset`),
     * jinak `{name, hash, seededAt}` po úspěšném seedu. Atomicky, vlastník
     * podle `config/`, i pod rootem.
     *
     * @param array{name: string, hash: string}|null $dataset
     * @throws \RuntimeException
     */
    protected function markDataset(string $dsDir, ?array $dataset): void
    {
        $seededAt = DataSourceState::formatUtc($this->now());
        MainConfigFile::patch($dsDir, static function (array $config) use ($dataset, $seededAt): array {
            return MainConfigPatcher::withDataset(
                $config,
                $dataset === null ? null : ['name' => $dataset['name'], 'hash' => $dataset['hash'], 'seededAt' => $seededAt],
            );
        });
    }

    /**
     * Delegace na `ds-reset --yes` ve stejném procesu (vzor DsResetCommand →
     * ds-upgrade). Produkční pojistku (režim zdroje dat) řeší ds-reset sám.
     */
    protected function runReset(OutputInterface $output): int
    {
        $app = $this->getApplication();
        if ($app === null) {
            $output->writeln('<error>Cannot run ds-reset: no application context</error>');
            return Command::FAILURE;
        }
        return $app->find('ds-reset')->run(new ArrayInput(['--yes' => true]), $output);
    }

    /**
     * `ds-upgrade` ve stejném procesu — čerstvý DS po `ds-create` nemá
     * schéma, takže by zápis nastavení před resetem neměl kam (#103 F2).
     */
    protected function runUpgrade(OutputInterface $output): int
    {
        $app = $this->getApplication();
        if ($app === null) {
            $output->writeln('<error>Cannot run ds-upgrade: no application context</error>');
            return Command::FAILURE;
        }
        return $app->find('ds-upgrade')->run(new ArrayInput([]), $output);
    }

    /** Existuje `core_system_settings`? Ne = DS bez schématu. */
    protected function hasSettingsTable(DataSourceConnection $dsConnection): bool
    {
        return in_array('core_system_settings', $dsConnection->getAllTableNames(), true);
    }

    /**
     * `setup/settings.jsonc` → `core_system_settings` ještě před resetem:
     * tabulka reset přežije (keepOnReset) a provisionery v ds-upgrade podle
     * ní seedují účtový rozvrh a fiskální roky.
     */
    protected function applySettingsBeforeReset(DatasetReader $reader, DataSourceConfig $dsConfig): int
    {
        $dsConnection = $this->dsConnection ?? new DataSourceConnection($dsConfig);
        return SetupSeeder::applySettings($reader, $dsConnection);
    }

    /**
     * Wiring až po resetu — tabulky i compiled config vznikají v ds-upgrade.
     */
    protected function createContext(
        DatasetReader $reader,
        DataSourceConfig $dsConfig,
        DataSourceConnection $dsConnection,
        string $dsDir,
        bool $merge,
    ): SeedContext {
        $lang = $dsConfig->getDefaultLanguage();
        $resolver = $this->buildResolver();
        $config = ConfigRuntime::load($dsDir, $lang);
        $tables = TableLoader::load($dsConfig, $resolver, $lang);
        $dibi = $dsConnection->getDibiConnection();
        $registry = DocumentLoader::load($dsConfig, $resolver);
        $journalEvents = JournalEventHandlerLoader::load($dsConfig, $resolver, $dibi, $config);
        $dispatcher = DocumentEventHandlerLoader::load($dsConfig, $resolver, $dibi, $config, $journalEvents);
        $attachments = new AttachmentService($dsConnection, $dsDir, $tables);

        return new SeedContext(
            reader: $reader,
            db: $dibi,
            dsConnection: $dsConnection,
            config: $config,
            dsConfig: $dsConfig,
            registry: $registry,
            tables: $tables,
            dsDir: $dsDir,
            attachments: $attachments,
            dispatcher: $dispatcher,
            merge: $merge,
        );
    }

    /**
     * Seedery podle aktivních tabulek, v pořadí sekcí sady.
     *
     * @return list<SectionSeeder>
     */
    protected function createSeeders(SeedContext $ctx): array
    {
        $db = $ctx->db;
        $party = new PartyResolver($db, new OwnCompanyResolver($db));
        $seeders = [new SetupSeeder()];

        // #103 D22/D23 — hned po setup/ (nastavení už platí), před záznamy.
        if (isset($ctx->tables['economy_codebooks_fiscal_years'])) {
            $seeders[] = new FiscalYearsSeeder();
        }
        // #121 D10 — kurzovní lístky před doklady a zprávami: applier z nich
        // doplňuje kurz dokladů a návrhů v cizí měně.
        if (isset($ctx->tables[ExchangeRateListImporter::TABLE_LISTS])) {
            $seeders[] = new ExchangeRatesSeeder(
                ExchangeRateListImporter::create($db, $ctx->config, $ctx->dsConfig, $ctx->registry, $ctx->tables),
            );
        }
        // Podle manifestu, ne podle tabulky: DS bez účetnictví má skončit
        // chybou accounting_inactive, ne tichým přeskočením.
        if ($ctx->reader->getManifest()->accountingItemsRequest() !== null) {
            $seeders[] = new AccountingItemsSeeder(new AccountingItemsOffer($ctx->dsConnection, $this->buildResolver()));
        }

        $personApplier = null;
        if (isset($ctx->tables['base_persons_persons'])) {
            $personApplier = PersonApplier::create($db, $ctx->config, $ctx->dsConfig, $ctx->registry, $ctx->tables);
            $seeders[] = new PersonSeeder($personApplier);
        }
        if (isset($ctx->tables['economy_items'])) {
            $seeders[] = new ItemSeeder(ItemApplier::create($db, $ctx->config, $ctx->dsConfig, $ctx->registry, $ctx->tables, $personApplier));
        }
        // Druhý průchod sekce setup (#224 U5): tabulky, které odkazují na
        // osobu sady (platební terminály) — za osobami a položkami, před
        // doklady, které terminál pokladny potřebují při úhradě kartou.
        $seeders[] = new SetupSeeder(afterRecords: true);
        // Zakázky (#131 fáze 2b) za osobami a položkami, před doklady — doklady
        // je odkazují číslem (dimenze); evidence období až za doklady.
        $hasWorkOrders = isset($ctx->tables[WorkOrderDocument::TABLE], $ctx->tables[WorkOrderDocument::ROWS_TABLE]);
        if ($hasWorkOrders) {
            $seeders[] = new WorkOrderSeeder(
                WorkOrderImportApplier::create($db, $ctx->config, $ctx->dsConfig, $ctx->registry, $ctx->tables),
                $party,
                new ItemResolver($db),
            );
        }
        // Majetek (#131 fáze 2c): karty před doklady — řádky pořízení je odkazují
        // inventárním číslem (dimenze); události až za doklady, bez importního módu.
        $hasAssets = isset($ctx->tables[AssetDocument::TABLE], $ctx->tables[AssetEventDocument::TABLE]);
        if ($hasAssets) {
            $seeders[] = new AssetSeeder($party);
        }
        if (isset($ctx->tables['docs_core_heads'])) {
            $seeders[] = new DocumentSeeder(DocumentApplier::create($db, $ctx->config, $ctx->dsConfig, $ctx->registry, $ctx->tables, $ctx->dispatcher));
        }
        if ($hasWorkOrders && isset($ctx->tables['docs_core_heads'])) {
            $seeders[] = new WorkOrderPeriodsSeeder();
        }
        if ($hasAssets) {
            $seeders[] = new AssetEventsSeeder();
        }
        // Bankovní výpisy (#131 fáze 2a) až za doklady: mikroengine při stavu 40
        // dohledává otevřené předpisy; dispatcher je nutný, jinak se nezaúčtuje nic.
        if (isset($ctx->tables['economy_bank_transactions'])) {
            $seeders[] = new BankStatementSeeder(
                BankStatementApplier::create($db, $ctx->config, $ctx->dsConfig, $ctx->registry, $ctx->tables, $ctx->dispatcher),
            );
        }
        if (isset($ctx->tables['base_registry_documents'])) {
            $seeders[] = new RegistrySeeder(
                new RegistryApplier($ctx->dsConnection, $ctx->registry, $ctx->attachments, $ctx->config, $party),
                $party,
            );
        }
        if (isset($ctx->tables['core_mail_incoming_messages'])) {
            $seeders[] = new MailSeeder($party);
        }
        return $seeders;
    }

    /**
     * Zapne doplňky sady v pořadí manifestu; první selhání nahrání ukončí.
     *
     * @param list<string> $ids
     */
    private function enableAddons(array $ids, bool $noUpgrade, OutputInterface $output): bool
    {
        foreach ($ids as $id) {
            $output->writeln("<info>Enabling add-on {$id}…</info>");
            if ($this->enableAddon($id, $noUpgrade, $output) !== Command::SUCCESS) {
                $output->writeln("<error>Add-on {$id} could not be enabled — dataset not seeded.</error>");
                return false;
            }
        }
        return true;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();
        if (!file_exists($dsDir . '/config/main.json')) {
            $output->writeln('<error>Not a data source directory (config/main.json missing).</error>');
            return Command::FAILURE;
        }

        // Vývojový server: beze změny, bez zámku (U20).
        if ($this->getServerMode() !== 'production') {
            return $this->runSeed($dsDir, false, $input, $output);
        }

        // Produkce: režim zdroje dat se čte až pod zámkem a zámek platí do
        // konce nahrání — mezi kontrolou a zápisem tak zdroj dat nepřejde do
        // ostrého provozu (U20).
        try {
            $lock = $this->createUpgradeLock($dsDir);
            $acquired = $lock->acquire($this->lockTimeoutSeconds(), static function () use ($output): void {
                $output->writeln('Waiting for another upgrade or module change of this data source to finish...');
            });
        } catch (\RuntimeException $e) {
            $output->writeln('<error>Cannot take the data source upgrade lock: ' . $e->getMessage() . ' — check the run directory (shpd-server fix-permissions). Nothing was changed.</error>');
            return Command::FAILURE;
        }
        if (!$acquired) {
            $output->writeln(sprintf(
                '<error>Another upgrade or module change of this data source is still running (lock %s) — nothing was changed. Try again when it finishes.</error>',
                $lock->path(),
            ));
            return Command::FAILURE;
        }
        try {
            return $this->runSeed($dsDir, true, $input, $output);
        } finally {
            $lock->release();
        }
    }

    /** Nahrání samo; na produkčním serveru drží volající zámek zdroje dat. */
    private function runSeed(string $dsDir, bool $production, InputInterface $input, OutputInterface $output): int
    {
        $merge = (bool) $input->getOption('no-reset');

        // 0. Produkční pojistka (U20) — dřív než sada, dotaz a první zápis:
        // nastavení ze sady se zapisuje ještě před resetem a `--no-reset`
        // reset s jeho pojistkou nevolá vůbec. Konfigurace se čte tady, pod
        // zámkem.
        $dsConfig = $this->dsConfig ?? new DataSourceConfig($dsDir);
        if ($production && $dsConfig->productionResetReason() === null) {
            $output->writeln('<error>Refusing to seed a dataset into a live data source on a production server — nothing was changed.</error>');
            $output->writeln('dataset-seed is a development/testing tool — on a production server it runs only in a data source in the trial mode or in the conversion mode (shpd-ds ds-mode), also with --no-reset.');
            if ($dsConfig->hasInvalidOperatingMode()) {
                $output->writeln('<comment>operatingMode in config/main.json is invalid — the data source counts as live.</comment>');
            }
            if ($dsConfig->hasLegacyEnableResetFlag()) {
                $output->writeln('<comment>"enableReset" in config/main.json is no longer read. For a disposable testing data source use: shpd-ds ds-mode trial</comment>');
            }
            return Command::FAILURE;
        }

        // 1. Sada + preflight — před jakoukoli změnou DS. DataSourceConfig
        // čte jen main.json, takže země DS je k dispozici už tady (D24).
        try {
            $reader = DatasetReader::open((string) $input->getArgument('path'));
            $manifest = $reader->getManifest();
        } catch (DatasetException $e) {
            $output->writeln("<error>{$e->getMessage()}</error>");
            return Command::FAILURE;
        }

        try {
            $sections = $this->createSections();
            $check = $this->createPreflight()->check(
                $reader,
                $dsConfig->getCountry(),
                $sections,
                $this->createAddons($dsDir, $dsConfig, $sections, $merge),
            );
        } catch (\Throwable $e) {
            // Definice modulů nejdou načíst, sekci deklarují dva moduly…
            $output->writeln("<error>Dataset preflight failed — nothing was changed: {$e->getMessage()}</error>");
            $reader->close();
            return Command::FAILURE;
        }
        $enableAddons = $check['enableAddons'];
        foreach ($check['warnings'] as $w) {
            $output->writeln("  <comment>warning:</comment> {$w}");
        }
        if ($check['errors'] !== []) {
            $output->writeln('<error>Dataset preflight failed — nothing was changed:</error>');
            foreach ($check['errors'] as $e) {
                $output->writeln("  <error>{$e}</error>");
            }
            if ($manifest->country !== null && !$dsConfig->hasCountry()) {
                $output->writeln('  <comment>(main.json zdroje dat nemá country — bere se cz)</comment>');
            }
            $reader->close();
            return Command::FAILURE;
        }

        // Hash obsahu sady (mail/ + expected/) ještě nad otevřeným readerem — u zipu
        // close() smaže rozbalenou složku (D59).
        $setHash = EvalRunStore::datasetHash($reader);

        $counts = [];
        foreach ($manifest->counts as $section => $n) {
            $counts[] = "{$section} {$n}";
        }
        $output->writeln(sprintf(
            '<info>Dataset</info> %s — %s (%s)',
            $manifest->name,
            $manifest->title,
            $counts !== [] ? implode(', ', $counts) : 'bez counts',
        ));
        if ($enableAddons !== []) {
            $output->writeln('Add-ons to enable: <info>' . implode(', ', $enableAddons) . '</info>');
        }

        // 2. Třída dat v dotazu (#126 D11) a potvrzení. Řádek se vypíše
        // i s --yes — delegovaný ds-reset ho zopakuje, nevadí.
        $isFree = $dsConfig->isFree();
        $purposeText = $dsConfig->getPurpose();
        $output->writeln($isFree
            ? 'Data class: free'
            : '<comment>Data class: realCopy — ' . ($purposeText ?? 'no purpose set') . '</comment>');
        if (!$input->getOption('yes')) {
            $realCopyNote = $isFree ? '' : ' — a REAL COPY (purpose: ' . ($purposeText ?? 'none') . ')';
            $question = new ConfirmationQuestion(
                $merge
                    ? "Seed dataset '{$manifest->name}' into data source '{$dsConfig->getName()}'{$realCopyNote} WITHOUT reset (merge into existing content)? [y/N] "
                    : "This will RESET data source '{$dsConfig->getName()}'{$realCopyNote} (all data tables dropped) and seed dataset '{$manifest->name}'. Continue? [y/N] ",
                false,
            );
            if (!$this->getHelper('question')->ask($input, $output, $question)) {
                $output->writeln('Aborted.');
                $reader->close();
                return Command::SUCCESS;
            }
        }

        // 3. Schéma na čerstvém DS, nastavení DS před resetem, reset, třída.
        $dsConnection = $this->dsConnection ?? new DataSourceConnection($dsConfig);
        if (!$merge) {
            if (!$this->hasSettingsTable($dsConnection)) {
                $output->writeln('<info>Fresh data source — running ds-upgrade to create the schema…</info>');
                if ($this->runUpgrade($output) !== Command::SUCCESS) {
                    $output->writeln('<error>ds-upgrade failed — dataset not seeded.</error>');
                    $reader->close();
                    return Command::FAILURE;
                }
            }
            // Doplňky sady před resetem, jen zápis main.json: schéma a výchozí
            // data doplňku založí ds-upgrade uvnitř resetu (U2).
            if (!$this->enableAddons($enableAddons, true, $output)) {
                $reader->close();
                return Command::FAILURE;
            }
            try {
                $n = $this->applySettingsBeforeReset($reader, $dsConfig);
                if ($n > 0) {
                    $output->writeln("Applied {$n} data source setting(s) from setup/settings.jsonc.");
                }
            } catch (\Throwable $e) {
                $output->writeln("<error>Settings failed: {$e->getMessage()}</error>");
                $reader->close();
                return Command::FAILURE;
            }
            $output->writeln('<info>Resetting data source…</info>');
            if ($this->runReset($output) !== Command::SUCCESS) {
                $output->writeln('<error>ds-reset failed — dataset not seeded.</error>');
                $reader->close();
                return Command::FAILURE;
            }

            // Třída free až po úspěšném resetu (D7, U4): reálná data jsou pryč.
            // Titulek sady jako účel jen přes stejnou validaci jako --purpose;
            // nevyhovující titulek = bez účelu, ne chyba.
            $origin = 'dataset-seed ' . $manifest->name;
            try {
                $titlePurpose = MainConfigPatcher::normalizePurpose($manifest->title);
                $titlePurpose = $titlePurpose === '' ? null : $titlePurpose;
            } catch (\InvalidArgumentException) {
                $titlePurpose = null;
            }
            try {
                $this->markFree($dsDir, $origin, $titlePurpose);
            } catch (\RuntimeException $e) {
                $output->writeln("<error>Data class update failed after reset: {$e->getMessage()}</error>");
                $output->writeln('<comment>  The data source is reset but still counts as realCopy — mark it in a terminal: shpd-ds ds-class set free</comment>');
                $reader->close();
                return Command::FAILURE;
            }
            $output->writeln("Data class: <info>free</info> (origin: {$origin})");
            if ($this->getServerMode() === 'development') {
                $output->writeln($this->serverOffersAi()
                    ? 'Server AI: on (free data source)'
                    : 'Server AI: off (no server AI key — shpd-server dev-ai-key)');
            }
        }

        if ($merge && !$this->enableAddons($enableAddons, false, $output)) {
            $reader->close();
            return Command::FAILURE;
        }

        // 4. Seed. Po zapnutí doplňku nová konfigurace zdroje dat — stará
        // instance jeho moduly (tabulky, dokumenty, sekce) nezná.
        try {
            if ($enableAddons !== []) {
                $dsConfig = $this->reloadConfig($dsDir);
            }
            $ctx = $this->createContext($reader, $dsConfig, $dsConnection, $dsDir, $merge);
            $report = (new DatasetSeeder())->seed($ctx, [...$this->createSeeders($ctx), ...$this->createSectionSeeders($ctx)]);
        } catch (\Throwable $e) {
            $output->writeln("<error>Seed failed: {$e->getMessage()}</error>");
            $reader->close();
            return Command::FAILURE;
        } finally {
            $reader->close();
        }

        foreach ($report->counts() as $section => $c) {
            $output->writeln(sprintf(
                '  %-17s ok %d%s%s',
                $section . ':',
                $c['ok'],
                $c['failed'] > 0 ? ", <error>failed {$c['failed']}</error>" : '',
                $c['skipped'] > 0 ? ", skipped {$c['skipped']}" : '',
            ));
        }
        foreach ($report->warnings() as $w) {
            $output->writeln("  <comment>warning:</comment> {$w}");
        }
        foreach ($report->errors() as $e) {
            $output->writeln("  <error>error:</error> {$e}");
        }

        if ($report->hasErrors()) {
            $output->writeln(sprintf('<error>Seed finished with %d error(s).</error>', count($report->errors())));
            return Command::FAILURE;
        }

        // 5. Která sada ve zdroji dat je (D59): po resetu zapsat, při merge odebrat.
        try {
            $this->markDataset($dsDir, $merge ? null : ['name' => $manifest->name, 'hash' => $setHash]);
        } catch (\RuntimeException $e) {
            $output->writeln("<error>Dataset record update failed after seed: {$e->getMessage()}</error>");
            return Command::FAILURE;
        }
        $output->writeln($merge
            ? 'Dataset: <comment>not recorded</comment> (merge into existing content — the data source is no longer a clean copy of one set)'
            : sprintf('Dataset: <info>%s</info> (%s)', $manifest->name, substr($setHash, 0, 12)));
        $output->writeln(sprintf('<info>Seed complete.</info> %d warning(s).', count($report->warnings())));
        return Command::SUCCESS;
    }
}
