<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Actions\TakeSetupFromSourceAction;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\SetupFromSource;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Akce **Převzít úvodní nastavení ze zdroje** (#185 D73, D81):
 * nerozhodnuté oblasti kroku Úvodní nastavení, které zdroj umí dodat,
 * dostanou způsob „ze zdroje“, návrhy jejich map se schválí a krok se
 * převede jedním voláním.
 */
class TakeSetupFromSourceTest extends ImportMapsTestCase
{
    private const USER = 7;
    private const FY = 'fiscalYears';
    /** Vlastní firma je z přípravy testu ručně a zamčená. */
    private const REST = [self::AREA_OWN_PERSON => 'manual/done'];
    private const OPTIONS = '{"firstFiscalYearMonth": 1, "currency": "czk", "vatPayer": true}';

    private ConfigRuntime $config;
    private DocumentRegistry $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
    }

    /** Snímek s konfigurací zdroje, první rok 2023 a obnovené mapy; `$year = null` rok nezvolí. */
    private function prepare(?string $year = '2023', array $replace = []): void
    {
        $this->loadSnapshot(replace: $replace, configFiles: [TestSystemConnector::OPTIONS_FILE => self::OPTIONS]);
        if ($year !== null) {
            $this->db->updateWhere(
                RawRegistry::SOURCES,
                ['first_fiscal_year' => $year, 'convert_from' => $year . '-01-01'],
                '[id] = %i',
                (int) $this->sourceRow($this->code)['id'],
            );
            $this->refresher()->refresh($this->code);
        }
        (new AreaStore($this->db))->ensure(ConversionPlan::fromConfig($this->config));
    }

    private function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig($this->config);
    }

    private function converter(): AreaConverter
    {
        return new AreaConverter($this->db, $this->documents, $this->config, $this->dsConfig, $this->tables, $this->plan(), $this->connectors());
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    /** Stav plánu si akce pamatuje po dobu jednoho vykreslení — každý krok testu má novou. */
    private function action(?ImportConnectors $connectors = null): TakeSetupFromSourceAction
    {
        return new class ($connectors ?? $this->connectors(), $this->plan()) extends TakeSetupFromSourceAction {
            public function __construct(private readonly ImportConnectors $registry, private readonly ConversionPlan $thePlan)
            {
            }

            protected function connectors(RecordActionContext $context): ImportConnectors
            {
                return $this->registry;
            }

            protected function plan(RecordActionContext $context): ConversionPlan
            {
                return $this->thePlan;
            }
        };
    }

    private function context(bool $execute = false): RecordActionContext
    {
        return new RecordActionContext(
            RawRegistry::SOURCES,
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

    /** @return array<string, string> oblast kroku Úvodní nastavení → `způsob/stav` */
    private function setupAreas(): array
    {
        $areas = [];
        foreach ($this->converter()->status($this->source())->steps[0]->areas as $area) {
            $areas[$area->area->id] = $area->mode->value . '/' . $area->state->value;
        }
        return $areas;
    }

    /** Způsob oblasti Registrace DPH — je v kroku Příprava dokladů (D112). */
    private function vatMode(): ?string
    {
        return $this->converter()->status($this->source())->area(self::AREA_VAT_REGISTRATIONS)?->mode->value;
    }

    /** @return list<string> názvy fiskálních roků tohoto testu v cíli */
    private function years(): array
    {
        return array_column(
            $this->db->fetchAll('SELECT [name] FROM [' . self::FISCAL_YEARS . '] WHERE [name] LIKE %s ORDER BY [name]', 'R__' . $this->prefix),
            'name',
        );
    }

    public function testStepIsTakenFromTheSourceInOneCall(): void
    {
        $this->prepare();
        $this->openParameters();
        $this->assertSame([self::AREA_PARAMETERS => 'undecided/undecided', self::FY => 'undecided/undecided'] + self::REST, $this->setupAreas());

        $this->assertTrue($this->action()->available(RawRegistry::SOURCES, $this->source(), $this->context()));
        $descriptor = $this->action()->describe(RawRegistry::SOURCES, $this->source(), $this->context());
        $this->assertSame(['Převzít úvodní nastavení ze zdroje', RecordActionDescriptor::PRIMARY], [$descriptor->label, $descriptor->variant]);
        $this->assertSame(
            'Oblasti kroku Úvodní nastavení, o kterých zatím nikdo nerozhodl, se budou plnit ze zdroje a převedou se:'
            . ' Parametry zdroje dat, Fiskální roky. Pokračovat?',
            $descriptor->toArray()['confirm'],
        );

        $result = $this->action()->execute(RawRegistry::SOURCES, $this->source(), new RecordActionInput([]), $this->context(true));
        $this->assertSame(RecordActionResult::SUCCESS, $result->level, $result->message);
        $this->assertStringStartsWith(
            'Ze zdroje se plní: Parametry zdroje dat, Fiskální roky. Parametry zdroje dat: nastaveno 3, beze změny 0. Fiskální roky: založeno 2,',
            $result->message,
        );

        // Parametry jsou rozhodnuté, roky od prvního převáděného založené — krok čeká jen na Hotovo.
        $this->assertSame(['economy.fiscalYearStartMonth' => 1, 'economy.homeCurrency' => 'czk', 'economy.vatAgenda' => true], $this->parameters());
        $this->assertSame([$this->yearName('2023'), $this->yearName('2024')], $this->years());
        $this->assertSame([self::AREA_PARAMETERS => 'source/ready', self::FY => 'source/ready'] + self::REST, $this->setupAreas());
        $this->assertSame([self::USER, self::USER], [(int) $this->area(self::AREA_PARAMETERS)['mode_by'], (int) $this->area(self::FY)['mode_by']]);

        // Není co převzít — akce se nenabízí.
        $this->assertFalse($this->action()->available(RawRegistry::SOURCES, $this->source(), $this->context()));
    }

    /**
     * Celý krok jedním voláním (D81): způsob, schválení návrhů mapy vlastní
     * firmy a převod — krok pak čeká jen na Hotovo. Registrace DPH jsou
     * v Přípravě dokladů (D112): akce je nepřebírá a jejich návrhy
     * neschvaluje, ani když o nich nikdo nerozhodl.
     */
    public function testWholeStepIsTakenWithTheProposalsOfItsMaps(): void
    {
        $this->prepare();
        $this->releaseOwnPerson();
        $this->openParameters();
        $this->openAreas(self::AREA_OWN_PERSON, self::AREA_VAT_REGISTRATIONS);
        // Oblasti byly z přípravy testu „ručně“ — návrhy „založit“ dá až obnova map (D86).
        $this->refresher()->refresh($this->code);
        $undecided = 'undecided/undecided';
        $this->assertSame(
            [self::AREA_PARAMETERS => $undecided, self::FY => $undecided, self::AREA_OWN_PERSON => $undecided],
            $this->setupAreas(),
        );
        $this->assertSame('undecided', $this->vatMode());
        $this->assertSame(['O' => 'proposed/create/-/create'], $this->decisions(self::AREA_OWN_PERSON));
        $this->assertSame(
            ['-cz' => 'proposed/create/-/create', '-cz-old' => 'proposed/skip/-/unused'],
            $this->decisions(self::AREA_VAT_REGISTRATIONS),
        );

        // Potvrzení říká, které oblasti akce převezme a kolik návrhů schválí
        // (roky se neschvalují — rozhoduje o nich první převáděný rok).
        $descriptor = $this->action()->describe(RawRegistry::SOURCES, $this->source(), $this->context());
        $this->assertSame(
            'Oblasti kroku Úvodní nastavení, o kterých zatím nikdo nerozhodl, se budou plnit ze zdroje a převedou se:'
            . ' Parametry zdroje dat, Fiskální roky, Vlastní firma. Schválí se návrhy jejich map: 1. Pokračovat?',
            $descriptor->toArray()['confirm'],
        );

        $result = $this->action()->execute(RawRegistry::SOURCES, $this->source(), new RecordActionInput([]), $this->context(true));
        $this->assertSame(RecordActionResult::SUCCESS, $result->level, $result->message);
        $this->assertStringStartsWith(
            'Ze zdroje se plní: Parametry zdroje dat, Fiskální roky, Vlastní firma. Schválených návrhů: 1.'
            . ' Parametry zdroje dat: nastaveno 3, beze změny 0. Fiskální roky: založeno 2,',
            $result->message,
        );
        $this->assertStringContainsString('Vlastní firma: založeno 1,', $result->message);
        $this->assertStringNotContainsString('Registrace DPH', $result->message);

        // Návrhy schválil ten, kdo akci spustil.
        $this->assertSame(['O' => 'approved/create/-/create'], $this->decisions(self::AREA_OWN_PERSON));
        $this->assertSame(self::USER, (int) $this->entries(self::AREA_OWN_PERSON)['O']['approved_by']);

        // Krok je převedený: vlastní firma s adresami, roky a parametry.
        $ready = 'source/ready';
        $this->assertSame(
            [self::AREA_PARAMETERS => $ready, self::FY => $ready, self::AREA_OWN_PERSON => $ready],
            $this->setupAreas(),
        );
        // Registrace DPH zůstaly, jak byly: bez způsobu, návrhy neschválené, nic založeného.
        $this->assertSame('undecided', $this->vatMode());
        $this->assertSame(
            ['-cz' => 'proposed/create/-/create', '-cz-old' => 'proposed/skip/-/unused'],
            $this->decisions(self::AREA_VAT_REGISTRATIONS),
        );
        $person = $this->db->fetchRow('SELECT [id], [is_own], [docState] FROM %n WHERE [person_id] = %s', self::PERSONS, $this->prefix . 'O');
        $this->assertSame([1, 40], [(int) $person['is_own'], (int) $person['docState']]);
        $this->assertSame(2, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [person] = %i', self::ADDRESSES, (int) $person['id']));
        $this->assertSame([], $this->db->fetchAll('SELECT [code] FROM %n WHERE [code] LIKE %s', self::VAT_REGISTRATIONS, $this->prefix . '%'));
        $this->assertFalse($this->action()->available(RawRegistry::SOURCES, $this->source(), $this->context()));
    }

    /** Položka bez návrhu zůstává na člověku — oblast po akci čeká na rozhodnutí. */
    public function testEntryWithoutAProposalStaysToDecide(): void
    {
        // Vlastní firmu s kódem delším než 10 znaků konektor založit neumí.
        $long = $this->prefix . 'OWNERCODE';
        $this->prepare(replace: ["(1,'{p}O'," => "(1,'" . $long . "',"]);
        $this->openAreas(self::AREA_OWN_PERSON);
        $this->assertSame(['OWNERCODE' => 'unmapped/-/-/-'], $this->decisions(self::AREA_OWN_PERSON));

        $result = $this->action()->execute(RawRegistry::SOURCES, $this->source(), new RecordActionInput([]), $this->context(true));

        $this->assertStringStartsWith('Ze zdroje se plní: Fiskální roky, Vlastní firma.', $result->message);
        $this->assertStringNotContainsString('Schválených návrhů', $result->message);
        $this->assertSame(['OWNERCODE' => 'unmapped/-/-/-'], $this->decisions(self::AREA_OWN_PERSON));
        $this->assertSame('source/toDecide', $this->setupAreas()[self::AREA_OWN_PERSON]);
        $this->assertSame([], $this->db->fetchAll('SELECT [id] FROM %n WHERE [person_id] = %s', self::PERSONS, $long));
    }

    public function testLockedAndDecidedAreasAreLeftAlone(): void
    {
        // Parametry jsou z přípravy testu ručně a zamčené; roky nikdo nerozhodl.
        $this->prepare();
        $parameters = $this->parameters();
        $candidates = SetupFromSource::candidates($this->converter()->status($this->source()));
        $this->assertSame([self::FY], array_map(static fn ($area): string => $area->area->id, $candidates));

        $result = $this->action()->execute(RawRegistry::SOURCES, $this->source(), new RecordActionInput([]), $this->context(true));
        $this->assertSame(RecordActionResult::SUCCESS, $result->level, $result->message);
        $this->assertStringStartsWith('Ze zdroje se plní: Fiskální roky. Fiskální roky: založeno 2,', $result->message);
        $this->assertStringNotContainsString('Parametry zdroje dat', $result->message);
        $this->assertSame([self::AREA_PARAMETERS => 'manual/done', self::FY => 'source/ready'] + self::REST, $this->setupAreas());
        $this->assertSame($parameters, $this->parameters());

        // Oblast, která způsob už má, akce nemění — ani neschvaluje návrhy její mapy.
        $this->openAreas(self::FY, self::AREA_OWN_PERSON);
        $this->areaModes()->change(self::AREA_OWN_PERSON, AreaMode::Source, self::USER);
        // Vlastní firma byla z přípravy testu „ručně“ — návrh „založit“ dá až obnova map (D86).
        $this->refresher()->refresh($this->code);
        $result = $this->action()->execute(RawRegistry::SOURCES, $this->source(), new RecordActionInput([]), $this->context(true));
        $this->assertStringStartsWith('Ze zdroje se plní: Fiskální roky. Fiskální roky:', $result->message);
        $this->assertSame(['O' => 'proposed/create/-/create'], $this->decisions(self::AREA_OWN_PERSON));

        // Oblast, kterou už někdo rozhodl jinak, akce nepřebírá.
        $this->openParameters();
        $this->areaModes()->change(self::AREA_PARAMETERS, AreaMode::Manual, self::USER);
        $this->assertFalse($this->action()->available(RawRegistry::SOURCES, $this->source(), $this->context()));
    }

    public function testAreaTheConnectorCannotFillIsNotTaken(): void
    {
        $this->prepare();
        $this->openParameters();

        // Konektor bez mapy fiskálních roků a bez návrhů parametrů nemá co dodat.
        $connectors = $this->connectorsWithoutYears();
        $this->assertFalse($this->action($connectors)->available(RawRegistry::SOURCES, $this->source(), $this->context()));
    }

    public function testWithoutTheFirstYearTheActionPointsToTheInitialSetup(): void
    {
        $this->prepare(year: null);
        $this->openParameters();

        // Parametry by zdroj dodal, akce se nabízí — ale hlavní je Úvodní nastavení.
        $this->assertTrue($this->action()->available(RawRegistry::SOURCES, $this->source(), $this->context()));
        $descriptor = $this->action()->describe(RawRegistry::SOURCES, $this->source(), $this->context());
        $this->assertSame(RecordActionDescriptor::SECONDARY, $descriptor->variant);

        try {
            $this->action()->execute(RawRegistry::SOURCES, $this->source(), new RecordActionInput([]), $this->context(true));
            $this->fail('bez prvního roku');
        } catch (RecordActionValidationException $e) {
            $this->assertSame(
                'Není zvolený první převáděný rok — nejdřív spusť akci Úvodní nastavení.',
                $e->fieldErrors()[RecordActionValidationException::FORM],
            );
        }
        $this->assertSame([self::AREA_PARAMETERS => 'undecided/undecided', self::FY => 'undecided/undecided'] + self::REST, $this->setupAreas());
        $this->assertSame([null, null, null], array_values($this->parameters()));
    }

    public function testFindingOfTheConversionIsAWarning(): void
    {
        $this->prepare();
        // Domácí měnu už někdo rozhodl jinak, než říká zdroj.
        $this->openParameters(['economy.homeCurrency' => 'eur']);

        $result = $this->action()->execute(RawRegistry::SOURCES, $this->source(), new RecordActionInput([]), $this->context(true));
        $this->assertSame(RecordActionResult::WARNING, $result->level);
        $this->assertStringContainsString('Parametry zdroje dat: nastaveno 2, beze změny 0. Problémů: 1.', $result->message);
        $this->assertSame('eur', $this->parameters()['economy.homeCurrency']);
        $this->assertSame([self::AREA_PARAMETERS => 'source/toConvert', self::FY => 'source/ready'] + self::REST, $this->setupAreas());
    }
}
