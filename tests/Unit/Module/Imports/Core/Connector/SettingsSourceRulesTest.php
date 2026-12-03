<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Connector;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\SettingProposal;
use Shipard\Module\Imports\Core\Connector\SettingsSource;
use Shipard\Module\Imports\Core\Connector\SettingsSourceRules;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithoutMaps;

/**
 * Pravidla návrhů parametrů od konektoru (#185 D73,
 * tasks/import-setup-params.md U4).
 */
class SettingsSourceRulesTest extends TestCase
{
    private const KEYS = ['economy.fiscalYearStartMonth', 'economy.homeCurrency'];

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 6);
        ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 6) . '/modules']));
    }

    public function testProposalsOfThePlanKeysPass(): void
    {
        $this->assertSame([], SettingsSourceRules::violations('testSystem', [], self::KEYS));
        $this->assertSame([], SettingsSourceRules::violations('testSystem', [
            new SettingProposal('economy.homeCurrency', 'eur', 'options.json: currency'),
            // Platnost hodnoty je věc plánu převodu, ne pravidel konektoru.
            new SettingProposal('economy.fiscalYearStartMonth', 13, 'options.json: firstFiscalYearMonth'),
        ], self::KEYS));
    }

    public function testViolationsNameTheConnectorAndTheKey(): void
    {
        $this->assertSame(
            ["Import connector 'testSystem': settingProposals() must return a list"],
            SettingsSourceRules::violations('testSystem', 'economy.homeCurrency', self::KEYS),
        );
        $this->assertSame(
            ["Import connector 'testSystem': settingProposals() must return a list"],
            SettingsSourceRules::violations('testSystem', ['economy.homeCurrency' => new SettingProposal('economy.homeCurrency', 'eur', 'x')], self::KEYS),
        );
        $this->assertSame(
            [
                "Import connector 'testSystem': settingProposals() must return SettingProposal objects",
                "Import connector 'testSystem': proposed setting 'economy.accountChart' is not a parameter of a settings area of the conversion plan",
                "Import connector 'testSystem': setting 'economy.homeCurrency' is proposed twice",
                "Import connector 'testSystem': proposal of the setting 'economy.homeCurrency' has no reason",
            ],
            SettingsSourceRules::violations('testSystem', [
                ['key' => 'economy.homeCurrency', 'value' => 'eur'],
                // Klíč mimo předané klíče plánu.
                new SettingProposal('economy.accountChart', 'default', 'options.json'),
                new SettingProposal('economy.homeCurrency', 'eur', 'options.json: currency'),
                new SettingProposal('economy.homeCurrency', 'czk', "  \n"),
            ], self::KEYS),
        );
    }

    public function testTestConnectorProposesOnlyKeysOfThePlanOfTheAddon(): void
    {
        $connector = new TestSystemConnector();
        $this->assertInstanceOf(SettingsSource::class, $connector);
        $this->assertNotInstanceOf(SettingsSource::class, new WithoutMaps());

        $planKeys = ConversionPlan::fromConfig(null)->settingKeys();
        $this->assertSame(['economy.fiscalYearStartMonth', 'economy.homeCurrency', 'economy.vatAgenda', 'economy.accountChart'], $planKeys);
        $this->assertSame([], array_values(array_diff(TestSystemConnector::OPTIONS, $planKeys)));
    }
}
