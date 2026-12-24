<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Items\ItemVatRate;
use Shipard\Module\Economy\Items\ItemVatRateResult;
use Shipard\Module\Economy\Items\VatGroupResolver;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Sazba, kterou se přepočítávají ceny položky (#223 D4, D12, U8, U13):
 * skupina → kód → sazba, bez skupiny základní sazba, a důvody, proč se
 * nepočítá nic.
 */
class ItemVatRateTest extends TestCase
{
    use VatGroupsConfig;

    private const GROUPS = [
        ['id' => 2, 'system_code' => 'reduced'],
        ['id' => 5, 'system_code' => null],
        ['id' => 7, 'system_code' => null],
    ];

    private const ROWS = [
        // Kód bez konce platnosti, který od roku 2024 nemá sazbu (U13).
        ['vat_group' => 5, 'country' => 'cz', 'valid_from' => null, 'valid_to' => null, 'vat_code' => 'cz-311'],
        ['vat_group' => 7, 'country' => 'cz', 'valid_from' => null, 'valid_to' => null, 'vat_code' => 'cz-000'],
    ];

    private function rate(): ItemVatRate
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(
            static function (string $sql, mixed ...$params): array {
                $ids = array_map('intval', (array) $params[0]);
                $rows = str_contains($sql, 'vat_group_rows');
                return array_values(array_filter(
                    $rows ? self::ROWS : self::GROUPS,
                    static fn(array $row): bool => in_array((int) $row[$rows ? 'vat_group' : 'id'], $ids, true),
                ));
            },
        );
        $rates = new VatRateResolver($this->vatGroupsConfig());
        return new ItemVatRate(new VatGroupResolver($db, $rates), $rates);
    }

    public function testGroupGivesItsCodeAndRate(): void
    {
        $result = $this->rate()->at(2, 'cz', '2026-12-24');

        $this->assertSame(12.0, $result->pct);
        $this->assertSame('cz-121', $result->code);
        $this->assertNull($result->reason);
        $this->assertTrue($result->fromGroup);
        $this->assertTrue($result->hasRate());
    }

    public function testItemWithoutGroupUsesTheStandardRate(): void
    {
        foreach ([null, 0] as $groupId) {
            $result = $this->rate()->at($groupId, 'CZ', '2026-12-24');
            $this->assertSame(21.0, $result->pct);
            $this->assertSame('cz-120', $result->code);
            $this->assertFalse($result->fromGroup);
        }
    }

    public function testGroupWithoutCodeDoesNotFallBackToTheStandardRate(): void
    {
        $result = $this->rate()->at(2, 'cz', '2020-06-01');

        $this->assertNull($result->pct);
        $this->assertNull($result->code);
        $this->assertSame(ItemVatRateResult::NO_CODE, $result->reason);
        $this->assertTrue($result->fromGroup);
    }

    public function testCodeWithoutRateOnTheDateSaysSo(): void
    {
        $this->assertSame(10.0, $this->rate()->at(5, 'cz', '2023-12-31')->pct);

        $result = $this->rate()->at(5, 'cz', '2024-01-01');
        $this->assertNull($result->pct);
        $this->assertSame('cz-311', $result->code);
        $this->assertSame(ItemVatRateResult::NO_RATE, $result->reason);
    }

    public function testOutOfScopeCodeMeansZeroRate(): void
    {
        $result = $this->rate()->at(7, 'cz', '2026-12-24');

        $this->assertSame(0.0, $result->pct);
        $this->assertSame('cz-000', $result->code);
    }

    public function testUnknownGroupAndCountryWithoutConfiguration(): void
    {
        $this->assertSame(ItemVatRateResult::UNKNOWN_GROUP, $this->rate()->at(99, 'cz', '2026-12-24')->reason);

        $result = $this->rate()->at(null, 'sk', '2026-12-24');
        $this->assertNull($result->pct);
        $this->assertSame(ItemVatRateResult::NO_CODE, $result->reason);
        $this->assertFalse($result->fromGroup);
    }
}
