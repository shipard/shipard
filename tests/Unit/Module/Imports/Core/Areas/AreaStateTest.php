<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\StepState;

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
        foreach ([AreaDiffGroup::Create, AreaDiffGroup::Update, AreaDiffGroup::Archive, AreaDiffGroup::Restore, AreaDiffGroup::Conflict] as $group) {
            $this->assertSame(AreaState::ToConvert, AreaState::of(AreaMode::Source, false, true, false, self::diff($group)), $group->value);
        }
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Source, false, true, false, $settled));
        $this->assertSame(AreaState::Ready, AreaState::of(AreaMode::Source, false, true, false, self::diff()));

        // Zámek má přednost: nové hodnoty ve snímku oblast neotevřou.
        foreach (AreaMode::cases() as $mode) {
            $this->assertSame(AreaState::Done, AreaState::of($mode, true, true, true, self::diff(AreaDiffGroup::ToDecide)), $mode->value);
        }
    }

    public function testStateOfAStepIsTheWorstOfItsAreas(): void
    {
        // Pořadí „nejhoršího“ stavu.
        $order = [AreaState::Undecided, AreaState::Stale, AreaState::ToDecide, AreaState::ToConvert, AreaState::Ready, AreaState::Done];
        $this->assertSame($order, AreaState::cases());
        foreach ($order as $index => $state) {
            $this->assertSame($index, $state->rank());
            $better = array_slice($order, $index);
            shuffle($better);
            $this->assertSame($state->value, StepState::of(true, $better)->value, $state->value);
        }

        $this->assertSame(StepState::Done, StepState::of(true, [AreaState::Done, AreaState::Done]));
        $this->assertSame(StepState::Ready, StepState::of(true, [AreaState::Done, AreaState::Ready]));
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
