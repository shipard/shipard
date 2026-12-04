<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Items\ItemKinds;
use Shipard\Module\Economy\Items\ItemKindsSeed;

/**
 * Výchozí druh typu položky (#185 D108): živý systémový druh typu, jinak
 * živý druh typu s nejnižším id, jinak nic. Databázi tu nahrazuje výpočet
 * nad řádky podle parametrů dotazu; proti skutečné databázi pravidlo
 * ověřuje integrační `ItemKindsDefaultTest`.
 */
class ItemKindsTest extends TestCase
{
    /** @var list<array{sql: string, params: list<mixed>}> */
    private array $queries = [];

    /** @param list<array<string, mixed>> $kinds řádky `economy_items_kinds` */
    private function kinds(array $kinds, ?ItemKindsSeed $seed = null): ItemKinds
    {
        $this->queries = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturnCallback(
            function (string $sql, mixed ...$params) use ($kinds): mixed {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                [$itemType, $states] = $params;
                $systemCodes = $params[2] ?? [];

                $rows = array_values(array_filter(
                    $kinds,
                    static fn (array $row): bool => (int) $row['item_type'] === $itemType
                        && in_array((int) $row['docState'], $states, true),
                ));
                usort($rows, static function (array $a, array $b) use ($systemCodes): int {
                    $system = static fn (array $row): int
                        => (int) in_array((string) ($row['system_code'] ?? ''), $systemCodes, true);
                    return [$system($b), (int) $a['id']] <=> [$system($a), (int) $b['id']];
                });
                return $rows[0]['id'] ?? null;
            },
        );
        return new ItemKinds($db, $seed);
    }

    public function testLiveStatesAreConceptOkAndReadOnlyArchive(): void
    {
        $this->assertSame([10, 40, 80], ItemKinds::LIVE_STATES);
    }

    public function testLiveSystemKindOfTheTypeWinsOverAnOlderCustomKind(): void
    {
        $kinds = $this->kinds([
            ['id' => 3, 'item_type' => 2, 'system_code' => null, 'docState' => 40],
            ['id' => 8, 'item_type' => 2, 'system_code' => 'accounting', 'docState' => 40],
            ['id' => 1, 'item_type' => 0, 'system_code' => 'service', 'docState' => 40],
        ]);

        $this->assertSame(8, $kinds->defaultFor(2));
        $this->assertCount(1, $this->queries, 'jeden dotaz na volání');
        $this->assertSame([2, [10, 40, 80], ['accounting']], $this->queries[0]['params']);
        $this->assertStringContainsString('system_code IN %in', $this->queries[0]['sql']);
        $this->assertStringContainsString('id ASC LIMIT 1', $this->queries[0]['sql']);
    }

    public function testArchivedSystemKindGivesTheLiveKindOfTheTypeWithTheLowestId(): void
    {
        $kinds = $this->kinds([
            ['id' => 2, 'item_type' => 2, 'system_code' => 'accounting', 'docState' => 70],
            ['id' => 9, 'item_type' => 2, 'system_code' => null, 'docState' => 40],
            ['id' => 5, 'item_type' => 2, 'system_code' => null, 'docState' => 80],
            ['id' => 4, 'item_type' => 2, 'system_code' => null, 'docState' => 90],
        ]);

        $this->assertSame(5, $kinds->defaultFor(2));
    }

    public function testOnlyCustomKindsGiveTheLowestId(): void
    {
        $kinds = $this->kinds([
            ['id' => 12, 'item_type' => 0, 'system_code' => null, 'docState' => 40],
            ['id' => 11, 'item_type' => 0, 'system_code' => null, 'docState' => 10],
            ['id' => 10, 'item_type' => 1, 'system_code' => null, 'docState' => 40],
        ]);

        $this->assertSame(11, $kinds->defaultFor(0));
        $this->assertSame(10, $kinds->defaultFor(1));
    }

    public function testTypeWithoutALiveKindHasNoDefault(): void
    {
        $kinds = $this->kinds([
            ['id' => 1, 'item_type' => 2, 'system_code' => 'accounting', 'docState' => 90],
            ['id' => 2, 'item_type' => 2, 'system_code' => null, 'docState' => 70],
            ['id' => 3, 'item_type' => 0, 'system_code' => 'service', 'docState' => 40],
        ]);

        $this->assertNull($kinds->defaultFor(2));
        $this->assertNull($kinds->defaultFor(3));
    }

    public function testSystemKindMovedToAnotherTypeIsNotTheDefaultOfItsSeedType(): void
    {
        // Systémový druh `accounting`, kterému někdo změnil typ na službu.
        $kinds = $this->kinds([
            ['id' => 1, 'item_type' => 0, 'system_code' => 'accounting', 'docState' => 40],
            ['id' => 2, 'item_type' => 0, 'system_code' => 'service', 'docState' => 40],
            ['id' => 6, 'item_type' => 2, 'system_code' => null, 'docState' => 40],
        ]);

        $this->assertSame(6, $kinds->defaultFor(2), 'účetní položka nesmí dostat druh typu služba');
        $this->assertSame(2, $kinds->defaultFor(0), 'systémový druh typu, ne druh s nižším id');
    }

    public function testTypeTheSeedDoesNotKnowTakesTheLowestIdWithoutSystemCodes(): void
    {
        $kinds = $this->kinds([
            ['id' => 7, 'item_type' => 9, 'system_code' => null, 'docState' => 40],
        ]);

        $this->assertSame(7, $kinds->defaultFor(9));
        $this->assertSame([9, [10, 40, 80]], $this->queries[0]['params']);
        $this->assertStringNotContainsString('system_code', $this->queries[0]['sql']);
    }

    public function testSeedOfTheModuleNamesOneSystemKindPerType(): void
    {
        $seed = ItemKindsSeed::default();
        $this->assertNotNull($seed);

        $this->assertSame(['service'], $seed->codesForType(0));
        $this->assertSame(['stock'], $seed->codesForType(1));
        $this->assertSame(['accounting'], $seed->codesForType(2));
        $this->assertSame(['other'], $seed->codesForType(3));
        $this->assertSame([], $seed->codesForType(9));
        $this->assertSame(['service', 'stock', 'accounting', 'other'], $seed->codes());
    }
}
