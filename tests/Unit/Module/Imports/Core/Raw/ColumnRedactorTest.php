<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Raw;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DatabaseManager;
use Shipard\Module\Imports\Core\Raw\Load\ColumnRedactor;

/**
 * Rozhodování kroku vymazání tajemství (#185 D39) nad podvrženým admin
 * spojením; samotné SQL ověřuje integrační `RawRedactColumnsTest`.
 */
class ColumnRedactorTest extends TestCase
{
    private const DB = 'ds__raw_7';

    /** @return list<array{name: string, type: string, nullable: bool, length: ?int}> */
    private static function accountColumns(): array
    {
        return [
            ['name' => 'id', 'type' => 'int', 'nullable' => false, 'length' => null],
            ['name' => 'api_token', 'type' => 'varchar', 'nullable' => true, 'length' => 120],
            ['name' => 'cert_password', 'type' => 'varchar', 'nullable' => false, 'length' => 60],
            ['name' => 'pin_code', 'type' => 'binary', 'nullable' => false, 'length' => 4],
            ['name' => 'kind', 'type' => 'enum', 'nullable' => false, 'length' => 5],
            ['name' => 'web_secret', 'type' => 'text', 'nullable' => true, 'length' => 65535],
        ];
    }

    private function admin(): DatabaseManager&MockObject
    {
        $admin = $this->createMock(DatabaseManager::class);
        $admin->method('listColumns')->with(self::DB)->willReturn([
            'accounts' => self::accountColumns(),
            'users' => [['name' => 'pwd_hash', 'type' => 'char', 'nullable' => false, 'length' => 40]],
        ]);
        return $admin;
    }

    public function testColumnsAreClearedAndCounted(): void
    {
        $admin = $this->admin();
        $cleared = [];
        $admin->method('clearColumn')->willReturnCallback(
            static function (string $db, string $table, string $column, bool $nullable, string $empty) use (&$cleared): int {
                $cleared[] = [$db, $table, $column, $nullable, bin2hex($empty)];
                return ['api_token' => 5, 'cert_password' => 0, 'pin_code' => 2][$column];
            },
        );
        $admin->expects($this->exactly(3))->method('countFilled')->willReturn(0);

        $result = (new ColumnRedactor($admin))->redact(self::DB, ['accounts' => ['api_token', 'cert_password', 'pin_code']]);

        $this->assertSame([
            [self::DB, 'accounts', 'api_token', true, ''],
            [self::DB, 'accounts', 'cert_password', false, ''],
            // binary(4): prázdná hodnota jsou čtyři nulové bajty.
            [self::DB, 'accounts', 'pin_code', false, '00000000'],
        ], $cleared);
        $this->assertSame(['accounts' => ['api_token' => 5, 'cert_password' => 0, 'pin_code' => 2]], $result->redacted);
        $this->assertSame(3, $result->columns());
        $this->assertSame(1, $result->tables());
        $this->assertSame(7, $result->rows());
        // Podezřelé sloupce načtené databáze bez těch vymazaných.
        $this->assertSame(['accounts' => ['web_secret'], 'users' => ['pwd_hash']], $result->secretLike);
    }

    public function testNothingToRedactStillReportsSecretLikeColumns(): void
    {
        $admin = $this->admin();
        $admin->expects($this->never())->method('clearColumn');

        $result = (new ColumnRedactor($admin))->redact(self::DB, []);

        $this->assertSame([], $result->redacted);
        $this->assertSame(0, $result->columns());
        $this->assertSame(0, $result->rows());
        $this->assertSame(
            ['accounts' => ['api_token', 'cert_password', 'web_secret'], 'users' => ['pwd_hash']],
            $result->secretLike,
        );
    }

    public function testMissingAndNonTextColumnsFailBeforeAnythingIsCleared(): void
    {
        $admin = $this->admin();
        $admin->expects($this->never())->method('clearColumn');

        try {
            (new ColumnRedactor($admin))->redact(self::DB, [
                'accounts' => ['api_token', 'gone', 'id', 'kind', 'API_TOKEN'],
                'ghost' => ['password'],
            ]);
            $this->fail('vymazání mělo skončit chybou');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('accounts.gone is not in the loaded database', $e->getMessage());
            $this->assertStringContainsString('accounts.id is of type int', $e->getMessage());
            $this->assertStringContainsString('accounts.kind is of type enum', $e->getMessage());
            // Názvy se berou přesně.
            $this->assertStringContainsString('accounts.API_TOKEN is not in the loaded database', $e->getMessage());
            $this->assertStringContainsString('ghost.password is not in the loaded database', $e->getMessage());
        }
    }

    public function testValueLeftAfterTheRedactionIsAnError(): void
    {
        $admin = $this->admin();
        $admin->method('clearColumn')->willReturn(3);
        $admin->method('countFilled')->willReturn(2);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('accounts.api_token still holds a value in 2 rows');
        (new ColumnRedactor($admin))->redact(self::DB, ['accounts' => ['api_token']]);
    }

    public function testFailedUpdateNamesTheColumn(): void
    {
        $admin = $this->admin();
        $admin->method('clearColumn')->willThrowException(new \RuntimeException('Duplicate entry'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('accounts.cert_password could not be redacted: Duplicate entry');
        (new ColumnRedactor($admin))->redact(self::DB, ['accounts' => ['cert_password']]);
    }
}
