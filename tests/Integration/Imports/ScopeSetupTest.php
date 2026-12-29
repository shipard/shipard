<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeChange;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeInput;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeRefused;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeSetup;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Command\ImportScopeCommand;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Nastavení a změna rozsahu převodu (#225 D8, task U9, U10): služba
 * `ScopeSetup` ukládá rozsah a období, nastavuje způsoby oblastí a obnovuje
 * mapy; příkaz `import-scope` je její konzole.
 *
 * Výchozí data Shipardu se v testech nepřevádějí — sdílený zdroj dat by si
 * je nechal. Převádějí se jen Osoby, které úklid testu zná.
 */
class ScopeSetupTest extends ImportMapsTestCase
{
    private const P = 'persons';
    private const I = 'items';
    private const D = 'documents';
    private const ACC = 'accounts';
    private const FY = 'fiscalYears';
    private const BA = 'bankAccounts';
    private const CC = 'costCenters';
    private const USER = 7;

    /** Oblasti, které testy sledují — plán zdroje dat smí mít i kroky modulů. */
    private const WATCHED = [
        'parameters', 'ownPerson', 'fiscalYears', 'chartParameters', 'accounts', 'balances',
        'bankAccounts', 'cashDesks', 'costCenters', 'persons', 'units', 'itemKinds', 'vatGroups', 'items',
        'placeKinds', 'places', 'docKinds', 'numberSeries', 'vatRegistrations', 'documents',
    ];

    private ConfigRuntime $config;
    private DocumentRegistry $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = $this->connectorConfig();
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
    }

    // ── Příprava ───────────────────────────────────────────────────────────

    private function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig($this->config);
    }

    /**
     * Konfigurace skutečného zdroje dat testu, která se hlásí v režimu
     * převodu nebo v ostrém provozu — služba čte snímek, takže potřebuje
     * přístup k databázi; `main.json` zdroje dat test nemění.
     */
    private function dsConfigOf(bool $conversion): DataSourceConfig
    {
        return new class ($this->realDsPath, $conversion) extends DataSourceConfig {
            public function __construct(string $dir, private readonly bool $conversion)
            {
                parent::__construct($dir);
            }

            public function operatingMode(): OperatingMode
            {
                return $this->conversion ? OperatingMode::Conversion : OperatingMode::Live;
            }
        };
    }

    private function scopeSetup(bool $conversion = true): ScopeSetup
    {
        return new ScopeSetup($this->db, $this->dsConfigOf($conversion), $this->connectors(), $this->targets(), $this->plan(), $this->config);
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    /**
     * Snímek a převod na začátku: krok Úvodní nastavení má Parametry
     * a Vlastní firmu hotové (ručně), všechno ostatní nikdo nerozhodl.
     */
    private function fresh(): void
    {
        $this->loadSnapshot();
        $this->openAreas(...array_diff(self::WATCHED, ['parameters', 'ownPerson']));
    }

    /** @return array<string, string> sledovaná oblast → způsob */
    private function modes(): array
    {
        $modes = AreaStore::modesOf((new AreaStore($this->db))->rows());
        $found = [];
        foreach (self::WATCHED as $area) {
            $found[$area] = ($modes[$area] ?? AreaMode::Undecided)->value;
        }
        return $found;
    }

    /** @return list<string> sledované oblasti s daným způsobem */
    private function areasIn(string $mode): array
    {
        return array_keys(array_filter($this->modes(), static fn (string $found): bool => $found === $mode));
    }

    /** @return array{0: mixed, 1: ?string, 2: ?string, 3: ?string} [rozsah, první rok, začátek dokladů, začátek používaných] */
    private function stored(): array
    {
        $source = $this->source();
        $day = static fn (mixed $value): ?string => $value === null ? null : ($value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10));
        $scope = $source['scope'] ?? null;
        return [
            is_string($scope) ? json_decode($scope, true) : $scope,
            $source['first_fiscal_year'] === null || $source['first_fiscal_year'] === '' ? null : (string) $source['first_fiscal_year'],
            $day($source['convert_from'] ?? null),
            $day($source['usage_from'] ?? null),
        ];
    }

    private function locked(string $area): bool
    {
        return AreaStore::isLocked((new AreaStore($this->db))->row($area));
    }

    private function converter(): AreaConverter
    {
        return new AreaConverter($this->db, $this->documents, $this->config, $this->dsConfig, $this->tables, $this->plan(), $this->connectors());
    }

    /** Schválí návrhy mapy a položky bez návrhu nepřevádí. */
    private function decide(string $mapId): void
    {
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        $map = $this->map($mapId);
        foreach ($this->entries($mapId) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $decisions->approve($entry, $map, self::USER);
            } elseif ((string) $entry['state'] === 'unmapped') {
                $decisions->skip($entry, self::USER);
            }
        }
    }

    /** @return array<string, string> krok → stav */
    private function stepStates(): array
    {
        $steps = [];
        foreach ($this->converter()->status($this->source())->steps as $step) {
            $steps[$step->step->id] = $step->state->value;
        }
        return $steps;
    }

    /** Rozsah Osoby a Položky s výchozí osnovou a výchozími druhy položek, používané od roku 2023. */
    private function personsAndItems(): ScopeChange
    {
        return $this->scopeSetup()->apply($this->source(), new ScopeInput(
            [self::P, self::I],
            [self::ACC => AreaMode::Standard, 'itemKinds' => AreaMode::Standard],
            usageYear: '2023',
        ), self::USER);
    }

    // ── Modelový případ ────────────────────────────────────────────────────

    public function testScopeOfPersonsAndItemsSetsTheModeOfEveryArea(): void
    {
        $this->fresh();
        $input = new ScopeInput([self::P, self::I], [self::ACC => AreaMode::Standard, 'itemKinds' => AreaMode::Standard], usageYear: '2023');

        // Plán nic nezapíše.
        $planned = $this->scopeSetup()->plan($this->source(), $input);
        $this->assertFalse($planned->applied);
        $this->assertSame([null, null, null, null], $this->stored());
        $this->assertSame(['parameters', 'ownPerson'], $this->areasIn('manual'));

        $change = $this->personsAndItems();
        $this->assertTrue($change->applied);
        $this->assertSame($planned->toArray()['areas'], $change->toArray()['areas']);
        // Bez Dokladů se první rok nevolí; používané období má vlastní začátek.
        $this->assertSame([[self::P, self::I], null, null, '2023-01-01'], $this->stored());

        $this->assertSame([
            'parameters' => 'manual',
            'ownPerson' => 'manual',
            'fiscalYears' => 'skip',
            // Parametry osnovy potřebují Účty; návrhy dává zdroj.
            'chartParameters' => 'source',
            'accounts' => 'standard',
            'balances' => 'skip',
            'bankAccounts' => 'skip',
            'cashDesks' => 'skip',
            'costCenters' => 'skip',
            'persons' => 'source',
            // Jednotky a daňové skupiny zdroj neplní — výchozí data Shipardu.
            'units' => 'standard',
            'itemKinds' => 'standard',
            'vatGroups' => 'standard',
            'items' => 'source',
            'placeKinds' => 'skip',
            'places' => 'skip',
            'docKinds' => 'skip',
            'numberSeries' => 'skip',
            'vatRegistrations' => 'skip',
            'documents' => 'skip',
        ], $this->modes());

        // U každé oblasti je vidět, proč v rozsahu je.
        $told = array_column($change->toArray()['areas'], null, 'area');
        $this->assertSame([true, true, [self::P]], [$told[self::P]['inScope'], $told[self::P]['chosen'], $told[self::P]['reasons']]);
        $this->assertSame([true, false], [$told[self::ACC]['inScope'], $told[self::ACC]['chosen']]);
        $this->assertContains(self::I, $told[self::ACC]['reasons']);
        $this->assertSame([false, []], [$told[self::D]['inScope'], $told[self::D]['reasons']]);
        $this->assertTrue($told['parameters']['always']);
        $this->assertSame(['source', 'undecided'], [$told[self::P]['mode'], $told[self::P]['was']]);

        // Mapy jsou obnovené za používané období a potřeba položek přepočítaná:
        // účet položky smí bez Dokladů zůstat prázdný.
        $this->assertNotNull($change->refresh);
        $this->assertSame('2023-01-01', substr((string) $this->map(self::P)['period_from'], 0, 10));
        $needs = array_map(static fn (array $entry): int => (int) $entry['need'], $this->entries(self::ACC));
        $this->assertSame(['501' => 1, '518' => 1], array_intersect_key($needs, ['501' => 1, '518' => 1]));

        // Osoby na rozvrh nečekají — jdou rozhodnout a převést hned po Úvodním nastavení.
        $steps = $this->stepStates();
        $this->assertSame(['done', 'toDecide'], [$steps['setup'], $steps['persons']]);
        $this->decide(self::P);
        $result = $this->converter()->convert($this->source(), self::P);
        $this->assertSame([true, true], [$result->written, $result->isClean()]);

        // Druhé nastavení téhož nic nemění.
        $again = $this->scopeSetup()->plan($this->source(), $input);
        $this->assertSame([[], [], [], []], [$again->changed, $again->added, $again->removed, $again->unlocked]);
    }

    // ── Změna rozsahu ──────────────────────────────────────────────────────

    public function testDocumentsAreAddedToAConvertedScope(): void
    {
        $this->fresh();
        $this->personsAndItems();
        $areas = new AreaStore($this->db);
        $this->decide(self::P);
        $this->assertTrue($this->converter()->convert($this->source(), self::P)->written);
        $areas->setLocked(self::P, true, self::USER);

        // Doklady chtějí první převáděný rok.
        try {
            $this->scopeSetup()->plan($this->source(), new ScopeInput([self::P, self::I, self::D]));
            $this->fail('Doklady bez prvního roku');
        } catch (ScopeRefused $e) {
            $this->assertSame(ScopeRefused::DOCUMENTS_YEAR_MISSING, $e->reason);
        }
        try {
            $this->scopeSetup()->plan($this->source(), new ScopeInput([self::P, self::I, self::D], documentsYear: '1999'));
            $this->fail('Rok, který zdroj nemá');
        } catch (ScopeRefused $e) {
            $this->assertSame(ScopeRefused::YEAR_UNKNOWN, $e->reason);
        }
        // Osoba z převáděného dokladu musí být používaná: používané nezačínají po dokladech.
        try {
            $this->scopeSetup()->plan($this->source(), new ScopeInput([self::P, self::I, self::D], documentsYear: '2023', usageYear: '2024'));
            $this->fail('Používané po dokladech');
        } catch (ScopeRefused $e) {
            $this->assertSame(ScopeRefused::USAGE_TOO_LATE, $e->reason);
        }
        $this->assertSame([[self::P, self::I], null, null, '2023-01-01'], $this->stored());
        // První výběr nic „nepřidal“ (#225 D14).
        $added = fn (): array => SourceScope::ofSource($this->source())->added;
        $this->assertNull($this->source()['scope_added']);

        $change = $this->scopeSetup()->apply($this->source(), new ScopeInput([self::P, self::I, self::D], documentsYear: '2023', usageYear: '2022'), self::USER);
        $this->assertSame([[self::P, self::I, self::D], '2023', '2023-01-01', '2022-01-01'], $this->stored());
        $this->assertSame([], $change->removed);
        foreach ([self::D, self::FY, 'balances', self::BA, 'numberSeries', 'vatRegistrations'] as $area) {
            $this->assertContains($area, $change->added, $area);
        }
        $modes = $this->modes();
        $this->assertSame(
            ['fiscalYears' => 'source', 'balances' => 'standard', 'bankAccounts' => 'source', 'numberSeries' => 'source', 'vatRegistrations' => 'source', 'documents' => 'source'],
            array_intersect_key($modes, ['fiscalYears' => 1, 'balances' => 1, 'bankAccounts' => 1, 'numberSeries' => 1, 'vatRegistrations' => 1, 'documents' => 1]),
        );
        // Doplňky Dokladů nikdo nevybral; co bylo rozhodnuté, zůstává — i Hotovo.
        $this->assertSame(
            ['accounts' => 'standard', 'cashDesks' => 'skip', 'costCenters' => 'skip', 'persons' => 'source', 'docKinds' => 'skip'],
            array_intersect_key($modes, ['cashDesks' => 1, 'costCenters' => 1, 'docKinds' => 1, 'accounts' => 1, 'persons' => 1]),
        );
        $this->assertSame([], $change->unlocked);
        $this->assertTrue($this->locked(self::P));
        // Co změna výběru přidala, si zdroj pamatuje — stránka podle toho říká pravý důvod.
        $this->assertSame($change->added, $added());
        $this->assertNotContains(self::P, $added());
        // S Doklady je účet položky povinný jako dřív.
        $needs = array_map(static fn (array $entry): int => (int) $entry['need'], $this->entries(self::ACC));
        $this->assertSame(['501' => 2, '518' => 2], array_intersect_key($needs, ['501' => 1, '518' => 1]));

        // Doplněk Dokladů jde vybrat jen s nimi.
        $withExtra = $this->scopeSetup()->apply($this->source(), new ScopeInput([self::P, self::I, self::D, self::CC]), self::USER);
        $this->assertSame([self::CC], $withExtra->added);
        $this->assertSame('source', $this->modes()[self::CC]);
        // Další změna dřívější přibylé nezahodí; hotová oblast ze seznamu vypadne.
        $this->assertSame([...$change->added, self::CC], $added());
        $this->registry->dropScopeAdded(self::FY);
        $this->assertSame(array_values(array_diff([...$change->added, self::CC], [self::FY])), $added());
        try {
            $this->scopeSetup()->plan($this->source(), new ScopeInput([self::P, self::CC]));
            $this->fail('Doplněk bez volby');
        } catch (ScopeRefused $e) {
            $this->assertSame(ScopeRefused::INVALID_CHOICES, $e->reason);
        }

        // Bez Dokladů první rok zase mizí a jejich podklady se nepřevádějí.
        $back = $this->scopeSetup()->apply($this->source(), new ScopeInput([self::P, self::I]), self::USER);
        $this->assertSame([[self::P, self::I], null, null, '2022-01-01'], $this->stored());
        foreach ([self::D, self::FY, self::CC, self::BA] as $area) {
            $this->assertContains($area, $back->removed, $area);
        }
        $this->assertSame([], $back->mismatched);
        // Co z rozsahu zase vypadlo, přibylé není.
        $this->assertSame([], array_intersect($added(), $back->removed));
        $this->assertSame([], $added());
        $this->assertNull($this->source()['scope_added']);
    }

    public function testRemovedAreaWithConvertedDataWaitsForTheRebuild(): void
    {
        $this->fresh();
        $this->personsAndItems();
        $this->decide(self::P);
        $converted = $this->converter()->convert($this->source(), self::P);
        $this->assertTrue($converted->written);
        (new AreaStore($this->db))->setLocked(self::P, true, self::USER);
        $before = $this->stored();

        // V ostrém provozu přestavět nejde — odebrání oblasti s daty služba odmítne.
        try {
            $this->scopeSetup(conversion: false)->apply($this->source(), new ScopeInput([self::I]), self::USER);
            $this->fail('Odebrání oblasti s daty v ostrém provozu');
        } catch (ScopeRefused $e) {
            $this->assertSame(ScopeRefused::KEEPS_CONVERTED_DATA, $e->reason);
            $this->assertSame(['areas' => 'Osoby'], $e->params);
        }
        $this->assertSame($before, $this->stored());
        $this->assertSame(['source', true], [$this->modes()[self::P], $this->locked(self::P)]);
        // Přidat jde i tam.
        $added = $this->scopeSetup(conversion: false)->apply($this->source(), new ScopeInput([self::P, self::I, 'places']), self::USER);
        $this->assertContains('places', $added->added);
        $this->assertSame('source', $this->modes()['places']);

        // V režimu převodu: oblast se nepřevádí, Hotovo se sundá a data čekají na přestavbu.
        $change = $this->scopeSetup()->apply($this->source(), new ScopeInput([self::I]), self::USER);
        $this->assertContains(self::P, $change->removed);
        $this->assertSame([self::P], $change->unlocked);
        $this->assertSame([self::P], array_keys($change->mismatched));
        $this->assertGreaterThan(0, $change->mismatched[self::P]);
        $this->assertSame(['skip', false], [$this->modes()[self::P], $this->locked(self::P)]);
        $this->assertSame('mismatch', $this->converter()->status($this->source())->area(self::P)?->state->value);
        $this->assertSame([[self::I], null, null, '2023-01-01'], $this->stored());

        // Oblast, která je v rozsahu vždy, vynechat nejde — ani přes odpověď na podklad mimo rozsah.
        $onlyPersons = $this->scopeSetup()->plan($this->source(), new ScopeInput([self::P], [self::ACC => AreaMode::Standard]));
        $this->assertSame([self::ACC], $onlyPersons->ignored);
        $this->assertSame(AreaMode::Skip, $onlyPersons->modes[self::ACC]);
        $this->assertSame(AreaMode::Manual, $onlyPersons->modes['ownPerson']);
    }

    public function testAnotherAnswerResetsTheUnderlay(): void
    {
        $this->fresh();
        $this->scopeSetup()->apply($this->source(), new ScopeInput([self::I], [self::ACC => AreaMode::Source], usageYear: '2023'), self::USER);
        $this->assertSame(['accounts' => 'source', 'itemKinds' => 'source'], array_intersect_key($this->modes(), ['accounts' => 1, 'itemKinds' => 1]));
        $areas = new AreaStore($this->db);
        // Hotové Účty i navazující krok Položky.
        foreach ([self::ACC, 'itemKinds', self::I] as $area) {
            $areas->setLocked($area, true, self::USER);
        }

        // Bez odpovědi zůstává dosavadní způsob i Hotovo.
        $same = $this->scopeSetup()->plan($this->source(), new ScopeInput([self::I]));
        $this->assertSame([[], []], [$same->changed, $same->unlocked]);

        // Jiná odpověď: Reset oblasti — Hotovo Účtů a navazujících kroků pryč, způsob nový.
        $change = $this->scopeSetup()->apply($this->source(), new ScopeInput([self::I], [self::ACC => AreaMode::Standard]), self::USER);
        $this->assertSame([self::ACC => [AreaMode::Source, AreaMode::Standard]], $change->changed);
        $unlocked = $change->unlocked;
        sort($unlocked);
        $this->assertSame([self::ACC, 'itemKinds', self::I], $unlocked);
        $this->assertSame(['accounts' => 'standard', 'itemKinds' => 'source', 'items' => 'source'], array_intersect_key($this->modes(), ['accounts' => 1, 'itemKinds' => 1, 'items' => 1]));
        $this->assertSame([false, false, false], [$this->locked(self::ACC), $this->locked('itemKinds'), $this->locked(self::I)]);
        $this->assertSame([], $change->added);
    }

    public function testFirstYearOfALockedFiscalYearsAreaCannotChange(): void
    {
        $this->fresh();
        $this->scopeSetup()->apply($this->source(), new ScopeInput([self::P, self::D], documentsYear: '2023'), self::USER);
        // První výběr s Doklady: používané začínají prvním rokem.
        $this->assertSame([[self::P, self::D], '2023', '2023-01-01', '2023-01-01'], $this->stored());
        (new AreaStore($this->db))->setLocked(self::FY, true, self::USER);

        try {
            $this->scopeSetup()->apply($this->source(), new ScopeInput([self::P, self::D], documentsYear: '2024'), self::USER);
            $this->fail('Jiný rok při zamčené oblasti roků');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::FIRST_YEAR_LOCKED, $e->rule);
        }
        $this->assertSame('2023', $this->stored()[1]);

        // Dřívější rok po odemčení: používané se posunou s ním, pozdější je nechá.
        (new AreaStore($this->db))->setLocked(self::FY, false, self::USER);
        $this->scopeSetup()->apply($this->source(), new ScopeInput([self::P, self::D], documentsYear: '2022'), self::USER);
        $this->assertSame([[self::P, self::D], '2022', '2022-01-01', '2022-01-01'], $this->stored());
        $this->scopeSetup()->apply($this->source(), new ScopeInput([self::P, self::D], documentsYear: '2024'), self::USER);
        $this->assertSame([[self::P, self::D], '2024', '2024-01-01', '2022-01-01'], $this->stored());
        // Celá historie.
        $this->scopeSetup()->apply($this->source(), new ScopeInput([self::P, self::D], wholeHistory: true), self::USER);
        $this->assertSame([[self::P, self::D], '2024', '2024-01-01', null], $this->stored());
    }

    // ── Příkaz ─────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $options
     * @param list<string>|null $answers odpovědi na dotaz; `null` = bez terminálu
     * @return array{0: int, 1: string}
     */
    private function runScope(array $options = [], ?array $answers = null): array
    {
        $command = new class ($this->dsConfig, $this->db, $this->admin) extends ImportScopeCommand {
            public ?ScopeSetup $setup = null;
            public ?ConfigRuntime $config = null;

            protected function createSetup(DataSourceConfig $config, DataSourceConnection $db): ScopeSetup
            {
                return $this->setup ?? throw new \LogicException('setup');
            }

            protected function configureLogging(DataSourceConfig $config, string $context): void
            {
            }

            protected function runtime(DataSourceConfig $config): ConfigRuntime
            {
                return $this->config ?? throw new \LogicException('config');
            }
        };
        $command->setup = $this->scopeSetup();
        $command->config = $this->config;
        $command->setHelperSet(new HelperSet([new QuestionHelper()]));
        $tester = new CommandTester($command);
        if ($answers !== null) {
            $tester->setInputs($answers);
        }
        $exit = $tester->execute(['code' => $this->code->code()] + $options, ['interactive' => $answers !== null]);
        return [$exit, $tester->getDisplay()];
    }

    public function testImportScopeCommand(): void
    {
        $this->fresh();

        // Bez voleb: výpis. Zdroj, kterému rozsah nikdo nevybral, převádí celý plán.
        [$exit, $display] = $this->runScope();
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Scope: not chosen yet', $display);
        [$exit, $display] = $this->runScope(['--usage-from' => '2023']);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('name the chosen areas with --choices', $display);

        $options = ['--choices' => 'persons, items', '--accounts' => 'standard', '--item-kinds' => 'standard', '--usage-from' => '2023'];

        // Nanečisto: řekne, co by se změnilo, a nezapíše nic.
        [$exit, $display] = $this->runScope($options + ['--dry-run' => true]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Scope: persons, items', $display);
        $this->assertStringContainsString('Documents from: – (documents are not converted)', $display);
        $this->assertStringContainsString('Persons and items used from: 2023-01-01', $display);
        $this->assertMatchesRegularExpression('/accounts\s+undecided → standard\s+needed by /', $display);
        $this->assertMatchesRegularExpression('/persons\s+undecided → source\s+chosen/', $display);
        $this->assertMatchesRegularExpression('/documents\s+undecided → skip\s+out of the scope/', $display);
        $this->assertStringContainsString('Dry run — nothing was written.', $display);
        $this->assertSame([null, null, null, null], $this->stored());
        $this->assertSame(['parameters', 'ownPerson'], $this->areasIn('manual'));

        [$exit, $display] = $this->runScope($options + ['--dry-run' => true, '--json' => true]);
        $this->assertSame(0, $exit, $display);
        $json = json_decode($display, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([$this->code->code(), true, false, ['persons', 'items'], '2023-01-01'], [$json['source'], $json['dryRun'], $json['applied'], $json['choices'], $json['usageFrom']]);
        $this->assertSame('standard', array_column($json['areas'], 'mode', 'area')['accounts']);
        $this->assertSame([null, null, null, null], $this->stored());

        // V terminálu se ptá; „ne“ nezapíše nic.
        [$exit, $display] = $this->runScope($options, ['n']);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Set the conversion scope and refresh the maps? [y/N]', $display);
        $this->assertStringContainsString('Aborted.', $display);
        $this->assertSame([null, null, null, null], $this->stored());

        // Bez terminálu zapíše bez dotazu a vypíše změnu.
        [$exit, $display] = $this->runScope($options);
        $this->assertSame(0, $exit, $display);
        $this->assertStringNotContainsString('[y/N]', $display);
        $this->assertMatchesRegularExpression('/persons\s+undecided → source\s+chosen/', $display);
        $this->assertStringContainsString('The conversion scope is set.', $display);
        $this->assertSame([['persons', 'items'], null, null, '2023-01-01'], $this->stored());
        $this->assertSame(['accounts' => 'standard', 'persons' => 'source', 'documents' => 'skip'], array_intersect_key($this->modes(), ['accounts' => 1, 'persons' => 1, 'documents' => 1]));

        // Výpis rozsahu s důvody a způsoby.
        [$exit, $display] = $this->runScope();
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Scope: persons, items', $display);
        $this->assertMatchesRegularExpression('/accounts\s+standard\s+needed by /', $display);
        $this->assertMatchesRegularExpression('/parameters\s+manual\s+always/', $display);
        $this->assertMatchesRegularExpression('/documents\s+skip\s+out of the scope/', $display);
        [$exit, $display] = $this->runScope(['--json' => true]);
        $shown = json_decode($display, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([true, ['persons', 'items'], null, '2023-01-01'], [$shown['chosen'], $shown['choices'], $shown['convertFrom'], $shown['usageFrom']]);

        // Změna jedné věci nese dosavadní rozsah; chyby říká příkaz větou.
        [$exit, $display] = $this->runScope(['--usage-from' => 'all']);
        $this->assertSame(0, $exit, $display);
        $this->assertSame([['persons', 'items'], null, null, null], $this->stored());
        [$exit, $display] = $this->runScope(['--accounts' => 'manual']);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("--accounts is 'source' or 'standard'.", $display);
        [$exit, $display] = $this->runScope(['--choices' => 'persons,accounts']);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("Area 'accounts' is not a choice of the conversion scope.", $display);
        [$exit, $display] = $this->runScope(['--choices' => 'persons,documents']);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('needs the first converted year', $display);
    }
}
