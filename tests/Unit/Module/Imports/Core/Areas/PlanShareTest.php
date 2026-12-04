<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Areas\PlanShare;
use Shipard\Module\Imports\Core\Areas\PlanStatus;

/**
 * Sdílení stavu plánu a definic tabulek po dobu jednoho čtení stránky
 * Převod dat (#185 D95) — platí jen uvnitř čtení, pro totéž připojení
 * a týž zdroj převodu.
 */
class PlanShareTest extends TestCase
{
    private static function planStatus(): PlanStatus
    {
        return (new \ReflectionClass(PlanStatus::class))->newInstanceWithoutConstructor();
    }

    /** @return array<string, TableDefinition> */
    private function tables(): array
    {
        return ['some_table' => $this->createStub(TableDefinition::class)];
    }

    public function testNothingIsSharedOutsideTheReading(): void
    {
        $db = $this->createStub(DataSourceConnection::class);

        $this->assertNull(PlanShare::statusOf($db, ['id' => 3]));
        $this->assertNull(PlanShare::tablesOf($db));
    }

    public function testStatusAndTablesAreSharedDuringTheReadingAndNotAfterIt(): void
    {
        $db = $this->createStub(DataSourceConnection::class);
        $status = self::planStatus();
        $tables = $this->tables();

        $seen = PlanShare::during($db, ['id' => 3], $status, $tables, static fn (): array => [
            PlanShare::statusOf($db, ['id' => '3']),
            PlanShare::tablesOf($db),
        ]);

        $this->assertSame([$status, $tables], $seen);
        $this->assertNull(PlanShare::statusOf($db, ['id' => 3]));
        $this->assertNull(PlanShare::tablesOf($db));
    }

    public function testAnotherConnectionOrSourceReadsItsOwnState(): void
    {
        $db = $this->createStub(DataSourceConnection::class);
        $other = $this->createStub(DataSourceConnection::class);

        $seen = PlanShare::during($db, ['id' => 3], self::planStatus(), $this->tables(), static fn (): array => [
            PlanShare::statusOf($other, ['id' => 3]),
            PlanShare::statusOf($db, ['id' => 4]),
            PlanShare::statusOf($db, []),
            PlanShare::tablesOf($other),
        ]);

        $this->assertSame([null, null, null, null], $seen);
    }

    public function testEmptyTablesAreNotShared(): void
    {
        $db = $this->createStub(DataSourceConnection::class);
        $status = self::planStatus();

        $seen = PlanShare::during($db, ['id' => 3], $status, [], static fn (): array => [
            PlanShare::statusOf($db, ['id' => 3]),
            PlanShare::tablesOf($db),
        ]);

        $this->assertSame([$status, null], $seen);
    }

    public function testSharingEndsWithAnExceptionAndNestedReadingRestoresTheOuterOne(): void
    {
        $db = $this->createStub(DataSourceConnection::class);
        $outer = self::planStatus();
        $inner = self::planStatus();

        $seen = PlanShare::during($db, ['id' => 3], $outer, [], static function () use ($db, $inner): array {
            $inside = PlanShare::during($db, ['id' => 3], $inner, [], static fn (): ?PlanStatus => PlanShare::statusOf($db, ['id' => 3]));
            return [$inside, PlanShare::statusOf($db, ['id' => 3])];
        });
        $this->assertSame([$inner, $outer], $seen);

        try {
            PlanShare::during($db, ['id' => 3], $outer, [], static fn () => throw new \RuntimeException('read failed'));
            $this->fail('the exception of the reading must pass through');
        } catch (\RuntimeException $e) {
            $this->assertSame('read failed', $e->getMessage());
        }
        $this->assertNull(PlanShare::statusOf($db, ['id' => 3]));
    }
}
