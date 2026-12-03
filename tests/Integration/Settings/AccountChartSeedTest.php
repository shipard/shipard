<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Settings;

use Shipard\Api\AuthContext;
use Shipard\Api\Controller\SetupController;
use Shipard\Api\Request;
use Shipard\Core\Alerts\AlertCheckRegistry;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Settings\AccountChartParameters;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Economy\Accounting\AccountChartProvisioner;
use Shipard\Module\Economy\Accounting\AccountingRules;
use Shipard\Module\Economy\Accounting\Checks\UndecidedAccountChartCheck;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Druh osnovy a doplňování výchozí osnovy jako dva parametry (#185 D90)
 * nad skutečnou databází: výchozí osnova se doplní jen s rozhodnutým druhem
 * a doplňováním Ano, druh řídí účetní pravidla i bez doplňování.
 *
 * Celý test běží v transakci, která se vrací — nastavení ani rozvrh zdroje
 * dat se nemění. `ds-upgrade` dělá tytéž dva kroky (převod hodnot
 * a provisioner druhu), test je volá přímo.
 */
class AccountChartSeedTest extends IntegrationTestCase
{
    private const ACCOUNTS = 'economy_accounting_accounts';

    private ModulePathResolver $modules;
    private bool $inTransaction = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->tables[self::ACCOUNTS])) {
            $this->markTestSkipped('Zdroj dat nemá účetní rozvrh (economy.accounting).');
        }
        $this->modules = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $this->db->begin();
        $this->inTransaction = true;
    }

    protected function onTearDown(): void
    {
        if ($this->inTransaction) {
            $this->db->rollback();
        }
    }

    public function testSwitchingSeedingOnAddsTheMissingAccountsAtOnce(): void
    {
        $number = $this->removeSeedAccount('default');
        $this->decide('default', null);

        $data = $this->save(['economy.accountChartSeed' => true]);

        $this->assertSame([], $data['warnings']);
        $this->assertTrue($this->accountExists($number), "účet {$number} se měl doplnit hned po uložení");
        $this->assertTrue($data['parameters']['economy.accountChartSeed']);
    }

    public function testKindAloneSeedsNothing(): void
    {
        $number = $this->removeSeedAccount('default');
        $this->decide(null, null);

        $data = $this->save(['economy.accountChart' => 'default']);

        $this->assertSame([], $data['warnings']);
        $this->assertFalse($this->accountExists($number), 'nerozhodnuté doplňování = neseedovat');
    }

    public function testSetupCheckReportsTheMissingSeedingDecision(): void
    {
        $this->decide(null, null);

        $data = $this->save(['economy.accountChart' => 'default']);

        $item = $this->chartItem($data);
        $this->assertNotNull($item, 'druh bez rozhodnutého doplňování je dál otevřená položka');
        $this->assertSame(['economy.accountChart', 'economy.accountChartSeed'], $item['parameters']);
        $this->assertSame('default', $data['parameters']['economy.accountChart']);
        $this->assertNull($data['parameters']['economy.accountChartSeed']);

        // Vlastní rozvrh je platné rozhodnutí — položka zmizí.
        $data = $this->save(['economy.accountChartSeed' => false]);
        $this->assertNull($this->chartItem($data));
    }

    public function testSeedingOffAddsNothingAndTheKindStillDrivesTheRules(): void
    {
        $number = $this->removeSeedAccount('npo');
        $this->decide(null, null);
        $before = $this->accountCount();

        $data = $this->save(['economy.accountChart' => 'npo', 'economy.accountChartSeed' => false]);

        $this->assertSame([], $data['warnings']);
        $this->assertSame($before, $this->accountCount(), 'vlastní rozvrh se nedoplňuje');
        $this->assertFalse($this->accountExists($number));

        // Pravidla NNO platí i s vlastním rozvrhem (#122): zaokrouhlení 549 místo 548.
        $config = ConfigRuntime::load($this->realDsPath, 'cs');
        $general = $config->cfgItem('economy.accounting.rules.cz');
        $this->assertIsArray($general);
        $npoMask = AccountingRules::firstMaskForCategory(AccountingRules::effective($general, 'npo'), 'rounding.cost');
        $this->assertNotSame(
            AccountingRules::firstMaskForCategory(AccountingRules::effective($general, 'default'), 'rounding.cost'),
            $npoMask,
        );
        $this->assertSame(
            $npoMask,
            AccountingRules::firstMaskForCategory(
                AccountingRules::resolve($config, $this->db->getDibiConnection()),
                'rounding.cost',
            ),
        );
    }

    public function testUpgradeStepsSeedTheChartOfASourceFromBeforeTheSplit(): void
    {
        // Zdroj dat z doby před rozdělením: druh bez doplňování a bez značky.
        $number = $this->removeSeedAccount('default');
        $this->decide('default', null, converted: false);

        $settings = new SettingsStore($this->db);
        $this->assertSame(['economy.accountChartSeed' => true], AccountChartParameters::convertStored($settings));
        $kind = AccountChartParameters::kindToSeed($settings);
        $this->assertSame('default', $kind);
        $result = AccountChartProvisioner::forKind($this->db, $this->modules, $kind)?->provision();

        $this->assertGreaterThanOrEqual(1, $result['accountChart']['created'] ?? 0);
        $this->assertTrue($this->accountExists($number));
        // Druhý běh nic nemění.
        $again = new SettingsStore($this->db);
        $this->assertSame([], AccountChartParameters::convertStored($again));
        $this->assertSame(
            0,
            AccountChartProvisioner::forKind($this->db, $this->modules, 'default')?->provision()['accountChart']['created'],
        );
    }

    public function testUpgradeStepsKeepACustomChartCustom(): void
    {
        $number = $this->removeSeedAccount('default');
        $this->decide('none', null, converted: false);

        $settings = new SettingsStore($this->db);
        $this->assertSame(
            ['economy.accountChart' => 'default', 'economy.accountChartSeed' => false],
            AccountChartParameters::convertStored($settings),
        );
        $this->assertNull(AccountChartParameters::kindToSeed($settings), 'vlastní rozvrh se nedoplňuje');
        $this->assertSame('default', AccountChartParameters::kind(new SettingsStore($this->db)));
        $this->assertFalse($this->accountExists($number));
    }

    // ── pomocné ─────────────────────────────────────────────────────────────

    /**
     * Uloží parametry cestou Nastavení zdroje dat (POST /_setup/parameters).
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed> data odpovědi
     */
    private function save(array $values): array
    {
        $controller = new SetupController(
            $this->db,
            new AlertCheckRegistry([
                ModuleDefinition::fromArray([
                    'id'          => 'economy.accounting',
                    'name'        => 'Accounting',
                    'alertChecks' => [[
                        'id'       => 'economy.accounting.undecided_account_chart',
                        'name'     => 'Account chart not chosen',
                        'class'    => UndecidedAccountChartCheck::class,
                        'severity' => 'warning',
                        'interval' => '5m',
                        'tags'     => ['setup'],
                    ]],
                ]),
            ], 'cs'),
            ConfigRuntime::load($this->realDsPath, 'cs'),
            'cs',
            $this->modules,
            null,
            $this->tables,
        );
        $payload = $controller->saveParameters(
            Request::fromArray('POST', '/_setup/parameters', [], (string) json_encode(['values' => $values]), []),
            new AuthContext(isAuthenticated: true, userId: 1),
        )->getPayload();

        $this->assertTrue($payload['success'] ?? false, (string) json_encode($payload['error'] ?? null));
        return $payload['data'];
    }

    /**
     * Položka průvodce nad nerozhodnutou osnovou, nebo null.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    private function chartItem(array $data): ?array
    {
        foreach ($data['items'] as $item) {
            if ($item['checkId'] === 'economy.accounting.undecided_account_chart') {
                return $item;
            }
        }
        return null;
    }

    /** Nastaví výchozí stav obou parametrů (null = nerozhodnuto) a značky převodu. */
    private function decide(?string $kind, ?bool $seed, bool $converted = true): void
    {
        $settings = new SettingsStore($this->db);
        $settings->set(AccountChartParameters::KIND, $kind);
        $settings->set(AccountChartParameters::SEED, $seed);
        $settings->set(AccountChartParameters::CONVERTED_MARKER, $converted ? true : null);
    }

    /** Smaže z rozvrhu jeden analytický účet výchozí osnovy druhu a vrátí jeho číslo. */
    private function removeSeedAccount(string $kind): string
    {
        $seedFile = AccountChartProvisioner::seedFile($this->modules, $kind);
        $this->assertNotNull($seedFile);
        $number = null;
        foreach (JsoncParser::parseFile($seedFile) as $entry) {
            if (strlen((string) ($entry['number'] ?? '')) === 6) {
                $number = (string) $entry['number'];
            }
        }
        $this->assertNotNull($number, 'výchozí osnova nemá analytický účet');
        $this->db->getDibiConnection()->query('DELETE FROM %n WHERE number = %s', self::ACCOUNTS, $number);
        return $number;
    }

    private function accountExists(string $number): bool
    {
        return $this->db->getDibiConnection()
            ->fetchSingle('SELECT COUNT(*) FROM %n WHERE number = %s', self::ACCOUNTS, $number) > 0;
    }

    private function accountCount(): int
    {
        return (int) $this->db->getDibiConnection()->fetchSingle('SELECT COUNT(*) FROM %n', self::ACCOUNTS);
    }
}
