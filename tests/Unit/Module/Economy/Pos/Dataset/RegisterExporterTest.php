<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Dataset;

use Dibi\Connection;
use Dibi\Row;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Economy\Pos\Dataset\PosRegistersSection;
use Shipard\Module\Economy\Pos\Dataset\RegisterExporter;

/**
 * Export kas do sekce `posRegisters/` (#224 U6): kasa celá, pokladna
 * a položka kódem, skupiny a tlačítka v pořadí kasy; co odkázat nejde, se
 * nepřenáší a export varuje.
 */
class RegisterExporterTest extends TestCase
{
    /** @return array<string, TableDefinition> */
    private static function tables(): array
    {
        $tables = [];
        foreach ([
            'economy/pos/tables/economy_pos_registers.jsonc',
            'economy/pos/tables/economy_pos_groups.jsonc',
            'economy/pos/tables/economy_pos_buttons.jsonc',
            'economy/codebooks/tables/economy_codebooks_cash_desks.jsonc',
            'economy/items/tables/economy_items.jsonc',
        ] as $relPath) {
            $tables[basename($relPath, '.jsonc')] = TableDefinition::fromArray(
                JsoncParser::parseFile(dirname(__DIR__, 6) . '/modules/' . $relPath),
            );
        }
        return $tables;
    }

    private static function register(array $over): Row
    {
        return new Row($over + [
            'notice' => null, 'cash_desk' => 3, 'sort_order' => '0', 'pay_cash' => 1, 'pay_card' => 0,
            'show_payment_buttons' => 1, 'allow_item_search' => 1, 'allow_price_change' => 0,
            'receipt_print' => 'onRequest', 'receipt_width' => '80', 'open_drawer' => 0,
            'docState' => 40, 'docStateMain' => 2,
        ]);
    }

    /**
     * @param list<Row> $registers
     * @param array<int, list<Row>> $groups kasa → skupiny
     * @param list<Row> $buttons
     * @param list<string> $queries zachycené dotazy
     */
    private function db(array $registers, array $groups, array $buttons, array &$queries = []): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('fetchAll')->willReturnCallback(
            static function (string $sql, mixed ...$args) use ($registers, $groups, $buttons, &$queries): array {
                $queries[] = $sql;
                if (str_contains($sql, 'ORDER BY [code], [id]')) {
                    return $registers;
                }
                if ($args[0] === 'economy_pos_groups') {
                    return $groups[$args[2]] ?? [];
                }
                return array_values(array_filter(
                    $buttons,
                    static fn (Row $b): bool => in_array($b['button_group'], $args[2], true),
                ));
            },
        );
        $db->method('fetch')->willReturnCallback(static fn (string $sql, int $id): ?Row => match (true) {
            str_contains($sql, '[economy_codebooks_cash_desks]') => $id === 3 ? new Row(['code' => 'POK']) : new Row(['code' => '']),
            str_contains($sql, '[economy_items]') => match ($id) {
                7 => new Row(['code' => 'KAVA']),
                8 => new Row(['code' => 'ROHLIK']),
                default => new Row(['code' => null]),
            },
            default => null,
        });
        return $db;
    }

    public function testRegisterIsWrittenWholeWithGroupsAndButtonsInOrder(): void
    {
        $queries = [];
        $db = $this->db(
            [self::register(['id' => 5, 'code' => 'hlavni-kasa', 'name' => 'Hlavní kasa', 'pay_card' => 1, 'receipt_print' => 'always', 'open_drawer' => 1])],
            [5 => [new Row(['id' => 21, 'name' => 'Pečivo']), new Row(['id' => 20, 'name' => 'Nápoje'])]],
            [
                new Row(['id' => 101, 'button_group' => 20, 'item' => 7, 'label' => null, 'color' => 'blue', 'ask' => 'none']),
                new Row(['id' => 100, 'button_group' => 21, 'item' => 8, 'label' => ' Rohlík ', 'color' => 'gray', 'ask' => 'quantity']),
                new Row(['id' => 102, 'button_group' => 20, 'item' => 7, 'label' => '', 'color' => 'gray', 'ask' => 'none']),
            ],
            $queries,
        );

        $exporter = new RegisterExporter($db, self::tables());
        $records = $exporter->exportAll();

        $this->assertSame(PosRegistersSection::ID, $exporter->section());
        $this->assertCount(1, $records);
        $this->assertSame([5, 'hlavni-kasa'], [$records[0]->id, $records[0]->slug]);
        $this->assertSame(
            [
                'format'   => 'shpd.dataset.posRegister.v1',
                'register' => [
                    'code' => 'hlavni-kasa', 'name' => 'Hlavní kasa', 'notice' => null,
                    'cashDesk' => 'POK', 'state' => 'confirmed',
                    'sortOrder' => 0, 'payCash' => true, 'payCard' => true, 'showPaymentButtons' => true,
                    'allowItemSearch' => true, 'allowPriceChange' => false,
                    'receiptPrint' => 'always', 'receiptWidth' => 80, 'openDrawer' => true,
                ],
                'groups' => [
                    ['name' => 'Pečivo', 'buttons' => [['item' => 'ROHLIK', 'label' => 'Rohlík', 'ask' => 'quantity']]],
                    ['name' => 'Nápoje', 'buttons' => [['item' => 'KAVA', 'color' => 'blue'], ['item' => 'KAVA']]],
                ],
            ],
            $records[0]->data,
            'kasa celá; tlačítko bez vlastního textu, výchozí barvy a dotazu',
        );
        $this->assertSame([], $exporter->getWarnings());
        $this->assertStringContainsString('ORDER BY [code], [id]', $queries[0]);
        $this->assertStringContainsString('ORDER BY [order_pos], [id]', $queries[1]);
        $this->assertStringContainsString('ORDER BY [order_pos], [id]', $queries[2]);
    }

    public function testStateIsWrittenByNameAndEditTravelsAsConfirmed(): void
    {
        $states = [];
        foreach ([10 => 'draft', 40 => 'confirmed', 80 => 'confirmed', 70 => 'archived'] as $docState => $expected) {
            $db = $this->db([self::register(['id' => 5, 'code' => 'k', 'name' => 'K', 'docState' => $docState])], [], []);
            $record = (new RegisterExporter($db, self::tables()))->exportAll()[0];
            $states[$docState] = $record->data['register']['state'];
            $this->assertSame([], $record->data['groups']);
            $this->assertSame($expected, $states[$docState]);
        }
    }

    public function testWhatCannotBeReferencedIsLeftOutWithAWarning(): void
    {
        $db = $this->db(
            [
                self::register(['id' => 4, 'code' => null, 'name' => 'Bez kódu']),
                self::register(['id' => 5, 'code' => 'bar', 'name' => 'Bar']),
                self::register(['id' => 6, 'code' => 'terasa', 'name' => 'Terasa', 'cash_desk' => 9]),
            ],
            [5 => [new Row(['id' => 20, 'name' => 'Nápoje'])]],
            [
                new Row(['id' => 100, 'button_group' => 20, 'item' => 7, 'label' => null, 'color' => 'gray', 'ask' => 'none']),
                new Row(['id' => 101, 'button_group' => 20, 'item' => 55, 'label' => 'Bez kódu', 'color' => 'gray', 'ask' => 'none']),
            ],
        );

        $exporter = new RegisterExporter($db, self::tables());
        $records = $exporter->exportAll();

        $this->assertSame(['bar'], array_map(static fn ($r): string => $r->slug, $records));
        $this->assertSame([['item' => 'KAVA']], $records[0]->data['groups'][0]['buttons']);
        $this->assertSame(
            [
                'posRegisters: kasa #4 nemá kód — nepřenáší se (kód doplní ds-upgrade)',
                'posRegisters bar: tlačítko ve skupině „Nápoje“ míří na položku #55 bez kódu — nepřenáší se',
                'posRegisters terasa: pokladna kasy nemá kód — kasa se nepřenáší',
            ],
            $exporter->getWarnings(),
        );
    }

    public function testExportByIdsLimitsTheRegisters(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())->method('fetchAll')->willReturnCallback(function (string $sql, mixed ...$args): array {
            $this->assertStringContainsString('[id] IN %in', $sql);
            $this->assertSame([5, 6], $args[2]);
            return [];
        });

        $exporter = new RegisterExporter($db, self::tables());
        $this->assertSame([], $exporter->exportByIds([5, '6']));
        $this->assertSame([], $exporter->exportByIds([]), 'prázdný výběr se databáze neptá');
    }
}
