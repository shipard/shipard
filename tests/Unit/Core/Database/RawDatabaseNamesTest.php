<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Database;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DatabaseManager;
use Shipard\Core\Database\RawDatabaseNames;

class RawDatabaseNamesTest extends TestCase
{
    private const DB = 'abcd_efgh_ijkl_mnop';

    public function testNameCarriesOnlyTheSnapshotNumber(): void
    {
        $this->assertSame('abcd_efgh_ijkl_mnop__raw_7', RawDatabaseNames::nameFor(self::DB, 7));
        $this->assertSame('abcd_efgh_ijkl_mnop__raw_', RawDatabaseNames::prefixOf(self::DB));
        // Název databáze MariaDB má nejvýš 64 znaků.
        $this->assertLessThanOrEqual(64, strlen(RawDatabaseNames::nameFor(self::DB, PHP_INT_MAX)));
    }

    public function testNumberMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RawDatabaseNames::nameFor(self::DB, 0);
    }

    public function testBelongsToMatchesPrefixAndDigitsOnly(): void
    {
        $this->assertTrue(RawDatabaseNames::belongsTo('abcd_efgh_ijkl_mnop__raw_1', self::DB));
        $this->assertTrue(RawDatabaseNames::belongsTo('abcd_efgh_ijkl_mnop__raw_1234', self::DB));

        $this->assertFalse(RawDatabaseNames::belongsTo(self::DB, self::DB), 'databáze zdroje dat sama');
        $this->assertFalse(RawDatabaseNames::belongsTo('abcd_efgh_ijkl_mnop__raw_', self::DB));
        $this->assertFalse(RawDatabaseNames::belongsTo('abcd_efgh_ijkl_mnop__raw_0', self::DB));
        $this->assertFalse(RawDatabaseNames::belongsTo('abcd_efgh_ijkl_mnop__raw_1x', self::DB));
        $this->assertFalse(RawDatabaseNames::belongsTo('abcd_efgh_ijkl_mnop__raw_1_backup', self::DB));
        $this->assertFalse(RawDatabaseNames::belongsTo('abcdXefgh_ijkl_mnop__raw_1', self::DB), '`_` není zástupný znak');
        $this->assertFalse(RawDatabaseNames::belongsTo('wxyz_efgh_ijkl_mnop__raw_1', self::DB), 'jiný zdroj dat');
    }

    public function testFilterKeepsOnlyRawDatabasesOfTheDataSource(): void
    {
        $this->assertSame(
            ['abcd_efgh_ijkl_mnop__raw_2', 'abcd_efgh_ijkl_mnop__raw_10'],
            RawDatabaseNames::filter(
                [self::DB, 'abcd_efgh_ijkl_mnop__raw_2', 'abcd_efgh_ijkl_mnop__raw_x', 'abcd_efgh_ijkl_mnop__raw_10', 'other__raw_1'],
                self::DB,
            ),
        );
    }

    public function testLoaderUserIsDerivedFromTheDataSourceUser(): void
    {
        $this->assertSame('shpd_abcdefgh_r12', RawDatabaseNames::loaderUser('shpd_abcdefgh', 12));
        $this->assertTrue(RawDatabaseNames::isLoaderUser('shpd_abcdefgh_r12', 'shpd_abcdefgh'));
        $this->assertFalse(RawDatabaseNames::isLoaderUser('shpd_abcdefgh', 'shpd_abcdefgh'));
        $this->assertFalse(RawDatabaseNames::isLoaderUser('shpd_abcdefgh_ro', 'shpd_abcdefgh'));
        $this->assertFalse(RawDatabaseNames::isLoaderUser('shpd_abcdefgh_r', 'shpd_abcdefgh'));
        $this->assertFalse(RawDatabaseNames::isLoaderUser('shpd_abcdefgx_r1', 'shpd_abcdefgh'));
    }

    public function testGrantPatternEscapesWildcards(): void
    {
        // Bez escapu by `_` v GRANT platilo jako zástupný znak.
        $this->assertSame('abcd\_efgh\_ijkl\_mnop\_\_raw\_7', DatabaseManager::escapeGrantPattern('abcd_efgh_ijkl_mnop__raw_7'));
        $this->assertSame('a\%b', DatabaseManager::escapeGrantPattern('a%b'));
        $this->assertSame('plain', DatabaseManager::escapeGrantPattern('plain'));
    }
}
