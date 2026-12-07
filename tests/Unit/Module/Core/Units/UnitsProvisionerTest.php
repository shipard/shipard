<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Units;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Core\Units\UnitsProvisioner;

/**
 * Seed systémových jednotek: čtecí `plan()` (#185 D105) hlásí totéž, co
 * `provision()` založí. Záznamový mock jako u provisionerů účtů.
 */
class UnitsProvisionerTest extends TestCase
{
    /** @param list<array<string, mixed>> $units */
    private function recordingDb(array $units = []): object
    {
        $store = new \stdClass();
        $store->units = $units;
        $store->queries = 0;

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(
            function (string $sql, mixed ...$params) use ($store): array {
                $this->assertStringContainsString('core_units', $sql);
                $store->queries++;
                // Jednotka drží kód seedu systémovým kódem, nebo svým kódem;
                // kolace sloupců nerozlišuje velikost písmen.
                $codes = array_map('strtolower', array_map('strval', (array) ($params[0] ?? [])));
                return array_values(array_filter(
                    $store->units,
                    static fn (array $row): bool => in_array(strtolower((string) ($row['system_code'] ?? '')), $codes, true)
                        || in_array(strtolower((string) ($row['code'] ?? '')), $codes, true),
                ));
            }
        );
        $db->method('insertRow')->willReturnCallback(
            function (string $table, array $data) use ($store): int {
                $this->assertSame('core_units', $table);
                $store->units[] = $data;
                return count($store->units);
            }
        );
        $store->db = $db;
        return $store;
    }

    private function provisioner(object $store): UnitsProvisioner
    {
        $provisioner = UnitsProvisioner::forDefaultSeed($store->db);
        $this->assertNotNull($provisioner);
        return $provisioner;
    }

    public function testEmptyTableMissesTheWholeSeed(): void
    {
        $store = $this->recordingDb();
        $provisioner = $this->provisioner($store);

        $plan = $provisioner->plan();
        $this->assertContains('pcs', $plan);
        $this->assertSame(1, $store->queries, 'plán čte tabulku jedním dotazem');
        $this->assertSame([], $store->units, 'plán nezapisuje');

        $result = $provisioner->provision();
        $this->assertSame(['created' => count($plan), 'existing' => 0], $result['units']);
        $this->assertSame($plan, array_column($store->units, 'system_code'));

        $piece = $store->units[array_search('pcs', $plan, true)];
        $this->assertSame('Kus', $piece['name']);
        $this->assertSame('ks', $piece['shortcut']);
        $this->assertSame(40, $piece['docState']);
        $this->assertSame(
            array_column($store->units, 'system_code'),
            array_column($store->units, 'code'),
            'systémová jednotka má kód rovný systémovému kódu (#185 D138)',
        );

        $this->assertSame([], $provisioner->plan(), 'druhý běh nemá co založit');
        $this->assertSame(['created' => 0, 'existing' => count($plan)], $provisioner->provision()['units']);
    }

    public function testPartlyFilledTableMissesOnlyTheRest(): void
    {
        $store = $this->recordingDb([
            ['system_code' => 'pcs', 'name' => 'Kusy po našem', 'docState' => 40],
            ['system_code' => null, 'name' => 'Paleta', 'docState' => 40],
        ]);
        $provisioner = $this->provisioner($store);

        $plan = $provisioner->plan();
        $this->assertNotContains('pcs', $plan);
        $this->assertContains('hr', $plan);

        $provisioner->provision();
        $this->assertSame('Kusy po našem', $store->units[0]['name'], 'existující jednotka se nemění');
    }

    public function testArchivedOrDeletedSystemUnitIsNotMissing(): void
    {
        $store = $this->recordingDb([
            ['system_code' => 'pcs', 'name' => 'Kus', 'docState' => 80],
            ['system_code' => 'hr', 'name' => 'Hodina', 'docState' => 90],
        ]);

        $plan = $this->provisioner($store)->plan();
        $this->assertNotContains('pcs', $plan);
        $this->assertNotContains('hr', $plan);
    }

    /** Kód seedu obsazený vlastní jednotkou: druhý řádek by porušil unikátní index kódu. */
    public function testSeedCodeHeldByTheCodeOfAnotherUnitIsNotMissing(): void
    {
        $store = $this->recordingDb([
            ['system_code' => null, 'code' => 'T', 'name' => 'Tucet', 'docState' => 40],
        ]);
        $provisioner = $this->provisioner($store);

        $this->assertNotContains('t', $provisioner->plan());
        $provisioner->provision();
        $this->assertNotContains('t', array_column($store->units, 'system_code'));
    }

    public function testCodesAreTheSystemCodesOfTheSeedWhateverTheTableHolds(): void
    {
        $store = $this->recordingDb([['system_code' => 'pcs', 'code' => 'pcs', 'name' => 'Kus', 'docState' => 40]]);
        $codes = $this->provisioner($store)->codes();

        $this->assertContains('pcs', $codes);
        $this->assertContains('hr_2', $codes);
        $this->assertSame(array_values(array_unique($codes)), $codes);
        $this->assertSame(0, $store->queries, 'klíče výchozích dat nečtou tabulku');
    }
}
