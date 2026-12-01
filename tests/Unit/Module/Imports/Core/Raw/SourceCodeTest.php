<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Raw;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Raw\SourceCode;

class SourceCodeTest extends TestCase
{
    public function testCodeIsKindDashId(): void
    {
        $code = SourceCode::fromParts('oldShipard', '11111111111111');

        $this->assertSame('oldShipard-11111111111111', $code->code());
        $this->assertSame('oldShipard-11111111111111', (string) $code);
    }

    public function testParseSplitsOnTheFirstDash(): void
    {
        $code = SourceCode::parse('someSystem-ab-12-cd');

        $this->assertSame('someSystem', $code->kind);
        $this->assertSame('ab-12-cd', $code->id);
        $this->assertSame('someSystem-ab-12-cd', $code->code());
    }

    /** @return array<string, array{string, string}> */
    public static function invalidParts(): array
    {
        return [
            'kind s velkým písmenem na začátku' => ['OldShipard', '1'],
            'kind jedním znakem' => ['o', '1'],
            'kind s pomlčkou' => ['old-shipard', '1'],
            'kind s podtržítkem' => ['old_shipard', '1'],
            'kind delší než 31 znaků' => ['a' . str_repeat('b', 31), '1'],
            'prázdné id' => ['oldShipard', ''],
            'id s lomítkem' => ['oldShipard', '../etc'],
            'id s tečkou' => ['oldShipard', '1.2'],
            'id s podtržítkem' => ['oldShipard', 'a_b'],
            'id delší než 40 znaků' => ['oldShipard', str_repeat('1', 41)],
        ];
    }

    #[DataProvider('invalidParts')]
    public function testInvalidPartsAreRejected(string $kind, string $id): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SourceCode::fromParts($kind, $id);
    }

    /** @return array<string, array{string}> */
    public static function invalidCodes(): array
    {
        return [
            'bez pomlčky' => ['oldShipard'],
            'prázdný' => [''],
            'cesta ven' => ['../x-1'],
            'jen id' => ['-123'],
            'jen kind' => ['oldShipard-'],
            // Kód jde do argv podprocesů — konec řádku za ním neprojde.
            'konec řádku' => ["oldShipard-123\n"],
        ];
    }

    #[DataProvider('invalidCodes')]
    public function testInvalidCodesAreRejected(string $code): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SourceCode::parse($code);
    }

    public function testLongestAllowedPartsPass(): void
    {
        $code = SourceCode::fromParts('a' . str_repeat('B', 30), str_repeat('z', 40));
        $this->assertSame(31 + 1 + 40, strlen($code->code()));
    }
}
