<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Economy\Vat\VatRegistrationSeedHandler;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Oblast **Registrace DPH** (#185 etapa 3c-2, tasks/import-own-person-vat.md
 * U7, D80): registrace vzniká převodem rovnou V pořádku cestou svého
 * dokumentu, s původem; Převést znovu nic nezapíše. Registrace ukončená
 * před převáděným obdobím dostane návrh „nepoužito“, registrace, kterou
 * konektor založit neumí, zůstane k rozhodnutí.
 *
 * Oblast je v kroku Příprava dokladů a **správce daně** bere odkazem na
 * položku mapy osob (D112, tasks/import-docs-prep.md U4): osobu, kterou
 * mapa osob zakládá nebo mapuje, registrace dostane; osoba bez rozhodnutí
 * nebo nepřeváděná je nález a řeší ho rozhodnutí v mapě osob.
 */
class VatRegistrationsAreaTest extends ImportMapsTestCase
{
    private const VAT = self::AREA_VAT_REGISTRATIONS;
    private const PERSONS_AREA = self::AREA_PERSONS;
    private const KIND = 'import.testSystem';
    private const USER = 7;
    /** Oblasti předchozích kroků, které základ testů nezamyká — krok Příprava dokladů na nich stojí. */
    private const EARLIER_AREAS = ['fiscalYears', 'accounts', 'bankAccounts', 'costCenters'];
    /** Náhrada ve fixtuře snímku: správcem daně registrace `-cz` je osoba A zdroje. */
    private const TAX_OFFICE = ["'CZ52654150',NULL,1," => "'CZ52654150',2,1,"];

    private ConfigRuntime $config;
    private DocumentRegistry $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = $this->connectorConfig();
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
    }

    /** Převodník jako v aplikaci — s handlery událostí dokumentu (seed instancí tvrzení). */
    private function converter(bool $withHandlers = false): AreaConverter
    {
        $dispatcher = $withHandlers ? new DocumentEventDispatcher(
            [['table' => self::VAT_REGISTRATIONS, 'class' => VatRegistrationSeedHandler::class, 'events' => ['afterSave']]],
            $this->db->getDibiConnection(),
            $this->config,
            $this->dsConfig,
        ) : null;
        return new AreaConverter(
            $this->db,
            $this->documents,
            $this->config,
            $this->dsConfig,
            $this->tables,
            ConversionPlan::fromConfig($this->config),
            $this->connectors(),
            $dispatcher,
        );
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    /**
     * Oblast ze zdroje nad prvním snímkem a obnovené mapy.
     *
     * Krok Příprava dokladů se otevře až s hotovými fiskálními roky, proto
     * je první převáděný rok vždy zvolený.
     *
     * @param string $firstYear první převáděný rok
     * @param array<string, string> $replace náhrady ve fixtuře snímku
     * @param string|null $convertFrom začátek převáděného období, když se nemá řídit prvním rokem
     */
    private function prepare(string $firstYear = '2023', array $replace = [], ?string $convertFrom = null): void
    {
        $this->loadSnapshot('converter.sql', $replace);
        $this->finishEarlierAreas();
        $this->openAreas(self::VAT);
        $this->areaModes()->change(self::VAT, AreaMode::Source, self::USER);
        $this->db->updateWhere(
            RawRegistry::SOURCES,
            ['first_fiscal_year' => $firstYear, 'convert_from' => $convertFrom ?? $firstYear . '-01-01'],
            '[id] = %i',
            (int) $this->sourceRow($this->code)['id'],
        );
        $this->refresher()->refresh($this->code);
    }

    /** Kroky před Přípravou dokladů hotové: jejich oblasti ručně a zamčené. */
    private function finishEarlierAreas(): void
    {
        $areas = new AreaStore($this->db);
        foreach (self::EARLIER_AREAS as $area) {
            $areas->setMode($area, AreaMode::Manual, self::USER);
            $areas->setLocked($area, true, self::USER);
        }
    }

    private function approveProposals(): void
    {
        foreach ($this->entries(self::VAT) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $this->store->updateEntry((int) $entry['id'], ['state' => 'approved']);
            }
        }
    }

    private function state(): string
    {
        return (string) $this->converter()->status($this->source())->area(self::VAT)?->state->value;
    }

    /**
     * Registrace tohoto testu v cíli: kód bez prefixu (`-cz`) → řádek.
     *
     * @return array<string, array<string, mixed>>
     */
    private function registrations(): array
    {
        $registrations = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [code] LIKE %s ORDER BY [code]', self::VAT_REGISTRATIONS, $this->prefix . '%') as $row) {
            $registrations[str_replace($this->prefix, '', (string) $row['code'])] = $row;
        }
        return $registrations;
    }

    private function reportPeriods(int $registrationId): int
    {
        return (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [vat_registration] = %i', self::VAT_REPORT_PERIODS, $registrationId);
    }

    private static function date(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }

    /** @return array<string, int> nenulové počty skupin plánu převodu */
    private static function counts(AreaConvertResult $result): array
    {
        return array_filter($result->counts);
    }

    public function testConvertCreatesTheRegistrations(): void
    {
        // Převáděné období od roku 2015 — použité jsou obě registrace.
        $this->prepare('2022', convertFrom: '2015-01-01');
        $this->assertSame(
            ['-cz' => 'proposed/create/-/create', '-cz-old' => 'proposed/create/-/create'],
            $this->decisions(self::VAT),
        );
        $this->approveProposals();
        $this->assertSame('toConvert', $this->state());
        $converter = $this->converter();

        $result = $converter->convert($this->source(), self::VAT);
        $this->assertSame([true, true], [$result->written, $result->isClean()], json_encode($result->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertSame(['create' => 2], self::counts($result));

        // Registrace rovnou V pořádku, s původem; správce daně ve zdroji nemá — bez nálezu (D112).
        $registrations = $this->registrations();
        $this->assertSame(['-cz', '-cz-old'], array_keys($registrations));
        $current = $registrations['-cz'];
        $this->assertSame(
            [self::KIND, $this->prefix . '-cz', 40, 'DPH CZ', 'eu', 'cz', 0, 'CZ52654150', 1, 1, 1, '2020-01-01', null, null],
            [
                $current['source_kind'], $current['source_ref'], (int) $current['docState'], $current['name'], $current['region'], $current['country'],
                (int) $current['taxpayer_kind'], $current['vat_id'], (int) $current['tax_period_kind'], (int) $current['cs_period_kind'],
                (int) $current['rs_period_kind'], self::date($current['valid_from']), self::date($current['valid_to']), $current['tax_office_person'],
            ],
        );
        $old = $registrations['-cz-old'];
        $this->assertSame([2, '2015-01-01', '2019-12-31'], [(int) $old['tax_period_kind'], self::date($old['valid_from']), self::date($old['valid_to'])]);

        // Oblast je převedená; druhý běh nic nezapíše.
        $this->assertSame('ready', $this->state());
        $again = $converter->convert($this->source(), self::VAT);
        $this->assertSame([true, true, 0], [$again->written, $again->isClean(), $again->operations()]);
        $this->assertSame(['unchanged' => 2], self::counts($again));
        $this->assertEquals($registrations, $this->registrations());
    }

    /** Registrace ukončená před převáděným obdobím se v něm nepoužila — návrh je nepřevádět. */
    public function testRegistrationEndedBeforeThePeriodIsProposedAsUnused(): void
    {
        $this->prepare('2023');
        $this->assertSame(
            ['-cz' => 'proposed/create/-/create', '-cz-old' => 'proposed/skip/-/unused'],
            $this->decisions(self::VAT),
        );
        $this->approveProposals();

        $result = $this->converter()->convert($this->source(), self::VAT);
        $this->assertSame([true, true], [$result->written, $result->isClean()]);
        $this->assertSame(['-cz'], array_keys($this->registrations()));
        $this->assertSame('ready', $this->state());
    }

    /** Registraci bez začátku platnosti konektor založit neumí — nemá návrh a čeká na člověka. */
    public function testRegistrationTheConnectorCannotCreateStaysToDecide(): void
    {
        $this->prepare('2023', ["1,'2020-01-01',NULL)" => '1,NULL,NULL)']);
        $this->assertSame(
            ['-cz' => 'unmapped/-/-/-', '-cz-old' => 'proposed/skip/-/unused'],
            $this->decisions(self::VAT),
        );
        $this->approveProposals();
        $this->assertSame('toDecide', $this->state());
        $this->assertSame([], $this->registrations());
    }

    /**
     * V aplikaci jde uložení registrace přes handlery událostí dokumentu —
     * `economy.vat` k ní hned založí instance tvrzení běžného období, stejně
     * jako po uložení formuláře. Převod to nemění.
     */
    public function testConvertedRegistrationGetsItsReportPeriodsLikeAFormSave(): void
    {
        if (!isset($this->tables[self::VAT_REPORT_PERIODS])) {
            $this->markTestSkipped('Zdroj dat nemá modul economy.vat.');
        }
        $this->prepare('2023');
        $this->approveProposals();

        $result = $this->converter(withHandlers: true)->convert($this->source(), self::VAT);
        $this->assertSame([true, true], [$result->written, $result->isClean()]);
        $registration = $this->registrations()['-cz'];
        $this->assertGreaterThan(0, $this->reportPeriods((int) $registration['id']));
        // Instance tvrzení oblast nesleduje — druhý běh je beze změny.
        $again = $this->converter(withHandlers: true)->convert($this->source(), self::VAT);
        $this->assertSame(0, $again->operations());
        $this->assertSame('ready', $this->state());
    }

    // ── Správce daně (D112) ────────────────────────────────────────────────

    /**
     * Registrace `-cz` se správcem daně (osoba A zdroje) v období od roku
     * 2023. Oblast Osoby zůstává ručně a zamčená (výchozí stav testu) —
     * osoba A je v její mapě bez rozhodnutí.
     */
    private function prepareWithTaxOffice(): void
    {
        $this->prepare('2023', self::TAX_OFFICE);
        $this->approveProposals();
    }

    /** Rozhodnutí osoby A v mapě osob zapsané napřímo — oblast Osoby je zamčená; `null` = bez rozhodnutí. */
    private function decidePerson(?string $action, ?string $target = null): void
    {
        $this->store->updateEntry((int) $this->entries(self::PERSONS_AREA)['A']['id'], [
            'state' => $action === null ? 'unmapped' : 'approved',
            'action' => $action,
            'target_ref' => $target === null ? null : '@' . $target,
        ]);
    }

    /** Osoba v cíli, kterou nezaložil převod; vrací její id. */
    private function targetPerson(string $letter): int
    {
        return $this->db->insertRow(self::PERSONS, [
            'person_id' => $this->prefix . $letter,
            'person_type' => 2,
            'full_name' => 'Finanční úřad',
            'last_name' => 'Finanční úřad',
            'first_name' => '',
            'is_own' => 0,
            'docState' => 40,
            'docStateMain' => 3,
        ]);
    }

    /**
     * Nevyřešené odkazy plánu oblasti: kód registrace bez prefixu → sloupec
     * → důvod.
     *
     * @return array<string, array<string, string>>
     */
    private function unresolved(): array
    {
        $out = [];
        $diff = $this->converter()->status($this->source())->area(self::VAT)?->diff;
        foreach ($diff?->items(AreaDiffGroup::Unresolved) ?? [] as $item) {
            foreach ($item->unresolved as $reference) {
                $out[str_replace($this->prefix, '', $item->sourceKey)][$reference->column] = $reference->reason;
            }
        }
        return $out;
    }

    /** @return list<string> nálezy zkráceně: `druh klíč` bez prefixu testu */
    private function findingsOf(AreaConvertResult $result): array
    {
        return array_map(
            fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . str_replace($this->prefix, '', $finding->sourceKey),
            $result->findings,
        );
    }

    private function taxOffice(): ?int
    {
        $value = $this->registrations()['-cz']['tax_office_person'] ?? null;
        return $value === null ? null : (int) $value;
    }

    /** Konektor posílá správce daně odkazem na položku mapy osob, ne jako id. */
    public function testTaxOfficeComesAsAReferenceToThePersonsMap(): void
    {
        $this->prepare(replace: self::TAX_OFFICE, convertFrom: '2015-01-01');

        $entries = $this->entries(self::VAT);
        $this->assertSame(
            ['map' => 'persons', 'key' => $this->prefix . 'A'],
            $entries['-cz']['create_values']['tax_office_person'] ?? null,
        );
        // Registrace bez správce daně ve zdroji sloupec nenese vůbec.
        $this->assertArrayNotHasKey('tax_office_person', $entries['-cz-old']['create_values']);
    }

    /** Osoba správce daně bez rozhodnutí je nález — registrace nevznikne, dokud ji mapa osob nerozhodne. */
    public function testRegistrationWaitsForTheDecisionOfItsTaxOffice(): void
    {
        $this->prepareWithTaxOffice();
        $this->assertSame('unmapped/-/-/-', $this->decisions(self::PERSONS_AREA)['A']);
        $this->assertSame(['-cz' => ['tax_office_person' => UnresolvedReference::UNDECIDED]], $this->unresolved());

        $result = $this->converter()->convert($this->source(), self::VAT);

        $this->assertSame(['unresolved' => 1], self::counts($result));
        $this->assertSame(['unresolved -cz'], $this->findingsOf($result));
        $this->assertSame(
            'Záznam nejde zapsat — Správce daně: ' . $this->prefix . 'A — Odběratel ' . $this->prefix . ' s.r.o. je v mapě Osoby k rozhodnutí.',
            $result->findings[0]->message,
        );
        $this->assertSame([], $this->registrations());
        // Nic k zápisu, jen nevyřešený odkaz (#225 D19).
        $this->assertSame('findings', $this->state());
        try {
            (new AreaLocks($this->db, ConversionPlan::fromConfig($this->config)))
                ->lock($this->converter()->status($this->source()), self::VAT, self::USER);
            $this->fail('Oblast s nevyřešeným odkazem nemá jít označit za hotovou.');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::NOT_READY, $e->rule);
        }

        // Rozhodnutí v mapě osob nález vyřeší — mapa registrací se nemění.
        $office = $this->targetPerson('Z');
        $this->decidePerson('map', $this->prefix . 'Z');
        $this->assertSame([], $this->unresolved());
        $result = $this->converter()->convert($this->source(), self::VAT);
        $this->assertTrue($result->written && $result->isClean(), json_encode($result->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertSame($office, $this->taxOffice());
        $this->assertSame('ready', $this->state());
    }

    /** Osoba zmapovaná na existující osobu zdroje dat je správcem daně registrace. */
    public function testTaxOfficeIsThePersonTheMapOfPersonsMapsOn(): void
    {
        $this->prepareWithTaxOffice();
        $office = $this->targetPerson('Z');
        $this->decidePerson('map', $this->prefix . 'Z');

        $result = $this->converter()->convert($this->source(), self::VAT);

        $this->assertSame([true, true], [$result->written, $result->isClean()]);
        $this->assertSame($office, $this->taxOffice());

        // Jiné rozhodnutí v mapě osob je běžná aktualizace registrace V pořádku.
        $other = $this->targetPerson('Y');
        $this->decidePerson('map', $this->prefix . 'Y');
        $this->assertSame('toConvert', $this->state());
        $id = (int) $this->registrations()['-cz']['id'];
        $result = $this->converter()->convert($this->source(), self::VAT);
        $this->assertSame([true, true, ['update' => 1]], [$result->written, $result->isClean(), self::counts($result)]);
        $this->assertSame([$id, 40, $other], [(int) $this->registrations()['-cz']['id'], (int) $this->registrations()['-cz']['docState'], $this->taxOffice()]);
        $this->assertSame('ready', $this->state());
    }

    /** Osoba, kterou mapa osob zakládá, je správcem daně, jakmile ji oblast Osoby převede. */
    public function testTaxOfficeIsThePersonTheConversionCreates(): void
    {
        $this->loadSnapshot('converter.sql', self::TAX_OFFICE);
        $this->finishEarlierAreas();
        $this->db->updateWhere(
            RawRegistry::SOURCES,
            ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'],
            '[id] = %i',
            (int) $this->sourceRow($this->code)['id'],
        );
        $this->openAreas(self::PERSONS_AREA, self::VAT);
        $this->areaModes()->change(self::PERSONS_AREA, AreaMode::Source, self::USER);
        $this->areaModes()->change(self::VAT, AreaMode::Source, self::USER);
        $this->refresher()->refresh($this->code);
        $this->approveProposals();
        // Osoby: návrhy schválené, osoba, kterou konektor založit neumí, se nepřevádí.
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        foreach ($this->entries(self::PERSONS_AREA) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $decisions->approve($entry, $this->map(self::PERSONS_AREA), self::USER);
            } elseif ((string) $entry['state'] === 'unmapped') {
                $decisions->skip($entry, self::USER);
            }
        }
        $this->assertSame('approved/create/-/create', $this->decisions(self::PERSONS_AREA)['A']);
        $converter = $this->converter();

        // Příprava dokladů stojí na kroku Osoby — dokud není hotový, registrace převést nejdou.
        $refused = $converter->convert($this->source(), self::VAT);
        $this->assertSame([false, AreaRuleException::STEP_LOCKED], [$refused->written, $refused->refused]);
        $this->assertSame([], $this->registrations());

        // Osoby převedené a hotové: registrace odkáže na osobu, kterou převod založil.
        $persons = $converter->convert($this->source(), self::PERSONS_AREA);
        $this->assertTrue($persons->written && $persons->isClean(), json_encode($persons->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
        (new AreaStore($this->db))->setLocked(self::PERSONS_AREA, true, self::USER);
        $person = $this->db->fetchRow(
            'SELECT [id] FROM %n WHERE [source_kind] = %s AND [source_ref] = %s',
            self::PERSONS, self::KIND, $this->prefix . 'A',
        );
        $this->assertNotNull($person);
        $result = $converter->convert($this->source(), self::VAT);
        $this->assertTrue($result->written && $result->isClean(), json_encode($result->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertSame((int) $person['id'], $this->taxOffice());
        $this->assertSame('ready', $this->state());
    }

    /** Osoba, kterou mapa osob nepřevádí, je nález; registrace, která v cíli už je, zůstává beze změny. */
    public function testTaxOfficeThatIsNotConvertedIsAFinding(): void
    {
        $this->prepareWithTaxOffice();
        $office = $this->targetPerson('Z');
        $this->decidePerson('map', $this->prefix . 'Z');
        $converter = $this->converter();
        $converter->convert($this->source(), self::VAT);
        $before = $this->registrations();
        $this->assertSame($office, $this->taxOffice());

        $this->decidePerson('skip');
        $result = $converter->convert($this->source(), self::VAT);

        $this->assertSame(['unresolved -cz'], $this->findingsOf($result));
        $this->assertSame(
            'Záznam nejde zapsat — Správce daně: ' . $this->prefix . 'A — Odběratel ' . $this->prefix . ' s.r.o. se podle mapy Osoby nepřevádí.',
            $result->findings[0]->message,
        );
        $this->assertSame(['-cz' => ['tax_office_person' => UnresolvedReference::NOT_CONVERTED]], $this->unresolved());
        $this->assertEquals($before, $this->registrations());
        $status = $converter->status($this->source())->area(self::VAT);
        $this->assertSame([1, false], [$status?->findings(), $status?->diff?->isSettled()]);

        // Totéž s osobou vrácenou k rozhodnutí (D103): řádek v cíli se nemění.
        $this->decidePerson(null);
        $result = $converter->convert($this->source(), self::VAT);
        $this->assertSame(['unresolved -cz'], $this->findingsOf($result));
        $this->assertSame(['-cz' => ['tax_office_person' => UnresolvedReference::UNDECIDED]], $this->unresolved());
        $this->assertEquals($before, $this->registrations());
    }

    /**
     * Zdroj dat, který měl registrace převedené a zamčené ještě v Úvodním
     * nastavení (bez správce daně), je po přesunu oblasti vidí v Přípravě
     * dokladů dál zamčené — a Převést jim správce daně doplní.
     */
    public function testLockedRegistrationFromBeforeTheMoveGetsItsTaxOffice(): void
    {
        // Stav před přesunem: registrace převedená bez správce daně, oblast Hotovo.
        $this->prepare('2023');
        $this->approveProposals();
        $converter = $this->converter();
        $converter->convert($this->source(), self::VAT);
        (new AreaStore($this->db))->setLocked(self::VAT, true, self::USER);
        $this->assertSame(['done', null], [$this->state(), $this->taxOffice()]);
        $id = (int) $this->registrations()['-cz']['id'];

        // Nový snímek správce daně nese a mapa osob ho mapuje na osobu zdroje dat.
        $this->loadSnapshot('converter.sql', self::TAX_OFFICE);
        $this->refresher()->refresh($this->code);
        $office = $this->targetPerson('Z');
        $this->decidePerson('map', $this->prefix . 'Z');
        $this->assertSame('lockedToConvert', $this->state());

        $result = $converter->convert($this->source(), self::VAT);

        $this->assertTrue($result->written && $result->isClean(), json_encode($result->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertSame([$id, $office], [(int) $this->registrations()['-cz']['id'], $this->taxOffice()]);
        $this->assertSame('done', $this->state());
    }
}
