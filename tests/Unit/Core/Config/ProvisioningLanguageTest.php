<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ProvisioningLanguage;

/**
 * Jazyk výchozích dat zdroje dat (#223 U28): `defaultLanguage`, bez klíče
 * hlavní jazyk země, je-li to jazyk rozhraní, jinak `en`.
 */
class ProvisioningLanguageTest extends TestCase
{
    private const COUNTRIES = [
        'cz' => ['languages' => ['cs']],
        'sk' => ['languages' => ['sk']],
        'gb' => ['languages' => ['en']],
        'ch' => ['languages' => ['de', 'fr', 'it']],
        'ca' => ['languages' => ['en', 'fr']],
        'aq' => ['languages' => []],
        'xx' => ['name' => 'Bez jazyků'],
    ];

    private string $dsDir;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shipard_provlang_' . uniqid();
        mkdir($this->dsDir . '/config/configuration', 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dsDir . '/config/configuration/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dsDir . '/config/configuration');
        @unlink($this->dsDir . '/config/main.json');
        rmdir($this->dsDir . '/config');
        rmdir($this->dsDir);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function countries(): iterable
    {
        yield 'česká země' => ['cz', 'cs'];
        yield 'velikost písmen a mezery' => [' CZ ', 'cs'];
        yield 'anglicky mluvící země' => ['gb', 'en'];
        yield 'rozhoduje první jazyk země' => ['ca', 'en'];
        yield 'hlavní jazyk není jazyk rozhraní' => ['sk', 'en'];
        yield 'vícejazyčná země bez jazyka rozhraní na prvním místě' => ['ch', 'en'];
        yield 'země bez jazyků' => ['aq', 'en'];
        yield 'země bez pole languages' => ['xx', 'en'];
        yield 'země mimo číselník' => ['zz', 'en'];
        yield 'prázdná země' => ['', 'en'];
    }

    #[DataProvider('countries')]
    public function testLanguageOfCountry(string $country, string $expected): void
    {
        $this->assertSame($expected, ProvisioningLanguage::ofCountry($country, self::COUNTRIES));
    }

    public function testDeclaredLanguageWinsOverTheCountry(): void
    {
        $this->writeCompiled('en', self::COUNTRIES);

        $this->assertSame('en', ProvisioningLanguage::forDataSource($this->dsConfig(['defaultLanguage' => 'en', 'country' => 'cz']), $this->dsDir));
        $this->assertSame('cs', ProvisioningLanguage::forDataSource($this->dsConfig(['defaultLanguage' => 'cs', 'country' => 'gb']), $this->dsDir));
    }

    public function testWithoutTheKeyTheCountryDecides(): void
    {
        $this->writeCompiled('en', self::COUNTRIES);

        $this->assertSame('cs', ProvisioningLanguage::forDataSource($this->dsConfig(['country' => 'cz']), $this->dsDir));
        $this->assertSame('en', ProvisioningLanguage::forDataSource($this->dsConfig(['country' => 'sk']), $this->dsDir));
        $this->assertSame('cs', ProvisioningLanguage::forDataSource($this->dsConfig(['defaultLanguage' => '', 'country' => 'cz']), $this->dsDir), 'prázdný klíč = neuvedený');
    }

    /** Zdroj dat z doby před klíčem `country` se bere jako český (`getCountry()`). */
    public function testWithoutKeyAndCountryTheCountryFallbackApplies(): void
    {
        $this->writeCompiled('en', self::COUNTRIES);

        $this->assertSame('cs', ProvisioningLanguage::forDataSource($this->dsConfig([]), $this->dsDir));
    }

    public function testWithoutCompiledConfigOrCountriesItIsEnglish(): void
    {
        $this->assertSame('en', ProvisioningLanguage::forDataSource($this->dsConfig(['country' => 'cz']), $this->dsDir), 'bez kompilátu');

        $this->writeCompiled('en', null);
        $this->assertSame('en', ProvisioningLanguage::forDataSource($this->dsConfig(['country' => 'cz']), $this->dsDir), 'bez číselníku zemí');
    }

    /** Getter jazyka rozhraní se pravidlem nemění. */
    public function testInterfaceLanguageGetterIsUntouched(): void
    {
        $config = $this->dsConfig(['country' => 'cz']);

        $this->assertFalse($config->hasDefaultLanguage());
        $this->assertSame('en', $config->getDefaultLanguage());
        $this->assertTrue($this->dsConfig(['defaultLanguage' => 'cs'])->hasDefaultLanguage());
    }

    /** @param array<string, mixed> $extra */
    private function dsConfig(array $extra): DataSourceConfig
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode($extra + [
            'id'            => 'abcd-efgh-ijkl-mnop',
            'name'          => 'Test DS',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created'       => '2026-03-12T10:00:00+01:00',
        ]));
        return new DataSourceConfig($this->dsDir);
    }

    /** @param array<string, mixed>|null $countries null = kompilát bez číselníku zemí */
    private function writeCompiled(string $language, ?array $countries): void
    {
        file_put_contents(
            $this->dsDir . '/config/configuration/compiled.' . $language . '.json',
            json_encode(['items' => $countries !== null ? ['world.base.countries' => $countries] : []]),
        );
    }
}
