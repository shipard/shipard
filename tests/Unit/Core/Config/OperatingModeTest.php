<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Config\OperatingModeTransition;

/**
 * Režim zdroje dat (#56 D11, U1–U3, U5): výklad `main.json` a tabulka
 * přechodů.
 */
class OperatingModeTest extends TestCase
{
    public function testMissingKeyIsLive(): void
    {
        $this->assertSame(OperatingMode::Live, OperatingMode::fromMainConfig([]));
        $this->assertFalse(OperatingMode::isInvalidInMainConfig([]));
    }

    public function testValidValuesAreRead(): void
    {
        $this->assertSame(OperatingMode::Trial, OperatingMode::fromMainConfig(['operatingMode' => 'trial']));
        $this->assertSame(OperatingMode::Conversion, OperatingMode::fromMainConfig(['operatingMode' => 'conversion']));
    }

    /** Překlep nesmí povolit mazání dat (U2) — a ostrý režim se do klíče nezapisuje. */
    #[DataProvider('invalidValues')]
    public function testInvalidValueIsLiveAndReported(mixed $raw): void
    {
        $config = ['operatingMode' => $raw];

        $this->assertSame(OperatingMode::Live, OperatingMode::fromMainConfig($config));
        $this->assertTrue(OperatingMode::isInvalidInMainConfig($config));
        $this->assertFalse(OperatingMode::fromMainConfig($config)->allowsProductionReset());
    }

    /** @return array<string, array{mixed}> */
    public static function invalidValues(): array
    {
        return [
            'překlep'       => ['trail'],
            'velká písmena' => ['Trial'],
            'live'          => ['live'],
            'true'          => [true],
            'null'          => [null],
            'prázdný'       => [''],
            'seznam'        => [['trial']],
        ];
    }

    public function testLegacyConversionKeyCountsWhileTheNewKeyIsMissing(): void
    {
        $this->assertSame(OperatingMode::Conversion, OperatingMode::fromMainConfig(['conversion' => true]));
        foreach ([false, 1, 'true', null, []] as $raw) {
            $this->assertSame(OperatingMode::Live, OperatingMode::fromMainConfig(['conversion' => $raw]), 'jen přesné true');
        }
    }

    public function testTheNewKeyWinsOverTheLegacyOne(): void
    {
        $this->assertSame(OperatingMode::Trial, OperatingMode::fromMainConfig(['operatingMode' => 'trial', 'conversion' => true]));
        // I neplatný nový klíč rozhoduje sám — starý zápis ho nezachrání.
        $this->assertSame(OperatingMode::Live, OperatingMode::fromMainConfig(['operatingMode' => 'convert', 'conversion' => true]));
    }

    public function testConfigValueAndProductionReset(): void
    {
        $this->assertSame('trial', OperatingMode::Trial->configValue());
        $this->assertSame('conversion', OperatingMode::Conversion->configValue());
        $this->assertNull(OperatingMode::Live->configValue(), 'ostrý režim klíč nemá');

        $this->assertTrue(OperatingMode::Trial->allowsProductionReset());
        $this->assertTrue(OperatingMode::Conversion->allowsProductionReset());
        $this->assertFalse(OperatingMode::Live->allowsProductionReset());
    }

    #[DataProvider('transitions')]
    public function testTransitionTable(OperatingMode $from, OperatingMode $to, OperatingModeTransition $expected): void
    {
        $this->assertSame($expected, $from->transitionTo($to));
    }

    /** @return array<string, array{OperatingMode, OperatingMode, OperatingModeTransition}> */
    public static function transitions(): array
    {
        return [
            'live → trial'            => [OperatingMode::Live, OperatingMode::Trial, OperatingModeTransition::NeedsConfirmation],
            'live → conversion'       => [OperatingMode::Live, OperatingMode::Conversion, OperatingModeTransition::NeedsConfirmation],
            'trial → trial'           => [OperatingMode::Trial, OperatingMode::Trial, OperatingModeTransition::Unchanged],
            'trial → conversion'      => [OperatingMode::Trial, OperatingMode::Conversion, OperatingModeTransition::Allowed],
            'conversion → trial'      => [OperatingMode::Conversion, OperatingMode::Trial, OperatingModeTransition::Refused],
            'conversion → conversion' => [OperatingMode::Conversion, OperatingMode::Conversion, OperatingModeTransition::Unchanged],
            // Do ostrého režimu tabulka nevede (tasks/ds-go-live.md).
            'trial → live'            => [OperatingMode::Trial, OperatingMode::Live, OperatingModeTransition::Refused],
            'conversion → live'       => [OperatingMode::Conversion, OperatingMode::Live, OperatingModeTransition::Refused],
            'live → live'             => [OperatingMode::Live, OperatingMode::Live, OperatingModeTransition::Unchanged],
        ];
    }
}
