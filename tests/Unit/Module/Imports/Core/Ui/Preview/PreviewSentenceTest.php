<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Ui\Preview;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Feed\FeedTexts;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Areas\Preview\PreviewKinds;
use Shipard\Module\Imports\Core\Areas\SettingsDiff;
use Shipard\Module\Imports\Core\Areas\Standard\StandardMissing;
use Shipard\Module\Imports\Core\Connector\SettingProposal;
use Shipard\Module\Imports\Core\Areas\Standard\StandardPlan;
use Shipard\Module\Imports\Core\Ui\Preview\AreaPreviews;
use Shipard\Module\Imports\Core\Ui\Preview\PreviewResult;
use Shipard\Module\Imports\Core\Ui\Preview\PreviewSentence;
use Shipard\Module\Imports\Core\Ui\Preview\TablePreview;
use Shipard\Tests\Unit\Module\Imports\Core\Ui\Page\PageFixture;

/**
 * Úvodní věta náhledu oblasti (#185 D99): řádky v cíli a co udělá Převést
 * podle plánu převodu oblasti.
 */
class PreviewSentenceTest extends TestCase
{
    /** @param array<string, int> $groups skupina plánu → počet položek */
    private static function areaStatus(
        AreaState $state,
        AreaMode $mode = AreaMode::Source,
        array $groups = [],
        ?StandardPlan $standard = null,
        bool $settings = false,
    ): AreaStatus {
        $items = [];
        foreach ($groups as $group => $count) {
            for ($i = 0; $i < $count; $i++) {
                $items[] = new AreaDiffItem(AreaDiffGroup::from($group), "{$group}-{$i}", "{$group} {$i}");
            }
        }
        $area = $settings
            ? new PlanArea('parameters', 'Parameters', null, 'setup', kind: PlanArea::KIND_SETTINGS, parameters: ['economy.homeCurrency'])
            : new PlanArea('costCenters', 'Cost centers', 'economy_codebooks_cost_centers', 'codebooks');
        return new AreaStatus(
            area: $area,
            row: null,
            mode: $mode,
            locked: false,
            map: null,
            hasDefinition: true,
            stale: false,
            diff: $groups === [] && $mode !== AreaMode::Source ? null : new AreaDiff($items),
            state: $state,
            standard: $standard,
        );
    }

    private static function sentence(AreaStatus $status, PreviewResult $result): string
    {
        // Bez konfigurace = anglické fallbacky zdroje.
        return PreviewSentence::of($status, $result, new FeedTexts(null, 'imports.core.pageTexts', 'en'));
    }

    public function testSentenceSaysWhatIsInTheTargetAndWhatConvertDoes(): void
    {
        $this->assertSame(
            'Rows in the target: 13, from the source: 11. Convert creates 11, updates 2.',
            self::sentence(
                self::areaStatus(AreaState::ToConvert, groups: ['create' => 11, 'update' => 2, 'unchanged' => 4]),
                new PreviewResult([], 13, 11),
            ),
        );
        $this->assertSame(
            'Rows in the target: 4, from the source: 4. Convert writes nothing.',
            self::sentence(self::areaStatus(AreaState::Ready, groups: ['unchanged' => 4]), new PreviewResult([], 4, 4)),
        );
    }

    public function testEveryKindOfWriteIsNamed(): void
    {
        $this->assertSame(
            'Rows in the target: 1,200, from the source: 3. Convert archives 1, restores 2, writes 5 dependent rows.',
            self::sentence(
                self::areaStatus(AreaState::LockedToConvert, groups: ['archive' => 1, 'restore' => 2, 'childCreate' => 3, 'childUpdate' => 2, 'conflict' => 1]),
                new PreviewResult([], 1200, 3),
            ),
        );
    }

    public function testTableWithoutLineageHasNoSourceCount(): void
    {
        $standard = new StandardPlan(['balances' => new StandardMissing(3, ['A', 'B', 'C'])]);
        $this->assertSame(
            'Rows in the target: 5. Convert adds 3 missing default rows.',
            self::sentence(self::areaStatus(AreaState::ToConvert, AreaMode::Standard, standard: $standard), new PreviewResult([], 5)),
        );
    }

    public function testStandardModeAddsOwnRowsDefaultRowsAndParameters(): void
    {
        $standard = new StandardPlan(
            ['accountChart' => new StandardMissing(2, ['311000', '321000'])],
            SettingsDiff::fromSource(['economy.accountChartSeed'], [new SettingProposal('economy.accountChartSeed', true, '')], []),
        );
        $this->assertSame(
            'Rows in the target: 0, from the source: 0. Convert creates 1, adds 2 missing default rows, sets 1 parameters.',
            self::sentence(
                self::areaStatus(AreaState::ToConvert, AreaMode::Standard, ['create' => 1], $standard),
                new PreviewResult([], 0, 0),
            ),
        );
    }

    public function testSettingsAreaHasNoRowsAndSetsParameters(): void
    {
        $this->assertSame(
            'Convert sets 2 parameters.',
            self::sentence(self::areaStatus(AreaState::ToConvert, groups: ['create' => 2, 'unchanged' => 1], settings: true), new PreviewResult()),
        );
        $this->assertSame(
            'Convert writes nothing.',
            self::sentence(self::areaStatus(AreaState::Ready, groups: ['unchanged' => 3], settings: true), new PreviewResult()),
        );
    }

    public function testAreaThatCannotBeConvertedSaysWhy(): void
    {
        $rows = new PreviewResult([], 7, 0);
        $this->assertSame(
            'Rows in the target: 7, from the source: 0. The area has no mode yet.',
            self::sentence(self::areaStatus(AreaState::Undecided, AreaMode::Undecided), $rows),
        );
        $this->assertSame(
            'Rows in the target: 7, from the source: 0. What Convert does is not known yet.',
            self::sentence(self::areaStatus(AreaState::Stale), $rows),
        );
        $this->assertSame(
            'Rows in the target: 7, from the source: 0. Convert is not available — the target holds data from another mode.',
            self::sentence(self::areaStatus(AreaState::Mismatch, AreaMode::Manual), $rows),
        );
        $this->assertSame(
            'Rows in the target: 7, from the source: 0. The area is not converted.',
            self::sentence(self::areaStatus(AreaState::Done, AreaMode::Skip), $rows),
        );
        $this->assertSame(
            'Rows in the target: 7, from the source: 0. Convert writes nothing.',
            self::sentence(self::areaStatus(AreaState::Ready, AreaMode::Manual), $rows),
        );
    }

    public function testRecordsAreaSaysHowManyDocumentsConvertCreates(): void
    {
        $sentence = static fn (array $rows): string => self::sentence(
            PageFixture::recordsArea(PageFixture::records($rows)),
            new PreviewResult([], 7, 3),
        );

        $this->assertSame('Rows in the target: 7, from the source: 3. Not checked yet.', $sentence([]));
        $this->assertSame(
            'Rows in the target: 7, from the source: 3. Convert creates 1 document; with a finding: 2.',
            $sentence([[RecordState::Converted, 'FV', 2], [RecordState::Ready, 'FV', 1], [RecordState::Unresolved, 'FP', 2]]),
        );
        $this->assertSame(
            'Rows in the target: 7, from the source: 3. Convert creates 4 documents; with a finding: 0.',
            $sentence([[RecordState::Ready, 'FV', 3], [RecordState::Converted, 'FP', 1]]),
        );
        $this->assertSame(
            'Rows in the target: 7, from the source: 3. Convert writes nothing.',
            $sentence([[RecordState::Converted, 'FV', 3], [RecordState::Skipped, 'FP', 2]]),
        );
    }

    public function testShortListKeepsThreeValuesAndCountsTheRest(): void
    {
        $this->assertSame('', TablePreview::shortList([], 3));
        $this->assertSame('311, 321', TablePreview::shortList(['311', '321'], 3));
        $this->assertSame('311, 321, 331', TablePreview::shortList(['311', '321', '331'], 3));
        $this->assertSame('311, 321, 331 +2', TablePreview::shortList(['311', '321', '331', '341', '351'], 3));
    }

    public function testEveryKindOfTheRegistryHasItsClass(): void
    {
        $this->assertSame(PreviewKinds::IDS, array_keys(AreaPreviews::CLASSES));
    }
}
