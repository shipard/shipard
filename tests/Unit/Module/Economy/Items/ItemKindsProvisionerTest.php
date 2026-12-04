<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Items\ItemKindsProvisioner;
use Shipard\Module\Economy\Items\ItemKindsRule;

/**
 * Seed systémových druhů položek: čtecí `plan()` (#185 D105) hlásí totéž,
 * co `provision()` založí, druh vzniká i s kódem a kód držený jiným druhem
 * se nezakládá podruhé. Dva režimy (#185 D108): podle kódu (plnič převodu)
 * a podle typu položky (`ds-upgrade`, výchozí) — systémový druh jen pro typ,
 * který žádný druh mimo koš nemá.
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
                if (str_contains($sql, 'DISTINCT item_type')) {
                    // Typy s druhem mimo koš.
                    $this->assertSame([90], $params);
                    $types = [];
                    foreach ($store->kinds as $row) {
                        if ((int) ($row['docState'] ?? 40) !== 90) {
                            $types[(int) $row['item_type']] = ['item_type' => (int) $row['item_type']];
                        }
                    }
                    return array_values($types);
                }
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

    public function testByCodeEmptyTableMissesAllKindsAndCreatesThemWithCode(): void
    {
        $store = $this->recordingDb();
        $provisioner = $this->provisioner($store);

        $this->assertSame(self::CODES, $provisioner->plan(ItemKindsRule::ByCode));
        $this->assertSame(1, $store->queries, 'plán čte tabulku jedním dotazem');
        $this->assertSame([], $store->kinds, 'plán nezapisuje');

        $this->assertSame(['created' => 4, 'existing' => 0], $provisioner->provision(ItemKindsRule::ByCode)['kinds']);
        $this->assertSame(self::CODES, array_column($store->kinds, 'system_code'));
        $this->assertSame(self::CODES, array_column($store->kinds, 'code'), 'kód = systémový kód');
        $this->assertSame([0, 1, 2, 3], array_column($store->kinds, 'item_type'));
        $this->assertSame('Účetní položka', $store->kinds[2]['name']);

        $this->assertSame([], $provisioner->plan(ItemKindsRule::ByCode), 'druhý běh nemá co založit');
        $this->assertSame(['created' => 0, 'existing' => 4], $provisioner->provision(ItemKindsRule::ByCode)['kinds']);
    }

    public function testByCodePartlyFilledTableMissesOnlyTheRest(): void
    {
        $store = $this->recordingDb([
            ['system_code' => 'service', 'code' => 'service', 'name' => 'Naše služby', 'docState' => 40],
            ['system_code' => null, 'code' => 'konzultace-it', 'name' => 'Konzultace IT', 'docState' => 40],
        ]);
        $provisioner = $this->provisioner($store);

        $this->assertSame(['stock', 'accounting', 'other'], $provisioner->plan(ItemKindsRule::ByCode));
        $this->assertSame(['created' => 3, 'existing' => 1], $provisioner->provision(ItemKindsRule::ByCode)['kinds']);
        $this->assertSame('Naše služby', $store->kinds[0]['name'], 'existující druh se nemění');
    }

    public function testByCodeArchivedOrDeletedSystemKindIsNotMissing(): void
    {
        $store = $this->recordingDb([
            ['system_code' => 'service', 'code' => 'service', 'docState' => 80],
            ['system_code' => 'stock', 'code' => null, 'docState' => 90],
        ]);

        $this->assertSame(['accounting', 'other'], $this->provisioner($store)->plan(ItemKindsRule::ByCode));
    }

    public function testByCodeCodeHeldByAnotherKindIsNotCreatedAgain(): void
    {
        // Druh převzatý převodem (typ zdroje `service` založený ze zdroje).
        $store = $this->recordingDb([
            ['system_code' => null, 'code' => 'Service', 'name' => 'Služby ze zdroje', 'source_kind' => 'import.testSystem', 'docState' => 40],
        ]);
        $provisioner = $this->provisioner($store);

        $this->assertSame(['stock', 'accounting', 'other'], $provisioner->plan(ItemKindsRule::ByCode));
        $provisioner->provision(ItemKindsRule::ByCode);
        $this->assertCount(4, $store->kinds);
        $this->assertNotContains('service', array_column($store->kinds, 'system_code'));
    }

    // ── Podle typu položky (#185 D108) — výchozí režim, `ds-upgrade` ──────

    public function testByTypeIsTheDefaultRule(): void
    {
        $custom = [['system_code' => null, 'code' => 'sluzby', 'item_type' => 0, 'docState' => 40]];

        $this->assertSame(['stock', 'accounting', 'other'], $this->provisioner($this->recordingDb($custom))->plan());
        $this->assertSame(
            ['created' => 3, 'existing' => 1],
            $this->provisioner($this->recordingDb($custom))->provision()['kinds'],
        );
    }

    public function testByTypeEmptyTableCreatesAllFourKinds(): void
    {
        $store = $this->recordingDb();
        $provisioner = $this->provisioner($store);

        $this->assertSame(self::CODES, $provisioner->plan(ItemKindsRule::ByType));
        $this->assertSame(2, $store->queries, 'kódy a obsazené typy — dva dotazy');
        $this->assertSame([], $store->kinds, 'plán nezapisuje');

        $this->assertSame(['created' => 4, 'existing' => 0], $provisioner->provision(ItemKindsRule::ByType)['kinds']);
        $this->assertSame(self::CODES, array_column($store->kinds, 'code'));

        $store->queries = 0;
        $this->assertSame([], $provisioner->plan(ItemKindsRule::ByType), 'druhý běh nemá co založit');
        $this->assertSame(1, $store->queries, 'nic nechybí podle kódu — na typy se neptá');
        $this->assertSame(['created' => 0, 'existing' => 4], $provisioner->provision(ItemKindsRule::ByType)['kinds']);
    }

    public function testByTypeCustomKindsOfThreeTypesLeaveOnlyOther(): void
    {
        // Druhy převedené ze zdroje: typy 0, 1, 2 mají druh, žádný systémový.
        $store = $this->recordingDb([
            ['system_code' => null, 'code' => 'prace', 'name' => 'Práce', 'item_type' => 0, 'docState' => 40],
            ['system_code' => null, 'code' => 'zbozi', 'name' => 'Zboží', 'item_type' => 1, 'docState' => 40],
            ['system_code' => null, 'code' => 'ucetni', 'name' => 'Účetní', 'item_type' => 2, 'docState' => 40],
        ]);
        $provisioner = $this->provisioner($store);

        $this->assertSame(['other'], $provisioner->plan(ItemKindsRule::ByType));
        $this->assertSame(['created' => 1, 'existing' => 3], $provisioner->provision(ItemKindsRule::ByType)['kinds']);
        $this->assertCount(4, $store->kinds);
        $this->assertSame('other', $store->kinds[3]['system_code']);
        $this->assertSame(3, $store->kinds[3]['item_type']);

        $this->assertSame([], $provisioner->plan(ItemKindsRule::ByType), 'druhý běh nic');
        $this->assertSame(['created' => 0, 'existing' => 4], $provisioner->provision(ItemKindsRule::ByType)['kinds']);

        // Plnič převodu nad týmiž druhy systémové druhy zakládá.
        $this->assertSame(
            ['service', 'stock', 'accounting'],
            $this->provisioner($this->recordingDb(array_slice($store->kinds, 0, 4)))->plan(ItemKindsRule::ByCode),
        );
    }

    public function testByTypeArchivedKindHoldsItsTypeAndDeletedDoesNot(): void
    {
        $store = $this->recordingDb([
            ['system_code' => null, 'code' => 'prace', 'item_type' => 0, 'docState' => 80],
            ['system_code' => null, 'code' => 'zbozi', 'item_type' => 1, 'docState' => 90],
        ]);
        $provisioner = $this->provisioner($store);

        $this->assertSame(['stock', 'accounting', 'other'], $provisioner->plan(ItemKindsRule::ByType));
        $provisioner->provision(ItemKindsRule::ByType);
        $this->assertSame(
            [null, null, 'stock', 'accounting', 'other'],
            array_column($store->kinds, 'system_code'),
        );
    }

    public function testByTypeDeletedSystemKindIsNotCreatedAgain(): void
    {
        // Systémový druh v koši typ neobsazuje, ale znovu se nezakládá.
        $store = $this->recordingDb([
            ['system_code' => 'service', 'code' => 'service', 'item_type' => 0, 'docState' => 90],
        ]);
        $provisioner = $this->provisioner($store);

        $this->assertSame(['stock', 'accounting', 'other'], $provisioner->plan(ItemKindsRule::ByType));
        $this->assertSame(['created' => 3, 'existing' => 1], $provisioner->provision(ItemKindsRule::ByType)['kinds']);
    }

    public function testByTypeKindCreatedInTheRunHoldsItsTypeForTheNextSeedEntry(): void
    {
        $seedFile = tempnam(sys_get_temp_dir(), 'kinds-seed');
        file_put_contents($seedFile, json_encode([
            ['system_code' => 'service', 'name' => 'Service', 'item_type' => 0],
            ['system_code' => 'labour', 'name' => 'Labour', 'item_type' => 0],
            ['system_code' => 'other', 'name' => 'Other', 'item_type' => 3],
        ]));
        try {
            $store = $this->recordingDb();
            $provisioner = new ItemKindsProvisioner($store->db, $seedFile);

            $this->assertSame(['service', 'other'], $provisioner->plan(ItemKindsRule::ByType));
            $this->assertSame(['created' => 2, 'existing' => 1], $provisioner->provision(ItemKindsRule::ByType)['kinds']);
            $this->assertSame(['service', 'other'], array_column($store->kinds, 'system_code'));

            // Podle kódu vzniknou všechny tři.
            $byCode = $this->recordingDb();
            $this->assertSame(
                ['created' => 3, 'existing' => 0],
                (new ItemKindsProvisioner($byCode->db, $seedFile))->provision(ItemKindsRule::ByCode)['kinds'],
            );
        } finally {
            unlink($seedFile);
        }
    }

    public function testPlanSaysExactlyWhatProvisionCreates(): void
    {
        $tables = [
            [],
            [['system_code' => null, 'code' => 'prace', 'item_type' => 0, 'docState' => 40]],
            [['system_code' => null, 'code' => 'Stock', 'item_type' => 3, 'docState' => 40]],
            [['system_code' => 'accounting', 'code' => 'accounting', 'item_type' => 2, 'docState' => 90]],
        ];
        foreach ([ItemKindsRule::ByType, ItemKindsRule::ByCode] as $rule) {
            foreach ($tables as $kinds) {
                $store = $this->recordingDb($kinds);
                $provisioner = $this->provisioner($store);
                $plan = $provisioner->plan($rule);
                $provisioner->provision($rule);
                $this->assertSame(
                    $plan,
                    array_column(array_slice($store->kinds, count($kinds)), 'system_code'),
                    $rule->name . ': ' . json_encode($kinds),
                );
            }
        }
    }
}
