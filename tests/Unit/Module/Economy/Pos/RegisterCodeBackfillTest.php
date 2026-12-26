<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Pos\RegisterCodeBackfill;
use Shipard\Tests\Fixtures\Core\Database\RecordCodeDb;

/** Doplnění kódu kasám z doby před sloupcem (#224 U1). */
class RegisterCodeBackfillTest extends TestCase
{
    use RecordCodeDb;

    /**
     * @param \ArrayObject<string, mixed> $store
     * @return array<int, ?string> id → kód
     */
    private static function codesOf(\ArrayObject $store): array
    {
        $codes = [];
        foreach ($store['rows'] as $row) {
            $codes[(int) $row['id']] = $row['code'] ?? null;
        }
        ksort($codes);
        return $codes;
    }

    public function testRegistersWithoutCodeGetItFromTheName(): void
    {
        $store = new \ArrayObject(['rows' => [
            ['id' => 1, 'name' => 'Prodejna', 'code' => null, 'docState' => 40],
            ['id' => 2, 'name' => 'Kasa u východu', 'code' => '', 'docState' => 10],
            ['id' => 3, 'name' => 'Sklad', 'code' => 'sklad-1', 'docState' => 40],
        ]]);

        $filled = (new RegisterCodeBackfill($this->recordCodeDb($store, 'cash_desk')))->run();

        $this->assertSame(2, $filled);
        $this->assertSame([1 => 'prodejna', 2 => 'kasa-u-vychodu', 3 => 'sklad-1'], self::codesOf($store));
    }

    public function testLiveRegistersGoBeforeTrashAndSameNamesGetSuffix(): void
    {
        $store = new \ArrayObject(['rows' => [
            ['id' => 1, 'name' => 'Bar', 'code' => null, 'docState' => 90],
            ['id' => 2, 'name' => 'Bar', 'code' => null, 'docState' => 40],
        ]]);

        (new RegisterCodeBackfill($this->recordCodeDb($store, 'cash_desk')))->run();

        $this->assertSame([1 => 'bar-2', 2 => 'bar'], self::codesOf($store));
    }

    public function testSecondRunFillsNothing(): void
    {
        $store = new \ArrayObject(['rows' => [
            ['id' => 1, 'name' => 'Prodejna', 'code' => null, 'docState' => 40],
        ]]);
        $backfill = new RegisterCodeBackfill($this->recordCodeDb($store, 'cash_desk'));

        $this->assertSame(1, $backfill->run());
        $this->assertSame(0, $backfill->run());
        $this->assertCount(1, $store['updates']);
    }

    public function testConcurrentWriterTakingTheCodeIsNotAnError(): void
    {
        $store = new \ArrayObject(['collide' => ['prodejna'], 'rows' => [
            ['id' => 1, 'name' => 'Prodejna', 'code' => null, 'docState' => 40],
        ]]);

        $this->assertSame(1, (new RegisterCodeBackfill($this->recordCodeDb($store, 'cash_desk')))->run());
        $this->assertSame([1 => 'prodejna-2'], self::codesOf($store));
    }
}
