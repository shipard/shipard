<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Items\ItemKindsProvisioner;

/**
 * Seed systémových druhů položek: čtecí `plan()` (#185 D105) hlásí totéž,
 * co `provision()` založí, druh vzniká i s kódem a kód držený jiným druhem
 * se nezakládá podruhé.
 */
class ItemKindsProvisionerTest extends TestCase
{
    private const CODES = ['service', 'stock', 'accounting', 'other'];

    /** @param list<array<string, mixed>> $kinds */
    private function recordingDb(array $kinds = []): object
    {
        $store = new \stdClass();
        $store->kinds = $kinds;
        $store->queries = 0;

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(
            function (string $sql, mixed ...$params) use ($store): array {
                $this->assertStringContainsString('economy_items_kinds', $sql);
                $store->queries++;
                // Kolace sloupců velikost písmen nerozlišuje.
                $codes = array_map('strtolower', array_map('strval', (array) ($params[0] ?? [])));
                return array_values(array_filter(
                    $store->kinds,
                    static fn (array $row): bool => in_array(strtolower((string) ($row['system_code'] ?? '')), $codes, true)
                        || in_array(strtolower((string) ($row['code'] ?? '')), $codes, true),
                ));
            }
        );
        $db->method('insertRow')->willReturnCallback(
            function (string $table, array $data) use ($store): int {
                $this->assertSame('economy_items_kinds', $table);
                $store->kinds[] = $data;
                return count($store->kinds);
            }
        );
        $store->db = $db;
        return $store;
    }

    private function provisioner(object $store): ItemKindsProvisioner
    {
        $provisioner = ItemKindsProvisioner::forDefaultSeed($store->db);
        $this->assertNotNull($provisioner);
        return $provisioner;
    }

    public function testSeedCodesAreTheSystemKinds(): void
    {
        $this->assertSame(self::CODES, $this->provisioner($this->recordingDb())->codes());
    }

    public function testEmptyTableMissesAllKindsAndCreatesThemWithCode(): void
    {
        $store = $this->recordingDb();
        $provisioner = $this->provisioner($store);

        $this->assertSame(self::CODES, $provisioner->plan());
        $this->assertSame(1, $store->queries, 'plán čte tabulku jedním dotazem');
        $this->assertSame([], $store->kinds, 'plán nezapisuje');

        $this->assertSame(['created' => 4, 'existing' => 0], $provisioner->provision()['kinds']);
        $this->assertSame(self::CODES, array_column($store->kinds, 'system_code'));
        $this->assertSame(self::CODES, array_column($store->kinds, 'code'), 'kód = systémový kód');
        $this->assertSame([0, 1, 2, 3], array_column($store->kinds, 'item_type'));
        $this->assertSame('Účetní položka', $store->kinds[2]['name']);

        $this->assertSame([], $provisioner->plan(), 'druhý běh nemá co založit');
        $this->assertSame(['created' => 0, 'existing' => 4], $provisioner->provision()['kinds']);
    }

    public function testPartlyFilledTableMissesOnlyTheRest(): void
    {
        $store = $this->recordingDb([
            ['system_code' => 'service', 'code' => 'service', 'name' => 'Naše služby', 'docState' => 40],
            ['system_code' => null, 'code' => 'konzultace-it', 'name' => 'Konzultace IT', 'docState' => 40],
        ]);
        $provisioner = $this->provisioner($store);

        $this->assertSame(['stock', 'accounting', 'other'], $provisioner->plan());
        $this->assertSame(['created' => 3, 'existing' => 1], $provisioner->provision()['kinds']);
        $this->assertSame('Naše služby', $store->kinds[0]['name'], 'existující druh se nemění');
    }

    public function testArchivedOrDeletedSystemKindIsNotMissing(): void
    {
        $store = $this->recordingDb([
            ['system_code' => 'service', 'code' => 'service', 'docState' => 80],
            ['system_code' => 'stock', 'code' => null, 'docState' => 90],
        ]);

        $this->assertSame(['accounting', 'other'], $this->provisioner($store)->plan());
    }

    public function testCodeHeldByAnotherKindIsNotCreatedAgain(): void
    {
        // Druh převzatý převodem (typ zdroje `service` založený ze zdroje).
        $store = $this->recordingDb([
            ['system_code' => null, 'code' => 'Service', 'name' => 'Služby ze zdroje', 'source_kind' => 'import.testSystem', 'docState' => 40],
        ]);
        $provisioner = $this->provisioner($store);

        $this->assertSame(['stock', 'accounting', 'other'], $provisioner->plan());
        $provisioner->provision();
        $this->assertCount(4, $store->kinds);
        $this->assertNotContains('service', array_column($store->kinds, 'system_code'));
    }
}
