<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Module\Imports\Core\Areas\Records\RecordResult;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Areas\Records\RecordStore;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Výsledky převodu po záznamech nad skutečnou tabulkou (#185 D117, task
 * import-records U4): zápis, časy kontroly a převodu, agregace pro stav
 * oblasti a přehled nálezů. Řádky patří smyšlenému zdroji převodu a po
 * testu se smažou.
 */
class RecordStoreTest extends IntegrationTestCase
{
    private const AREA = 'documents';

    private int $source = 0;
    private RecordStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->tables[RecordStore::TABLE])) {
            $this->markTestSkipped('Zdroj dat nemá tabulku výsledků převodu (doplněk imports.core + ds-upgrade).');
        }
        $this->source = random_int(900_000_000, 999_999_999);
        $this->store = new RecordStore($this->db);
    }

    protected function onTearDown(): void
    {
        if ($this->source !== 0) {
            $this->db->deleteWhere(RecordStore::TABLE, '[source] = %i', $this->source);
        }
    }

    public function testCheckThenConvertKeepsOneRowPerRecordWithBothTimes(): void
    {
        $checked = new \DateTimeImmutable('2026-12-01 10:00:00');
        $converted = new \DateTimeImmutable('2026-12-01 11:00:00');

        $this->store->save($this->source, self::AREA, [
            new RecordResult('D-1', 'invoicesOut', 'FV-0001', '2026-03-01', RecordState::Ready),
            new RecordResult('D-2', 'invoicesOut', 'FV-0002', '2026-03-02', RecordState::Failed, findings: [
                RecordResult::entry('vat_code_missing', 'Chybí kód DPH', 'rows.0.vat.code'),
            ]),
        ], true, $checked);

        $known = $this->store->known($this->source, self::AREA);
        $this->assertSame(['D-1', 'D-2'], array_keys($known));
        $this->assertSame(RecordState::Ready, $known['D-1']['state']);
        $this->assertNull($known['D-1']['targetId']);
        $this->assertNull($known['D-1']['fingerprint']);
        $this->assertSame('FV-0002', $known['D-2']['label']);
        $this->assertSame('invoicesOut', $known['D-2']['group']);

        $times = $this->store->times($this->source, self::AREA);
        $this->assertSame('2026-12-01 10:00:00', $times['checkedAt']?->format('Y-m-d H:i:s'));
        $this->assertNull($times['convertedAt']);

        // Převod: týž záznam, jiný stav — řádek se přepíše, čas kontroly zůstává.
        $fingerprint = hash('sha256', 'D-1');
        $this->store->save($this->source, self::AREA, [
            new RecordResult('D-1', 'invoicesOut', 'FV-0001', '2026-03-01', RecordState::Converted, 501, $fingerprint, notes: [
                RecordResult::entry('numberOutsidePattern', 'Číslo neodpovídá vzorci řady'),
            ]),
        ], false, $converted);

        $rows = $this->rows();
        $this->assertCount(2, $rows);
        $this->assertSame('converted', $rows['D-1']['state']);
        $this->assertSame(501, (int) $rows['D-1']['target_id']);
        $this->assertSame($fingerprint, $rows['D-1']['fingerprint']);
        $this->assertNull($rows['D-1']['findings']);
        $this->assertSame(
            [['code' => 'numberOutsidePattern', 'path' => '', 'message' => 'Číslo neodpovídá vzorci řady']],
            RecordStore::decode($rows['D-1']['notes']),
        );
        $this->assertStringStartsWith('2026-12-01', (string) $rows['D-1']['checked_at']);
        $this->assertStringContainsString('11:00:00', (string) $rows['D-1']['converted_at']);
        $this->assertStringContainsString('10:00:00', (string) $rows['D-1']['created']);
        // Selhaný záznam převod nerazítkuje.
        $this->assertNull($rows['D-2']['converted_at']);

        $times = $this->store->times($this->source, self::AREA);
        $this->assertSame('2026-12-01 11:00:00', $times['convertedAt']?->format('Y-m-d H:i:s'));
    }

    public function testMarkCheckedTouchesOnlyTheTimeAndDropRemovesRows(): void
    {
        $this->store->save($this->source, self::AREA, [
            new RecordResult('D-1', 'invoicesOut', 'FV-0001', null, RecordState::Converted, 501, hash('sha256', 'a')),
            new RecordResult('D-2', 'invoicesOut', 'FV-0002', null, RecordState::Unresolved, findings: [
                RecordResult::entry('records.unresolved', 'Osoba není rozhodnutá', 'customer.ref'),
            ]),
        ], false, new \DateTimeImmutable('2026-12-01 09:00:00'));

        $this->store->markChecked($this->source, self::AREA, ['D-1'], new \DateTimeImmutable('2026-12-02 08:00:00'));
        $rows = $this->rows();
        $this->assertStringStartsWith('2026-12-02', (string) $rows['D-1']['checked_at']);
        $this->assertSame('converted', $rows['D-1']['state']);
        $this->assertNull($rows['D-2']['checked_at']);

        $this->store->drop($this->source, self::AREA, ['D-2', 'neznámý']);
        $this->assertSame(['D-1'], array_keys($this->rows()));
        // Prázdný seznam nic nedělá.
        $this->store->drop($this->source, self::AREA, []);
        $this->store->markChecked($this->source, self::AREA, []);
        $this->assertSame(['D-1'], array_keys($this->rows()));
    }

    public function testCountsAndFindingSummaryAggregateTheArea(): void
    {
        $accounting = [RecordResult::entry('records.accountingError', 'Účet 311 nenalezen')];
        $missingVat = static fn (int $row): array => [RecordResult::entry('vat_code_missing', "Řádek {$row}: chybí kód DPH", "rows.{$row}.vat.code")];
        $this->store->save($this->source, self::AREA, [
            new RecordResult('D-1', 'invoicesOut', 'FV-0001', null, RecordState::Converted, 501, hash('sha256', '1')),
            new RecordResult('D-2', 'invoicesOut', 'FV-0002', null, RecordState::Converted, 502, hash('sha256', '2'), $accounting),
            new RecordResult('D-3', 'invoicesOut', 'FV-0003', null, RecordState::Failed, findings: $missingVat(0)),
            new RecordResult('D-4', 'invoicesOut', 'FV-0004', null, RecordState::Failed, findings: $missingVat(2)),
            new RecordResult('D-5', 'invoicesIn', 'FP-0001', null, RecordState::Skipped),
            new RecordResult('D-6', 'invoicesIn', 'FP-0002', null, RecordState::Gone, 503),
        ], false);
        // Jiná oblast a jiný zdroj se do agregace nepletou.
        $this->store->save($this->source, 'other', [new RecordResult('X-1', 'g', 'X', null, RecordState::Failed)], false);

        $counts = $this->store->counts($this->source, self::AREA);
        $this->assertSame(6, $counts->total());
        $this->assertSame(2, $counts->of(RecordState::Converted));
        $this->assertSame(1, $counts->convertedClean());
        $this->assertSame(2, $counts->settled());
        $this->assertSame(4, $counts->findings());
        $this->assertSame(1, $counts->findings('invoicesIn'));
        $this->assertSame(['invoicesIn', 'invoicesOut'], $counts->groups());
        $this->assertSame(0, $this->store->counts($this->source + 1, self::AREA)->total());

        $summary = $this->store->findingSummary($this->source, self::AREA);
        $byCode = [];
        foreach ($summary as $line) {
            $byCode[$line['state']->value . '/' . $line['group'] . '/' . $line['code']] = $line;
        }
        $this->assertSame(
            ['failed/invoicesOut/vat_code_missing', 'converted/invoicesOut/records.accountingError', 'gone/invoicesIn/'],
            array_keys($byCode),
        );
        $this->assertSame(2, $byCode['failed/invoicesOut/vat_code_missing']['count']);
        $this->assertSame('FV-0003', $byCode['failed/invoicesOut/vat_code_missing']['label']);
        $this->assertSame('Řádek 0: chybí kód DPH', $byCode['failed/invoicesOut/vat_code_missing']['message']);
        $this->assertSame('Účet 311 nenalezen', $byCode['converted/invoicesOut/records.accountingError']['message']);
        $this->assertSame('', $byCode['gone/invoicesIn/']['message']);
    }

    /** @return array<string, array<string, mixed>> klíč záznamu → řádek */
    private function rows(): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [source] = %i AND [area] = %s ORDER BY [source_key]', RecordStore::TABLE, $this->source, self::AREA) as $row) {
            $rows[(string) $row['source_key']] = $row;
        }
        return $rows;
    }
}
