<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaLockRules;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaResetRules;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\PlanStep;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Areas\StepStatus;

/**
 * Kdy jde oblast označit Hotovo a kdy odemknout (#185 D67, task U7).
 */
class AreaLockRulesTest extends TestCase
{
    private static function area(string $id, string $step): PlanArea
    {
        return new PlanArea($id, ucfirst($id), 'some_table_' . strtolower($id), $step);
    }

    /** Plán se čtyřmi kroky: setup → chart → codebooks → docs, vedle nich nezávislý krok. */
    private static function plan(): ConversionPlan
    {
        return new ConversionPlan([
            new PlanStep('setup', 'Setup', 10, [], [self::area('fiscalYears', 'setup')]),
            new PlanStep('chart', 'Chart', 20, ['setup'], [self::area('accounts', 'chart')]),
            new PlanStep('codebooks', 'Codebooks', 30, ['chart'], [self::area('bankAccounts', 'codebooks'), self::area('costCenters', 'codebooks')]),
            new PlanStep('docs', 'Documents', 40, ['codebooks'], [self::area('invoices', 'docs')]),
            new PlanStep('aside', 'Aside', 50, [], [self::area('places', 'aside')]),
        ]);
    }

    private static function areaStatus(AreaState $state, bool $locked = false): AreaStatus
    {
        return new AreaStatus(self::area('accounts', 'chart'), null, AreaMode::Source, $locked, ['id' => 1], true, false, null, $state);
    }

    private static function step(StepState $state): StepStatus
    {
        return new StepStatus(new PlanStep('chart', 'Chart', 20, ['setup'], [self::area('accounts', 'chart')]), $state, []);
    }

    public function testOnlyAReadyAreaOfAnOpenStepCanBeMarkedAsDone(): void
    {
        $this->assertNull(AreaLockRules::lockViolation(self::areaStatus(AreaState::Ready), self::step(StepState::Ready)));
        // Ostatní oblasti kroku ještě hotové nejsou — tahle zamknout jde.
        $this->assertNull(AreaLockRules::lockViolation(self::areaStatus(AreaState::Ready), self::step(StepState::ToDecide)));

        foreach ([AreaState::Undecided, AreaState::Stale, AreaState::ToDecide, AreaState::ToConvert] as $state) {
            $this->assertSame(
                AreaRuleException::NOT_READY,
                AreaLockRules::lockViolation(self::areaStatus($state), self::step(StepState::ToDecide)),
                $state->value,
            );
        }
        // Data z jiného způsobu (D89) zamknout nejde.
        $this->assertSame(
            AreaRuleException::MISMATCH,
            AreaLockRules::lockViolation(self::areaStatus(AreaState::Mismatch), self::step(StepState::Mismatch)),
        );
        $this->assertSame(
            AreaRuleException::LOCKED,
            AreaLockRules::lockViolation(self::areaStatus(AreaState::Done, locked: true), self::step(StepState::Done)),
        );
        $this->assertSame(
            AreaRuleException::STEP_LOCKED,
            AreaLockRules::lockViolation(self::areaStatus(AreaState::Ready), self::step(StepState::Locked)),
        );
    }

    public function testAreaIsUnlockedOnlyWhenNoDependentStepHasALockedArea(): void
    {
        $plan = self::plan();
        $ids = static fn (array $areas): array => array_map(static fn (PlanArea $area): string => $area->id, $areas);

        // Nic navazujícího zamčené není.
        $this->assertSame([], AreaLockRules::unlockBlockers($plan, 'accounts', ['fiscalYears', 'accounts']));
        // Zamčená oblast téhož kroku ani nezávislého kroku nebrání.
        $this->assertSame([], AreaLockRules::unlockBlockers($plan, 'bankAccounts', ['costCenters', 'places', 'accounts']));

        // Přímo navazující krok.
        $this->assertSame(['bankAccounts'], $ids(AreaLockRules::unlockBlockers($plan, 'accounts', ['accounts', 'bankAccounts'])));
        // Závislost přes krok (setup → chart → codebooks → docs), v pořadí plánu.
        $this->assertSame(
            ['accounts', 'costCenters', 'invoices'],
            $ids(AreaLockRules::unlockBlockers($plan, 'fiscalYears', ['invoices', 'costCenters', 'fiscalYears', 'accounts', 'places'])),
        );
        // Poslední krok nikdo neblokuje, neznámá oblast také ne.
        $this->assertSame([], AreaLockRules::unlockBlockers($plan, 'invoices', ['invoices', 'accounts']));
        $this->assertSame([], AreaLockRules::unlockBlockers($plan, 'nope', ['accounts']));
    }

    public function testResetReturnsTheAreaWithTheLockedAreasOfTheFollowingSteps(): void
    {
        // #185 D88.
        $plan = self::plan();
        $ids = static fn (array $areas): array => array_map(static fn (PlanArea $area): string => $area->id, $areas);

        // Oblast sama, i když navazující zamčené nejsou; oblasti téhož a nezávislého kroku zůstávají.
        $this->assertSame(['accounts'], $ids(AreaResetRules::scope($plan, 'accounts', ['fiscalYears', 'accounts', 'places'])));
        $this->assertSame(['bankAccounts'], $ids(AreaResetRules::scope($plan, 'bankAccounts', ['bankAccounts', 'costCenters'])));
        // Zamčené oblasti kroků, které na kroku oblasti přímo i nepřímo závisí — nezamčené ne.
        $this->assertSame(
            ['accounts', 'bankAccounts', 'invoices'],
            $ids(AreaResetRules::scope($plan, 'accounts', ['invoices', 'bankAccounts', 'accounts', 'fiscalYears'])),
        );
        $this->assertSame([], AreaResetRules::scope($plan, 'nope', ['accounts']));

        // Nabízí se u rozhodnuté nebo zamčené oblasti.
        $this->assertFalse(AreaResetRules::available(AreaMode::Undecided, false));
        $this->assertTrue(AreaResetRules::available(AreaMode::Undecided, true));
        foreach ([AreaMode::Source, AreaMode::Manual, AreaMode::Standard, AreaMode::Skip] as $mode) {
            $this->assertTrue(AreaResetRules::available($mode, false), $mode->value);
        }
    }
}
