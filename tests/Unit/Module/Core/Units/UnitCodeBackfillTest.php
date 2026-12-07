<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Units;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Core\Units\UnitCodeBackfill;

/** Doplnění kódu existujícím jednotkám (#185 D138, U1). */
class UnitCodeBackfillTest extends TestCase
{
    use UnitDbTrait;

    public function testSystemUnitsGetSystemCodeAndOthersCodeFromShortcut(): void
    {
        $store = new \ArrayObject();
        $filled = (new UnitCodeBackfill($this->unitsDb([
            ['id' => 1, 'name' => 'Kus', 'shortcut' => 'ks', 'system_code' => 'pcs', 'code' => null, 'docState' => 40],
            ['id' => 2, 'name' => 'Půlhodina', 'shortcut' => '30min', 'system_code' => 'hr_2', 'code' => null, 'docState' => 40],
            ['id' => 3, 'name' => 'Běžný metr', 'shortcut' => 'bm', 'system_code' => null, 'code' => null, 'docState' => 40],
            ['id' => 4, 'name' => 'Paleta', 'shortcut' => '', 'system_code' => null, 'code' => null, 'docState' => 40],
        ], $store)))->run();

        $this->assertSame(4, $filled);
        $this->assertSame([1 => 'pcs', 2 => 'hr_2', 3 => 'bm', 4 => 'paleta'], self::codesOf($store));
    }

    public function testLiveUnitsGoBeforeTrash(): void
    {
        $store = new \ArrayObject();
        (new UnitCodeBackfill($this->unitsDb([
            ['id' => 1, 'name' => 'Balení', 'shortcut' => 'bal', 'code' => null, 'docState' => 90],
            ['id' => 2, 'name' => 'Balení', 'shortcut' => 'bal', 'code' => null, 'docState' => 40],
            ['id' => 3, 'name' => 'Balík', 'shortcut' => 'bal', 'code' => null, 'docState' => 80],
        ], $store)))->run();

        $this->assertSame([1 => 'bal-3', 2 => 'bal', 3 => 'bal-2'], self::codesOf($store));
    }

    public function testUserUnitDoesNotTakeTheCodeOfALaterSystemUnit(): void
    {
        // Uživatelská jednotka má nižší id a zkratku shodnou se systémovým kódem.
        $store = new \ArrayObject();
        (new UnitCodeBackfill($this->unitsDb([
            ['id' => 1, 'name' => 'Kilo', 'shortcut' => 'kg', 'system_code' => null, 'code' => null, 'docState' => 40],
            ['id' => 2, 'name' => 'Kilogram', 'shortcut' => 'kg', 'system_code' => 'kg', 'code' => null, 'docState' => 40],
        ], $store)))->run();

        $this->assertSame([1 => 'kg-2', 2 => 'kg'], self::codesOf($store));
    }

    public function testSecondRunFillsNothing(): void
    {
        $store = new \ArrayObject();
        $backfill = new UnitCodeBackfill($this->unitsDb([
            ['id' => 1, 'name' => 'Běžný metr', 'shortcut' => 'bm', 'code' => null, 'docState' => 40],
            ['id' => 2, 'name' => 'Paleta', 'shortcut' => 'pal', 'code' => 'PAL', 'docState' => 40],
        ], $store));

        $this->assertSame(1, $backfill->run());
        $this->assertSame([1 => 'bm', 2 => 'PAL'], self::codesOf($store));
        $this->assertSame(0, $backfill->run());
        $this->assertCount(1, $store['updates']);
    }

    public function testConcurrentWriterTakingTheCodeIsNotAnError(): void
    {
        $store = new \ArrayObject(['collide' => ['bm']]);
        $filled = (new UnitCodeBackfill($this->unitsDb([
            ['id' => 1, 'name' => 'Běžný metr', 'shortcut' => 'bm', 'code' => null, 'docState' => 40],
        ], $store)))->run();

        $this->assertSame(1, $filled);
        $this->assertSame([1 => 'bm-2'], self::codesOf($store));
    }
}
