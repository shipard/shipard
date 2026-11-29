<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Raw;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Raw\SecretLikeColumns;
use Shipard\Module\Imports\Core\Raw\TableColumns;

/**
 * Pravidlo podezřelých sloupců (#185 D39). Sada názvů je sdílená s testem
 * baliče (`scripts/raw-pack/tests/test_raw_pack_mysql.py`) — obě strany tak
 * dávají nad stejnými názvy stejný výsledek.
 */
class SecretLikeColumnsTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../../../../Fixtures/raw/secret-like-columns.json';

    /** @return array<string, bool> */
    private static function names(): array
    {
        return json_decode((string) file_get_contents(self::FIXTURE), true, 8, JSON_THROW_ON_ERROR);
    }

    public function testRuleMatchesTheSharedFixture(): void
    {
        $names = self::names();
        $this->assertGreaterThan(20, count($names));
        foreach ($names as $name => $expected) {
            $this->assertSame($expected, SecretLikeColumns::matches((string) $name), (string) $name);
        }
    }

    public function testEveryPartOfTheRuleIsInTheFixture(): void
    {
        $matching = array_keys(array_filter(self::names()));
        foreach (SecretLikeColumns::PARTS as $part) {
            $this->assertNotEmpty(
                array_filter($matching, static fn (int|string $name): bool => str_contains(strtolower((string) $name), $part)),
                "část '{$part}' nemá ve sdílené sadě žádný název",
            );
        }
    }

    public function testRedactedColumnsAreNotReported(): void
    {
        $columns = [
            'accounts' => ['id', 'name', 'api_token', 'cert_password', 'web_secret'],
            'users' => ['id', 'login', 'pwd_hash', 'Salt'],
            'items' => ['id', 'name'],
        ];

        $found = SecretLikeColumns::find($columns, ['accounts' => ['api_token', 'cert_password']]);

        $this->assertSame(['accounts' => ['web_secret'], 'users' => ['pwd_hash', 'Salt']], $found);
        $this->assertSame(3, TableColumns::count($found));
        $this->assertSame(['accounts.web_secret', 'users.pwd_hash', 'users.Salt'], TableColumns::qualified($found));
    }

    public function testFullyCoveredDatabaseReportsNothing(): void
    {
        $this->assertSame([], SecretLikeColumns::find(['accounts' => ['id', 'api_token']], ['accounts' => ['api_token']]));
        $this->assertSame(0, TableColumns::count([]));
    }
}
