<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Settings;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Settings\LayerCParameterWriter;

/**
 * Sdílená validace parametrů vrstvy C pro průvodce nastavením i převodník
 * importu (#185 D73).
 */
class LayerCParameterWriterTest extends TestCase
{
    /** @return array<string, array{string, mixed, string|int|bool}> */
    public static function valid(): array
    {
        return [
            'měsíc číslem' => ['economy.fiscalYearStartMonth', 4, 4],
            'měsíc textem' => ['economy.fiscalYearStartMonth', '12', 12],
            'měna' => ['economy.homeCurrency', 'eur', 'eur'],
            'agenda DPH ano' => ['economy.vatAgenda', true, true],
            'agenda DPH ne' => ['economy.vatAgenda', false, false],
            'agenda DPH textem' => ['economy.vatAgenda', 'false', false],
            'agenda DPH číslem' => ['economy.vatAgenda', 1, true],
            'osnova' => ['economy.accountChart', 'npo', 'npo'],
            'doplňování osnovy ano' => ['economy.accountChartSeed', true, true],
            'doplňování osnovy ne' => ['economy.accountChartSeed', false, false],
            'doplňování osnovy textem' => ['economy.accountChartSeed', 'true', true],
        ];
    }

    #[DataProvider('valid')]
    public function testNormalizeGivesTheValueToStore(string $key, mixed $value, string|int|bool $expected): void
    {
        $this->assertSame($expected, LayerCParameterWriter::normalize($key, $value));
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function invalid(): array
    {
        return [
            'neznámý klíč' => ['economy.unknown', 1, 'Unknown layer C parameter: economy.unknown'],
            'měsíc 13' => ['economy.fiscalYearStartMonth', 13, 'Allowed: integer 1-12'],
            'měsíc 0' => ['economy.fiscalYearStartMonth', 0, 'Allowed: integer 1-12'],
            'měna velkými' => ['economy.homeCurrency', 'EUR', 'three-letter lower-case'],
            'osnova none' => ['economy.accountChart', 'none', 'Doplňovat výchozí osnovu = Ne'],
            'doplňování osnovy textem' => ['economy.accountChartSeed', 'ano', 'Allowed: true, false'],
            'agenda DPH slovem' => ['economy.vatAgenda', 'yes', 'Allowed: true, false'],
            'pole' => ['economy.homeCurrency', ['eur'], 'Value must be a scalar'],
            'null' => ['economy.homeCurrency', null, 'Value must be a scalar'],
        ];
    }

    #[DataProvider('invalid')]
    public function testNormalizeRefusesWhatSettingsRefuse(string $key, mixed $value, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        LayerCParameterWriter::normalize($key, $value);
    }

    public function testCheckValidatesTheWholePayloadAtOnce(): void
    {
        $checked = LayerCParameterWriter::check([
            'economy.fiscalYearStartMonth' => '4',
            'economy.vatAgenda' => false,
            // `null` = smazání klíče, legální akce.
            'economy.homeCurrency' => null,
        ]);
        $this->assertSame([], $checked['errors']);
        $this->assertSame(
            ['economy.fiscalYearStartMonth' => 4, 'economy.vatAgenda' => false, 'economy.homeCurrency' => null],
            $checked['values'],
        );

        $checked = LayerCParameterWriter::check([
            'economy.unknown' => 1,
            'economy.homeCurrency' => ['eur'],
            'economy.fiscalYearStartMonth' => 13,
            'economy.vatAgenda' => true,
        ]);
        $this->assertSame(
            [
                ['economy.unknown', LayerCParameterWriter::UNKNOWN_PARAMETER, 'Unknown layer C parameter: economy.unknown'],
                ['economy.homeCurrency', LayerCParameterWriter::INVALID_TYPE, 'Value must be a scalar or null'],
            ],
            array_map(static fn (array $e): array => [$e['field'], $e['code'], $e['message']], array_slice($checked['errors'], 0, 2)),
        );
        $this->assertSame(['economy.fiscalYearStartMonth', LayerCParameterWriter::INVALID_VALUE], [$checked['errors'][2]['field'], $checked['errors'][2]['code']]);
        $this->assertStringContainsString('Allowed: integer 1-12', $checked['errors'][2]['message']);
        $this->assertSame(['economy.vatAgenda' => true], $checked['values']);
    }
}
