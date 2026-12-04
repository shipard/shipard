<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Items\ItemKindCodeBackfill;

/** Doplnění kódu existujícím druhům položek (#185 D105, U1). */
class ItemKindCodeBackfillTest extends TestCase
{
    use ItemKindDbTrait;

    public function testSystemKindsGetSystemCodeAndOthersCodeFromName(): void
    {
        $store = new \ArrayObject();
        $filled = (new ItemKindCodeBackfill($this->kindsDb([
            ['id' => 1, 'name' => 'Služba', 'system_code' => 'service', 'code' => null, 'docState' => 40],
            ['id' => 2, 'name' => 'Účetní položka', 'system_code' => 'accounting', 'code' => null, 'docState' => 40],
            ['id' => 3, 'name' => 'Konzultace IT', 'system_code' => null, 'code' => null, 'docState' => 40],
        ], $store)))->run();

        $this->assertSame(3, $filled);
        $this->assertSame([1 => 'service', 2 => 'accounting', 3 => 'konzultace-it'], self::codesOf($store));
    }

    public function testLiveKindsGoBeforeTrash(): void
    {
        $store = new \ArrayObject();
        (new ItemKindCodeBackfill($this->kindsDb([
            ['id' => 1, 'name' => 'Materiál', 'code' => null, 'docState' => 90],
            ['id' => 2, 'name' => 'Materiál', 'code' => null, 'docState' => 40],
            ['id' => 3, 'name' => 'Materiál', 'code' => null, 'docState' => 80],
        ], $store)))->run();

        $this->assertSame([1 => 'material-3', 2 => 'material', 3 => 'material-2'], self::codesOf($store));
    }

    public function testUserKindDoesNotTakeTheCodeOfALaterSystemKind(): void
    {
        // Uživatelský druh má nižší id a název shodný se systémovým kódem.
        $store = new \ArrayObject();
        (new ItemKindCodeBackfill($this->kindsDb([
            ['id' => 1, 'name' => 'Service', 'system_code' => null, 'code' => null, 'docState' => 40],
            ['id' => 2, 'name' => 'Služba', 'system_code' => 'service', 'code' => null, 'docState' => 40],
        ], $store)))->run();

        $this->assertSame([1 => 'service-2', 2 => 'service'], self::codesOf($store));
    }

    public function testSecondRunFillsNothing(): void
    {
        $store = new \ArrayObject();
        $backfill = new ItemKindCodeBackfill($this->kindsDb([
            ['id' => 1, 'name' => 'Materiál', 'code' => null, 'docState' => 40],
            ['id' => 2, 'name' => 'Energie', 'code' => 'en', 'docState' => 40],
        ], $store));

        $this->assertSame(1, $backfill->run());
        $this->assertSame([1 => 'material', 2 => 'en'], self::codesOf($store));
        $this->assertSame(0, $backfill->run());
        $this->assertCount(1, $store['updates']);
    }

    public function testConcurrentWriterTakingTheCodeIsNotAnError(): void
    {
        $store = new \ArrayObject(['collide' => ['material']]);
        $filled = (new ItemKindCodeBackfill($this->kindsDb([
            ['id' => 1, 'name' => 'Materiál', 'code' => null, 'docState' => 40],
        ], $store)))->run();

        $this->assertSame(1, $filled);
        $this->assertSame([1 => 'material-2'], self::codesOf($store));
    }
}
