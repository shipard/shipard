<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting\Reaccount;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountCandidates;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountFilter;

/**
 * Kandidáti přeúčtování (#197 U23): podmínky dotazu podle filtru. Výběr nad
 * skutečnými daty hlídá integrační `AccountingReaccountTest`.
 */
class ReaccountCandidatesTest extends TestCase
{
    /** @var list<array<int, mixed>> */
    private array $queries = [];

    private function candidates(): ReaccountCandidates
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturnCallback(function (mixed ...$args): int {
            $this->queries[] = $args;
            return 3;
        });
        $db->method('fetchAll')->willReturnCallback(function (mixed ...$args): array {
            $this->queries[] = $args;
            return [['id' => 5], ['id' => 9]];
        });

        return new class ($db) extends ReaccountCandidates {
            protected function syntheticRules(string $synthetic): array
            {
                return [[4, 8], ['602006']];
            }
        };
    }

    public function testFiltersBecomeConditionsInOrder(): void
    {
        $filter = new ReaccountFilter('2026-01-01', '2026-12-31', '602', null, ['invni'], [3]);

        $this->assertSame([5, 9], $this->candidates()->ids($filter));
        $params = $this->queries[0];
        $sql = array_shift($params);

        $this->assertStringContainsString('h.`docState` = %i', $sql);
        $this->assertStringContainsString('h.`accounting_date` >= %d', $sql);
        $this->assertStringContainsString('h.`accounting_date` <= %d', $sql);
        $this->assertStringContainsString('h.`doc_type` IN %in', $sql);
        $this->assertStringContainsString('h.`number_series` IN %in', $sql);
        $this->assertStringContainsString(
            'j.`account_number` LIKE %like~ OR j.`account_rule` IN %in OR j.`account_number` IN %in',
            $sql,
        );
        $this->assertSame([40, '2026-01-01', '2026-12-31', ['invni'], [3], '602', [4, 8], ['602006']], $params);
    }

    public function testWithoutSyntheticThereIsNoJournalCondition(): void
    {
        $this->assertSame(3, $this->candidates()->count(new ReaccountFilter(docTypes: ['invno'])));
        $params = $this->queries[0];
        $sql = array_shift($params);

        $this->assertStringNotContainsString('economy_accounting_journal', $sql);
        $this->assertSame([40, ['invno']], $params);
    }

    public function testEmptyPeriodSelectsNothingWithoutQuery(): void
    {
        $filter = new ReaccountFilter('2026-07-01', '2026-06-30');

        $this->assertSame([], $this->candidates()->ids($filter));
        $this->assertSame(0, $this->candidates()->count($filter));
        $this->assertSame([], $this->queries);
    }
}
