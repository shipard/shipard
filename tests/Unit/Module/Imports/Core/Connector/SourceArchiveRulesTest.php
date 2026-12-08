<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Connector\SourceArchiveRules;
use Shipard\Module\Imports\Core\Connector\SourceStats;
use Shipard\Module\Imports\Core\Connector\SourceValue;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Hodnota „založit v archivu“ jen nad tabulkou se stavem archivu
 * (#185 D142, tasks/import-cash-desks.md U3).
 */
class SourceArchiveRulesTest extends TestCase
{
    private const WITH_ARCHIVE = [
        '10' => ['viewGroup' => 'active', 'goto' => [40]],
        '40' => ['viewGroup' => 'active', 'goto' => [70]],
        '70' => ['viewGroup' => 'archive', 'goto' => [40]],
    ];

    private const WITHOUT_ARCHIVE = [
        '10' => ['viewGroup' => 'active', 'goto' => [40]],
        '40' => ['viewGroup' => 'active', 'goto' => [90]],
        '90' => ['viewGroup' => 'trash', 'goto' => [10]],
    ];

    private static function table(?string $cfgItem): TableDefinition
    {
        return TableDefinition::fromArray([
            'tableId' => 9001,
            'name' => 'Test',
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
                ['id' => 'docState', 'name' => 'State', 'type' => 'tinyint', 'default' => 10],
                ['id' => 'docStateMain', 'name' => 'Main state', 'type' => 'tinyint', 'default' => 1],
            ],
        ] + ($cfgItem === null ? [] : [
            'docStates' => ['stateColumn' => 'docState', 'mainColumn' => 'docStateMain', 'cfgItem' => $cfgItem],
        ]));
    }

    private static function value(bool $archived): SourceValue
    {
        return new SourceValue('K2', 'Stará pokladna', new SourceStats(), createValues: ['code' => 'K2'], createArchived: $archived);
    }

    public function testTableNeedsAnArchiveGroupInItsStates(): void
    {
        $config = ConfigRuntimeFactory::fromItems(['test.withArchive' => self::WITH_ARCHIVE, 'test.withoutArchive' => self::WITHOUT_ARCHIVE]);

        $this->assertTrue(SourceArchiveRules::tableHasArchive(self::table('test.withArchive'), $config));
        $this->assertFalse(SourceArchiveRules::tableHasArchive(self::table('test.withoutArchive'), $config));
        // Sada stavů, kterou konfigurace nezná, archiv nemá.
        $this->assertFalse(SourceArchiveRules::tableHasArchive(self::table('test.unknown'), $config));
        $this->assertFalse(SourceArchiveRules::tableHasArchive(self::table(null), $config));
        $this->assertFalse(SourceArchiveRules::tableHasArchive(null, $config));
    }

    public function testWithoutConfigurationOnlyATableWithoutStatesIsRefused(): void
    {
        $this->assertTrue(SourceArchiveRules::tableHasArchive(self::table('test.withoutArchive'), null));
        $this->assertFalse(SourceArchiveRules::tableHasArchive(self::table(null), null));
    }

    public function testOnlyAnArchivedValueOverATableWithoutArchiveIsAViolation(): void
    {
        $this->assertSame([], SourceArchiveRules::violations(self::value(false), 'test_table', false));
        $this->assertSame([], SourceArchiveRules::violations(self::value(true), 'test_table', true));
        $this->assertSame(
            ["Source value 'K2': createArchived needs an archive state, the table 'test_table' has none"],
            SourceArchiveRules::violations(self::value(true), 'test_table', false),
        );
    }
}
