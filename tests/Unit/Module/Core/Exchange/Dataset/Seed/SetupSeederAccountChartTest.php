<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Exchange\Dataset\Seed;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Core\Exchange\Dataset\Seed\SetupSeeder;

/**
 * Sada z doby před rozdělením `economy.accountChart` na druh a doplňování
 * (#185 D90) se při seedu doplní týmž převodem jako zdroj dat v `ds-upgrade`.
 */
class SetupSeederAccountChartTest extends TestCase
{
    public function testOlderDatasetWithAKindGetsSeedingOn(): void
    {
        $rows = [
            ['key' => 'economy.accountChart', 'value' => 'npo'],
            ['key' => 'economy.vatAgenda', 'value' => false],
        ];

        $this->assertSame(
            [...$rows, ['key' => 'economy.accountChartSeed', 'value' => true]],
            SetupSeeder::withAccountChartSeed($rows),
        );
    }

    public function testOlderDatasetWithACustomChartBecomesDefaultWithoutSeeding(): void
    {
        $this->assertSame(
            [
                ['key' => 'economy.homeCurrency', 'value' => 'czk'],
                ['key' => 'economy.accountChart', 'value' => 'default'],
                ['key' => 'economy.accountChartSeed', 'value' => false],
            ],
            SetupSeeder::withAccountChartSeed([
                ['key' => 'economy.accountChart', 'value' => 'none'],
                ['key' => 'economy.homeCurrency', 'value' => 'czk'],
            ]),
        );
    }

    public function testDatasetWithBothParametersIsLeftAlone(): void
    {
        $rows = [
            ['key' => 'economy.accountChart', 'value' => 'default'],
            ['key' => 'economy.accountChartSeed', 'value' => false],
        ];

        $this->assertSame($rows, SetupSeeder::withAccountChartSeed($rows));
    }

    public function testDatasetWithoutAKindIsLeftAlone(): void
    {
        $rows = [['key' => 'economy.vatAgenda', 'value' => true], 'nesmysl'];

        $this->assertSame($rows, SetupSeeder::withAccountChartSeed($rows));
    }
}
