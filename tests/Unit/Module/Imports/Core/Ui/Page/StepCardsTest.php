<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Ui\Page;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Page\PageCard;
use Shipard\Core\Page\PageCardBody;
use Shipard\Core\Page\PageContract;
use Shipard\Core\Page\PageResult;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Overview\AreaAdvice;
use Shipard\Module\Imports\Core\Ui\Page\StepCards;

/**
 * Karty kroků a položky oblastí stránky Převod dat (#185 D97, D98) —
 * co karta ukáže, je vlastnost stavu kroku.
 */
class StepCardsTest extends TestCase
{
    private static function cards(): StepCards
    {
        return new StepCards(PageFixture::texts(), PageFixture::telling());
    }

    /** @return array<string, mixed> */
    private static function action(): array
    {
        return PageFixture::recordAction(AreaAdvice::ACTION_CONVERT, 'Convert');
    }

    public function testOpenStepShowsItsStateAndTheAdviceForItsFirstOpenArea(): void
    {
        $step = PageFixture::step('codebooks', StepState::ToDecide, [
            PageFixture::area('units', AreaState::Done),
            PageFixture::area('centers', AreaState::ToDecide, groups: ['toDecide' => 3], mapPending: 2),
            PageFixture::area('projects', AreaState::Undecided, AreaMode::Undecided),
        ]);

        $card = self::cards()->card($step, 2, [$step], true, 0, [], self::action());

        $this->assertSame('codebooks', $card->id);
        $this->assertSame('2 · Codebooks', $card->title);
        $this->assertSame('Centers: decide the entries (5)', $card->subtitle);
        $this->assertSame([['label' => 'To decide', 'style' => 'edit']], $card->badges);
        $this->assertSame(PageCard::TONE_NEUTRAL, $card->tone);
        $this->assertFalse($card->muted);
        $this->assertTrue($card->open);
        $this->assertTrue($card->lazy);
        $this->assertSame(self::action(), $card->action);
    }

    public function testWaitingStepIsMutedNamesTheStepsItWaitsForAndHasNoAction(): void
    {
        $setup = PageFixture::step('setup', StepState::Done);
        $chart = PageFixture::step('chart', StepState::ToDecide);
        $persons = PageFixture::step('persons', StepState::Locked, [
            PageFixture::area('persons', AreaState::Undecided, AreaMode::Undecided),
        ], ['setup', 'chart']);

        $this->assertSame(['Chart'], StepCards::waitingFor($persons, [$setup, $chart, $persons]));

        $card = self::cards()->card($persons, 3, [$setup, $chart, $persons], false, 0, [], self::action());

        $this->assertTrue($card->muted);
        $this->assertFalse($card->open);
        $this->assertNull($card->subtitle);
        $this->assertNull($card->action);
        $this->assertSame([['label' => 'Waiting for: Chart', 'style' => 'neutral']], $card->badges);
    }

    public function testDoneStepSaysWhenAndWhoFinishedIt(): void
    {
        $step = PageFixture::step('setup', StepState::Done, [
            PageFixture::area('years', AreaState::Done, row: ['id' => 1, 'locked_at' => '2026-11-02 08:00:00', 'locked_by' => 4]),
            PageFixture::area('person', AreaState::Done, row: ['id' => 2, 'locked_at' => '2026-11-03 09:30:00', 'locked_by' => 9]),
        ]);

        $card = self::cards()->card($step, 1, [$step], false, 0, [9 => 'Jane Doe'], self::action());

        $this->assertSame(PageCard::TONE_SUCCESS, $card->tone);
        $this->assertSame('Finished 2026-11-03 09:30 — Jane Doe', $card->subtitle);
        $this->assertNull($card->action);
        // Bez jména jen čas, bez času jen slovo.
        $this->assertSame('Finished 2026-11-03 09:30', self::cards()->card($step, 1, [$step], false, 0, [], null)->subtitle);
        $bare = PageFixture::step('setup', StepState::Done, [PageFixture::area('years', AreaState::Done)]);
        $this->assertSame('Finished', self::cards()->card($bare, 1, [$bare], false, 0, [], null)->subtitle);
    }

    public function testStepWithDataFromAnotherModeWarns(): void
    {
        $step = PageFixture::step('codebooks', StepState::Mismatch, [
            PageFixture::area('centers', AreaState::Mismatch, AreaMode::Manual),
        ]);

        $card = self::cards()->card($step, 2, [$step], true, 0, [], null);

        $this->assertSame(PageCard::TONE_WARNING, $card->tone);
        $this->assertSame([['label' => 'Data from another mode', 'style' => 'warning']], $card->badges);
        $this->assertSame('Centers: data from another mode — Start over', $card->subtitle);
    }

    public function testSetupStepAdvisesTakingTheSetupFromTheSourceOrTheFirstYear(): void
    {
        $undecided = PageFixture::step('setup', StepState::Undecided, [
            PageFixture::area('parameters', AreaState::Undecided, AreaMode::Undecided, settings: true),
        ]);
        $this->assertSame(AreaAdvice::TakeSetup, StepCards::advice($undecided, 2));
        $this->assertSame(AreaAdvice::ChooseMode, StepCards::advice($undecided));
        $this->assertSame(
            'Parameters: the source can supply the initial setup — take it from the source',
            self::cards()->card($undecided, 1, [$undecided], true, 2, [], null)->subtitle,
        );
        $this->assertSame(
            'Parameters: choose the mode',
            self::cards()->card($undecided, 1, [$undecided], true, 0, [], null)->subtitle,
        );

        // Oblasti hotové a krok ne: chybí první převáděný rok.
        $noYear = PageFixture::step('setup', StepState::Undecided, [PageFixture::area('years', AreaState::Done)]);
        $this->assertNull(StepCards::advice($noYear));
        $this->assertSame(
            'The first converted year is not chosen — Initial setup',
            self::cards()->card($noYear, 1, [$noYear], true, 0, [], null)->subtitle,
        );
    }

    public function testItemCarriesStateCountsActionsAndPreview(): void
    {
        $area = PageFixture::area(
            'centers',
            AreaState::LockedToConvert,
            groups: ['create' => 2, 'unchanged' => 1],
            row: ['id' => 7, 'converted_at' => '2026-11-03 09:30:00'],
        );
        $link = ['id' => 'openArea', 'kind' => 'open_viewer', 'target' => ['viewerId' => 'imports.core.areas', 'recordId' => 7]];
        $menu = [PageFixture::recordAction('imports.core.unlock', 'Unlock')];
        $preview = [['type' => 'text', 'text' => 'Rows in the target: 1.']];

        $item = self::cards()->item($area, $link, self::action(), $menu, $preview);

        $this->assertSame('centers', $item->id);
        $this->assertSame('Centers', $item->title);
        $this->assertSame($link, $item->link);
        $this->assertSame(
            'From the source · To decide: 0 • to write: 2 • findings: 0 · converted 2026-11-03 09:30',
            $item->meta,
        );
        // Hotová oblast k převedení varuje, i když její styl v číselníku je „hotovo“.
        $this->assertSame([['label' => 'Done — to convert', 'style' => 'warning']], $item->badges);
        $this->assertSame(self::action(), $item->action);
        $this->assertSame($menu, $item->actions);
        $this->assertSame(['type' => 'composite', 'blocks' => $preview], $item->content);
        $this->assertNull(self::cards()->item($area, null, null, [], [])->content);

        // Nerozhodnutý způsob říká štítek stavu — řádek pod názvem ho neopakuje;
        // návrh zdroje (D82) v něm zůstává.
        $undecided = PageFixture::area('centers', AreaState::Undecided, AreaMode::Undecided);
        $this->assertNull(self::cards()->meta($undecided));
        $proposed = PageFixture::area('centers', AreaState::Undecided, AreaMode::Undecided, row: ['id' => 7, 'proposed_mode' => 'source']);
        $this->assertSame('the source proposes: From the source', self::cards()->meta($proposed));
    }

    public function testCardAndItemPassThePageContract(): void
    {
        $area = PageFixture::area('centers', AreaState::ToDecide, groups: ['toDecide' => 1], row: ['id' => 7]);
        $step = PageFixture::step('codebooks', StepState::ToDecide, [$area]);
        $card = self::cards()->card($step, 1, [$step], true, 0, [], self::action());
        $item = self::cards()->item($area, null, self::action(), [], [['type' => 'text', 'text' => 'x']]);

        $this->assertSame('codebooks', PageContract::result(new PageResult(title: 'Data conversion', cards: [$card]))['cards'][0]['id']);
        $this->assertSame('centers', PageContract::cardBody(new PageCardBody(items: [$item]))['items'][0]['id']);
    }
}
