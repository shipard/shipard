<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaConvertRules;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\PlanStep;
use Shipard\Module\Imports\Core\Areas\SettingsDiff;
use Shipard\Module\Imports\Core\Areas\SettingsRead;
use Shipard\Module\Imports\Core\Areas\Standard\StandardMissing;
use Shipard\Module\Imports\Core\Areas\Standard\StandardPlan;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Areas\StepStatus;
use Shipard\Module\Imports\Core\Connector\SettingProposal;

/**
 * Kdy jde oblast převést a jak se výsledek říká slovy (#185 task U5).
 */
class AreaConvertRulesTest extends TestCase
{
    private static function area(): PlanArea
    {
        return new PlanArea('costCenters', 'Cost centers', 'economy_codebooks_cost_centers', 'codebooks', optional: true);
    }

    private static function diff(): AreaDiff
    {
        return AreaDiff::compute([], [], 'import.testSystem', 'code', 'docState', [70, 90]);
    }

    private static function areaStatus(
        AreaMode $mode = AreaMode::Source,
        bool $locked = false,
        bool $map = true,
        bool $stale = false,
        bool $diff = true,
        AreaState $state = AreaState::Ready,
    ): AreaStatus {
        return new AreaStatus(
            self::area(),
            null,
            $mode,
            $locked,
            $map ? ['id' => 1] : null,
            true,
            $stale,
            $diff ? self::diff() : null,
            $state,
        );
    }

    private static function step(StepState $state = StepState::Ready): StepStatus
    {
        return new StepStatus(new PlanStep('codebooks', 'Codebooks', 30, ['chart'], [self::area()]), $state, []);
    }

    public function testAreaIsConvertedOnlyFromTheSourceInAnOpenStepAndCurrent(): void
    {
        $this->assertNull(AreaConvertRules::violation(self::areaStatus(), self::step()));
        // Krok, který má co rozhodnout, převod nezastaví — neschválené položky se jen nepřevádějí.
        $this->assertNull(AreaConvertRules::violation(self::areaStatus(), self::step(StepState::ToDecide)));

        // Hotovo zamyká rozhodnutí, ne převod — zamčenou oblast převést jde (D72).
        $this->assertNull(AreaConvertRules::violation(self::areaStatus(locked: true), self::step()));
        $this->assertNull(AreaConvertRules::violation(self::areaStatus(locked: true), self::step(StepState::LockedToConvert)));
        $this->assertSame(AreaRuleException::NOT_SOURCE, AreaConvertRules::violation(self::areaStatus(AreaMode::Manual), self::step()));
        $this->assertSame(AreaRuleException::NOT_SOURCE, AreaConvertRules::violation(self::areaStatus(AreaMode::Undecided), self::step()));
        $this->assertSame(AreaRuleException::NOT_SOURCE, AreaConvertRules::violation(self::areaStatus(AreaMode::Skip), self::step()));
        $this->assertSame(AreaRuleException::STEP_LOCKED, AreaConvertRules::violation(self::areaStatus(), self::step(StepState::Locked)));
        $this->assertSame(AreaRuleException::STALE, AreaConvertRules::violation(self::areaStatus(stale: true), self::step()));
        $this->assertSame(AreaRuleException::STALE, AreaConvertRules::violation(self::areaStatus(map: false), self::step()));
        $this->assertSame(AreaRuleException::STALE, AreaConvertRules::violation(self::areaStatus(diff: false), self::step()));
        // Ostatní podmínky platí i pro zamčenou oblast.
        $this->assertSame(AreaRuleException::NOT_SOURCE, AreaConvertRules::violation(self::areaStatus(AreaMode::Manual, locked: true), self::step(StepState::Locked)));
        $this->assertSame(AreaRuleException::STEP_LOCKED, AreaConvertRules::violation(self::areaStatus(locked: true), self::step(StepState::Locked)));
        $this->assertSame(AreaRuleException::STALE, AreaConvertRules::violation(self::areaStatus(locked: true, stale: true), self::step()));
    }

    public function testSettingsAreaIsConvertedWhenTheProposalsOfTheSourceCanBeRead(): void
    {
        $area = new PlanArea('parameters', 'Parameters', null, 'setup', kind: PlanArea::KIND_SETTINGS, parameters: ['economy.homeCurrency']);
        $step = new StepStatus(new PlanStep('setup', 'Setup', 10, [], [$area]), StepState::ToConvert, []);
        $status = static fn (AreaMode $mode, bool $hasSource, ?SettingsRead $read): AreaStatus => new AreaStatus(
            $area,
            null,
            $mode,
            false,
            // Oblast bez tabulky mapu nemá nikdy.
            null,
            $hasSource,
            $read?->diff === null,
            $read?->diff?->diff(),
            AreaState::ToConvert,
            $read,
        );
        $diff = SettingsRead::of(SettingsDiff::fromSource($area->parameters, [new SettingProposal('economy.homeCurrency', 'eur', 'options.json')], []));

        $this->assertNull(AreaConvertRules::violation($status(AreaMode::Source, true, $diff), $step));
        $this->assertTrue($status(AreaMode::Source, true, $diff)->hasSource());
        $this->assertSame(AreaRuleException::NOT_SOURCE, AreaConvertRules::violation($status(AreaMode::Manual, true, $diff), $step));
        // Důvod, proč návrhy nejsou, říká čtečka.
        $this->assertSame(
            AreaRuleException::NO_SETTINGS_SOURCE,
            AreaConvertRules::violation($status(AreaMode::Source, false, SettingsRead::failed(SettingsRead::NO_SOURCE)), $step),
        );
        $this->assertSame(
            AreaRuleException::SETTINGS_UNAVAILABLE,
            AreaConvertRules::violation($status(AreaMode::Source, true, SettingsRead::failed(SettingsRead::UNAVAILABLE, 'not valid JSON')), $step),
        );
        $this->assertSame(AreaRuleException::NO_SETTINGS_SOURCE, AreaConvertRules::violation($status(AreaMode::Source, false, null), $step));
        $this->assertSame(
            'The import source does not propose the parameters of the area Parameters — fill them manually in Settings.',
            AreaRuleTexts::of(null, AreaRuleException::NO_SETTINGS_SOURCE, 'Parameters'),
        );
        $this->assertSame(
            'The parameters of the area Parameters cannot be read from the import source — load a new snapshot first.',
            AreaRuleTexts::of(null, AreaRuleException::SETTINGS_UNAVAILABLE, 'Parameters'),
        );
    }

    public function testResultIsToldInOneSentence(): void
    {
        $area = self::area();
        $counts = [AreaDiffGroup::Create->value => 2, AreaDiffGroup::Update->value => 1, AreaDiffGroup::Unchanged->value => 4];

        $done = new AreaConvertResult($area, written: true, counts: $counts);
        $this->assertTrue($done->isClean());
        $this->assertSame(3, $done->operations());
        $this->assertSame('Cost centers: created 2, updated 1, archived 0, restored 0, unchanged 4.', ConvertTelling::result(null, $done));

        $nothing = new AreaConvertResult($area, written: true, counts: [AreaDiffGroup::Unchanged->value => 4]);
        $this->assertSame('Cost centers: the data source already matches the decisions.', ConvertTelling::result(null, $nothing));

        $plan = new AreaConvertResult($area, dryRun: true, counts: $counts);
        $this->assertSame('Cost centers: create 2, update 1, archive 0, restore 0.', ConvertTelling::result(null, $plan));

        $refused = AreaConvertResult::refused($area, AreaRuleException::STALE);
        $this->assertFalse($refused->isClean());
        $this->assertSame('The map of the area Cost centers is not up to date — refresh the maps first.', ConvertTelling::result(null, $refused));

        // Vrácená oblast: věta a první nálezy, zbytek výpustkou. Zpráva
        // selhaného zápisu položku jmenuje sama — klíč zdroje se nepředřazuje.
        $findings = [];
        for ($i = 1; $i <= ConvertTelling::FINDINGS_SHOWN + 2; $i++) {
            $findings[] = new AreaConvertFinding(AreaConvertFinding::FAILED, 'K' . $i, 'K' . $i . ' — Name', 'problem ' . $i);
        }
        $failed = new AreaConvertResult($area, counts: $counts, findings: $findings);
        $this->assertSame(
            'Cost centers: nothing was written, the conversion failed. Problems: 7. problem 1 | problem 2 | problem 3 | problem 4 | problem 5 | …',
            ConvertTelling::result(null, $failed),
        );
        $this->assertSame('Cost centers: nothing was written, the conversion failed.', ConvertTelling::result(null, $failed, withFindings: false));
        $this->assertSame(
            [
                'area' => 'costCenters', 'dryRun' => false, 'written' => false, 'refused' => null, 'locked' => false,
                'counts' => $counts, 'standardRows' => 0, 'parametersSet' => 0, 'skippedChildren' => 0,
            ],
            array_diff_key($failed->toArray(), ['findings' => true]),
        );
        $this->assertSame(
            ['kind' => 'failed', 'sourceKey' => 'K1', 'label' => 'K1 — Name', 'message' => 'problem 1'],
            $failed->toArray()['findings'][0],
        );
    }

    /** Výchozí data Shipardu (#185 D84): Převést stačí odemčený krok, mapa se nečte. */
    public function testAreaWithRecordsOfAnotherModeIsNotConverted(): void
    {
        // #185 D89: řádky převedené z mapy v oblasti, která se ze zdroje neplní, srovná jen Přestavět z rozhodnutí.
        foreach ([AreaMode::Standard, AreaMode::Manual, AreaMode::Skip] as $mode) {
            $this->assertSame(
                AreaRuleException::MISMATCH,
                AreaConvertRules::violation(self::areaStatus($mode, state: AreaState::Mismatch), self::step(StepState::Mismatch)),
                $mode->value,
            );
        }
        $this->assertSame(
            AreaRuleException::MISMATCH,
            AreaConvertRules::violation(self::areaStatus(AreaMode::Standard, locked: true, state: AreaState::Mismatch), self::step(StepState::Locked)),
        );
    }

    public function testAreaFilledWithShipardDefaultsNeedsNoMap(): void
    {
        $standard = self::areaStatus(AreaMode::Standard, map: false, stale: true, diff: false);

        $this->assertNull(AreaConvertRules::violation($standard, self::step()));
        $this->assertNull(AreaConvertRules::violation(self::areaStatus(AreaMode::Standard, locked: true, map: false, diff: false), self::step()));
        $this->assertSame(AreaRuleException::STEP_LOCKED, AreaConvertRules::violation($standard, self::step(StepState::Locked)));
        $this->assertSame(
            'The area Cost centers is filled neither from the source nor from the Shipard defaults.',
            AreaRuleTexts::of(null, AreaRuleException::NOT_SOURCE, 'Cost centers'),
        );
    }

    public function testDefaultRowsAndParametersAreToldWithTheResult(): void
    {
        $area = self::area();
        $counts = [AreaDiffGroup::Create->value => 2, AreaDiffGroup::Unchanged->value => 4];

        // Jen výchozí data — o mapě se nemluví.
        $filled = new AreaConvertResult($area, written: true, standardRows: 12, parametersSet: 1);
        $this->assertSame(13, $filled->operations());
        $this->assertSame('Cost centers: Default rows added: 12. Parameters set: 1.', ConvertTelling::result(null, $filled));
        $this->assertSame(
            'Cost centers: Default rows added: 3.',
            ConvertTelling::result(null, new AreaConvertResult($area, written: true, counts: [AreaDiffGroup::Unchanged->value => 4], standardRows: 3)),
        );

        // Mapa i výchozí data.
        $both = new AreaConvertResult($area, written: true, counts: $counts, standardRows: 3, parametersSet: 1);
        $this->assertSame(6, $both->operations());
        $this->assertSame(
            'Cost centers: created 2, updated 0, archived 0, restored 0, unchanged 4. Default rows added: 3. Parameters set: 1.',
            ConvertTelling::result(null, $both),
        );

        // Suchý běh.
        $this->assertSame(
            'Cost centers: default rows to add: 12; parameters to set: 1.',
            ConvertTelling::result(null, new AreaConvertResult($area, dryRun: true, standardRows: 12, parametersSet: 1)),
        );
        $this->assertSame(
            'Cost centers: create 2, update 0, archive 0, restore 0; default rows to add: 3.',
            ConvertTelling::result(null, new AreaConvertResult($area, dryRun: true, counts: $counts, standardRows: 3)),
        );
        $this->assertSame(['standardRows' => 3, 'parametersSet' => 1], array_intersect_key($both->toArray(), ['standardRows' => 1, 'parametersSet' => 1]));
    }

    public function testPlanOfAnAreaCountsTheDefaultsToo(): void
    {
        $missing = new StandardPlan(
            ['accountChart' => StandardMissing::ofKeys(['211000', '261000']), 'systemAccounts' => StandardMissing::ofKeys(['261000', '799000'])],
            SettingsDiff::fromSource(['economy.accountChartSeed'], [new SettingProposal('economy.accountChartSeed', true, 'plan')], []),
        );
        $status = static fn (AreaMode $mode, ?AreaDiff $diff, ?StandardPlan $standard): AreaStatus => new AreaStatus(
            self::area(),
            null,
            $mode,
            false,
            null,
            true,
            false,
            $diff,
            AreaState::ToConvert,
            standard: $standard,
        );

        $this->assertSame('default rows to add: 3; parameters to set: 1', ConvertTelling::planOfArea(null, $status(AreaMode::Standard, null, $missing)));
        $this->assertSame(4, $status(AreaMode::Standard, null, $missing)->operations());
        // Ze zdroje s vyrovnanou mapou: jen co doplní výchozí data.
        $this->assertSame('default rows to add: 3; parameters to set: 1', ConvertTelling::planOfArea(null, $status(AreaMode::Source, self::diff(), $missing)));
        $this->assertSame('create 0, update 0, archive 0, restore 0', ConvertTelling::planOfArea(null, $status(AreaMode::Source, self::diff(), null)));

        $this->assertSame(
            'The default chart of accounts cannot be added — the chart kind is not decided. Decide it in the area Chart parameters first.',
            ConvertTelling::standardBlocked(null, StandardMissing::BLOCKED_NO_CHART_KIND),
        );
        $this->assertSame('Shipard has no default data to add here.', ConvertTelling::standardBlocked(null, StandardMissing::BLOCKED_NO_SEED));
        $conflict = SettingsDiff::fromSource(
            ['economy.accountChartSeed'],
            [new SettingProposal('economy.accountChartSeed', false, 'plan')],
            ['economy.accountChartSeed' => true],
        );
        $this->assertSame(
            'The parameter economy.accountChartSeed is already decided in the data source (true), the mode of the area needs false. '
            . 'The conversion never overwrites a decided parameter — change it in Settings, or choose another mode of the area.',
            ConvertTelling::modeParameter(null, (new StandardPlan([], $conflict))->parameterConflicts()[0]),
        );
    }

    public function testConflictOfALockedAreaAdvisesToUnlockIt(): void
    {
        $area = self::area();
        $conflict = new AreaConvertFinding(AreaConvertFinding::CONFLICT, 'K1', 'K1 — Name', 'the key is taken');
        $hint = 'The area Cost centers is marked as done, so Convert cannot settle its conflicts — unlock the area and change the decisions.';

        $locked = new AreaConvertResult($area, written: true, counts: [AreaDiffGroup::Conflict->value => 1], findings: [$conflict], locked: true);
        $this->assertTrue($locked->hasLockedConflict());
        $this->assertSame($hint, ConvertTelling::lockedHint(null, $locked));
        $this->assertSame(
            'Cost centers: the data source already matches the decisions. Problems: 1. K1: the key is taken ' . $hint,
            ConvertTelling::result(null, $locked),
        );
        // Příkaz vypisuje nálezy i radu sám.
        $this->assertStringNotContainsString('unlock', ConvertTelling::result(null, $locked, withFindings: false));

        // Odemčené oblasti stačí změnit rozhodnutí; jiný nález než konflikt radu nenese.
        $unlocked = new AreaConvertResult($area, written: true, findings: [$conflict]);
        $this->assertNull(ConvertTelling::lockedHint(null, $unlocked));
        $failed = new AreaConvertResult($area, findings: [new AreaConvertFinding(AreaConvertFinding::FAILED, 'K1', 'K1', 'x')], locked: true);
        $this->assertNull(ConvertTelling::lockedHint(null, $failed));
        $this->assertNull(ConvertTelling::lockedHint(null, new AreaConvertResult($area, written: true, locked: true)));
    }

    public function testEveryRuleHasItsSentence(): void
    {
        $rules = [
            AreaRuleException::LOCKED, AreaRuleException::NOT_SOURCE, AreaRuleException::STEP_LOCKED, AreaRuleException::STALE,
            AreaRuleException::NOT_OPTIONAL, AreaRuleException::NO_MAP, AreaRuleException::UNKNOWN_AREA,
            AreaRuleException::NOT_READY, AreaRuleException::NOT_LOCKED, AreaRuleException::DEPENDENT_LOCKED,
            AreaRuleException::MISMATCH,
        ];
        $texts = array_map(static fn (string $rule): string => AreaRuleTexts::of(null, $rule, 'Accounts', ['areas' => 'Bank accounts']), $rules);
        $this->assertCount(count($rules), array_unique($texts));
        foreach ($texts as $text) {
            $this->assertStringContainsString('Accounts', $text);
        }
        $this->assertSame('The conversion plan has no area nope.', AreaRuleTexts::of(null, 'somethingElse', 'nope'));
        // Výjimka nese název oblasti i jména těch, které odemčení brání.
        $blocked = new AreaRuleException(AreaRuleException::DEPENDENT_LOCKED, 'x', ['area' => 'Accounts', 'areas' => 'Bank accounts, Cost centers']);
        $this->assertSame(
            'The area Accounts cannot be unlocked while the areas of the following steps are done — unlock them first: Bank accounts, Cost centers.',
            AreaRuleTexts::ofException(null, $blocked),
        );
    }
}
