<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Auth\CurrentUser;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Actions\ApproveCreateAction;
use Shipard\Module\Imports\Core\Actions\ApproveEntryAction;
use Shipard\Module\Imports\Core\Actions\ResetEntryAction;
use Shipard\Module\Imports\Core\Actions\ScopeAction;
use Shipard\Module\Imports\Core\Actions\SkipEntryAction;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeWizard;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * **Rozhodnutí fiskálních roků z prvního převáděného roku** (#185 etapa 3b,
 * tasks/import-area-children.md U5): Úvodní nastavení rozhodne, které roky
 * se založí; položky mapy roků jdou jen číst; u zamčené oblasti se
 * rozhodnutí nemění a jiný rok zvolit nejde.
 */
class FirstYearDecisionsTest extends ImportMapsTestCase
{
    private const FY = 'fiscalYears';
    private const CC = 'costCenters';
    private const USER = 7;
    private const DERIVED = 'O převodu roků rozhoduje první převáděný rok (akce Změnit výběr).';
    private const YEAR_LOCKED = 'První převáděný rok nejde změnit, dokud je oblast Fiskální roky označená jako hotová — rok rozhoduje o jejích položkách. Nejdřív oblast odemkni.';

    private ConfigRuntime $config;
    private DocumentRegistry $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = $this->connectorConfig();
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
        CurrentUser::set(self::USER);
    }

    protected function onTearDown(): void
    {
        CurrentUser::reset();
        parent::onTearDown();
    }

    // ── Pomocníci ──────────────────────────────────────────────────────────

    private function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig($this->config);
    }

    /** @param class-string<RecordAction> $class */
    private function action(string $class): RecordAction
    {
        $args = [$this->connectors(), $this->plan()];
        return match ($class) {
            ScopeAction::class => new class (...$args) extends ScopeAction {
                use TestSystemActionWiring;
            },
            ApproveEntryAction::class => new class (...$args) extends ApproveEntryAction {
                use TestSystemActionWiring;
            },
            SkipEntryAction::class => new class (...$args) extends SkipEntryAction {
                use TestSystemActionWiring;
            },
            ResetEntryAction::class => new class (...$args) extends ResetEntryAction {
                use TestSystemActionWiring;
            },
            ApproveCreateAction::class => new class (...$args) extends ApproveCreateAction {
                use TestSystemActionWiring;
            },
        };
    }

    private function context(string $table, bool $execute = false): RecordActionContext
    {
        return new RecordActionContext(
            $table,
            $this->db,
            $this->config,
            $this->dsConfig,
            'cs',
            userId: self::USER,
            isAdmin: true,
            documents: $execute ? $this->documents : null,
            tables: $execute ? $this->tables : [],
        );
    }

    /** @return array<string, mixed> holý řádek tabulky, jak ho akce dostává */
    private function record(string $table, int $id): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', $table, $id);
        $this->assertNotNull($row, "{$table} {$id}");
        return $row;
    }

    /** @return array<string, mixed> */
    private function source(): array
    {
        return $this->record(RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
    }

    /**
     * První převáděný rok průvodcem „Co chci převést“: celý plán (všechny
     * volby a doplňky) s doklady od daného roku. Používané období test
     * nevyplňuje — průvodce nabídne uložené, a kdyby začínalo později než
     * doklady, rok dokladů.
     */
    private function chooseYear(string $year): RecordActionResult
    {
        $values = [ScopeWizard::DOCUMENTS_YEAR => $year];
        foreach ($this->plan()->areas() as $area) {
            if ($area->scope->isSelectable()) {
                $values[ScopeWizard::AREA . $area->id] = true;
            }
        }
        return $this->action(ScopeAction::class)->execute(
            RawRegistry::SOURCES,
            $this->source(),
            new RecordActionInput($values),
            $this->context(RawRegistry::SOURCES, true),
        );
    }

    /** @param class-string<RecordAction> $class */
    private function offered(string $class, string $table, int $id): bool
    {
        return $this->action($class)->available($table, $this->record($table, $id), $this->context($table));
    }

    private function converter(): AreaConverter
    {
        return new AreaConverter($this->db, $this->documents, $this->config, $this->dsConfig, $this->tables, $this->plan(), $this->connectors());
    }

    private function state(): string
    {
        return (string) $this->converter()->status($this->source())->area(self::FY)?->state->value;
    }

    private function sourceGateway(): TableGateway
    {
        return new TableGateway(
            RawRegistry::SOURCES,
            $this->db->getDibiConnection(),
            new DocumentRegistry([[
                'table' => RawRegistry::SOURCES,
                'class' => \Shipard\Module\Test\ImportConnector\TestSourceDocument::class,
            ]]),
            null,
            $this->config,
            $this->dsConfig,
            tableDef: $this->tables[RawRegistry::SOURCES],
        );
    }

    private function entryGateway(): TableGateway
    {
        return new TableGateway(
            MapStore::ENTRIES,
            $this->db->getDibiConnection(),
            $this->documents,
            null,
            $this->config,
            $this->dsConfig,
            tableDef: $this->tables[MapStore::ENTRIES],
        );
    }

    /** @return array{string, string} rok a začátek převáděného období zdroje */
    private function period(): array
    {
        $source = $this->source();
        $from = $source['convert_from'];
        return [
            (string) ($source['first_fiscal_year'] ?? ''),
            $from instanceof \DateTimeInterface ? $from->format('Y-m-d') : substr((string) $from, 0, 10),
        ];
    }

    // ── Testy ──────────────────────────────────────────────────────────────

    public function testSetupDecidesTheYearsAndConvertCreatesThemWithMonths(): void
    {
        $this->loadSnapshot();
        $this->areaModes()->change(self::FY, AreaMode::Source, self::USER);
        $this->refresher()->refresh($this->code);
        // Bez prvního roku položky rozhodnutí nemají a oblast čeká.
        $this->assertSame(
            ['2022' => 'unmapped/-/-/-', '2023' => 'unmapped/-/-/-', '2024' => 'unmapped/-/-/-'],
            $this->decisions(self::FY),
        );
        $this->assertSame('toDecide', $this->state());

        $this->assertSame(RecordActionResult::SUCCESS, $this->chooseYear('2023')->level);
        $this->assertSame(
            ['2022' => 'approved/skip/-/firstYear', '2023' => 'approved/create/-/firstYear', '2024' => 'approved/create/-/firstYear'],
            $this->decisions(self::FY),
        );
        $entries = $this->entries(self::FY);
        $this->assertSame([null, null], [$entries['2023']['approved_by'], $entries['2023']['approved_at']]);
        // Ostatní mapy dál dostávají návrhy heuristik.
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::CC)['C']);
        $this->assertSame('toConvert', $this->state());

        // Druhá obnova nad stejným snímkem nic nezapíše.
        $this->refresher()->refresh($this->code);
        $this->assertEquals($entries, $this->entries(self::FY));

        // Převést založí roky období i s měsíci a původem.
        $result = $this->converter()->convert($this->source(), self::FY);
        $this->assertSame([true, true], [$result->written, $result->isClean()]);
        $this->assertSame(['create' => 2, 'childCreate' => 34], array_filter($result->counts));
        $names = [];
        foreach ($this->db->fetchAll(
            'SELECT [source_ref], [name] FROM %n WHERE [source_kind] = %s AND [name] LIKE %s ORDER BY [source_ref]',
            self::FISCAL_YEARS,
            'import.testSystem',
            'R__' . $this->prefix,
        ) as $row) {
            $names[(string) $row['source_ref']] = (string) $row['name'];
        }
        $this->assertSame([2023 => $this->yearName('2023'), 2024 => $this->yearName('2024')], $names);
        $regular = (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM %n m JOIN %n y ON y.[id] = m.[fiscal_year] WHERE y.[name] = %s AND m.[period_type] = 1 AND m.[source_kind] = %s',
            self::FISCAL_MONTHS,
            self::FISCAL_YEARS,
            $this->yearName('2024'),
            'import.testSystem',
        );
        $this->assertSame(18, $regular);
        $this->assertSame('ready', $this->state());
    }

    public function testAnotherYearRecomputesTheDecisionsAndOverridesAHumanOne(): void
    {
        $this->loadSnapshot();
        $this->chooseYear('2023');
        $entries = $this->entries(self::FY);
        // Rozhodnutí z doby před etapou 3b: člověk rok 2022 schválil k založení;
        // další položka ve snímku už není.
        $this->store->updateEntry((int) $entries['2022']['id'], [
            'state' => 'approved', 'action' => 'create', 'proposed_by' => 'user', 'approved_by' => self::USER, 'approved_at' => new \DateTimeImmutable(),
        ]);
        $this->store->insertEntry((int) $this->map(self::FY)['id'], $this->prefix . '1999', [
            'source_label' => 'Zaniklý rok', 'present' => 0, 'state' => 'approved', 'action' => 'create', 'proposed_by' => 'user',
        ]);

        // Obnova map rozhodnutí člověka přepíše — i u položky mimo snímek.
        $this->refresher()->refresh($this->code);
        $this->assertSame(
            ['1999' => 'approved/skip/-/firstYear', '2022' => 'approved/skip/-/firstYear', '2023' => 'approved/create/-/firstYear', '2024' => 'approved/create/-/firstYear'],
            $this->decisions(self::FY),
        );
        $this->assertNull($this->entries(self::FY)['2022']['approved_by']);

        // Pozdější první rok: 2023 se už nepřevádí.
        $this->chooseYear('2024');
        $this->assertSame(['2024', '2024-01-01'], $this->period());
        $this->assertSame(
            ['1999' => 'approved/skip/-/firstYear', '2022' => 'approved/skip/-/firstYear', '2023' => 'approved/skip/-/firstYear', '2024' => 'approved/create/-/firstYear'],
            $this->decisions(self::FY),
        );

        // Formulář zdroje je druhá cesta k roku: dřívější rok vrací roky do převodu, zrušení roku rozhodnutí smaže.
        $sourceId = (int) $this->source()['id'];
        $this->assertTrue($this->sourceGateway()->saveDocument(['id' => $sourceId, 'first_fiscal_year' => '2022'])->isSuccess());
        $this->assertSame(
            ['1999' => 'skip', '2022' => 'create', '2023' => 'create', '2024' => 'create'],
            array_map(static fn (array $entry): string => (string) $entry['action'], $this->entries(self::FY)),
        );
        $this->assertTrue($this->sourceGateway()->saveDocument(['id' => $sourceId, 'first_fiscal_year' => ''])->isSuccess());
        $this->assertSame(
            ['unmapped/-/-/-'],
            array_values(array_unique($this->decisions(self::FY))),
        );
    }

    /**
     * „Používané od roku“ fiskální roky neřídí (#225 D6): o položkách roků
     * rozhoduje jen první převáděný rok; pozdější začátek používaného
     * období se s prvním rokem posouvá.
     */
    public function testUsagePeriodDoesNotDecideTheFiscalYears(): void
    {
        $this->loadSnapshot();
        $this->chooseYear('2024');
        $sourceId = (int) $this->source()['id'];
        $registry = new RawRegistry($this->db);
        $registry->setScope($sourceId, ['documents']);
        $registry->setUsageFrom($sourceId, '2022-01-01');
        $usage = fn (): ?string => SourceScope::ofSource($this->source())->usageFrom;
        $years = ['2022' => 'approved/skip/-/firstYear', '2023' => 'approved/skip/-/firstYear', '2024' => 'approved/create/-/firstYear'];

        // Používané od roku 2022, doklady od roku 2024: roky 2022 a 2023 se nepřevádějí.
        $result = $this->refresher()->refresh($this->code);
        $this->assertSame('2022-01-01', $result->periodFrom);
        $this->assertSame($years, $this->decisions(self::FY));
        // Statistika ostatních map běží od roku 2022 — středisko z roku 2022 je použité.
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['C']);
        // Mapy jsou aktuální proti používanému období, ne proti prvnímu roku.
        $status = fn (): ConversionStatus => ConversionStatus::load($this->db, $this->connectors(), $this->source(), $this->plan());
        $this->assertSame([true, true], [$status()->state->yearChosen, $status()->state->mapsCurrent]);
        $registry->setUsageFrom($sourceId, '2023-01-01');
        $this->assertFalse($status()->state->mapsCurrent);
        $this->refresher()->refresh($this->code);
        $this->assertTrue($status()->state->mapsCurrent);
        $this->assertSame($years, $this->decisions(self::FY));

        // Dřívější první rok: používané období začíná později — posune se s ním (akce i formulář).
        $registry->setUsageFrom($sourceId, '2024-01-01');
        $this->chooseYear('2023');
        $this->assertSame([['2023', '2023-01-01'], '2023-01-01'], [$this->period(), $usage()]);
        $this->assertTrue($this->sourceGateway()->saveDocument(['id' => $sourceId, 'first_fiscal_year' => '2022'])->isSuccess());
        $this->assertSame([['2022', '2022-01-01'], '2022-01-01'], [$this->period(), $usage()]);
        // Pozdější první rok dřívější začátek používaného období nemění.
        $this->chooseYear('2024');
        $this->assertSame([['2024', '2024-01-01'], '2022-01-01'], [$this->period(), $usage()]);
        $this->assertSame($years, $this->decisions(self::FY));
        // Celá historie se neposouvá nikdy.
        $registry->setUsageFrom($sourceId, null);
        $this->chooseYear('2023');
        $this->assertNull($usage());
    }

    /** Bez dokladů v rozsahu zdroj první rok nemá (#225 D6): formulář ho odmítne; průvodce rozsahem se nabízí dál. */
    public function testWithoutDocumentsInTheScopeThereIsNoFirstYear(): void
    {
        $this->loadSnapshot();
        $sourceId = (int) $this->source()['id'];
        $this->assertTrue($this->offered(ScopeAction::class, RawRegistry::SOURCES, $sourceId));
        $registry = new RawRegistry($this->db);
        $registry->setScope($sourceId, ['persons', 'items']);
        $registry->setUsageFrom($sourceId, '2023-01-01');

        $this->assertTrue($this->offered(ScopeAction::class, RawRegistry::SOURCES, $sourceId));
        $saved = $this->sourceGateway()->saveDocument(['id' => $sourceId, 'first_fiscal_year' => '2023']);
        $this->assertFalse($saved->isSuccess());
        $error = $saved->getValidation()?->getErrors()[0];
        $this->assertSame(['first_fiscal_year', 'scope_without_documents'], [$error?->column, $error?->code]);
        $this->assertSame(['', ''], $this->period());

        // Úvodní nastavení je hotové výběrem rozsahu — další krok jsou mapy, ne volba roku.
        $state = ConversionStatus::load($this->db, $this->connectors(), $this->source(), $this->plan())->state;
        $this->assertSame([true, false], [$state->yearChosen, $state->mapsCurrent]);
        // S doklady v rozsahu první rok chybí.
        $registry->setScope($sourceId, ['persons', 'documents']);
        $this->assertFalse(ConversionStatus::load($this->db, $this->connectors(), $this->source(), $this->plan())->state->yearChosen);
    }

    public function testLockedAreaKeepsItsDecisionsAndRefusesAnotherYear(): void
    {
        $this->loadSnapshot();
        $this->areaModes()->change(self::FY, AreaMode::Source, self::USER);
        $this->chooseYear('2023');
        $converter = $this->converter();
        $converter->convert($this->source(), self::FY);
        $locks = new AreaLocks($this->db, $this->plan());
        $locks->lock($converter->status($this->source()), self::FY, self::USER);
        $before = $this->decisions(self::FY);

        // Úvodní nastavení jiný rok odmítne a nic nezmění.
        try {
            $this->chooseYear('2024');
            $this->fail('Jiný první rok se u zamčené oblasti roků neměl uložit.');
        } catch (RecordActionValidationException $e) {
            $this->assertSame([ScopeWizard::DOCUMENTS_YEAR => self::YEAR_LOCKED], $e->fieldErrors());
        }
        $this->assertSame(['2023', '2023-01-01'], $this->period());

        // Formulář zdroje odmítne změnu i zrušení roku.
        $sourceId = (int) $this->source()['id'];
        foreach (['2024', ''] as $year) {
            $result = $this->sourceGateway()->saveDocument(['id' => $sourceId, 'first_fiscal_year' => $year]);
            $this->assertFalse($result->isSuccess(), "rok '{$year}'");
            $error = $result->getValidation()?->getErrors()[0];
            $this->assertSame(['first_fiscal_year', 'area_locked', self::YEAR_LOCKED], [$error?->column, $error?->code, $error?->message]);
        }
        $this->assertSame(['2023', '2023-01-01'], $this->period());

        // Stejný rok projde — jen obnoví mapy; rozhodnutí zamčené oblasti se nemění.
        $this->assertSame(RecordActionResult::SUCCESS, $this->chooseYear('2023')->level);
        $this->assertSame($before, $this->decisions(self::FY));

        // Ani kdyby se období změnilo jinudy: obnova zamčené oblasti rozhodnutí nechá
        // a nová položka zůstane bez rozhodnutí.
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2024', 'convert_from' => '2024-01-01'], '[id] = %i', $sourceId);
        $this->db->deleteWhere(MapStore::ENTRIES, '[id] = %i', (int) $this->entries(self::FY)['2024']['id']);
        $this->refresher()->refresh($this->code);
        $this->assertSame(
            ['2022' => 'approved/skip/-/firstYear', '2023' => 'approved/create/-/firstYear', '2024' => 'unmapped/-/-/-'],
            $this->decisions(self::FY),
        );
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', $sourceId);

        // Po odemčení rok změnit jde a rozhodnutí se přepočítají. Odemyká se
        // odzadu — hotové oblasti navazujícího kroku (základ testu) nejdřív.
        $this->openAreas(self::AREA_CHART_PARAMETERS, self::AREA_BALANCES, self::AREA_CASH_DESKS, self::AREA_PERSONS, self::AREA_UNITS, self::AREA_ITEM_KINDS, self::AREA_VAT_GROUPS, self::AREA_ITEMS, self::AREA_PLACE_KINDS, self::AREA_PLACES, self::AREA_DOC_KINDS, self::AREA_NUMBER_SERIES, self::AREA_VAT_REGISTRATIONS);
        $locks->unlock(self::FY, self::USER);
        $this->assertSame(RecordActionResult::SUCCESS, $this->chooseYear('2024')->level);
        $this->assertSame(
            ['2022' => 'approved/skip/-/firstYear', '2023' => 'approved/skip/-/firstYear', '2024' => 'approved/create/-/firstYear'],
            $this->decisions(self::FY),
        );
    }

    public function testEntriesOfTheYearsAreReadOnly(): void
    {
        $this->loadSnapshot();
        $this->chooseYear('2023');
        $entries = MapStore::ENTRIES;
        $mapId = (int) $this->map(self::FY)['id'];
        $entryId = (int) $this->entries(self::FY)['2023']['id'];
        $before = $this->decisions(self::FY);

        // Akce položky se nenabízejí — ani položce, která by návrh měla.
        foreach ([SkipEntryAction::class, ResetEntryAction::class] as $class) {
            $this->assertFalse($this->offered($class, $entries, $entryId), $class);
        }
        // Položka střediska akci dál nabízí.
        $this->assertTrue($this->offered(SkipEntryAction::class, $entries, (int) $this->entries(self::CC)['A']['id']));

        // Služba rozhodnutí odmítne i volání mimo nabídku.
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        $entry = $this->record($entries, $entryId);
        foreach ([
            'skip' => static fn () => $decisions->skip($entry, self::USER),
            'approve' => fn () => $decisions->approve($entry, $this->map(self::FY), self::USER),
            'reset' => fn () => $decisions->reset($entry, $this->map(self::FY), null),
        ] as $what => $call) {
            try {
                $call();
                $this->fail($what);
            } catch (DecisionRefused $e) {
                $this->assertSame(self::DERIVED, $e->getMessage(), $what);
            }
        }

        // Formulář položky přes gateway: zámek záznamu s důvodem.
        $result = $this->entryGateway()->saveDocument(['id' => $entryId, 'action' => 'skip', 'target_ref' => null]);
        $this->assertFalse($result->isSuccess());
        $error = $result->getValidation()?->getErrors()[0];
        $this->assertSame([ValidationError::FIELD_FORM, 'locked'], [$error?->column, $error?->code]);
        $this->assertStringContainsString(self::DERIVED, (string) $error?->message);
        $this->assertSame($before, $this->decisions(self::FY));

        // Hromadná schválení mapu roků vynechají, i kdyby v ní návrh zůstal z dřívějška.
        $this->db->updateWhere($entries, ['state' => 'proposed', 'proposed_by' => 'create'], '[id] = %i', $entryId);
        $this->assertFalse($this->offered(ApproveEntryAction::class, $entries, $entryId));
        $this->assertFalse($this->offered(ApproveCreateAction::class, MapStore::MAPS, $mapId));
        $sourceId = (int) $this->source()['id'];
        $confirm = (string) $this->action(ApproveCreateAction::class)
            ->describe(RawRegistry::SOURCES, $this->record(RawRegistry::SOURCES, $sourceId), $this->context(RawRegistry::SOURCES))
            ->toArray()['confirm'];
        $this->assertStringNotContainsString('fiscalYears', $confirm);
        $this->action(ApproveCreateAction::class)->execute(
            RawRegistry::SOURCES,
            $this->record(RawRegistry::SOURCES, $sourceId),
            new RecordActionInput([]),
            $this->context(RawRegistry::SOURCES, true),
        );
        $this->assertSame('proposed/create/-/create', $this->decisions(self::FY)['2023']);
        // Další obnova map návrh nahradí odvozeným rozhodnutím.
        $this->refresher()->refresh($this->code);
        $this->assertSame($before, $this->decisions(self::FY));
    }
}
