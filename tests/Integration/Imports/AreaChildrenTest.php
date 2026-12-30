<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\Preview\PreviewColumn;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * **Závislé záznamy oblasti** (#185 etapa 3b, tasks/import-area-children.md
 * U3, U4): fiskální rok se zakládá i s měsíci ze zdroje, Převést znovu je
 * srovná podle původu, měsíc, který ve zdroji zmizel, a rok s neúplnými
 * měsíci jsou nálezy a oblast s nimi nejde zamknout. Závislá tabulka, které
 * ve zdroji dat chybí modul, z plánu zmizí a obnova map její řádky zahodí
 * (#185 D157, tasks/import-accounting-rules.md U1).
 */
class AreaChildrenTest extends ImportMapsTestCase
{
    private const FY = 'fiscalYears';
    private const KIND = 'import.testSystem';
    private const USER = 7;

    private ConfigRuntime $config;
    private DocumentRegistry $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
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

    /**
     * Fiskální roky ze zdroje: první převáděný rok rozhodne, které roky se
     * zakládají (rok 2023 = roky 2023 a 2024, rok 2022 = všechny tři).
     *
     * @param array<string, string> $replace náhrady ve fixtuře snímku
     */
    private function prepare(string $firstYear = '2023', array $replace = []): void
    {
        $this->loadSnapshot('converter.sql', $replace);
        $this->areaModes()->change(self::FY, AreaMode::Source, self::USER);
        $this->firstYear($firstYear);
    }

    /** Zvolí první převáděný rok a obnoví mapy — rozhodnutí roků se z něj odvodí. */
    private function firstYear(string $year): void
    {
        $this->db->updateWhere(
            RawRegistry::SOURCES,
            ['first_fiscal_year' => $year, 'convert_from' => $year . '-01-01'],
            '[id] = %i',
            (int) $this->sourceRow($this->code)['id'],
        );
        $this->refresher()->refresh($this->code);
    }

    private function state(): string
    {
        return (string) $this->converter()->status($this->source())->area(self::FY)?->state->value;
    }

    /** @return array<int, array<string, mixed>> roky tohoto testu v cíli: rok (23) → řádek */
    private function years(): array
    {
        $years = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [name] LIKE %s ORDER BY [name]', self::FISCAL_YEARS, 'R__' . $this->prefix) as $row) {
            $years[substr((string) $row['name'], 1, 2)] = $row;
        }
        return $years;
    }

    /**
     * Měsíce roku v cíli: klíč ve zdroji bez prefixu → řádek, v pořadí začátků.
     *
     * @return array<string, array<string, mixed>>
     */
    private function months(int $yearId): array
    {
        $months = [];
        foreach ($this->db->fetchAll(
            'SELECT * FROM %n WHERE [fiscal_year] = %i ORDER BY [date_begin], [period_type], [id]',
            self::FISCAL_MONTHS,
            $yearId,
        ) as $row) {
            $months[str_replace($this->prefix, '', (string) ($row['source_ref'] ?? '#' . $row['id']))] = $row;
        }
        return $months;
    }

    private static function date(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }

    /** @return array<string, int> nenulové počty skupin plánu převodu */
    private static function counts(AreaConvertResult $result): array
    {
        return array_filter($result->counts);
    }

    /** @return list<string> nálezy zkráceně: `druh klíč` */
    private static function findings(AreaConvertResult $result): array
    {
        return array_map(static fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . $finding->sourceKey, $result->findings);
    }

    private function refuseLock(): string
    {
        try {
            (new AreaLocks($this->db, $this->plan()))->lock($this->converter()->status($this->source()), self::FY, self::USER);
        } catch (AreaRuleException $e) {
            return $e->rule;
        }
        $this->fail('Oblast fiskálních roků se neměla dát zamknout.');
    }

    /**
     * Plán zdroje dat z konfigurace, ve které měsíce fiskálního roku
     * vyžadují modul `$module` — `null` = oblast měsíce vůbec nezná.
     */
    private function planWithMonths(?string $module): ConversionPlan
    {
        $items = (new \ReflectionProperty(ConfigRuntime::class, 'items'))->getValue($this->config);
        foreach ($items[ConversionPlan::CFG_ITEM]['steps'] as $s => $step) {
            foreach ($step['areas'] as $a => $area) {
                if ($area['id'] === self::FY) {
                    $items[ConversionPlan::CFG_ITEM]['steps'][$s]['areas'][$a]['children'] = $module === null
                        ? []
                        : [['table' => self::FISCAL_MONTHS, 'foreignKey' => 'fiscal_year', 'requiresModules' => [$module]]];
                }
            }
        }
        return ConversionPlan::forDataSource(ConfigRuntimeFactory::fromItems($items), $this->dsConfig);
    }

    /** @return array<string, list<string>> klíč roku → závislé tabulky uložené u položky mapy */
    private function storedChildren(): array
    {
        return array_map(
            static fn (array $entry): array => array_keys($entry['create_children'] ?? []),
            $this->entries(self::FY),
        );
    }

    public function testChildTableWithoutItsModuleIsLeftOutOfThePlanAndTheRefresh(): void
    {
        $this->loadSnapshot('converter.sql');
        $this->areaModes()->change(self::FY, AreaMode::Source, self::USER);
        $this->db->updateWhere(
            RawRegistry::SOURCES,
            ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'],
            '[id] = %i',
            (int) $this->sourceRow($this->code)['id'],
        );
        $hidden = $this->planWithMonths('test.notInstalled');

        // Plán zdroje dat tabulku vypustil i se sloupcem náhledu nad ní; oblast zůstává.
        $area = $hidden->area(self::FY);
        $this->assertNotNull($area);
        $this->assertSame([], $area->children);
        $this->assertSame([self::FISCAL_MONTHS], $area->hiddenChildren);
        $columns = array_map(static fn (PreviewColumn $column): string => $column->id(), $area->preview?->columns ?? []);
        $this->assertNotContains('_count_' . self::FISCAL_MONTHS, $columns);
        $this->assertContains('_count_' . self::FISCAL_MONTHS, array_map(
            static fn (PreviewColumn $column): string => $column->id(),
            $this->plan()->area(self::FY)?->preview?->columns ?? [],
        ));

        // Konektor měsíce dodává dál — obnova je zahodí bez chyby.
        $this->refresher(null, $hidden)->refresh($this->code);
        $this->assertSame(['2022' => [], '2023' => [], '2024' => []], $this->storedChildren());

        // Plán s modulem je uloží, další obnova bez modulu je zase zahodí.
        $this->refresher(null, $this->plan())->refresh($this->code);
        $this->assertSame([self::FISCAL_MONTHS], $this->storedChildren()['2023']);
        $this->refresher(null, $hidden)->refresh($this->code);
        $this->assertSame([], $this->storedChildren()['2023']);

        // Převést zakládá roky bez měsíců.
        $converter = new AreaConverter($this->db, $this->documents, $this->config, $this->dsConfig, $this->tables, $hidden, $this->connectors());
        $this->assertSame(['create' => 2], self::counts($converter->convert($this->source(), self::FY, dryRun: true)));

        // Tabulka, kterou oblast nezná ani s moduly, je dál chyba konektoru.
        try {
            $this->refresher(null, $this->planWithMonths(null))->refresh($this->code);
            $this->fail('Měsíce mimo závislé tabulky oblasti měly být chyba konektoru.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString("table '" . self::FISCAL_MONTHS . "' is not a child of the area 'fiscalYears'", $e->getMessage());
        }
    }

    public function testConvertCreatesTheYearsWithTheirMonths(): void
    {
        $this->prepare();
        $converter = $this->converter();
        $this->assertSame('toConvert', $this->state());

        // Nanečisto: dva roky, 14 + 20 měsíců, žádný zápis.
        $plan = $converter->convert($this->source(), self::FY, dryRun: true);
        $this->assertSame(['create' => 2, 'childCreate' => 34], self::counts($plan));
        $this->assertTrue($plan->isClean());
        $this->assertSame([], $this->years());

        $result = $converter->convert($this->source(), self::FY);
        $this->assertSame([true, true], [$result->written, $result->isClean()]);
        $this->assertSame(['create' => 2, 'childCreate' => 34], self::counts($result));
        $this->assertSame(
            'Fiskální roky: založeno 2, aktualizováno 0, archivováno 0, obnoveno 0, beze změny 0. Závislé záznamy: založeno 34, aktualizováno 0.',
            ConvertTelling::result($this->config, $result),
        );

        $years = $this->years();
        $this->assertSame([23, 24], array_keys($years));
        $this->assertSame(
            [self::KIND, '2023', 40, '2023-01-01', '2023-12-31'],
            [$years['23']['source_kind'], $years['23']['source_ref'], (int) $years['23']['docState'], self::date($years['23']['date_begin']), self::date($years['23']['date_end'])],
        );

        // Standardní rok: otevření, 12 měsíců, uzavření — s původem a s rokem a měsícem ze začátku období.
        $months = $this->months((int) $years['23']['id']);
        $this->assertCount(14, $months);
        $this->assertSame(['2023-O', '2023-01', '2023-02'], array_slice(array_keys($months), 0, 3));
        $this->assertSame('2023-C', array_key_last($months));
        $november = $months['2023-11'];
        $this->assertSame(
            [self::KIND, 1, '2023-11-01', '2023-11-30', 2023, 11, 0],
            [
                $november['source_kind'], (int) $november['period_type'], self::date($november['date_begin']), self::date($november['date_end']),
                (int) $november['calendar_year'], (int) $november['calendar_month'], (int) $november['locked'],
            ],
        );
        $this->assertSame([0, 2], [(int) $months['2023-O']['period_type'], (int) $months['2023-C']['period_type']]);

        // Prodloužený rok má 18 běžných měsíců, poslední v červnu 2025.
        $months = $this->months((int) $years['24']['id']);
        $regular = array_filter($months, static fn (array $month): bool => (int) $month['period_type'] === 1);
        $this->assertCount(18, $regular);
        $this->assertSame(['2025-06', '2025-06-30', 2025, 6], [
            array_key_last($regular),
            self::date($regular['2025-06']['date_end']),
            (int) $regular['2025-06']['calendar_year'],
            (int) $regular['2025-06']['calendar_month'],
        ]);

        // Oblast je převedená a jde zamknout; druhý běh nic nezapíše.
        $this->assertSame('ready', $this->state());
        $before = [$this->years(), $this->months((int) $years['23']['id'])];
        $again = $converter->convert($this->source(), self::FY);
        $this->assertSame([true, true, 0], [$again->written, $again->isClean(), $again->operations()]);
        $this->assertSame(['unchanged' => 2], self::counts($again));
        $this->assertEquals($before, [$this->years(), $this->months((int) $years['23']['id'])]);
    }

    public function testNewSnapshotUpdatesAndAddsMonthsAndTheVanishedOneIsAFinding(): void
    {
        $this->prepare();
        $converter = $this->converter();
        $converter->convert($this->source(), self::FY);
        $yearId = (int) $this->years()['23']['id'];
        $before = $this->months($yearId);
        // Ručně doplněný měsíc bez původu převod nezajímá.
        $this->db->insertRow(self::FISCAL_MONTHS, [
            'fiscal_year' => $yearId, 'period_type' => 1, 'date_begin' => '2023-12-01', 'date_end' => '2023-12-31',
            'calendar_year' => 2023, 'calendar_month' => 12, 'locked' => 0,
        ]);

        // Druhý snímek: listopad zkrácený, přibyla jeho druhá půlka, uzavření roku zmizelo.
        $this->loadSnapshot('converter-next.sql');
        $this->refresher()->refresh($this->code);
        $this->assertSame('toConvert', $this->state());

        $result = $converter->convert($this->source(), self::FY);
        $this->assertTrue($result->written);
        $this->assertSame(['unchanged' => 2, 'childCreate' => 1, 'childUpdate' => 1, 'childGone' => 1], self::counts($result));
        $this->assertSame(['childGone 2023'], self::findings($result));
        $this->assertStringContainsString(
            'Závislý záznam ' . $this->prefix . '2023-C (Fiskální měsíce) ve zdroji už není. Převod ho nemaže',
            $result->findings[0]->message,
        );

        $after = $this->months($yearId);
        // Aktualizovaný měsíc má stejné id, nový přibyl, zmizelý zůstal.
        $this->assertSame((int) $before['2023-11']['id'], (int) $after['2023-11']['id']);
        $this->assertSame('2023-11-15', self::date($after['2023-11']['date_end']));
        $this->assertSame(['2023-11-16', '2023-11-30'], [self::date($after['2023-11B']['date_begin']), self::date($after['2023-11B']['date_end'])]);
        $this->assertSame((int) $before['2023-C']['id'], (int) $after['2023-C']['id']);
        $this->assertCount(16, $after);

        // Se zmizelým měsícem oblast převedená není a zamknout nejde — Převést už nemá co zapsat (#225 D19).
        $this->assertSame('findings', $this->state());
        $this->assertSame(AreaRuleException::NOT_READY, $this->refuseLock());
        $again = $converter->convert($this->source(), self::FY);
        $this->assertSame([0, ['childGone 2023']], [$again->operations(), self::findings($again)]);

        // Člověk měsíc smaže — oblast je srovnaná.
        $this->db->deleteWhere(self::FISCAL_MONTHS, '[id] = %i', (int) $after['2023-C']['id']);
        $this->assertSame('ready', $this->state());
    }

    public function testBlockedYearIsAFindingAndTheAreaCannotBeLocked(): void
    {
        // Rok 2022 má měsíce neúplné — a první převáděný rok ho do převodu zahrnul.
        $this->prepare('2022');
        $this->assertSame('approved/create/-/firstYear', $this->decisions(self::FY)['2022']);
        $converter = $this->converter();

        $plan = $converter->convert($this->source(), self::FY, dryRun: true);
        $this->assertSame(['create' => 2, 'childCreate' => 34, 'blocked' => 1], self::counts($plan));
        $this->assertSame(['blocked 2022'], self::findings($plan));

        // Ostatní roky se založí, blokovaný ne.
        $result = $converter->convert($this->source(), self::FY);
        $this->assertTrue($result->written);
        $this->assertSame(['blocked 2022'], self::findings($result));
        $this->assertSame('Záznam nejde založit: Měsíce roku jsou ve zdroji neúplné.', $result->findings[0]->message);
        $this->assertSame([23, 24], array_keys($this->years()));

        // S blokovaným rokem oblast převedená není — a Převést to nezmění (#225 D19).
        $this->assertSame('findings', $this->state());
        $this->assertSame(AreaRuleException::NOT_READY, $this->refuseLock());

        // Pozdější první rok blokovaný rok z převodu vyřadí.
        $this->firstYear('2023');
        $this->assertSame('approved/skip/-/firstYear', $this->decisions(self::FY)['2022']);
        $this->assertSame('ready', $this->state());
    }

    public function testInvalidMonthRollsTheWholeAreaBack(): void
    {
        // Otevření roku 2023 končí dřív, než začíná — dokument měsíce ho odmítne.
        $this->prepare(replace: [
            "'{p}2023-O',2,0,'2023-01-01','2023-01-01'" => "'{$this->prefix}2023-O',2,0,'2023-01-01','2022-12-31'",
        ]);

        $result = $this->converter()->convert($this->source(), self::FY);

        $this->assertFalse($result->written);
        $this->assertSame(['failed 2023'], self::findings($result));
        // Závislý řádek jmenuje svůj klíč a nadřazenou položku, problém sloupec názvem.
        $this->assertStringContainsString(
            'Závislý záznam ' . $this->prefix . '2023-O položky „2023 — Rok 2023“ (zdroj 2023) nejde založit: Konec období:',
            $result->findings[0]->message,
        );
        // Nevznikl ani rok, ani měsíce druhého roku.
        $this->assertSame([], $this->years());
        $this->assertSame(0, (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM %n WHERE [source_kind] = %s AND [source_ref] LIKE %s',
            self::FISCAL_MONTHS,
            self::KIND,
            $this->prefix . '%',
        ));
        $this->assertNull($this->area(self::FY)['converted_at'] ?? null);
    }

    /** Stav z etapy 3a: roky založené převodem bez měsíců a oblast zamčená. */
    public function testLockedYearsWithoutMonthsAreCompletedByConvertAll(): void
    {
        $this->prepare();
        $converter = $this->converter();
        $converter->convert($this->source(), self::FY);
        (new AreaLocks($this->db, $this->plan()))->lock($converter->status($this->source()), self::FY, self::USER);
        $this->assertSame('done', $this->state());
        $years = $this->years();

        $this->db->deleteWhere(self::FISCAL_MONTHS, '[fiscal_year] IN %in', [(int) $years['23']['id'], (int) $years['24']['id']]);
        $status = $converter->status($this->source());
        $this->assertSame('lockedToConvert', $status->area(self::FY)?->state->value);
        $this->assertSame('lockedToConvert', $status->steps[0]->state->value);

        // Převést vše měsíce doplní — rozhodnutí zamčené oblasti se nemění, roky zůstávají.
        $results = $converter->convertAll($this->source());
        $this->assertSame([self::FY], array_map(static fn (AreaConvertResult $result): string => $result->area->id, $results));
        $this->assertSame(['unchanged' => 2, 'childCreate' => 34], self::counts($results[0]));
        $this->assertTrue($results[0]->isClean());

        $this->assertEquals(array_column($years, 'id'), array_column($this->years(), 'id'));
        $this->assertCount(14, $this->months((int) $years['23']['id']));
        $this->assertCount(20, $this->months((int) $years['24']['id']));
        $status = $converter->status($this->source());
        $this->assertSame('done', $status->area(self::FY)?->state->value);
        $this->assertSame('done', $status->steps[0]->state->value);
    }
}
