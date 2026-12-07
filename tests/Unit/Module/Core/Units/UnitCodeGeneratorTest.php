<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Units;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\RecordCode;
use Shipard\Module\Core\Units\UnitCodeGenerator;

/** Pravidla kódu jednotky (#185 D138, U1). */
class UnitCodeGeneratorTest extends TestCase
{
    use UnitDbTrait;

    public function testShortcutIsFoldedToAsciiLowercase(): void
    {
        $this->assertSame('bm', UnitCodeGenerator::compose('bm', 'Běžný metr', []));
        $this->assertSame('mes', UnitCodeGenerator::compose('měs.', 'Měsíc', []));
        $this->assertSame('m2', UnitCodeGenerator::compose('m²', 'Metr čtvereční', []));
        $this->assertSame('os-hod', UnitCodeGenerator::compose('Os / hod', 'Osobohodina', []));
        $this->assertSame('bal.10', UnitCodeGenerator::compose('bal.10', 'Balení', []));
    }

    public function testEmptyShortcutFallsBackToTheName(): void
    {
        $this->assertSame('bezny-metr', UnitCodeGenerator::compose('', 'Běžný metr', []));
        $this->assertSame('paleta', UnitCodeGenerator::compose(' % ', 'Paleta', []), 'zkratka bez použitelného znaku');
    }

    public function testNothingUsableGetsFallback(): void
    {
        $this->assertSame('unit', UnitCodeGenerator::compose('', '', []));
        $this->assertSame('unit', UnitCodeGenerator::compose('%', ' — ', []));
        $this->assertSame('unit-2', UnitCodeGenerator::compose('***', '', ['unit' => true]));
    }

    public function testTakenCodeGetsSuffix(): void
    {
        $this->assertSame('bm-2', UnitCodeGenerator::compose('bm', '', ['bm' => true]));
        $this->assertSame('bm-3', UnitCodeGenerator::compose('BM', '', ['bm' => true, 'bm-2' => true]));
    }

    public function testCodeFitsTheColumnAndTheShape(): void
    {
        $name = 'Velmi dlouhý název jednotky pro test délky kódu';
        $code = UnitCodeGenerator::compose('', $name, []);

        $this->assertLessThanOrEqual(UnitCodeGenerator::MAX_LENGTH, strlen($code));
        $this->assertTrue(RecordCode::isValid($code));

        $numbered = UnitCodeGenerator::compose('', $name, [RecordCode::key($code) => true]);
        $this->assertLessThanOrEqual(UnitCodeGenerator::MAX_LENGTH, strlen($numbered));
        $this->assertStringEndsWith('-2', $numbered);
    }

    public function testSystemUnitHasItsSystemCode(): void
    {
        // I když kód drží jiný řádek — systémová jednotka jiný kód mít nesmí.
        $generator = new UnitCodeGenerator($this->unitsDb([
            ['id' => 1, 'name' => 'Pieces', 'shortcut' => 'pcs', 'code' => 'pcs', 'docState' => 40],
        ]));

        $this->assertSame('pcs', $generator->generate(['id' => 2, 'name' => 'Kus', 'shortcut' => 'ks', 'system_code' => 'pcs']));
        $this->assertSame('hr_2', $generator->generate(['name' => 'Půlhodina', 'shortcut' => '30min', 'system_code' => 'hr_2']));
    }

    public function testCodeHeldByAnotherUnitIncludingTrashIsTaken(): void
    {
        $generator = new UnitCodeGenerator($this->unitsDb([
            ['id' => 1, 'name' => 'Běžný metr', 'shortcut' => 'bm', 'code' => 'bm', 'docState' => 90],
        ]));

        $this->assertSame('bm-2', $generator->generate(['name' => 'Běžný metr', 'shortcut' => 'bm']));
        $this->assertSame('bm', $generator->generate(['id' => 1, 'name' => 'Běžný metr', 'shortcut' => 'bm']), 'vlastní kód obsazený není');
        $this->assertSame(['id' => 1, 'name' => 'Běžný metr', 'deleted' => true], $generator->holder('BM'));
        $this->assertNull($generator->holder('bm', 1));
    }

    public function testSystemCodeOfAnotherUnitIsTakenEvenBeforeItHasTheCode(): void
    {
        $generator = new UnitCodeGenerator($this->unitsDb([
            ['id' => 5, 'name' => 'Kilogram', 'shortcut' => 'kg', 'code' => null, 'system_code' => 'kg', 'docState' => 40],
        ]));

        $this->assertSame('kg-2', $generator->generate(['id' => 3, 'name' => 'Kilo', 'shortcut' => 'KG']));
        $this->assertSame(['id' => 5, 'name' => 'Kilogram'], $generator->systemHolder('kg'));
        $this->assertNull($generator->systemHolder('kg', 5));
    }

    public function testAlsoTakenCodesAreSkipped(): void
    {
        $generator = new UnitCodeGenerator($this->unitsDb());

        $this->assertSame('bm-2', $generator->generate(['name' => 'Běžný metr', 'shortcut' => 'bm'], ['bm' => true]));
    }
}
