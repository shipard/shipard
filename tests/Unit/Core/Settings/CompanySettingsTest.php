<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Settings;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Settings\AccountChartParameters;
use Shipard\Core\Settings\BrandingStorage;
use Shipard\Core\Settings\CompanySettings;
use Shipard\Core\Settings\LayerCParameters;
use Shipard\Module\Core\Exchange\Export\SetupExporter;

/**
 * Výčet nastavení firmy (#56 D13, U18) — jedno místo pro datové sady i pro
 * reset, který má zdroj dat vrátit do stavu „ještě nenastaveno“.
 */
class CompanySettingsTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function keys(): array
    {
        return [
            // Čí zdroj dat je a jak firma účtuje.
            'name' => ['app.name', true],
            'short name' => ['app.shortName', true],
            'account chart' => [AccountChartParameters::KIND, true],
            'account chart seeding' => [AccountChartParameters::SEED, true],
            'fiscal year start' => ['economy.fiscalYearStartMonth', true],
            'home currency' => ['economy.homeCurrency', true],
            'vat agenda' => ['economy.vatAgenda', true],
            'document dimensions' => ['economy.accounting.dimension.asset', true],
            'series of a module' => ['economy.assets.accountingSeries', true],
            // Co si uživatel nastavil pro sebe nebo pro provoz.
            'theme' => ['app.theme', false],
            'shell' => ['app.shell', false],
            'icon' => [BrandingStorage::SLOT_SETTINGS_KEYS['icon'] ?? 'app.icon', false],
            'default sender' => ['mail.defaultFrom', false],
            'print look' => ['core.prints.accentColor', false],
            'document author' => ['docs.autoAuthor', false],
            // Značka převodu hodnot osnovy — bez ní by se chybějící doplňování po resetu samo zapnulo.
            'upgrade marker' => [AccountChartParameters::CONVERTED_MARKER, false],
            // Prefix je `economy.`, ne `economy`.
            'prefix without the dot' => ['economyOther', false],
            'empty' => ['', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('keys')]
    public function testCovers(string $key, bool $expected): void
    {
        $this->assertSame($expected, CompanySettings::covers($key));
    }

    public function testTheListIsTheOneFromTheTask(): void
    {
        $this->assertSame(['economy.'], CompanySettings::PREFIXES);
        $this->assertSame(['app.name', 'app.shortName'], CompanySettings::KEYS);
    }

    public function testEveryDecisionOfTheSetupGuideIsACompanySetting(): void
    {
        // Po resetu s nastavením firmy se průvodce nastavením musí zeptat znovu
        // na všechno: žádný rozhodovací parametr nesmí zůstat mimo výčet.
        $this->assertNotSame([], LayerCParameters::keys());
        foreach (LayerCParameters::keys() as $key) {
            $this->assertTrue(CompanySettings::covers($key), "parametr {$key} by reset nechal rozhodnutý");
        }
    }

    public function testExistingKeysAreTheCompanyKeysTheDataSourceHas(): void
    {
        $query = null;
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(function (mixed ...$args) use (&$query): array {
            $query = $args;
            return [
                ['key' => 'economy.vatAgenda'],
                ['key' => 'app.theme'],
                ['key' => 'app.name'],
                ['key' => 'mail.defaultFrom'],
                ['key' => 'economy.accountChart'],
                ['key' => AccountChartParameters::CONVERTED_MARKER],
            ];
        });

        $this->assertSame(['app.name', 'economy.accountChart', 'economy.vatAgenda'], CompanySettings::existingKeys($db));
        $this->assertStringContainsString('core_system_settings', (string) $query[0]);
    }

    public function testDatasetCarriesCompanySettingsPlusAppearance(): void
    {
        // Sada čte výčet odtud; navíc má jen vzhled a rozložení, míň jen id řad dokladů.
        foreach (self::keys() as [$key, $company]) {
            $portable = SetupExporter::isPortableSetting($key);
            if (in_array($key, SetupExporter::SETTINGS_EXCLUDED, true)) {
                $this->assertFalse($portable, $key);
            } elseif (in_array($key, SetupExporter::SETTINGS_APPEARANCE_KEYS, true)) {
                $this->assertTrue($portable, $key);
                $this->assertFalse($company, $key);
            } else {
                $this->assertSame($company, $portable, $key);
            }
        }
        $this->assertSame(['app.theme', 'app.shell'], SetupExporter::SETTINGS_APPEARANCE_KEYS);
    }
}
