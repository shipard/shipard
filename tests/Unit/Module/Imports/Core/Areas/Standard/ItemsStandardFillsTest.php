<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas\Standard;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Areas\Standard\ItemKindsFill;
use Shipard\Module\Imports\Core\Areas\Standard\StandardContext;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\Standard\StandardKeys;
use Shipard\Module\Imports\Core\Areas\Standard\UnitsFill;

/**
 * Plniče kroku Položky (#185 D105): `units` a `itemKinds` nad provisionery
 * modulů — `missing()` jen čte a hlásí totéž, co `fill()` doplní.
 */
final class ItemsStandardFillsTest extends TestCase
{
    /**
     * @param list<array<string, mixed>> $units
     * @param list<array<string, mixed>> $kinds
     */
    private function recordingDb(array $units = [], array $kinds = []): object
    {
        $store = new \stdClass();
        $store->tables = ['core_units' => $units, 'economy_items_kinds' => $kinds];
        $store->writes = 0;

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(
            static function (string $sql, mixed ...$params) use ($store): array {
                $table = str_contains($sql, 'core_units') ? 'core_units' : 'economy_items_kinds';
                $codes = array_map('strval', (array) ($params[0] ?? []));
                return array_values(array_filter(
                    $store->tables[$table],
                    static fn (array $row): bool => in_array((string) ($row['system_code'] ?? ''), $codes, true)
                        || in_array((string) ($row['code'] ?? ''), $codes, true),
                ));
            },
        );
        $db->method('insertRow')->willReturnCallback(
            static function (string $table, array $data) use ($store): int {
                $store->tables[$table][] = $data;
                $store->writes++;
                return count($store->tables[$table]);
            },
        );
        $store->db = $db;
        return $store;
    }

    public function testUnitsFillAddsMissingSystemUnits(): void
    {
        $store = $this->recordingDb(units: [['system_code' => 'pcs', 'name' => 'Kus', 'docState' => 80]]);
        $fill = new UnitsFill();
        $context = new StandardContext($store->db);

        $missing = $fill->missing($context);
        $this->assertNull($missing->blocked);
        $this->assertGreaterThan(0, $missing->count);
        $this->assertNotContains('pcs', $missing->keys, 'archivovaná jednotka nechybí');
        $this->assertContains('hr', $missing->keys);
        $this->assertSame(0, $store->writes, 'missing() jen čte');

        $this->assertSame($missing->count, $fill->fill($context));
        $this->assertTrue($fill->missing($context)->isSettled());
        $this->assertSame(0, $fill->fill($context), 'druhý běh nic');
        foreach ($store->tables['core_units'] as $row) {
            $this->assertArrayNotHasKey('source_kind', $row, 'řádky plniče nemají původ');
        }
    }

    public function testItemKindsFillAddsMissingSystemKinds(): void
    {
        $store = $this->recordingDb(kinds: [['system_code' => 'service', 'code' => 'service', 'name' => 'Služba']]);
        $fill = new ItemKindsFill();
        $context = new StandardContext($store->db);

        $missing = $fill->missing($context);
        $this->assertSame(['stock', 'accounting', 'other'], $missing->keys);
        $this->assertSame(3, $missing->count);
        $this->assertSame(0, $store->writes, 'missing() jen čte');

        $this->assertSame(3, $fill->fill($context));
        $this->assertTrue($fill->missing($context)->isSettled());
        $this->assertSame(0, $fill->fill($context), 'druhý běh nic');
        foreach ($store->tables['economy_items_kinds'] as $row) {
            $this->assertArrayNotHasKey('source_kind', $row, 'řádky plniče nemají původ');
        }
    }

    public function testItemKindsFillAddsSystemKindsNextToTheKindsOfTheSource(): void
    {
        // Režim podle kódu (#185 D108): druh téhož typu převedený ze zdroje
        // systémový druh nenahrazuje — ve „výchozí Shipardu“ vzniknou vždy.
        $store = $this->recordingDb(kinds: [
            ['system_code' => null, 'code' => 'prace', 'name' => 'Práce', 'item_type' => 0, 'docState' => 40],
            ['system_code' => null, 'code' => 'zbozi', 'name' => 'Zboží', 'item_type' => 1, 'docState' => 40],
            ['system_code' => null, 'code' => 'ucetni', 'name' => 'Účetní', 'item_type' => 2, 'docState' => 40],
        ]);
        $fill = new ItemKindsFill();
        $context = new StandardContext($store->db);

        $this->assertSame(['service', 'stock', 'accounting', 'other'], $fill->missing($context)->keys);
        $this->assertSame(4, $fill->fill($context));
        $this->assertTrue($fill->missing($context)->isSettled());
    }

    public function testItemKindsFillKeysAreTheCodesOfSystemKinds(): void
    {
        $fill = new ItemKindsFill();
        $this->assertInstanceOf(StandardKeys::class, $fill);

        // Klíče výchozích dat nezávisí na tom, co už v cíli je.
        $empty = new StandardContext($this->recordingDb()->db);
        $full = new StandardContext($this->recordingDb(kinds: [['system_code' => 'service', 'code' => 'service']])->db);
        $this->assertSame(['service', 'stock', 'accounting', 'other'], $fill->keys($empty));
        $this->assertSame($fill->keys($empty), $fill->keys($full));
    }

    public function testUnitsFillKeysAreTheCodesOfSystemUnits(): void
    {
        // Mapa jednotek (#185 D137): „založit“ na kód výchozí jednotky je konflikt.
        $fill = new UnitsFill();
        $this->assertInstanceOf(StandardKeys::class, $fill);

        $empty = new StandardContext($this->recordingDb()->db);
        $full = new StandardContext($this->recordingDb(units: [['system_code' => 'pcs', 'code' => 'pcs']])->db);
        $keys = $fill->keys($empty);
        $this->assertContains('pcs', $keys);
        $this->assertContains('hr_2', $keys);
        $this->assertSame($keys, $fill->keys($full), 'klíče výchozích dat nezávisí na tom, co už v cíli je');
        $this->assertSame($keys, $fill->missing($empty)->keys, 'v prázdné tabulce chybí právě klíče výchozích dat');
    }

    public function testRegistryNamesBothFillsWithTheirModules(): void
    {
        $fills = StandardFills::default();
        $this->assertInstanceOf(UnitsFill::class, $fills->get(StandardFills::UNITS));
        $this->assertInstanceOf(ItemKindsFill::class, $fills->get(StandardFills::ITEM_KINDS));
        $this->assertSame('core.units', StandardFills::MODULES[StandardFills::UNITS]);
        $this->assertSame('economy.items', StandardFills::MODULES[StandardFills::ITEM_KINDS]);
    }
}
