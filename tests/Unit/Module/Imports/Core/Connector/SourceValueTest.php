<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Connector\SourceStats;
use Shipard\Module\Imports\Core\Connector\SourceValue;

/**
 * Hodnota mapy ve zdroji (#185 etapa 3b, tasks/import-area-children.md U2):
 * tvar závislých záznamů a blokace založení.
 */
class SourceValueTest extends TestCase
{
    private const MONTHS = 'economy_codebooks_fiscal_months';

    /** @param array<string, mixed> $extra pojmenované argumenty konstruktoru */
    private static function value(array $extra = []): SourceValue
    {
        return new SourceValue(...['key' => '2023', 'label' => 'Rok 2023', 'stats' => new SourceStats()] + $extra);
    }

    public function testChildrenAreCarriedPerTable(): void
    {
        $value = self::value([
            'createValues' => ['name' => '2023'],
            'createChildren' => [self::MONTHS => [
                ['key' => 'm-1', 'values' => ['date_begin' => '2023-01-01', 'date_end' => '2023-01-31']],
                ['key' => str_repeat('k', 60), 'values' => []],
            ]],
        ]);

        $this->assertSame('m-1', $value->createChildren[self::MONTHS][0]['key']);
        $this->assertNull($value->createBlocked);
        $this->assertNull(self::value()->createChildren);
        // Tabulka bez řádků = žádné závislé záznamy.
        $this->assertSame([self::MONTHS => []], self::value(['createChildren' => [self::MONTHS => []]])->createChildren);
    }

    public function testShapeOfChildrenIsChecked(): void
    {
        foreach ([
            'seznam místo tabulek' => [[['key' => 'm-1', 'values' => []]], 'must map a table name to a list of rows'],
            'řádky podle klíče' => [[self::MONTHS => ['m-1' => ['key' => 'm-1', 'values' => []]]], 'must map a table name to a list of rows'],
            'řádek bez klíče' => [[self::MONTHS => [['values' => []]]], 'needs a key of 1–60 characters'],
            'prázdný klíč' => [[self::MONTHS => [['key' => '', 'values' => []]]], 'needs a key of 1–60 characters'],
            'číselný klíč' => [[self::MONTHS => [['key' => 12, 'values' => []]]], 'needs a key of 1–60 characters'],
            'klíč nad 60 znaků' => [[self::MONTHS => [['key' => str_repeat('k', 61), 'values' => []]]], 'needs a key of 1–60 characters'],
            'řádek bez hodnot' => [[self::MONTHS => [['key' => 'm-1']]], "row 'm-1' of '" . self::MONTHS . "' needs values keyed by column"],
            'hodnoty seznamem' => [[self::MONTHS => [['key' => 'm-1', 'values' => ['2023-01-01']]]], 'needs values keyed by column'],
        ] as $case => [$children, $message]) {
            try {
                self::value(['createChildren' => $children]);
                $this->fail("children should be refused: {$case}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage(), $case);
            }
        }
    }

    public function testBlockedValueCarriesNothingToCreate(): void
    {
        $blocked = self::value(['createBlocked' => 'Měsíce roku jsou ve zdroji neúplné.']);
        $this->assertSame('Měsíce roku jsou ve zdroji neúplné.', $blocked->createBlocked);
        $this->assertNull($blocked->createValues);

        foreach ([
            ['createBlocked' => 'x', 'createValues' => ['name' => '2023']],
            ['createBlocked' => 'x', 'createChildren' => [self::MONTHS => []]],
            ['createBlocked' => '  '],
        ] as $extra) {
            try {
                self::value($extra);
                $this->fail('blocked value should be refused: ' . json_encode($extra));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("Source value '2023'", $e->getMessage());
            }
        }
    }
}
