<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\SettingsDiff;
use Shipard\Module\Imports\Core\Areas\Standard\StandardMissing;
use Shipard\Module\Imports\Core\Areas\Standard\StandardPlan;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Connector\SettingProposal;

/**
 * Dopočítané stavy oblastí a kroků plánu převodu (#185 D66, D67, task U4).
 */
class AreaStateTest extends TestCase
{
    private static function diff(AreaDiffGroup ...$groups): AreaDiff
    {
        return new AreaDiff(array_map(
            static fn (AreaDiffGroup $group): AreaDiffItem => new AreaDiffItem($group, 'K', 'Label'),
            $groups,
        ));
    }

    public function testStateOfAnAreaFollowsItsModeMapAndPlan(): void
    {
        $settled = self::diff(AreaDiffGroup::Unchanged);

        $this->assertSame(AreaState::Undecided, AreaState::of(AreaMode::Undecided, false, true, false, null));
        // „Nepřevádí se“ a „ručně“ jsou rovnou připravené k zamčení.
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Skip, false, false, true, null));
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Manual, false, false, true, null));

        // Ze zdroje: bez mapy nebo s neaktuální mapou nejdřív obnova.
        $this->assertSame(AreaState::Stale, AreaState::of(AreaMode::Source, false, false, false, null));
        $this->assertSame(AreaState::Stale, AreaState::of(AreaMode::Source, false, true, true, $settled));
        $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Source, false, true, false, self::diff(AreaDiffGroup::ToDecide, AreaDiffGroup::Create)));
        // Závislé záznamy k zápisu, zmizelý závislý řádek i blokované založení: oblast převedená není (etapa 3b).
        foreach ([...AreaDiffGroup::operations(), ...AreaDiffGroup::findings()] as $group) {
            $this->assertSame(AreaState::ToConvert, AreaState::of(AreaMode::Source, false, true, false, self::diff($group)), $group->value);
        }
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Source, false, true, false, $settled));
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Source, false, true, false, self::diff()));

    }

    public function testLockedAreaIsDoneOnlyWhenItsTargetMatchesTheDecisions(): void
    {
        $settled = self::diff(AreaDiffGroup::Unchanged);

        // Ručně a „nepřevádí se“ nemají co převádět — zámek je hotovo.
        foreach ([AreaMode::Skip, AreaMode::Manual, AreaMode::Undecided] as $mode) {
            foreach ([null, self::diff(AreaDiffGroup::Create)] as $diff) {
                $this->assertSame(AreaState::Done, AreaState::of($mode, true, false, true, $diff), $mode->value);
            }
        }

        // Ze zdroje: mapa musí být aktuální, jinak nejdřív obnova.
        $this->assertSame(AreaState::Stale, AreaState::of(AreaMode::Source, true, false, false, null));
        $this->assertSame(AreaState::Stale, AreaState::of(AreaMode::Source, true, true, true, $settled));
        $this->assertSame(AreaState::Stale, AreaState::of(AreaMode::Source, true, true, false, null));

        // Cíl neodpovídá zamrzlým rozhodnutím (po Začít znovu) — Převést.
        // Závislé záznamy k zápisu, zmizelý závislý řádek i blokované založení: oblast převedená není (etapa 3b).
        foreach ([...AreaDiffGroup::operations(), ...AreaDiffGroup::findings()] as $group) {
            $this->assertSame(AreaState::LockedToConvert, AreaState::of(AreaMode::Source, true, true, false, self::diff($group)), $group->value);
            $this->assertSame(AreaState::LockedToConvert, AreaState::of(AreaMode::Source, true, true, false, self::diff($group, AreaDiffGroup::ToDecide)), $group->value);
        }

        // Vyrovnaný plán je hotovo; nové hodnoty ve snímku oblast neotevřou.
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Source, true, true, false, $settled));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Source, true, true, false, self::diff()));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Source, true, true, false, self::diff(AreaDiffGroup::ToDecide, AreaDiffGroup::Unchanged)));
    }

    /**
     * Výchozí data Shipardu a parametry způsobu (#185 D84): oblast je
     * vyrovnaná až s nimi, nález (plnič nemůže doplnit, parametr rozhodnutý
     * jinak) ji drží nepřevedenou.
     */
    public function testAreaIsSettledOnlyWithItsDefaultsAndModeParameters(): void
    {
        $settled = self::diff(AreaDiffGroup::Unchanged);
        $parameter = static fn (mixed $current): SettingsDiff => SettingsDiff::fromSource(
            ['economy.accountChartSeed'],
            [new SettingProposal('economy.accountChartSeed', true, 'plan')],
            $current === null ? [] : ['economy.accountChartSeed' => $current],
        );
        $complete = new StandardPlan(['accountChart' => StandardMissing::none()], $parameter(true));
        $unsettled = [
            'missing rows' => new StandardPlan(['accountChart' => StandardMissing::ofKeys(['211000'])]),
            'blocked fill' => new StandardPlan(['accountChart' => StandardMissing::blocked(StandardMissing::BLOCKED_NO_CHART_KIND)]),
            'parameter to set' => new StandardPlan([], $parameter(null)),
            'parameter conflict' => new StandardPlan([], $parameter(false)),
        ];
        $this->assertTrue($complete->isSettled());

        // Výchozí Shipardu: mapa ani plán podle mapy nerozhodují.
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Standard, false, false, true, null, $complete));
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Standard, false, false, true, null));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Standard, true, false, true, null, $complete));
        // Ze zdroje: vyrovnaná mapa nestačí.
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Source, false, true, false, $settled, $complete));
        $this->assertSame(AreaState::Done, AreaState::of(AreaMode::Source, true, true, false, $settled, $complete));

        foreach ($unsettled as $name => $standard) {
            $this->assertFalse($standard->isSettled(), $name);
            $this->assertSame(AreaState::ToConvert, AreaState::of(AreaMode::Standard, false, false, true, null, $standard), $name);
            $this->assertSame(AreaState::LockedToConvert, AreaState::of(AreaMode::Standard, true, false, true, null, $standard), $name);
            $this->assertSame(AreaState::ToConvert, AreaState::of(AreaMode::Source, false, true, false, $settled, $standard), $name);
            $this->assertSame(AreaState::LockedToConvert, AreaState::of(AreaMode::Source, true, true, false, $settled, $standard), $name);
            // Rozhodování a neaktuální mapa mají ve způsobu „ze zdroje“ přednost.
            $this->assertSame(AreaState::ToDecide, AreaState::of(AreaMode::Source, false, true, false, self::diff(AreaDiffGroup::ToDecide), $standard), $name);
            $this->assertSame(AreaState::Stale, AreaState::of(AreaMode::Source, false, true, true, $settled, $standard), $name);
        }
    }

    public function testStandardPlanCountsEachMissingRowOnce(): void
    {
        $plan = new StandardPlan([
            'accountChart' => StandardMissing::ofKeys(['211000', '261000']),
            'systemAccounts' => StandardMissing::ofKeys(['261000', '799000']),
            // Řádky bez klíče (řádky existujících skupin saldokont) se jen počítají.
            'balances' => new StandardMissing(5, ['rcv', 'pay']),
        ]);

        $this->assertSame(['211000', '261000', '799000', 'rcv', 'pay'], $plan->missingKeys());
        $this->assertSame(8, $plan->missingRows());
        $this->assertSame(8, $plan->operations());
        $this->assertSame(0, $plan->findings());
        $this->assertSame([], $plan->blocked());

        $blocked = new StandardPlan(['accountChart' => StandardMissing::blocked(StandardMissing::BLOCKED_NO_SEED), 'systemAccounts' => StandardMissing::none()]);
        $this->assertSame(['accountChart' => StandardMissing::BLOCKED_NO_SEED], $blocked->blocked());
        $this->assertSame(0, $blocked->operations());
        $this->assertSame(1, $blocked->findings());
        $this->assertTrue((new StandardPlan())->isSettled());
    }

    public function testStateOfAStepIsTheWorstOfItsAreas(): void
    {
        // Pořadí „nejhoršího“ stavu.
        $order = [AreaState::Undecided, AreaState::Stale, AreaState::ToDecide, AreaState::ToConvert, AreaState::LockedToConvert, AreaState::Ready, AreaState::Done];
        $this->assertSame($order, AreaState::cases());
        foreach ($order as $index => $state) {
            $this->assertSame($index, $state->rank());
            $better = array_slice($order, $index);
            shuffle($better);
            $this->assertSame($state->value, StepState::of(true, $better)->value, $state->value);
        }

        $this->assertSame(StepState::Done, StepState::of(true, [AreaState::Done, AreaState::Done]));
        $this->assertSame(StepState::Ready, StepState::of(true, [AreaState::Done, AreaState::Ready]));
        // Zamčený krok s nepřevedenou oblastí hotový není — navazující kroky čekají.
        $this->assertSame(StepState::LockedToConvert, StepState::of(true, [AreaState::Done, AreaState::LockedToConvert]));
        $this->assertSame(StepState::LockedToConvert, StepState::of(true, [AreaState::Ready, AreaState::LockedToConvert]));
        $this->assertSame(StepState::ToConvert, StepState::of(true, [AreaState::ToConvert, AreaState::LockedToConvert]));
        // Úvodní nastavení bez zvoleného roku hotové není, ani když jsou oblasti zamčené.
        $this->assertSame(StepState::Undecided, StepState::of(true, [AreaState::Done], extraDone: false));
        $this->assertSame(StepState::Ready, StepState::of(true, [AreaState::Ready], extraDone: false));
    }

    public function testStepIsLockedUntilItsRequirementsAreDone(): void
    {
        foreach ([[AreaState::Done], [AreaState::Undecided], []] as $areas) {
            $this->assertSame(StepState::Locked, StepState::of(false, $areas));
        }
    }
}
