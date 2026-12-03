<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Overview;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Areas\AreaFocus;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Overview\AreaAdvice;
use Shipard\Module\Imports\Core\Overview\ConversionState;
use Shipard\Module\Imports\Core\Overview\NextStep;

/**
 * Rada pro oblast převodu (#185 D97): každý stav oblasti má jednu radu
 * a jednu akci — tutéž pro „Další krok“ i pro kartu kroku.
 */
class AreaAdviceTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../../../../modules/imports/core';

    /** @return iterable<string, array{AreaState, int, ?AreaAdvice}> */
    public static function states(): iterable
    {
        yield 'bez způsobu' => [AreaState::Undecided, 0, AreaAdvice::ChooseMode];
        // Úvodní nastavení, které zdroj umí dodat (D73).
        yield 'bez způsobu, zdroj umí dodat' => [AreaState::Undecided, 2, AreaAdvice::TakeSetup];
        yield 'neaktuální mapa' => [AreaState::Stale, 0, AreaAdvice::RefreshMaps];
        yield 'data z jiného způsobu' => [AreaState::Mismatch, 0, AreaAdvice::Restart];
        yield 'k rozhodnutí' => [AreaState::ToDecide, 0, AreaAdvice::Decide];
        yield 'k převedení' => [AreaState::ToConvert, 0, AreaAdvice::Convert];
        yield 'hotová k převedení' => [AreaState::LockedToConvert, 0, AreaAdvice::Convert];
        yield 'připravená' => [AreaState::Ready, 0, AreaAdvice::Lock];
        yield 'hotová' => [AreaState::Done, 0, null];
        // Kandidáti úvodního nastavení mění radu jen nerozhodnuté oblasti.
        yield 'k převedení vedle nerozhodnutých' => [AreaState::ToConvert, 3, AreaAdvice::Convert];
        yield 'hotová vedle nerozhodnutých' => [AreaState::Done, 3, null];
    }

    #[DataProvider('states')]
    public function testEachStateHasItsAdvice(AreaState $state, int $takeSetup, ?AreaAdvice $expected): void
    {
        $this->assertSame($expected, AreaAdvice::of($state, $takeSetup));
    }

    public function testEveryStateIsCovered(): void
    {
        foreach (AreaState::cases() as $state) {
            $advice = AreaAdvice::of($state);
            $this->assertSame($state === AreaState::Done, $advice === null, $state->value);
        }
    }

    public function testAdviceNamesTheActionAndWhereItRuns(): void
    {
        $this->assertSame(
            [
                'takeSetup'   => [AreaAdvice::ACTION_TAKE_SETUP, true],
                'chooseMode'  => [AreaAdvice::ACTION_MODE, false],
                'refreshMaps' => [AreaAdvice::ACTION_REFRESH_MAPS, true],
                'restart'     => [AreaAdvice::ACTION_RESTART, true],
                // Rozhoduje se v položkách mapy, ne akcí záznamu.
                'decide'      => [null, false],
                'convert'     => [AreaAdvice::ACTION_CONVERT, false],
                'lock'        => [AreaAdvice::ACTION_LOCK, false],
            ],
            array_combine(
                array_map(static fn (AreaAdvice $advice): string => $advice->value, AreaAdvice::cases()),
                array_map(static fn (AreaAdvice $advice): array => [$advice->action(), $advice->onSource()], AreaAdvice::cases()),
            ),
        );
    }

    public function testActionsAreDeclaredOnTheTableWhereTheAdviceRuns(): void
    {
        $declared = [];
        foreach (JsoncParser::parseFile(self::MODULE . '/module.jsonc')['recordActions'] as $action) {
            $declared['imports.core.' . $action['id']] = $action['table'];
        }
        foreach (AreaAdvice::cases() as $advice) {
            if ($advice->action() === null) {
                continue;
            }
            $this->assertSame(
                $advice->onSource() ? 'imports_core_sources' : 'imports_core_areas',
                $declared[$advice->action()] ?? null,
                $advice->value,
            );
        }
    }

    public function testNextStepOfTheFocusedAreaIsItsAdvice(): void
    {
        $state = new ConversionState(hasSnapshot: true, hasConnector: true, redacted: true, yearChosen: true, mapsCurrent: true);
        foreach (AreaState::cases() as $areaState) {
            $advice = AreaAdvice::of($areaState);
            if ($advice === null) {
                continue;
            }
            $focus = new AreaFocus('Codebooks', 'costCenters', 'Cost centers', $areaState, 7);
            $this->assertSame($advice->nextStep(), $state->withFocus($focus)->nextStep(), $areaState->value);
        }
        // Rady oblastí pokrývají právě kroky plánu mimo Převést vše a hotový plán.
        $this->assertSame(
            [NextStep::TakeSetup, NextStep::ChooseMode, NextStep::RefreshMaps, NextStep::RestartForMode, NextStep::DecideArea, NextStep::ConvertArea, NextStep::LockArea],
            array_map(static fn (AreaAdvice $advice): NextStep => $advice->nextStep(), AreaAdvice::cases()),
        );
    }
}
