<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Settings;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Settings\LayerCParameters;

class LayerCParametersTest extends TestCase
{
    public function testKeysListsAllParameters(): void
    {
        $keys = LayerCParameters::keys();

        $this->assertContains('economy.accountChart', $keys);
        $this->assertContains('economy.accountChartSeed', $keys);
        $this->assertContains('economy.fiscalYearStartMonth', $keys);
        $this->assertContains('economy.vatAgenda', $keys);
        $this->assertContains('economy.homeCurrency', $keys);
    }

    public function testAccountChartAcceptsBothKinds(): void
    {
        foreach (['default', 'npo'] as $kind) {
            $this->assertSame($kind, LayerCParameters::validate('economy.accountChart', $kind));
        }
    }

    public function testAccountChartRejectsUnknownVariant(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LayerCParameters::validate('economy.accountChart', 'foo');
    }

    public function testAccountChartRejectsLegacyNoneWithAHintToTheSeedParameter(): void
    {
        // #185 D90: vlastní osnova = druh + doplňování Ne, hodnota none zanikla.
        try {
            LayerCParameters::validate('economy.accountChart', 'none');
            $this->fail("value 'none' should be rejected");
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString(
                'Vlastní osnova se nastavuje parametrem Doplňovat výchozí osnovu = Ne',
                $e->getMessage(),
            );
            $this->assertStringContainsString('economy.accountChartSeed', $e->getMessage());
            $this->assertStringContainsString('default, npo', $e->getMessage());
        }
    }

    public function testAccountChartSeedAcceptsBooleanShapes(): void
    {
        $this->assertTrue(LayerCParameters::validate('economy.accountChartSeed', 'true'));
        $this->assertTrue(LayerCParameters::validate('economy.accountChartSeed', '1'));
        $this->assertFalse(LayerCParameters::validate('economy.accountChartSeed', 'false'));
        $this->assertFalse(LayerCParameters::validate('economy.accountChartSeed', '0'));
    }

    public function testAccountChartSeedRejectsAnythingElse(): void
    {
        foreach (['yes', 'ano', 'none', 'default', ''] as $invalid) {
            try {
                LayerCParameters::validate('economy.accountChartSeed', $invalid);
                $this->fail("value '{$invalid}' should be rejected");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testBothAccountChartParametersBelongToTheSetupKeys(): void
    {
        $this->assertContains('economy.accountChart', LayerCParameters::setupKeys());
        $this->assertContains('economy.accountChartSeed', LayerCParameters::setupKeys());
        $this->assertSame('economy.accounting', LayerCParameters::SPECS['economy.accountChartSeed']['module']);
    }

    public function testFiscalYearStartMonthAcceptsRangeAsInt(): void
    {
        $this->assertSame(1, LayerCParameters::validate('economy.fiscalYearStartMonth', '1'));
        $this->assertSame(12, LayerCParameters::validate('economy.fiscalYearStartMonth', '12'));
    }

    public function testFiscalYearStartMonthRejectsOutOfRange(): void
    {
        foreach (['0', '13', 'leden', '-1'] as $invalid) {
            try {
                LayerCParameters::validate('economy.fiscalYearStartMonth', $invalid);
                $this->fail("value '{$invalid}' should be rejected");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testVatAgendaAcceptsBooleanShapes(): void
    {
        $this->assertTrue(LayerCParameters::validate('economy.vatAgenda', 'true'));
        $this->assertTrue(LayerCParameters::validate('economy.vatAgenda', '1'));
        $this->assertFalse(LayerCParameters::validate('economy.vatAgenda', 'false'));
        $this->assertFalse(LayerCParameters::validate('economy.vatAgenda', '0'));
    }

    public function testVatAgendaRejectsAnythingElse(): void
    {
        foreach (['yes', 'ano', 'TRUE', ''] as $invalid) {
            try {
                LayerCParameters::validate('economy.vatAgenda', $invalid);
                $this->fail("value '{$invalid}' should be rejected");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testHomeCurrencyAcceptsLowerCaseIsoCode(): void
    {
        $this->assertSame('czk', LayerCParameters::validate('economy.homeCurrency', 'czk'));
        $this->assertSame('eur', LayerCParameters::validate('economy.homeCurrency', 'eur'));
    }

    public function testHomeCurrencyRejectsWrongShape(): void
    {
        foreach (['CZK', 'cz', 'czks', ''] as $invalid) {
            try {
                LayerCParameters::validate('economy.homeCurrency', $invalid);
                $this->fail("value '{$invalid}' should be rejected");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUnknownKeyRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LayerCParameters::validate('economy.unknown', 'x');
    }
}
