<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Core\Exchange\Records\RecordFormat;
use Shipard\Module\Core\Exchange\Records\RecordOutcome;
use Shipard\Module\Imports\Core\Areas\Records\RecordResult;
use Shipard\Module\Imports\Core\Areas\Records\RecordRunOptions;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Areas\Records\RecordStore;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\RecordFilter;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithCashDesks;
use Shipard\Module\Test\ImportConnector\WithoutMaps;

/**
 * Převod záznamů oblasti `records` (#185 D111, D113, D115–D119) nad
 * skutečným aplikátorem dokladů: doklady fixtury `rec_docs` se ukládají
 * v importním módu, účtují se a výsledek každého je v evidenci.
 *
 * Doklady fixtury v období od roku 2023: `R1` faktura vydaná s DPH, `R2`
 * účetní doklad bez řady, `R3` faktura řady, která se nepřevádí, `R4`
 * potvrzená (konektor ji blokuje), `R5` faktura osoby, která se nepřevádí,
 * `R6` faktura přijatá se střediskem, `R7` faktura s číslem mimo vzorec.
 */
class RecordConverterTest extends RecordsTestCase
{
    private const COUNTERS = 'docs_core_number_counters';
    private const JOURNAL = 'economy_accounting_journal';

    /** @return array<string, mixed>|null */
    private function row(string $table, string $column, string $value): ?array
    {
        return $this->db->fetchRow('SELECT * FROM %n WHERE %n = %s', $table, $column, $value);
    }

    private function seriesId(string $code): int
    {
        return (int) $this->row(self::NUMBER_SERIES, 'code', $this->prefix . $code)['id'];
    }

    private function personId(string $letter): int
    {
        return (int) $this->row(self::PERSONS, 'person_id', $this->prefix . $letter)['id'];
    }

    private function costCenterId(string $letter): int
    {
        return (int) $this->row(self::COST_CENTERS, 'code', $this->prefix . $letter)['id'];
    }

    /** @return array<int, int> id řady → poslední přidělené pořadí (řady testu) */
    private function counters(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT c.[number_series], MAX(c.[last_assigned]) AS [last] FROM %n c JOIN %n s ON s.[id] = c.[number_series]'
            . ' WHERE s.[code] LIKE %s GROUP BY c.[number_series]',
            self::COUNTERS,
            self::NUMBER_SERIES,
            $this->prefix . '%',
        );
        $counters = [];
        foreach ($rows as $row) {
            $counters[(int) $row['number_series']] = (int) $row['last'];
        }
        return $counters;
    }

    private function rowCount(string $table): int
    {
        return (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n', $table);
    }

    /** @return list<array<string, mixed>> */
    private function journal(int $docId): array
    {
        return $this->db->fetchAll('SELECT * FROM %n WHERE [doc_head] = %i ORDER BY [id]', self::JOURNAL, $docId);
    }

    private function decidePerson(string $letter, ?string $action, ?string $target = null): void
    {
        $this->decideEntry(self::AREA_PERSONS, $this->entries(self::AREA_PERSONS)[$letter], $action, $target === null ? null : $this->prefix . $target);
    }

    // ── Převést ─────────────────────────────────────────────────────────────

    public function testConvertCreatesTheDocumentsOfTheSource(): void
    {
        $this->prepareDocuments();
        $yy = date('y');

        // Před převodem: sedm převoditelných dokladů čeká, příjemka a smazaný doklad se nepřevádějí.
        $area = $this->documentsArea();
        $this->assertSame(AreaState::ToConvert, $area->state);
        $this->assertSame([7, 2, 7, 0], [$area->records?->convertible(), $area->records?->notConvertible(), $area->operations(), $area->findings()]);

        $progress = [];
        $result = $this->runRecords(progress: static function (int $done, ?int $total) use (&$progress): void {
            $progress[] = [$done, $total];
        });
        $this->assertNull($result->refused);
        $this->assertSame([7, 7, 4, 2], [$result->processed, $result->total, $result->created, $result->withFindings]);
        // Celek je znát od začátku běhu, poslední hlášení nese konečný počet.
        $this->assertSame([[0, 7], [7, 7]], $progress);
        $this->assertSame(
            ['R1' => 'converted', 'R2' => 'converted', 'R3' => 'skipped', 'R4' => 'blocked', 'R5' => 'unresolved', 'R6' => 'converted', 'R7' => 'converted'],
            $this->states(),
        );
        $this->assertEquals(
            ['blocked' => ['FV' => 1], 'converted' => ['FV' => 2, 'UD' => 1, 'FP' => 1], 'skipped' => ['FV' => 1], 'unresolved' => ['FV' => 1]],
            $result->counts,
        );

        // Doklady: V pořádku, s původem, číslem zdroje a zaúčtované.
        $heads = $this->heads();
        $this->assertEqualsCanonicalizing(['R1', 'R2', 'R6', 'R7'], array_keys($heads));
        $brief = static fn (array $head): array => [
            $head['doc_type'], $head['doc_number'], $head['sequence_number'] === null ? null : (int) $head['sequence_number'],
            (int) $head['docState'], (int) $head['accounting_state'], $head['source_kind'], (int) $head['imported'],
        ];
        $this->assertSame(['invno', '1' . $yy . '0001', 1, 40, 1, self::KIND, 1], $brief($heads['R1']));
        $this->assertSame(['invni', '2' . $yy . '0001', 1, 40, 1, self::KIND, 1], $brief($heads['R6']));
        // D111: číslo mimo vzorec řady a číslo dokladu bez řady zůstávají, pořadí nemají.
        $this->assertSame(['cmnbkp', 'UD-23-1', null, 40, 1, self::KIND, 1], $brief($heads['R2']));
        $this->assertSame(['invno', 'F-2024/17', null, 40, 1, self::KIND, 1], $brief($heads['R7']));
        // Odkazy pokynu vedou na záznamy převedené dřív.
        $this->assertSame(
            [$this->seriesId('fv'), $this->personId('A'), null],
            [(int) $heads['R1']['number_series'], (int) $heads['R1']['partner'], $heads['R1']['cost_center']],
        );
        $this->assertSame(
            [$this->seriesId('fp'), $this->personId('B'), $this->costCenterId('B')],
            [(int) $heads['R6']['number_series'], (int) $heads['R6']['partner'], (int) $heads['R6']['cost_center']],
        );
        $this->assertSame([$this->seriesId('fv-2'), $this->costCenterId('A')], [(int) $heads['R7']['number_series'], (int) $heads['R7']['cost_center']]);
        $this->assertEqualsWithDelta(1210.0, (float) $heads['R1']['total_amount'], 0.001);
        // Účetní doklad: 501 MD / 321 D, jak je ve zdroji.
        $journal = $this->journal((int) $heads['R2']['id']);
        $this->assertCount(2, $journal);
        foreach ($heads as $key => $head) {
            $this->assertNotSame([], $this->journal((int) $head['id']), $key . ' nemá zápis v deníku');
        }
        // Počítadlo posouvá jen číslo, které do vzorce řady sedí.
        $this->assertSame([$this->seriesId('fv') => 1, $this->seriesId('fp') => 1], $this->counters());

        // Výsledky po záznamech: protějšek v cíli, otisk, poznámky a nálezy.
        $results = $this->results();
        foreach (['R1', 'R2', 'R6', 'R7'] as $key) {
            $this->assertSame((int) $heads[$key]['id'], (int) $results[$key]['target_id'], $key);
            $this->assertSame(64, strlen((string) $results[$key]['fingerprint']), $key);
            $this->assertNotNull($results[$key]['converted_at'], $key);
            $this->assertNull($results[$key]['findings'], $key);
        }
        $this->assertSame(['FV', '1' . $yy . '0001', '2023-02-14'], [$results['R1']['record_group'], $results['R1']['label'], (string) $results['R1']['record_date']]);
        $this->assertSame([], self::entriesOf($results['R1'], 'notes'));
        $this->assertSame(
            ['numberOutsidePattern: Číslo UD-23-1 nejde ověřit proti číselné řadě — zůstává, jak je, a žádné počítadlo se neposouvá.'],
            self::entriesOf($results['R2'], 'notes'),
        );
        $this->assertSame(
            ['numberOutsidePattern: Číslo F-2024/17 neodpovídá vzorci své číselné řady — zůstává, jak je, a počítadlo řady se neposouvá.'],
            self::entriesOf($results['R7'], 'notes'),
        );
        // Varování aplikátoru jsou poznámky převedeného dokladu.
        $this->assertContains('company_id_invalid', array_column(json_decode((string) $results['R6']['notes'], true), 'code'));
        // Řada se nepřevádí → doklad také ne (`skipWhenNotConverted`), není to nález.
        $this->assertSame(
            [null, ['records.notConverted: Číselné řady: ' . $this->prefix . 'old — Zrušená řada se nepřevádí.']],
            [$results['R3']['target_id'], self::entriesOf($results['R3'], 'notes')],
        );
        $this->assertSame(['records.blocked: ' . TestSystemConnector::RECORD_CONFIRMED], self::entriesOf($results['R4']));
        // Osoba se nepřevádí a oblast osob povinná je → nález s cestou v pokynu.
        $this->assertSame(['records.unresolved: ' . $this->prefix . 'LONG se podle mapy Osoby nepřevádí'], self::entriesOf($results['R5']));
        $this->assertSame('customer.ref', json_decode((string) $results['R5']['findings'], true)[0]['path']);

        // Oblast: převedeno, ale dva nálezy ji drží mimo připraveno.
        $area = $this->documentsArea();
        $this->assertSame([AreaState::ToConvert, 0, 2], [$area->state, $area->operations(), $area->findings()]);
        $this->assertFalse($area->records?->outdated);

        // Druhý běh nic nezapíše — do cíle ani do výsledků.
        $again = $this->runRecords();
        $this->assertSame([7, 0, 2], [$again->processed, $again->created, $again->withFindings]);
        $this->assertSame(4, $again->of(RecordState::Converted));
        $this->assertEquals($heads, $this->heads());
        $this->assertEquals($results, $this->results());
        $this->assertSame([$this->seriesId('fv') => 1, $this->seriesId('fp') => 1], $this->counters());
    }

    public function testSkippedCostCentersLeaveTheDimensionEmpty(): void
    {
        // D115: středisko je volitelná oblast — „nepřevádí se“ dá dokladu prázdnou dimenzi, ne nález.
        $this->prepareDocuments(AreaMode::Skip);

        $result = $this->runRecords(filter: new RecordFilter(keys: [$this->prefix . 'R6', $this->prefix . 'R7']));
        $this->assertSame([2, null, 2, 0], [$result->processed, $result->total, $result->created, $result->withFindings]);
        $heads = $this->heads();
        $this->assertSame([null, null], [$heads['R6']['cost_center'], $heads['R7']['cost_center']]);
        $this->assertSame($this->personId('B'), (int) $heads['R6']['partner']);

        // Běh s filtrem není podklad pro Hotovo: oblast dál čeká na úplný běh.
        $area = $this->documentsArea();
        $this->assertTrue($area->records?->outdated);
        $this->assertSame(AreaState::ToConvert, $area->state);
        $this->assertSame(['R6' => 'converted', 'R7' => 'converted'], $this->states());
    }

    public function testUnresolvedReferenceIsConvertedAfterTheDecision(): void
    {
        $this->prepareDocuments();
        $only = new RecordFilter(keys: [$this->prefix . 'R5']);

        // Osoba čeká na rozhodnutí v mapě.
        $this->decidePerson('LONG', null);
        $this->runRecords(filter: $only);
        $this->assertSame(['R5' => 'unresolved'], $this->states());
        $this->assertSame(['records.unresolved: ' . $this->prefix . 'LONG je v mapě Osoby k rozhodnutí'], self::entriesOf($this->results()['R5']));
        $this->assertSame([], $this->heads());

        // Rozhodnutí v odkazované mapě nález vyřeší — doklad dostane osobu, na kterou položka vede.
        $this->decidePerson('LONG', 'map', 'A');
        $result = $this->runRecords(filter: $only);
        $this->assertSame([1, 0], [$result->created, $result->withFindings]);
        $this->assertSame(['R5' => 'converted'], $this->states());
        $this->assertSame($this->personId('A'), (int) $this->heads()['R5']['partner']);
        $this->assertNull($this->results()['R5']['findings']);
    }

    public function testRefusedInstructionIsAFindingOfTheApplier(): void
    {
        // Řádek dokladu s DPH bez kódu DPH: doklad nejde potvrdit.
        $this->prepareDocuments(replace: [",'cz-120')" => ',NULL)']);

        $result = $this->runRecords(filter: new RecordFilter(keys: [$this->prefix . 'R1', $this->prefix . 'R2']));
        $this->assertSame([2, 1, 1], [$result->processed, $result->created, $result->withFindings]);
        $this->assertSame(['R1' => 'failed', 'R2' => 'converted'], $this->states());
        $this->assertSame(['R2'], array_keys($this->heads()));

        // Nález nese kód a cestu aplikátoru; výsledek nemá protějšek ani otisk.
        $failed = $this->results()['R1'];
        $findings = json_decode((string) $failed['findings'], true);
        $this->assertSame('vat_code_missing', $findings[0]['code']);
        $this->assertStringStartsWith('rows.0', $findings[0]['path']);
        $this->assertNotSame('', $findings[0]['message']);
        $this->assertSame([null, null, null], [$failed['target_id'], $failed['fingerprint'], $failed['converted_at']]);
        $this->assertSame('failed', $result->examples[0]['state']);
        // Počítadlo řady se odmítnutým dokladem neposunulo.
        $this->assertSame([], $this->counters());
    }

    public function testOneRecordDoesNotStopTheRun(): void
    {
        $this->prepareDocuments(options: [TestSystemConnector::OPTION_RECORDS_BROKEN => true, TestSystemConnector::OPTION_RECORDS_PREFIX => $this->prefix]);

        // Aplikátor u dokladu R2 spadne; konektor navíc dodá záznam mimo pravidla a hodnotu, která záznamem není.
        $throwing = static fn (RecordFormat $format): RecordFormat => new class ($format) implements RecordFormat {
            public function __construct(private readonly RecordFormat $inner)
            {
            }

            public function existing(string $lineageKind): array
            {
                return $this->inner->existing($lineageKind);
            }

            public function finish(array $payload): array
            {
                return $this->inner->finish($payload);
            }

            public function apply(array $payload): RecordOutcome
            {
                if (($payload['docType'] ?? '') === 'accountingDocument') {
                    throw new \RuntimeException('Applier broke down');
                }
                return $this->inner->apply($payload);
            }

            public function check(array $payload): RecordOutcome
            {
                return $this->inner->check($payload);
            }

            public function release(): void
            {
                $this->inner->release();
            }
        };
        $result = $this->recordConverter(null, $throwing)->run($this->source(), self::AREA_DOCUMENTS, new RecordRunOptions());

        // Zdroj dodává osm klíčů; hodnota, která záznamem není, se jen zaloguje.
        $this->assertSame([9, 8, 3], [$result->processed, $result->total, $result->created]);
        $this->assertSame(
            ['BAD' => 'failed', 'R1' => 'converted', 'R2' => 'failed', 'R3' => 'skipped', 'R4' => 'blocked', 'R5' => 'unresolved', 'R6' => 'converted', 'R7' => 'converted'],
            $this->states(),
        );
        $results = $this->results();
        $this->assertSame(['records.exception: Applier broke down'], self::entriesOf($results['R2']));
        $this->assertStringStartsWith('records.connectorError: ', self::entriesOf($results['BAD'])[0]);
        $this->assertStringContainsString('source', self::entriesOf($results['BAD'])[0]);
        $this->assertSame(['R1', 'R6', 'R7'], array_keys($this->heads()));

        // Příští běh bez chyby aplikátoru doklad doplní.
        $again = $this->runRecords();
        $this->assertSame(1, $again->created);
        $this->assertSame('converted', $this->states()['R2']);
    }

    // ── změna a zmizení ────────────────────────────────────────────────────

    public function testChangedDecisionAndNewSnapshotAreFindingsNotRewrites(): void
    {
        $this->prepareDocuments(replace: $this->r4Done());
        $this->decidePerson('LONG', 'map', 'A');
        // Výsledek záznamu, který zdroj nezná a v cíli není, úplný běh uklidí.
        (new RecordStore($this->db))->save($this->sourceId(), self::AREA_DOCUMENTS, [
            new RecordResult($this->prefix . 'ZZ', 'FV', 'ZZ', null, RecordState::Failed, findings: [RecordResult::entry('x', 'starý nález')]),
        ], false);

        $first = $this->runRecords();
        $this->assertSame([6, 0], [$first->created, $first->withFindings]);
        $this->assertSame(
            ['R1' => 'converted', 'R2' => 'converted', 'R3' => 'skipped', 'R4' => 'converted', 'R5' => 'converted', 'R6' => 'converted', 'R7' => 'converted'],
            $this->states(),
        );
        $heads = $this->heads();
        $this->assertSame(AreaState::Ready, $this->documentsArea()->state);

        // Změna rozhodnutí v odkazované mapě: doklad by dnes vznikl jinak — nález, cíl se nepřepisuje.
        $this->decideEntry(self::CC, $this->entries(self::CC)['B'], 'map', $this->prefix . 'A');
        // Dokud Střediska nejsou převedená podle nového rozhodnutí, krok Doklady čeká.
        $this->assertSame(AreaRuleException::STEP_LOCKED, $this->runRecords()->refused);
        $this->converter()->convertAll($this->source());
        $changed = $this->runRecords();
        $this->assertSame([0, 1], [$changed->created, $changed->withFindings]);
        $this->assertSame('changed', $this->states()['R6']);
        $result = $this->results()['R6'];
        $this->assertSame(
            ['records.changed: Záznam se ve zdroji převodu od převedení změnil — Převést záznamy jen zakládá, znovu ho postaví Přestavět z rozhodnutí.'],
            self::entriesOf($result),
        );
        $this->assertSame((int) $heads['R6']['id'], (int) $result['target_id']);
        $this->assertEquals($heads, $this->heads());
        $this->assertSame(AreaState::ToConvert, $this->documentsArea()->state);

        // Rozhodnutí zpět: otisk z převodu zůstal, doklad je zase převedený.
        $this->decideEntry(self::CC, $this->entries(self::CC)['B'], 'create');
        $this->converter()->convertAll($this->source());
        $this->runRecords();
        $this->assertSame('converted', $this->states()['R6']);
        $this->assertSame(AreaState::Ready, $this->documentsArea()->state);

        // Nový snímek: R1 má jinou cenu, R6 ve zdroji není. Mapy nejsou aktuální —
        // předchozí kroky nejsou hotové a běh se odmítne.
        $this->loadSnapshot('converter.sql', $this->r4Done() + [
            "(1,1,1,NULL,NULL,'Konzultace únor',2.000,500.00,'cz-120')" => "(1,1,1,NULL,NULL,'Konzultace únor',2.000,650.00,'cz-120')",
            "    (6,'{p}R6','2{yy}0001','FP','done',3,'2023-06-15',3,2,NULL,0,'Nákup materiálu'),\n" => '',
            "    (7,6,2,NULL,NULL,'Materiál',3.000,250.00,NULL),\n" => '',
        ]);
        $this->assertSame(AreaState::Stale, $this->documentsArea()->state);
        $this->assertSame(AreaRuleException::STEP_LOCKED, $this->runRecords()->refused);
        $this->refresh();

        $next = $this->runRecords();
        $this->assertNull($next->refused);
        $this->assertSame([6, 6, 0, 2], [$next->processed, $next->total, $next->created, $next->withFindings]);
        $states = $this->states();
        $this->assertSame(['changed', 'gone'], [$states['R1'], $states['R6']]);
        $this->assertSame(
            ['records.gone: Záznam ve zdroji dat je, ale zdroj převodu ho už nedodává.'],
            self::entriesOf($this->results()['R6']),
        );
        // Převod doklady nemaže ani nepřepisuje.
        $this->assertEquals($heads, $this->heads());
        $this->assertEqualsWithDelta(1210.0, (float) $this->heads()['R1']['total_amount'], 0.001);
        $this->assertArrayNotHasKey('ZZ', $states);
    }

    // ── Zkontrolovat ───────────────────────────────────────────────────────

    public function testCheckWritesNothingToTheDataSource(): void
    {
        $this->prepareDocuments();
        $before = [
            $this->rowCount(self::HEADS), $this->rowCount('docs_core_rows'), $this->rowCount(self::JOURNAL), $this->rowCount(self::COUNTERS),
            $this->rowCount(self::NUMBER_SERIES), $this->rowCount(self::VAT_REPORT_PERIODS), $this->rowCount(self::PERSONS),
        ];

        $result = $this->runRecords(check: true);
        $this->assertTrue($result->check);
        $this->assertSame([7, 7, 0, 2], [$result->processed, $result->total, $result->created, $result->withFindings]);
        $this->assertSame(
            ['R1' => 'ready', 'R2' => 'ready', 'R3' => 'skipped', 'R4' => 'blocked', 'R5' => 'unresolved', 'R6' => 'ready', 'R7' => 'ready'],
            $this->states(),
        );
        $this->assertSame($before, [
            $this->rowCount(self::HEADS), $this->rowCount('docs_core_rows'), $this->rowCount(self::JOURNAL), $this->rowCount(self::COUNTERS),
            $this->rowCount(self::NUMBER_SERIES), $this->rowCount(self::VAT_REPORT_PERIODS), $this->rowCount(self::PERSONS),
        ]);
        $this->assertSame([], $this->heads());
        foreach ($this->results() as $key => $row) {
            $this->assertNotNull($row['checked_at'], $key);
            $this->assertNull($row['converted_at'], $key);
            $this->assertNull($row['target_id'], $key);
        }
        // Poznámky jsou vidět už z kontroly.
        $this->assertStringStartsWith('numberOutsidePattern: ', self::entriesOf($this->results()['R7'], 'notes')[0]);
        // Kontrola oblast nepřevádí: záznamy dál čekají na Převést.
        $area = $this->documentsArea();
        $this->assertSame([AreaState::ToConvert, 4, 2], [$area->state, $area->operations(), $area->findings()]);
        $this->assertNotNull($area->records?->checkedAt);

        // Po převodu se kontrola převedených dokladů nedotkne, jen zapíše čas.
        $this->runRecords();
        $results = $this->results();
        $this->db->updateWhere(RecordStore::TABLE, ['checked_at' => null], '[source] = %i', $this->sourceId());
        $again = $this->runRecords(check: true);
        $this->assertSame([4, 0], [$again->of(RecordState::Converted), $again->created]);
        foreach ($this->results() as $key => $row) {
            $this->assertNotNull($row['checked_at'], $key);
            $this->assertSame([$results[$key]['state'], $results[$key]['target_id'], $results[$key]['fingerprint']], [$row['state'], $row['target_id'], $row['fingerprint']], $key);
            $this->assertEquals($results[$key]['converted_at'], $row['converted_at'], $key);
        }
    }

    public function testCheckFindsTheInstructionTheApplierWouldRefuse(): void
    {
        $this->prepareDocuments(replace: [",'cz-120')" => ',NULL)']);

        $result = $this->runRecords(check: true, filter: new RecordFilter(groups: ['FV'], to: '2023-12-31'));
        // Skupina a období zužují běh: R1, R3, R4.
        $this->assertSame(['R1' => 'failed', 'R3' => 'skipped', 'R4' => 'blocked'], $this->states());
        $this->assertSame(3, $result->processed);
        $this->assertSame('vat_code_missing', json_decode((string) $this->results()['R1']['findings'], true)[0]['code']);
        $this->assertSame([], $this->heads());
    }

    // ── stav oblasti a pravidla ────────────────────────────────────────────

    public function testAreaIsReadyAfterTheFullRunAndLocksAsTheLastOne(): void
    {
        $this->prepareDocuments(replace: $this->r4Done());
        $this->decidePerson('LONG', 'map', 'A');
        $source = $this->source();

        // Převod oblastí oblast záznamů nepřevádí — ani jednotlivě, ani Převést vše.
        $refused = $this->converter()->convert($source, self::AREA_DOCUMENTS);
        $this->assertSame(AreaRuleException::RECORDS_BY_JOB, $refused->refused);
        $this->assertNotContains(self::AREA_DOCUMENTS, array_map(static fn ($result): string => $result->area->id, $this->converter()->convertAll($source)));
        $this->assertSame([], $this->heads());

        // Hotovo nejde, dokud doklady nejsou převedené.
        $locks = new AreaLocks($this->db, $this->plan());
        try {
            $locks->lock($this->converter()->status($source), self::AREA_DOCUMENTS, self::USER);
            $this->fail('Oblast s nepřevedenými záznamy nejde zamknout.');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::NOT_READY, $e->rule);
        }

        $result = $this->runRecords();
        $this->assertTrue($result->isClean());
        $this->assertSame([6, 1], [$result->of(RecordState::Converted), $result->of(RecordState::Skipped)]);
        $area = $this->documentsArea();
        $this->assertSame([AreaState::Ready, 0, 0], [$area->state, $area->operations(), $area->findings()]);

        $locks->lock($this->converter()->status($source), self::AREA_DOCUMENTS, self::USER);
        $status = $this->converter()->status($source);
        $this->assertSame(AreaState::Done, $status->area(self::AREA_DOCUMENTS)?->state);
        $this->assertTrue($status->isDone());

        // Zamčená oblast, jejíž doklady v cíli chybí (Přestavět z rozhodnutí), čeká na Převést — a převést ji jde.
        $ids = array_map(static fn (array $head): int => (int) $head['id'], $this->heads());
        foreach (['economy_accbal_ledger', self::JOURNAL, 'docs_core_vat_recap', 'docs_core_rows'] as $table) {
            $this->db->deleteWhere($table, '[doc_head] IN %in', $ids);
        }
        $this->db->deleteWhere(self::HEADS, '[id] IN %in', $ids);
        $this->db->deleteWhere(RecordStore::TABLE, '[source] = %i', $this->sourceId());
        $this->db->deleteWhere(self::COUNTERS, '[number_series] IN %in', [$this->seriesId('fv'), $this->seriesId('fp')]);
        $this->assertSame(AreaState::LockedToConvert, $this->documentsArea()->state);
        $rebuilt = $this->runRecords();
        $this->assertSame([6, true], [$rebuilt->created, $rebuilt->isClean()]);
        $this->assertSame(AreaState::Done, $this->documentsArea()->state);
    }

    public function testRunIsRefusedWithoutItsPreconditions(): void
    {
        $this->prepareDocuments();
        $areas = new AreaStore($this->db);

        // Krok čeká na předchozí kroky.
        $areas->setLocked(self::AREA_ITEMS, false, self::USER);
        $status = $this->converter()->status($this->source());
        foreach ($status->steps as $step) {
            if ($step->step->id === 'documents') {
                $this->assertSame(StepState::Locked, $step->state);
            }
        }
        $this->assertSame(AreaRuleException::STEP_LOCKED, $this->runRecords()->refused);
        $this->assertSame(AreaRuleException::STEP_LOCKED, $this->runRecords(check: true)->refused);
        $areas->setLocked(self::AREA_ITEMS, true, self::USER);

        // Oblast bez způsobu.
        $this->openAreas(self::AREA_DOCUMENTS);
        $this->assertSame(AreaState::Undecided, $this->documentsArea()->state);
        $this->assertSame(AreaRuleException::NOT_SOURCE, $this->runRecords()->refused);
        $this->mode(self::AREA_DOCUMENTS, AreaMode::Source);

        // Konektor, který záznamy nedodává.
        $without = new ImportConnectors([TestSystemConnector::KIND => new WithoutMaps()]);
        $this->assertSame(AreaRuleException::RECORDS_NOT_SUPPORTED, $this->runRecords(connectors: $without)->refused);
        $this->assertSame(AreaState::Stale, $this->converter($without)->status($this->source())->area(self::AREA_DOCUMENTS)?->state);
        $this->assertNull($this->runRecords(check: true)->refused);

        // Oblast, která oblastí záznamů není.
        $this->expectException(AreaRuleException::class);
        $this->recordConverter()->run($this->source(), self::AREA_ITEMS);
    }

    // ── paměť a čas ─────────────────────────────────────────────────────────

    public function testThousandsOfRecordsKeepTheMemoryFlat(): void
    {
        $count = max(1, (int) (getenv('SHIPARD_IMPORT_RECORDS') ?: 600));
        $this->prepareDocuments(options: $this->generated($count));

        $progress = [];
        $memory = [];
        $result = $this->runRecords(
            filter: new RecordFilter(groups: ['UD']),
            progress: static function (int $done, ?int $total) use (&$progress, &$memory): void {
                $progress[] = $done;
                $memory[] = memory_get_usage();
            },
        );
        $this->assertSame([$count + 1, $count + 1, 0], [$result->processed, $result->created, $result->withFindings]);
        $this->assertSame($count + 1, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [source_kind] = %s AND [source_ref] LIKE %s', self::HEADS, self::KIND, $this->prefix . '%'));
        // Průběh po dávkách a na konci.
        $this->assertSame(intdiv($count + 1, 200) + 1, count($progress));
        $this->assertSame($count + 1, end($progress));
        // Paměť s počtem záznamů neroste: mezi první a poslední dávkou nejvýš o pár MB.
        if (count($memory) > 2) {
            $this->assertLessThan(8 * 1024 * 1024, $memory[count($memory) - 2] - $memory[0], 'paměť mezi dávkami roste');
        }
        // Měření pro člověka: jen při běhu s vyžádaným počtem záznamů.
        if (getenv('SHIPARD_IMPORT_RECORDS') !== false) {
            fwrite(STDERR, sprintf(
                "\n[records] %d dokladů: %.1f s (%.1f ms/doklad), paměť po první dávce %.1f MB, po poslední %.1f MB, špička procesu %.1f MB\n",
                $count + 1,
                $result->seconds,
                $result->seconds * 1000 / ($count + 1),
                ($memory[0] ?? 0) / 1048576,
                ($memory[max(0, count($memory) - 2)] ?? 0) / 1048576,
                $result->peakMemory / 1048576,
            ));
        }

        // Druhý běh tisíce dokladů jen porovná — nic nezakládá.
        $again = $this->runRecords(filter: new RecordFilter(groups: ['UD']));
        $this->assertSame([$count + 1, 0], [$again->of(RecordState::Converted), $again->created]);
    }

    // ── Jednotka z mapy jednotek (D139) ────────────────────────────────────

    /**
     * Řádek dokladu nese jednotku odkazem na mapu jednotek: převodník ho
     * vyhodnotí na id — vlastní jednotky zdroje založené převodem i výchozí
     * jednotky, na kterou je jednotka zdroje zmapovaná — a pokyn s id
     * projde aplikátorem.
     */
    public function testDocumentRowTakesItsUnitFromTheMapOfUnits(): void
    {
        $this->useUnitsMap();
        // Položka I1 (řádek faktury R1) je ve vlastní jednotce zdroje `os`.
        $this->prepareDocuments(replace: [
            "(1,'{p}I1','{p}I1','Konzultace',1,'{p}U',NULL)" => "(1,'{$this->prefix}I1','{$this->prefix}I1','Konzultace',1,'{$this->prefix}os',NULL)",
        ]);
        $own = $this->row(self::UNITS, 'code', $this->prefix . 'os');
        $default = $this->row(self::UNITS, 'code', $this->prefix . 'U');
        $this->assertSame([self::KIND, null], [$own['source_kind'] ?? null, $default['source_kind'] ?? null]);

        $result = $this->runRecords();
        $this->assertNull($result->refused);
        $states = $this->states();
        $this->assertSame(['converted', 'converted'], [$states['R1'], $states['R6']], implode(' | ', self::entriesOf($this->results()['R1'])));

        $unitOf = fn (string $key): int => (int) $this->db->fetchSingle(
            'SELECT [unit] FROM [docs_core_rows] WHERE [doc_head] = %i ORDER BY [id] LIMIT 1',
            (int) $this->heads()[$key]['id'],
        );
        // R1: položka I1 ve vlastní jednotce; R6: položka I2 v jednotce zmapované na výchozí.
        $this->assertSame([(int) $own['id'], (int) $default['id']], [$unitOf('R1'), $unitOf('R6')]);
    }

    // ── Faktura hotově ──────────────────────────────────────────────────────

    /**
     * D144: faktura zaplacená hotově nese pokladnu odkazem do mapy pokladen —
     * po vyhodnocení id pokladny, doklad se zaúčtuje na účet pokladny a do
     * saldokonta nejde. Pokladna v archivu (import historie) projde také.
     */
    public function testCashInvoiceTakesItsDeskFromTheMapOfDesks(): void
    {
        $this->useCashDesks();
        $this->prepareDocuments();
        $desk = fn (string $code): int => (int) $this->row(self::CASH_DESKS, 'code', $this->prefix . $code)['id'];
        $this->assertSame([40, 70], [(int) $this->row(self::CASH_DESKS, 'id', (string) $desk('K1'))['docState'], (int) $this->row(self::CASH_DESKS, 'id', (string) $desk('K2'))['docState']]);

        $result = $this->runRecords();
        $this->assertNull($result->refused);
        $states = $this->states();
        foreach (['R1', 'R6', 'R7'] as $key) {
            $this->assertSame('converted', $states[$key], $key . ': ' . implode(' | ', self::entriesOf($this->results()[$key])));
            $this->assertNull($this->results()[$key]['findings'], $key);
        }

        $heads = $this->heads();
        $cashAccount = (int) $this->row(self::ACCOUNTS, 'number', $this->account(WithCashDesks::CASH_ACCOUNT))['id'];
        // Hlavička: hotově (způsob úhrady 0) s pokladnou z mapy — R1 s pokladnou v archivu.
        $this->assertSame(
            ['R1' => [$desk('K2'), 0], 'R6' => [$desk('K1'), 0], 'R7' => [$desk('K1'), 0]],
            array_map(
                static fn (array $head): array => [(int) $head['cash_desk'], (int) $head['payment_method']],
                array_intersect_key($heads, ['R1' => 1, 'R6' => 1, 'R7' => 1]),
            ),
        );
        // Účetní doklad pokladnu nenese.
        $this->assertNull($heads['R2']['cash_desk']);
        foreach (['R1', 'R6', 'R7'] as $key) {
            $id = (int) $heads[$key]['id'];
            $this->assertSame(1, (int) $heads[$key]['accounting_state'], $key);
            $accounts = array_map(static fn (array $row): int => (int) $row['account'], $this->journal($id));
            // Protiúčet je účet pokladny — pohledávka ani závazek nevzniká.
            $this->assertContains($cashAccount, $accounts, $key);
            foreach ($this->journal($id) as $row) {
                $this->assertDoesNotMatchRegularExpression('/^(311|321)/', (string) $row['account_number'], $key);
            }
            $this->assertSame(0, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM [economy_accbal_ledger] WHERE [doc_head] = %i', $id), $key);
        }
    }

    /**
     * D144: Pokladny jsou volitelná oblast, faktura hotově ale pokladnu
     * potřebuje — pokladna „nepřevádět“ i nerozhodnutá je nevyřešený odkaz
     * a doklad nevznikne (bez pokladny by se nedal zaúčtovat).
     */
    public function testCashInvoiceOfADeskThatIsNotConvertedIsAFinding(): void
    {
        $this->useCashDesks();
        $this->prepareDocuments();
        $only = new RecordFilter(keys: [$this->prefix . 'R6']);
        $entry = fn (): array => $this->entries(self::AREA_CASH_DESKS)['K1'];

        // Pokladna se nepřevádí: Převést ji archivuje, odkaz faktury je nález.
        $this->decideEntry(self::AREA_CASH_DESKS, $entry(), 'skip');
        $this->convertClean(self::AREA_CASH_DESKS);
        $result = $this->runRecords(filter: $only);
        $this->assertNull($result->refused);
        $this->assertSame(['R6' => 'unresolved'], $this->states());
        $this->assertSame(
            ['records.unresolved: ' . $this->prefix . 'K1 se podle mapy Pokladny nepřevádí'],
            self::entriesOf($this->results()['R6']),
        );
        $this->assertSame('cashDesk', json_decode((string) $this->results()['R6']['findings'], true)[0]['path']);
        $this->assertSame([], $this->heads());

        // Pokladna čeká na rozhodnutí.
        $this->decideEntry(self::AREA_CASH_DESKS, $entry(), null);
        $this->runRecords(filter: $only);
        $this->assertSame(['R6' => 'unresolved'], $this->states());
        $this->assertSame(
            ['records.unresolved: ' . $this->prefix . 'K1 je v mapě Pokladny k rozhodnutí'],
            self::entriesOf($this->results()['R6']),
        );
        $this->assertSame([], $this->heads());

        // Rozhodnutí v mapě pokladen nález vyřeší: pokladna zpět „založit“ → Převést ji obnoví.
        $this->decideEntry(self::AREA_CASH_DESKS, $entry(), 'create');
        $this->convertClean(self::AREA_CASH_DESKS);
        $result = $this->runRecords(filter: $only);
        $this->assertSame([1, 0], [$result->created, $result->withFindings]);
        $this->assertSame(['R6' => 'converted'], $this->states());
        $this->assertSame(
            (int) $this->row(self::CASH_DESKS, 'code', $this->prefix . 'K1')['id'],
            (int) $this->heads()['R6']['cash_desk'],
        );
    }

    /** Celá oblast Pokladny „nepřevádí se“: faktura hotově je nález, faktura převodem projde. */
    public function testSkippedCashDesksAreAFindingOfTheCashInvoiceOnly(): void
    {
        $this->useCashDesks();
        $this->cashDesksMode = AreaMode::Skip;
        $this->prepareDocuments();
        $this->assertNull($this->row(self::CASH_DESKS, 'code', $this->prefix . 'K1'));

        $result = $this->runRecords(filter: new RecordFilter(keys: [$this->prefix . 'R6', $this->prefix . 'R2']));
        $this->assertNull($result->refused);
        $this->assertSame(['R2' => 'converted', 'R6' => 'unresolved'], $this->states());
        $this->assertSame(
            ['records.unresolved: ' . $this->prefix . 'K1 se podle mapy Pokladny nepřevádí'],
            self::entriesOf($this->results()['R6']),
        );
    }
}
