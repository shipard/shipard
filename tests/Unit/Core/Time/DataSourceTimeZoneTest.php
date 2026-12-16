<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Time;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Time\DataSourceTimeZone;
use Shipard\Core\Time\ResolvedTimeZone;
use Shipard\Core\Time\TimeZoneException;

/** Určení a uplatnění časové zóny zdroje dat (#179 D2, D3). */
class DataSourceTimeZoneTest extends TestCase
{
    private string $dsDir;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd-ds-time-zone-' . uniqid();
        mkdir($this->dsDir . '/config', 0755, true);
    }

    protected function tearDown(): void
    {
        DataSourceTimeZone::server();
        exec('rm -rf ' . escapeshellarg($this->dsDir));
    }

    private static function modules(): ModulePathResolver
    {
        return new ModulePathResolver([dirname(__DIR__, 4) . '/modules']);
    }

    /** @param array<string, mixed> $extra */
    private function config(array $extra = []): DataSourceConfig
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode([
            'id'            => 'abcd-efgh-ijkl-mnop',
            'name'          => 'Test DS',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created'       => '2026-03-12T10:00:00+01:00',
        ] + $extra));
        return new DataSourceConfig($this->dsDir);
    }

    public function testKeyInMainJsonWins(): void
    {
        $resolved = DataSourceTimeZone::resolve($this->config(['country' => 'cz', 'timeZone' => 'Europe/London']), self::modules());

        $this->assertSame('Europe/London', $resolved->zone);
        $this->assertSame(ResolvedTimeZone::SOURCE_CONFIG, $resolved->source);
    }

    public function testMissingKeyFallsBackToTheCountry(): void
    {
        $resolved = DataSourceTimeZone::resolve($this->config(['country' => 'sk']), self::modules());

        $this->assertSame('Europe/Bratislava', $resolved->zone);
        $this->assertSame(ResolvedTimeZone::SOURCE_COUNTRY, $resolved->source);
    }

    public function testMissingCountryMeansCzechia(): void
    {
        // Přechodný fallback DataSourceConfig::getCountry() pro zdroje dat bez klíče country.
        $this->assertSame('Europe/Prague', DataSourceTimeZone::resolve($this->config(), self::modules())->zone);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidZones(): iterable
    {
        yield 'neznámé jméno' => ['Mars/Olympus'];
        yield 'posun' => ['+02:00'];
        yield 'zkratka' => ['CEST'];
        yield 'zastaralý alias' => ['Europe/Kiev'];
        yield 'jiná velikost písmen' => ['europe/prague'];
        yield 'prázdný řetězec' => [''];
        yield 'null' => [null];
        yield 'číslo' => [2];
        yield 'pole' => [['Europe/Prague']];
    }

    #[DataProvider('invalidZones')]
    public function testInvalidKeyFailsEvenWithACountryDefault(mixed $value): void
    {
        $config = $this->config(['country' => 'cz', 'timeZone' => $value]);

        try {
            DataSourceTimeZone::resolve($config, self::modules());
            $this->fail('neplatná zóna prošla');
        } catch (TimeZoneException $e) {
            $this->assertSame(TimeZoneException::INVALID, $e->reason);
            $this->assertStringContainsString('not a valid IANA time zone name', $e->getMessage());
        }
    }

    public function testMissingKeyAndCountryWithoutADefaultFails(): void
    {
        try {
            DataSourceTimeZone::resolve($this->config(['country' => 'us']), self::modules());
            $this->fail('země bez výchozí zóny prošla');
        } catch (TimeZoneException $e) {
            $this->assertSame(TimeZoneException::MISSING, $e->reason);
            $this->assertStringContainsString("country 'us' has no default time zone", $e->getMessage());
        }
    }

    public function testCountryWithoutADefaultIsFineWithTheKey(): void
    {
        $resolved = DataSourceTimeZone::resolve($this->config(['country' => 'us', 'timeZone' => 'America/New_York']), self::modules());

        $this->assertSame('America/New_York', $resolved->zone);
    }

    public function testResolveMainConfigMatchesResolve(): void
    {
        $modules = self::modules();

        $this->assertEquals(
            new ResolvedTimeZone('Europe/Prague', ResolvedTimeZone::SOURCE_COUNTRY),
            DataSourceTimeZone::resolveMainConfig(['country' => 'cz'], $modules),
        );
        $this->assertEquals(
            new ResolvedTimeZone('Europe/Prague', ResolvedTimeZone::SOURCE_COUNTRY),
            DataSourceTimeZone::resolveMainConfig([], $modules),
        );
        $this->assertEquals(
            new ResolvedTimeZone('UTC', ResolvedTimeZone::SOURCE_CONFIG),
            DataSourceTimeZone::resolveMainConfig(['country' => 'us', 'timeZone' => 'UTC'], $modules),
        );

        $this->expectException(TimeZoneException::class);
        DataSourceTimeZone::resolveMainConfig(['timeZone' => null], $modules);
    }

    public function testApplySetsTheProcessZoneAndServerResetsIt(): void
    {
        DataSourceTimeZone::apply($this->config(['timeZone' => 'Europe/Prague']), self::modules());
        $this->assertSame('Europe/Prague', date_default_timezone_get());
        // Silvestr 23:30 UTC je v Praze už Nový rok.
        $this->assertSame('2027-01-01', date('Y-m-d', gmmktime(23, 30, 0, 12, 31, 2026)));

        DataSourceTimeZone::server();
        $this->assertSame('UTC', date_default_timezone_get());
        $this->assertSame('2026-12-31', date('Y-m-d', gmmktime(23, 30, 0, 12, 31, 2026)));
    }

    public function testFailedApplyKeepsTheProcessZone(): void
    {
        DataSourceTimeZone::server();
        try {
            DataSourceTimeZone::apply($this->config(['timeZone' => 'Nowhere/City']), self::modules());
            $this->fail('neplatná zóna prošla');
        } catch (TimeZoneException) {
            $this->assertSame('UTC', date_default_timezone_get());
        }
    }

    public function testApplyForDirectoryInsideADataSource(): void
    {
        $this->config(['country' => 'sk']);

        $this->assertNull(DataSourceTimeZone::applyForDirectory($this->dsDir, self::modules()));
        $this->assertSame('Europe/Bratislava', date_default_timezone_get());
    }

    public function testApplyForDirectoryOutsideADataSourceIsUtc(): void
    {
        date_default_timezone_set('Europe/Prague');

        $this->assertNull(DataSourceTimeZone::applyForDirectory(sys_get_temp_dir(), self::modules()));
        $this->assertSame('UTC', date_default_timezone_get());
    }

    public function testApplyForDirectoryReportsAnUndeterminableZoneAndStaysInUtc(): void
    {
        $this->config(['timeZone' => 'Nowhere/City']);
        date_default_timezone_set('Europe/Prague');

        $error = DataSourceTimeZone::applyForDirectory($this->dsDir, self::modules());

        $this->assertIsString($error);
        $this->assertStringContainsString("'Nowhere/City'", $error);
        $this->assertSame('UTC', date_default_timezone_get());
    }

    public function testApplyForDirectoryLeavesAnUnusableMainJsonToTheCommand(): void
    {
        file_put_contents($this->dsDir . '/config/main.json', '{not json');

        $this->assertNull(DataSourceTimeZone::applyForDirectory($this->dsDir, self::modules()));
        $this->assertSame('UTC', date_default_timezone_get());
    }

    public function testConfigGetters(): void
    {
        $without = $this->config();
        $this->assertFalse($without->hasTimeZone());
        $this->assertNull($without->getTimeZone());

        $with = $this->config(['timeZone' => 'Europe/Prague']);
        $this->assertTrue($with->hasTimeZone());
        $this->assertSame('Europe/Prague', $with->getTimeZone());

        $broken = $this->config(['timeZone' => 7]);
        $this->assertTrue($broken->hasTimeZone());
        $this->assertNull($broken->getTimeZone());
        $this->assertSame(7, $broken->getTimeZoneRaw());

        $this->assertContains('timeZone', DataSourceConfig::CORE_KEYS, 'sekce modulu ho číst nesmí');
    }
}
