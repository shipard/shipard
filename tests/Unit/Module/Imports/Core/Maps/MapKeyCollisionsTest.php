<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Maps;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Maps\MapKeyCollision;
use Shipard\Module\Imports\Core\Maps\MapKeyCollisions;

/**
 * Společné klíče map nad jednou cílovou tabulkou (#185 D93): kolize je jen
 * mezi mapami se stejnou tabulkou, klíče se porovnávají přesně a obnova
 * jedné mapy porovnává jen dvojice s ní.
 */
class MapKeyCollisionsTest extends TestCase
{
    private const PERSONS = 'base_persons_persons';
    private const ACCOUNTS = 'economy_accounting_accounts';

    public function testSharedKeyOfTwoMapsOverOneTableIsACollision(): void
    {
        $collisions = MapKeyCollisions::find(
            ['ownPerson' => self::PERSONS, 'persons' => self::PERSONS],
            ['ownPerson' => ['1'], 'persons' => ['1', '2', '3']],
        );

        $this->assertSame(
            [['table' => self::PERSONS, 'maps' => ['ownPerson', 'persons'], 'keys' => ['1'], 'total' => 1]],
            $collisions,
        );
    }

    public function testSameKeyOverDifferentTablesIsFine(): void
    {
        $this->assertSame([], MapKeyCollisions::find(
            ['persons' => self::PERSONS, 'accounts' => self::ACCOUNTS],
            ['persons' => ['1', '321'], 'accounts' => ['321', '1']],
        ));
    }

    public function testMapsOverOneTableWithoutASharedKeyAreFine(): void
    {
        $this->assertSame([], MapKeyCollisions::find(
            ['ownPerson' => self::PERSONS, 'persons' => self::PERSONS],
            ['ownPerson' => ['1'], 'persons' => ['2', '3']],
        ));
        // Mapa bez hodnot nekoliduje s ničím.
        $this->assertSame([], MapKeyCollisions::find(
            ['ownPerson' => self::PERSONS, 'persons' => self::PERSONS],
            ['persons' => ['2', '3']],
        ));
    }

    public function testKeysAreComparedExactly(): void
    {
        // Sloupec klíče má binární collation: `A1` a `a1` jsou dvě hodnoty,
        // `01` není `1`.
        $this->assertSame([], MapKeyCollisions::find(
            ['a' => self::PERSONS, 'b' => self::PERSONS],
            ['a' => ['A1', '01'], 'b' => ['a1', '1']],
        ));
        // Číselný klíč z PHP pole (int) je týž klíč jako text.
        $this->assertCount(1, MapKeyCollisions::find(
            ['a' => self::PERSONS, 'b' => self::PERSONS],
            ['a' => [7], 'b' => ['7']],
        ));
    }

    public function testCollisionCarriesAtMostFiveKeysAndTheirCount(): void
    {
        $keys = array_map('strval', range(10, 21));
        $collisions = MapKeyCollisions::find(
            ['a' => self::PERSONS, 'b' => self::PERSONS],
            ['a' => $keys, 'b' => array_reverse($keys)],
        );

        $this->assertCount(1, $collisions);
        $this->assertSame(['10', '11', '12', '13', '14'], $collisions[0]['keys']);
        $this->assertSame(12, $collisions[0]['total']);
    }

    public function testEveryPairOfMapsOverTheTableIsReported(): void
    {
        $collisions = MapKeyCollisions::find(
            ['a' => self::PERSONS, 'b' => self::PERSONS, 'c' => self::PERSONS, 'd' => self::ACCOUNTS],
            ['a' => ['1', '2'], 'b' => ['2', '3'], 'c' => ['3', '1'], 'd' => ['1', '2', '3']],
        );

        $this->assertSame(
            [['a', 'b', ['2']], ['a', 'c', ['1']], ['b', 'c', ['3']]],
            array_map(static fn (array $c): array => [$c['maps'][0], $c['maps'][1], $c['keys']], $collisions),
        );
    }

    /**
     * Obnova jedné mapy (`--map`): její nové klíče proti uloženým položkám
     * ostatních map — ostatní mapy se mezi sebou neporovnávají.
     */
    public function testSingleMapRefreshComparesOnlyPairsWithThatMap(): void
    {
        $tables = ['ownPerson' => self::PERSONS, 'archive' => self::PERSONS, 'persons' => self::PERSONS];
        $keys = ['ownPerson' => ['1', '9'], 'archive' => ['9'], 'persons' => ['1', '2']];

        $collisions = MapKeyCollisions::find($tables, $keys, 'persons');

        $this->assertSame(
            [['table' => self::PERSONS, 'maps' => ['ownPerson', 'persons'], 'keys' => ['1'], 'total' => 1]],
            $collisions,
        );
        $this->assertSame([], MapKeyCollisions::find($tables, ['persons' => ['2']] + $keys, 'persons'));
    }

    public function testExceptionNamesTheMapsAndKeys(): void
    {
        $exception = new MapKeyCollision([
            ['table' => self::PERSONS, 'maps' => ['ownPerson', 'persons'], 'keys' => ['1'], 'total' => 1],
            ['table' => self::ACCOUNTS, 'maps' => ['a', 'b'], 'keys' => ['10', '11', '12', '13', '14'], 'total' => 12],
        ]);

        $this->assertInstanceOf(\LogicException::class, $exception);
        $this->assertSame(
            'The connector put the value 1 into both maps ownPerson and persons over the same table base_persons_persons — that is a connector error.'
            . ' The connector put the value 10, 11, 12, 13, 14 … (+7) into both maps a and b over the same table economy_accounting_accounts — that is a connector error.',
            $exception->getMessage(),
        );
        $this->assertSame($exception->getMessage(), $exception->describe(null));
    }
}
