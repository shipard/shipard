<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas\Standard;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Accbal\ClearingInfrastructureProvisioner;
use Shipard\Module\Economy\Accounting\OffBalanceAccountsProvisioner;
use Shipard\Module\Economy\Accounting\TransitAccountsProvisioner;
use Shipard\Module\Imports\Core\Areas\Standard\AccountChartFill;
use Shipard\Module\Imports\Core\Areas\Standard\BalancesFill;
use Shipard\Module\Imports\Core\Areas\Standard\ItemKindsFill;
use Shipard\Module\Imports\Core\Areas\Standard\NumberSeriesFill;
use Shipard\Module\Imports\Core\Areas\Standard\PlaceKindsFill;
use Shipard\Module\Imports\Core\Areas\Standard\StandardContext;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\Standard\StandardMissing;
use Shipard\Module\Imports\Core\Areas\Standard\SystemAccountsFill;
use Shipard\Module\Imports\Core\Areas\Standard\UnitsFill;
use Shipard\Module\Imports\Core\Areas\Standard\VatGroupsFill;

/**
 * Plniče výchozích dat převodu (#185 D84, D85, D87): `missing()` jen čte
 * a hlásí totéž, co `fill()` doplní; druhý běh nic. Nad záznamovým mockem
 * jako testy provisionerů — pravidla párování drží provisionery.
 */
final class StandardFillsTest extends TestCase
{
    /**
     * @param array<string, mixed> $settings klíč nastavení → hodnota
     * @param list<array<string, mixed>> $accounts
     * @param list<array<string, mixed>> $balances
     * @param list<array<string, mixed>> $balanceAccounts
     */
    private function recordingDb(array $settings = [], array $accounts = [], array $balances = [], array $balanceAccounts = []): object
    {
        $store = new \stdClass();
        $store->tables = [
            'economy_accounting_accounts'     => $accounts,
            'economy_accbal_balances'         => $balances,
            'economy_accbal_balance_accounts' => $balanceAccounts,
        ];
        $store->autoIncrement = 1000;
        $store->writes = 0;

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturnCallback(
            static fn (string $sql, mixed ...$params): mixed => array_key_exists((string) ($params[0] ?? ''), $settings)
                ? json_encode($settings[(string) $params[0]])
                : null,
        );
        $db->method('fetchAll')->willReturnCallback(
            static function (string $sql, mixed ...$params) use ($store): array {
                $wanted = (array) ($params[0] ?? []);
                if (str_contains($sql, 'economy_accounting_accounts')) {
                    $numbers = array_map('strval', $wanted);
                    return array_values(array_filter(
                        $store->tables['economy_accounting_accounts'],
                        static fn (array $row): bool => in_array((string) $row['number'], $numbers, true),
                    ));
                }
                if (str_contains($sql, 'economy_accbal_balance_accounts')) {
                    $ids = array_map('intval', $wanted);
                    return array_values(array_filter(
                        $store->tables['economy_accbal_balance_accounts'],
                        static fn (array $row): bool => in_array((int) $row['balance'], $ids, true),
                    ));
                }
                $codes = array_map('strval', $wanted);
                return array_values(array_filter(
                    $store->tables['economy_accbal_balances'],
                    static fn (array $row): bool => in_array((string) $row['code'], $codes, true),
                ));
            },
        );
        $db->method('fetchRow')->willReturnCallback(
            static function (string $sql, mixed ...$params) use ($store): ?array {
                if (str_contains($sql, 'COUNT(*)')) {
                    return ['cnt' => 0];
                }
                foreach ($store->tables['economy_accbal_balances'] as $row) {
                    if ((string) $row['code'] === (string) ($params[0] ?? '')) {
                        return $row;
                    }
                }
                return null;
            },
        );
        $db->method('insertRow')->willReturnCallback(
            static function (string $table, array $data) use ($store): int {
                $store->autoIncrement++;
                $store->writes++;
                $store->tables[$table][] = $data + ['id' => $store->autoIncrement];
                return $store->autoIncrement;
            },
        );
        $db->method('execute')->willReturnCallback(static function () use ($store): void {
            $store->writes++;
        });

        $store->db = $db;
        return $store;
    }

    private function seedFile(string $name, array $content): string
    {
        $path = sys_get_temp_dir() . '/shpd_standard_' . $name . '_' . uniqid() . '.jsonc';
        file_put_contents($path, json_encode($content, JSON_UNESCAPED_UNICODE));
        $this->seedFiles[] = $path;
        return $path;
    }

    /** @var list<string> */
    private array $seedFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->seedFiles as $path) {
            @unlink($path);
        }
    }

    // ── accountChart ─────────────────────────────────────────────────────────

    public function testAccountChartWithoutTheChartKindIsBlocked(): void
    {
        $store = $this->recordingDb();
        $fill = new AccountChartFill();
        $context = new StandardContext($store->db);

        $missing = $fill->missing($context);

        $this->assertSame(StandardMissing::BLOCKED_NO_CHART_KIND, $missing->blocked);
        $this->assertFalse($missing->isSettled());
        $this->assertSame(0, $fill->fill($context), 'bez druhu osnovy se nic nedoplní');
        $this->assertSame(0, $store->writes);
    }

    public function testAccountChartFillsWhatIsMissing(): void
    {
        $seed = $this->seedFile('chart', [
            ['number' => '5', 'name' => 'Náklady', 'account_kind' => 2],
            ['number' => '501', 'name' => 'Spotřeba materiálu', 'account_kind' => 2],
            ['number' => '501100', 'name' => 'Spotřeba materiálu', 'account_kind' => 2],
        ]);
        $store = $this->recordingDb(
            ['economy.accountChart' => 'default'],
            [['id' => 1, 'number' => '501', 'name' => 'Vlastní název']],
        );
        $fill = new AccountChartFill($seed);
        $context = new StandardContext($store->db);

        $missing = $fill->missing($context);
        $this->assertSame(['5', '501100'], $missing->keys);
        $this->assertSame(2, $missing->count);
        $this->assertSame(0, $store->writes, 'missing() jen čte');

        $this->assertSame(2, $fill->fill($context));
        $this->assertSame('Vlastní název', $store->tables['economy_accounting_accounts'][0]['name'], 'existující účet se nemění');
        $this->assertTrue($fill->missing($context)->isSettled());
        $this->assertSame(0, $fill->fill($context), 'druhý běh nic');
    }

    public function testDefaultAccountChartSeedFollowsTheChartKind(): void
    {
        foreach (['default', 'npo'] as $kind) {
            $store = $this->recordingDb(['economy.accountChart' => $kind]);
            $missing = (new AccountChartFill())->missing(new StandardContext($store->db));

            $this->assertNull($missing->blocked);
            $this->assertGreaterThan(100, $missing->count, "výchozí osnova druhu {$kind}");
        }
    }

    // ── systemAccounts ───────────────────────────────────────────────────────

    public function testSystemAccountsComeFromTheProvisioners(): void
    {
        $store = $this->recordingDb();
        $fill = new SystemAccountsFill();
        $context = new StandardContext($store->db, ['economy.accounting', 'economy.accbal']);

        $expected = [
            ...array_column(TransitAccountsProvisioner::ACCOUNTS, 'number'),
            ...array_column(OffBalanceAccountsProvisioner::ACCOUNTS, 'number'),
            ...array_column(ClearingInfrastructureProvisioner::ACCOUNTS, 'number'),
        ];
        $missing = $fill->missing($context);
        $this->assertSame($expected, $missing->keys);
        $this->assertSame(0, $store->writes, 'missing() jen čte');

        $this->assertSame(count($expected), $fill->fill($context));
        $this->assertSame($expected, array_column($store->tables['economy_accounting_accounts'], 'number'));
        $this->assertTrue($fill->missing($context)->isSettled());
    }

    public function testClearingAccountsNeedTheBalancesModule(): void
    {
        $store = $this->recordingDb();
        $fill = new SystemAccountsFill();
        $context = new StandardContext($store->db, ['economy.accounting']);

        $this->assertNotContains('261200', $fill->missing($context)->keys);
        $fill->fill($context);
        $this->assertNotContains('261200', array_column($store->tables['economy_accounting_accounts'], 'number'));
    }

    public function testSystemAccountsNeverTouchExistingRows(): void
    {
        // Podrozvahový účet ze zdroje s povahou Aktiva: plnič ho nechá být —
        // opravu povahy dělá jen ds-upgrade.
        $store = $this->recordingDb([], [['id' => 1, 'number' => '75', 'account_kind' => 0]]);
        $fill = new SystemAccountsFill();
        $context = new StandardContext($store->db, ['economy.accounting']);

        $before = $store->tables['economy_accounting_accounts'][0];
        $created = $fill->fill($context);

        $this->assertSame($before, $store->tables['economy_accounting_accounts'][0]);
        $this->assertSame($created, $store->writes, 'jen vkládání chybějících účtů, žádný UPDATE');
    }

    // ── balances ─────────────────────────────────────────────────────────────

    public function testBalancesFillDefaultGroupsAndTheClearingGroup(): void
    {
        $seed = $this->seedFile('balances', [[
            'code' => 'receivables',
            'name' => 'Pohledávky',
            'accounts' => [
                ['account_number' => '311', 'acc_side' => 0, 'bal_side' => 0, 'modify_sign' => false],
                ['account_number' => '311', 'acc_side' => 1, 'bal_side' => 1, 'modify_sign' => false],
            ],
        ]]);
        $store = $this->recordingDb();
        $fill = new BalancesFill($seed);
        $context = new StandardContext($store->db);

        $missing = $fill->missing($context);
        $this->assertSame(['receivables', 'unmatched_payments'], $missing->keys);
        // Skupina seedu + skupina nespárovaných plateb se čtyřmi řádky.
        $this->assertSame(1 + 1 + 4, $missing->count);
        $this->assertSame(0, $store->writes, 'missing() jen čte');

        $this->assertSame($missing->count, $fill->fill($context));
        $this->assertSame(['receivables', 'unmatched_payments'], array_column($store->tables['economy_accbal_balances'], 'code'));
        $this->assertNull($store->tables['economy_accbal_balances'][0]['provisioning_variant'], 'výchozí varianta, ne legacy');
        $this->assertTrue($fill->missing($context)->isSettled());
        $this->assertSame(0, $fill->fill($context), 'druhý běh nic');
    }

    public function testDefaultBalancesSeedCarriesTheClearingGroupOnce(): void
    {
        $store = $this->recordingDb();
        $fill = new BalancesFill();
        $context = new StandardContext($store->db);

        $missing = $fill->missing($context);
        $this->assertSame(1, count(array_keys($missing->keys, 'unmatched_payments', true)));
        $this->assertSame(count($missing->keys), $missing->count, 'na prázdném zdroji chybí jen skupiny');

        $this->assertSame($missing->count, $fill->fill($context));
        $this->assertTrue($fill->missing($context)->isSettled());
    }

    public function testExistingGroupGetsOnlyItsMissingRows(): void
    {
        $seed = $this->seedFile('balances', [[
            'code' => 'receivables',
            'name' => 'Pohledávky',
            'accounts' => [
                ['account_number' => '311', 'acc_side' => 0, 'bal_side' => 0, 'modify_sign' => false],
                ['account_number' => '315', 'acc_side' => 0, 'bal_side' => 0, 'modify_sign' => false],
            ],
        ]]);
        $store = $this->recordingDb(
            [],
            [],
            [['id' => 1, 'code' => 'receivables', 'name' => 'Naše pohledávky'], ['id' => 2, 'code' => 'unmatched_payments']],
            [
                ['id' => 10, 'balance' => 1, 'account_number' => '311', 'acc_side' => 0, 'bal_side' => 0, 'modify_sign' => 0, 'sort_order' => 10],
                ...array_map(
                    static fn (array $acc, int $i): array => ['id' => 20 + $i, 'balance' => 2, 'sort_order' => 10 * ($i + 1), 'modify_sign' => $acc['modify_sign'] ? 1 : 0] + $acc,
                    ClearingInfrastructureProvisioner::GROUP['accounts'],
                    array_keys(ClearingInfrastructureProvisioner::GROUP['accounts']),
                ),
            ],
        );
        $fill = new BalancesFill($seed);
        $context = new StandardContext($store->db);

        $missing = $fill->missing($context);
        $this->assertSame([], $missing->keys, 'žádná skupina nechybí');
        $this->assertSame(1, $missing->count, 'chybí jen řádek 315');
        $this->assertSame(1, $fill->fill($context));
        $this->assertSame('Naše pohledávky', $store->tables['economy_accbal_balances'][0]['name']);
    }

    // ── registr ──────────────────────────────────────────────────────────────

    public function testRegistryKnowsExactlyTheDeclaredFills(): void
    {
        $fills = StandardFills::default();
        foreach (StandardFills::IDS as $id) {
            $this->assertSame(
                $id,
                array_search($fills->get($id)::class, [
                    StandardFills::ACCOUNT_CHART => AccountChartFill::class,
                    StandardFills::SYSTEM_ACCOUNTS => SystemAccountsFill::class,
                    StandardFills::BALANCES => BalancesFill::class,
                    StandardFills::UNITS => UnitsFill::class,
                    StandardFills::ITEM_KINDS => ItemKindsFill::class,
                    StandardFills::NUMBER_SERIES => NumberSeriesFill::class,
                    StandardFills::PLACE_KINDS => PlaceKindsFill::class,
                    StandardFills::VAT_GROUPS => VatGroupsFill::class,
                ], true),
            );
        }

        $own = new AccountChartFill('/tmp/own.jsonc');
        $this->assertSame($own, $fills->with(StandardFills::ACCOUNT_CHART, $own)->get(StandardFills::ACCOUNT_CHART));
        $this->assertNotSame($own, $fills->get(StandardFills::ACCOUNT_CHART), 'původní registr se nemění');

        $this->expectException(\LogicException::class);
        $fills->get('nothing');
    }
}
