<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Settings;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Settings\AccountChartParameters;
use Shipard\Core\Settings\SettingsStore;

/**
 * Druh osnovy a doplňování výchozí osnovy jako dva parametry (#185 D90):
 * čtení a převod hodnot z doby před rozdělením.
 */
class AccountChartParametersTest extends TestCase
{
    /** @var array<string, string> klíč → JSON, jak leží v core_system_settings */
    private array $kv = [];

    private const MARKER = AccountChartParameters::CONVERTED_MARKER;

    /** @return array<string, array{mixed, mixed, bool, array<string, string|bool>}> */
    public static function legacy(): array
    {
        $kind = AccountChartParameters::KIND;
        $seed = AccountChartParameters::SEED;
        return [
            'none → default + nedoplňovat' => ['none', null, true, [$kind => 'default', $seed => false]],
            'none i po prvním běhu' => ['none', null, false, [$kind => 'default', $seed => false]],
            'none s rozhodnutým doplňováním' => ['none', true, true, [$kind => 'default']],
            'default bez doplňování' => ['default', null, true, [$seed => true]],
            'npo bez doplňování' => ['npo', null, true, [$seed => true]],
            'default bez doplňování na novém zdroji' => ['default', null, false, []],
            'druh chybí' => [null, null, true, []],
            'druh chybí, doplňování je' => [null, false, true, []],
            'doplňování už existuje (ano)' => ['default', true, true, []],
            'doplňování už existuje (ne)' => ['npo', false, true, []],
            'neznámý druh' => ['foo', null, true, []],
        ];
    }

    /** @param array<string, string|bool> $expected */
    #[DataProvider('legacy')]
    public function testConvertLegacy(mixed $kind, mixed $seed, bool $fillMissingSeed, array $expected): void
    {
        $this->assertSame($expected, AccountChartParameters::convertLegacy($kind, $seed, $fillMissingSeed));
    }

    public function testStoredNoneBecomesDefaultWithoutSeeding(): void
    {
        $settings = $this->store(['economy.accountChart' => 'none']);

        $changes = AccountChartParameters::convertStored($settings);

        $this->assertSame(['economy.accountChart' => 'default', 'economy.accountChartSeed' => false], $changes);
        $this->assertSame('"default"', $this->kv['economy.accountChart']);
        $this->assertSame('false', $this->kv['economy.accountChartSeed']);
        $this->assertSame('true', $this->kv[self::MARKER]);
    }

    public function testStoredKindGetsSeedingOnTheFirstRunOnly(): void
    {
        $settings = $this->store(['economy.accountChart' => 'npo']);

        $this->assertSame(['economy.accountChartSeed' => true], AccountChartParameters::convertStored($settings));
        $this->assertSame('true', $this->kv['economy.accountChartSeed']);

        // Druhý běh nic nemění — ani s novou instancí úložiště.
        $this->assertSame([], AccountChartParameters::convertStored(new SettingsStore($this->db())));
    }

    public function testUndecidedKindStaysUndecidedAndTheSourceIsMarked(): void
    {
        $settings = $this->store([]);

        $this->assertSame([], AccountChartParameters::convertStored($settings));
        $this->assertArrayNotHasKey('economy.accountChart', $this->kv);
        $this->assertArrayNotHasKey('economy.accountChartSeed', $this->kv);
        $this->assertSame('true', $this->kv[self::MARKER]);
    }

    public function testKindDecidedAfterTheFirstRunKeepsSeedingUndecided(): void
    {
        // Nový zdroj dat: převod proběhl bez druhu, druh padl až potom —
        // chybějící doplňování je rozhodnutí, které ještě nepadlo (D2, D6).
        $settings = $this->store([]);
        AccountChartParameters::convertStored($settings);
        $settings->set('economy.accountChart', 'npo');

        $this->assertSame([], AccountChartParameters::convertStored(new SettingsStore($this->db())));
        $this->assertArrayNotHasKey('economy.accountChartSeed', $this->kv);
    }

    public function testExistingSeedingIsNeverRewritten(): void
    {
        $settings = $this->store(['economy.accountChart' => 'default', 'economy.accountChartSeed' => false]);

        $this->assertSame([], AccountChartParameters::convertStored($settings));
        $this->assertSame('false', $this->kv['economy.accountChartSeed']);
    }

    public function testReadsKindAndSeeding(): void
    {
        $undecided = $this->store([]);
        $this->assertNull(AccountChartParameters::kind($undecided));
        $this->assertNull(AccountChartParameters::seed($undecided));
        $this->assertNull(AccountChartParameters::kindToSeed($undecided));

        $kindOnly = $this->store(['economy.accountChart' => 'default']);
        $this->assertSame('default', AccountChartParameters::kind($kindOnly));
        $this->assertNull(AccountChartParameters::kindToSeed($kindOnly), 'nerozhodnuté doplňování = neseedovat');

        $custom = $this->store(['economy.accountChart' => 'npo', 'economy.accountChartSeed' => false]);
        $this->assertSame('npo', AccountChartParameters::kind($custom), 'druh platí i bez doplňování');
        $this->assertFalse(AccountChartParameters::seed($custom));
        $this->assertNull(AccountChartParameters::kindToSeed($custom));

        $seeded = $this->store(['economy.accountChart' => 'npo', 'economy.accountChartSeed' => true]);
        $this->assertSame('npo', AccountChartParameters::kindToSeed($seeded));

        $seedOnly = $this->store(['economy.accountChartSeed' => true]);
        $this->assertNull(AccountChartParameters::kindToSeed($seedOnly), 'nerozhodnutý druh = neseedovat');

        $legacy = $this->store(['economy.accountChart' => 'none', 'economy.accountChartSeed' => true]);
        $this->assertNull(AccountChartParameters::kind($legacy), 'none už druh není');
        $this->assertNull(AccountChartParameters::kindToSeed($legacy));
    }

    /** @param array<string, mixed> $settings */
    private function store(array $settings): SettingsStore
    {
        $this->kv = array_map(static fn (mixed $value): string => (string) json_encode($value), $settings);
        return new SettingsStore($this->db());
    }

    private function db(): DataSourceConnection
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturnCallback(
            fn (mixed ...$args): ?string => $this->kv[(string) ($args[1] ?? '')] ?? null,
        );
        $db->method('execute')->willReturnCallback(function (mixed ...$args): void {
            $this->kv[(string) $args[1]] = (string) $args[2];
        });
        $db->method('deleteWhere')->willReturnCallback(function (mixed ...$args): void {
            unset($this->kv[(string) $args[2]]);
        });
        return $db;
    }
}
