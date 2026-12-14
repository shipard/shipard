<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Time;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Time\CountryTimeZones;
use Shipard\Core\Time\DataSourceTimeZone;
use Shipard\Core\Utils\JsoncParser;

/** Výchozí zóny zemí v datech `world.base` (#179 D2). */
class CountryTimeZonesTest extends TestCase
{
    private static function modules(): ModulePathResolver
    {
        return new ModulePathResolver([dirname(__DIR__, 4) . '/modules']);
    }

    public function testEveryTimeZoneInTheDataIsAValidZone(): void
    {
        $zones = CountryTimeZones::all(self::modules());

        $this->assertGreaterThan(150, count($zones));
        foreach ($zones as $country => $zone) {
            $this->assertTrue(DataSourceTimeZone::isValid($zone), "{$country}: {$zone}");
        }
    }

    public function testCzechiaAndSlovakia(): void
    {
        $this->assertSame('Europe/Prague', CountryTimeZones::zoneOf('cz', self::modules()));
        $this->assertSame('Europe/Bratislava', CountryTimeZones::zoneOf('sk', self::modules()));
    }

    public function testEuropeanCountriesWithMoreZonesHaveTheMainOne(): void
    {
        $expected = ['de' => 'Europe/Berlin', 'es' => 'Europe/Madrid', 'pt' => 'Europe/Lisbon', 'ua' => 'Europe/Kyiv'];
        foreach ($expected as $country => $zone) {
            $this->assertSame($zone, CountryTimeZones::zoneOf($country, self::modules()), $country);
        }
    }

    public function testCountriesWithMoreZonesOutsideEuropeHaveNone(): void
    {
        foreach (['us', 'ru', 'ca', 'au', 'br', 'kz'] as $country) {
            $this->assertNull(CountryTimeZones::zoneOf($country, self::modules()), $country);
        }
        $this->assertNull(CountryTimeZones::zoneOf('zz', self::modules()), 'neznámá země');
    }

    /** Země s jedinou zónou podle PHP ji mají v datech — nová země bez pole by tiše vyžadovala --time-zone. */
    public function testSingleZoneCountriesAreComplete(): void
    {
        $modules = self::modules();
        $file = $modules->getPath(CountryTimeZones::MODULE) . '/' . CountryTimeZones::FILE;
        $countries = JsoncParser::parse((string) file_get_contents($file));

        $missing = [];
        foreach (array_keys($countries) as $country) {
            $ids = \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, strtoupper((string) $country));
            if (count($ids) === 1 && CountryTimeZones::zoneOf((string) $country, $modules) !== $ids[0]) {
                $missing[] = $country;
            }
        }
        $this->assertSame([], $missing);
    }

    public function testMissingModuleOrFileGivesNoZones(): void
    {
        $empty = sys_get_temp_dir() . '/shpd-country-zones-' . uniqid();
        mkdir($empty . '/world/base', 0755, true);
        try {
            $this->assertSame([], CountryTimeZones::all(new ModulePathResolver([$empty])), 'bez modulu');

            file_put_contents($empty . '/world/base/module.jsonc', '{"id": "world.base", "name": "World"}');
            $this->assertSame([], CountryTimeZones::all(new ModulePathResolver([$empty])), 'bez souboru zemí');
        } finally {
            exec('rm -rf ' . escapeshellarg($empty));
        }
    }
}
