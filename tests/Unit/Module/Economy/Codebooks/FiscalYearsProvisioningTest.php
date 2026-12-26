<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Codebooks;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Economy\Codebooks\FiscalYearsProvisioning;

/**
 * Podmínka zakládání fiskálních roků na jednom místě
 * (tasks/fiscal-years-ensure.md R2) — čte ji `ds-upgrade`, průvodce
 * nastavením i denní úloha `fiscal-years-ensure`.
 */
class FiscalYearsProvisioningTest extends TestCase
{
    /** @param array<string, mixed> $values hodnoty nastavení; chybějící klíč = nerozhodnuto */
    private function settings(array $values): SettingsStore
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturnCallback(
            static fn (mixed ...$args): mixed => array_key_exists((string) ($args[1] ?? ''), $values)
                ? json_encode($values[(string) $args[1]])
                : null,
        );
        return new SettingsStore($db);
    }

    public function testDecidedSettingsInStandardModeAllowProvisioning(): void
    {
        $decision = FiscalYearsProvisioning::decide(
            ProvisioningMode::Standard,
            $this->settings(['economy.fiscalYearStartMonth' => 7, 'economy.homeCurrency' => 'eur']),
        );

        $this->assertTrue($decision->allowed());
        $this->assertNull($decision->skip);
        $this->assertSame(7, $decision->startMonth);
        $this->assertSame('eur', $decision->currency);
        $this->assertSame([], $decision->missingKeys);
    }

    public function testStartMonthStoredAsStringIsAccepted(): void
    {
        // `ds-setting set economy.fiscalYearStartMonth 1` ukládá řetězec.
        $decision = FiscalYearsProvisioning::decide(
            ProvisioningMode::Standard,
            $this->settings(['economy.fiscalYearStartMonth' => '1', 'economy.homeCurrency' => 'czk']),
        );

        $this->assertTrue($decision->allowed());
        $this->assertSame(1, $decision->startMonth);
    }

    public function testUndecidedStartMonthSkips(): void
    {
        $decision = FiscalYearsProvisioning::decide(
            ProvisioningMode::Standard,
            $this->settings(['economy.homeCurrency' => 'czk']),
        );

        $this->assertFalse($decision->allowed());
        $this->assertSame(FiscalYearsProvisioning::SKIP_UNDECIDED, $decision->skip);
        $this->assertSame(['economy.fiscalYearStartMonth'], $decision->missingKeys);
    }

    public function testUndecidedHomeCurrencySkips(): void
    {
        foreach ([[], ['economy.homeCurrency' => ''], ['economy.homeCurrency' => 5]] as $currency) {
            $decision = FiscalYearsProvisioning::decide(
                ProvisioningMode::Standard,
                $this->settings(['economy.fiscalYearStartMonth' => 1] + $currency),
            );

            $this->assertSame(FiscalYearsProvisioning::SKIP_UNDECIDED, $decision->skip);
            $this->assertSame(['economy.homeCurrency'], $decision->missingKeys);
        }
    }

    public function testBothUndecidedNamesBothKeys(): void
    {
        $decision = FiscalYearsProvisioning::decide(ProvisioningMode::Standard, $this->settings([]));

        $this->assertSame(
            ['economy.fiscalYearStartMonth', 'economy.homeCurrency'],
            $decision->missingKeys,
        );
    }

    public function testConversionModeSkipsEvenWithDecidedSettings(): void
    {
        $decision = FiscalYearsProvisioning::decide(
            ProvisioningMode::Conversion,
            $this->settings(['economy.fiscalYearStartMonth' => 1, 'economy.homeCurrency' => 'czk']),
        );

        $this->assertFalse($decision->allowed());
        $this->assertSame(FiscalYearsProvisioning::SKIP_CONVERSION, $decision->skip);
        $this->assertSame([], $decision->missingKeys);
    }

    public function testDisabledProvisioningSkipsEvenWithDecidedSettings(): void
    {
        $decision = FiscalYearsProvisioning::decide(
            ProvisioningMode::LegacyImport,
            $this->settings(['economy.fiscalYearStartMonth' => 1, 'economy.homeCurrency' => 'czk']),
        );

        $this->assertFalse($decision->allowed());
        $this->assertSame(FiscalYearsProvisioning::SKIP_PROVISIONING_DISABLED, $decision->skip);
    }

    public function testProvisionerIsRefusedWhenProvisioningIsSkipped(): void
    {
        $decision = FiscalYearsProvisioning::decide(ProvisioningMode::Conversion, $this->settings([]));

        $this->expectException(\LogicException::class);
        $decision->provisioner(
            $this->createMock(DataSourceConnection::class),
            $this->createMock(ConfigRuntime::class),
        );
    }
}
