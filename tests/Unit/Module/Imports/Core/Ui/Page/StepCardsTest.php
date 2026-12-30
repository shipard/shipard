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
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Overview\AreaAdvice;
use Shipard\Module\Imports\Core\Overview\MapCounts;
use Shipard\Module\Imports\Core\Ui\Page\PageActions;
use Shipard\Module\Imports\Core\Ui\Page\AreaChanges;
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
        $this->assertSame('Centers: decide 5 values', $card->subtitle);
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
        $this->assertSame('Centers: data from another mode — Rebuild from decisions', $card->subtitle);
    }

    /** Položky bez cíle (#195 D152): rozhodnout znovu, u hotové oblasti nejdřív odemknout — až když Převést nemá co dělat. */
    public function testStepWithEntriesWithoutATargetAdvisesDecidingThemAgain(): void
    {
        $decide = PageFixture::step('codebooks', StepState::ToDecide, [
            PageFixture::area('centers', AreaState::ToDecide, groups: ['targetMissing' => 2, 'unchanged' => 3]),
        ]);
        $this->assertSame('Centers: the target of 2 values does not exist — decide them again', self::cards()->card($decide, 2, [$decide], true, 0, [], null)->subtitle);

        $locked = PageFixture::step('codebooks', StepState::LockedToConvert, [
            PageFixture::area('centers', AreaState::LockedToConvert, groups: ['targetMissing' => 2]),
        ]);
        $this->assertSame('Centers: the target of 2 values does not exist — unlock the area and decide them again', self::cards()->card($locked, 2, [$locked], true, 0, [], null)->subtitle);

        // Nejdřív Převést: dokud má co zapsat, radí Převést a položky bez cíle nepočítá.
        $convert = PageFixture::step('codebooks', StepState::ToConvert, [
            PageFixture::area('centers', AreaState::ToConvert, groups: ['targetMissing' => 2, 'create' => 1]),
        ]);
        $this->assertSame('Centers: the records do not match the decisions — Convert', self::cards()->card($convert, 2, [$convert], true, 0, [], null)->subtitle);
        $this->assertSame(0, $convert->areas[0]->targetMissingToDecide());
        $this->assertSame(2, $convert->areas[0]->targetMissing());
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
            'Nothing is chosen for the conversion yet — What to convert',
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

    /** #225 D16: oblast s jediným rozhodnutým parametrem říká v názvu jeho hodnotu. */
    public function testSettingsAreaWithOneParameterNamesItsValue(): void
    {
        $decided = PageFixture::area('chartParameters', AreaState::Done, settings: true, parameters: ['economy.accountChart' => 'default']);
        $this->assertSame('Chart kind: for businesses', self::cards()->item($decided, null, null, [], [])->title);

        // Řádek se jmenuje po parametru i před převodem (#225 D21) — s navrženou hodnotou za dvojtečkou.
        $undecided = PageFixture::area('chartParameters', AreaState::ToDecide, settings: true, parameters: ['economy.accountChart' => null]);
        $this->assertSame('Chart kind', self::cards()->item($undecided, null, null, [], [])->title);
        $proposed = PageFixture::area(
            'chartParameters',
            AreaState::ToConvert,
            settings: true,
            parameters: ['economy.accountChart' => null],
            proposals: ['economy.accountChart' => 'npo'],
        );
        $this->assertSame('Chart kind: for non-profit organizations', self::cards()->item($proposed, null, null, [], [])->title);
        // Bez přečtených hodnot (způsob nikdo nezvolil) zůstává jméno parametru.
        $unread = PageFixture::area('chartParameters', AreaState::Undecided, AreaMode::Undecided, settings: true);
        $this->assertSame('Home currency', self::cards()->item($unread, null, null, [], [])->title);

        $more = PageFixture::area('parameters', AreaState::Done, settings: true, parameters: ['economy.accountChart' => 'npo', 'economy.homeCurrency' => 'CZK']);
        $this->assertSame('Parameters', self::cards()->item($more, null, null, [], [])->title);
    }

    /** #225 D21: rady jmenují, co se rozhoduje — jménem z plánu oblasti, bez něj „hodnoty“. */
    public function testAdviceNamesWhatIsDecided(): void
    {
        $noun = '{count, plural, one {# account} other {# accounts}}';
        $subtitle = static function (AreaStatus $area): ?string {
            $step = PageFixture::step('codebooks', StepState::ToDecide, [$area]);
            return self::cards()->card($step, 2, [$step], true, 0, [], null)->subtitle;
        };

        $this->assertSame('Centers: decide 3 accounts', $subtitle(PageFixture::area('centers', AreaState::ToDecide, groups: ['toDecide' => 3], noun: $noun)));
        $this->assertSame('Centers: decide 1 account', $subtitle(PageFixture::area('centers', AreaState::ToDecide, groups: ['toDecide' => 1], noun: $noun)));
        $this->assertSame('Centers: decide 1 value', $subtitle(PageFixture::area('centers', AreaState::ToDecide, groups: ['toDecide' => 1])));
        $this->assertSame(
            'Centers: the target of 2 accounts does not exist — decide them again',
            $subtitle(PageFixture::area('centers', AreaState::ToDecide, groups: ['targetMissing' => 2, 'unchanged' => 3], noun: $noun)),
        );
        // Položky bez návrhu: s počtem a jménem, ne „položky mapy“.
        $toChoose = PageFixture::area(
            'centers',
            AreaState::ToDecide,
            groups: ['toDecide' => 2],
            counts: new MapCounts(pendingUnmapped: 2, pending: 2, offeredUnmapped: 2),
            noun: $noun,
        );
        $this->assertSame('Centers: 2 accounts without a proposal — choose the target', $subtitle($toChoose));
    }

    /** #225 D16: co Převést změní, říká řádek větou — počty „k zápisu“ ji neopakují. */
    public function testConvertedAreaSaysWhatConvertWillChange(): void
    {
        $changes = new AreaChanges(PageFixture::texts(), []);
        $row = ['id' => 7, 'converted_at' => '2026-11-03 09:30:00'];

        $differs = PageFixture::area('centers', AreaState::ToConvert, groups: ['update' => 11, 'unchanged' => 3], row: $row, changed: ['phone']);
        $this->assertTrue(AreaChanges::applies($differs));
        $this->assertSame(11, $changes->count($differs));
        $this->assertSame('11 records differ in: phone.', $changes->sentence($differs));
        $this->assertSame(
            'From the source · converted 2026-11-03 09:30 · 11 records differ in: phone.',
            self::cards()->meta($differs, null, $changes->sentence($differs)),
        );

        $mixed = PageFixture::area('centers', AreaState::ToConvert, groups: ['create' => 5, 'update' => 2], row: $row, changed: ['name']);
        $this->assertSame(7, $changes->count($mixed));
        $this->assertSame('5 to add, 2 to change.', $changes->sentence($mixed));

        // S rozhodováním zůstávají i počty; první převod větu nemá.
        $pending = PageFixture::area('centers', AreaState::ToDecide, groups: ['toDecide' => 1, 'update' => 2], row: $row, changed: ['name']);
        $this->assertSame(
            'From the source · To decide: 1 • to write: 2 • findings: 0 · converted 2026-11-03 09:30 · 2 records differ in: name.',
            self::cards()->meta($pending, null, $changes->sentence($pending)),
        );
        $first = PageFixture::area('centers', AreaState::ToConvert, groups: ['create' => 2], row: ['id' => 7]);
        $this->assertFalse(AreaChanges::applies($first));
        $this->assertNull($changes->sentence($first));

        // Víc sloupců, než věta vyjmenuje, zastoupí počet.
        $wide = PageFixture::area('centers', AreaState::ToConvert, groups: ['update' => 1], row: $row, changed: ['a', 'b', 'c', 'd', 'e', 'f']);
        $this->assertSame('1 record differs in: a, b, c, d and 2 more.', $changes->sentence($wide));
    }

    /** #225 D12, D16: konflikt s počtem, „Nové“ a hotová oblast, která potřebuje dorozhodnout. */
    public function testBadgesSayConflictsNewAreasAndDoneAreasToDecideAgain(): void
    {
        $conflict = PageFixture::area('centers', AreaState::Conflict, groups: ['conflict' => 2, 'unchanged' => 4]);
        $this->assertSame(['Conflict (2)'], array_column(self::cards()->item($conflict, null, null, [], [])->badges, 'label'));

        $added = PageFixture::area('centers', AreaState::ToDecide, groups: ['toDecide' => 3]);
        $this->assertSame(['To decide', 'New'], array_column(self::cards()->item($added, null, null, [], [], added: true)->badges, 'label'));
        // Hotová oblast „Nové“ nenese, i kdyby ji evidence ještě jmenovala.
        $done = PageFixture::area('centers', AreaState::Done);
        $this->assertSame(['Done'], array_column(self::cards()->item($done, null, null, [], [], added: true)->badges, 'label'));

        $reopen = PageFixture::area('centers', AreaState::Done, groups: ['toDecide' => 2, 'unchanged' => 4]);
        $item = self::cards()->item($reopen, null, null, [], []);
        $this->assertSame([['label' => 'Needs more decisions', 'style' => 'warning']], $item->badges);
        $this->assertStringStartsWith('Was done · From the source', (string) $item->meta);

        // Věta navíc (účetní položky bez účtu) jde na konec řádku.
        $this->assertStringEndsWith(' · Note.', (string) self::cards()->item($done, null, null, [], [], note: 'Note.')->meta);
    }

    /**
     * #225 D19: oblast, které bez zápisů zbývají nálezy, má štítek s počtem,
     * větu důvodu v řádku a rada karty neposílá na Převést.
     */
    public function testAreaWithFindingsOnlySaysSoAndIsNotAdvisedToConvert(): void
    {
        $stuck = PageFixture::area('centers', AreaState::Findings, groups: ['blocked' => 1, 'unresolved' => 1, 'unchanged' => 4]);
        $item = self::cards()->item($stuck, null, null, [], [], findings: '2 entries cannot be converted.');
        $this->assertSame([['label' => 'Cannot be converted (2)', 'style' => 'cancelled']], $item->badges);
        $this->assertStringEndsWith(' · 2 entries cannot be converted.', (string) $item->meta);

        $step = PageFixture::step('codebooks', StepState::Findings, [$stuck]);
        $this->assertSame(
            'Centers: what cannot be converted (2) — Convert will not change it, see why',
            self::cards()->card($step, 2, [$step], true, 0, [], null)->subtitle,
        );
        // Hotová oblast: nejdřív odemknout.
        $locked = PageFixture::step('codebooks', StepState::LockedToConvert, [
            PageFixture::area('centers', AreaState::LockedToConvert, groups: ['blocked' => 2]),
        ]);
        $this->assertSame(
            'Centers: what cannot be converted (2) — unlock the area and see why',
            self::cards()->card($locked, 2, [$locked], true, 0, [], null)->subtitle,
        );
        // Konflikt vedle jiného nálezu: oblast stojí na konfliktu, štítek počítá jen konflikty.
        $both = PageFixture::area('centers', AreaState::Conflict, groups: ['conflict' => 1, 'blocked' => 2]);
        $this->assertSame(['Conflict (1)'], array_column(self::cards()->item($both, null, null, [], [])->badges, 'label'));
        // Je co zapsat: běžný štítek stavu, konflikty říká věta řádku.
        $writes = PageFixture::area('centers', AreaState::ToConvert, groups: ['create' => 2, 'conflict' => 1]);
        $this->assertNotContains('Conflict (1)', array_column(self::cards()->item($writes, null, null, [], [])->badges, 'label'));
    }

    public function testRecordsAreaIsAdvisedByItsResults(): void
    {
        $cards = self::cards();
        $subtitle = static fn (array $rows): ?string => $cards->card(
            PageFixture::step('documents', StepState::ToConvert, [PageFixture::recordsArea(PageFixture::records($rows))]),
            7,
            [],
            true,
            0,
            [],
            null,
        )->subtitle;

        $this->assertSame('Documents: not checked yet — Check', $subtitle([]));
        $this->assertSame('Documents: to convert 4 — Convert', $subtitle([[RecordState::Ready, 'FV', 3], [RecordState::Converted, 'FP', 1]]));
        $this->assertSame(
            'Documents: findings (2) — resolve them',
            $subtitle([[RecordState::Converted, 'FV', 3], [RecordState::Unresolved, 'FP', 1], [RecordState::Failed, 'FP', 1]]),
        );
    }

    public function testRecordsItemCountsRecordsAndShowsTheRunningJob(): void
    {
        $cards = self::cards();
        $area = PageFixture::recordsArea(
            PageFixture::records([[RecordState::Converted, 'FV', 3, 1], [RecordState::Ready, 'FP', 1], [RecordState::Blocked, 'FP', 1]]),
            row: ['id' => 9],
        );

        // Převedený doklad s nálezem účtování je nález, ne hotový doklad.
        $counts = 'In the period: 5 • converted: 2 • to convert: 1 • findings: 2';
        $this->assertSame("From the source · {$counts}", $cards->meta($area));

        // Běžící úloha oblasti jde první: co běží a kolik je hotovo z celku.
        $this->assertSame(
            "Converting documents: 120 / 1,216 · From the source · {$counts}",
            $cards->meta($area, PageFixture::recordsJob(phase: Job::PHASE_RECORDS, done: 120, total: 1216)),
        );
        $this->assertSame(
            'Checking documents: 0 / 5',
            $cards->jobProgress(PageFixture::recordsJob(Job::MODE_CHECK, Job::PHASE_RECORDS_CHECK, 0, 5)),
        );
        // Běh s filtrem celek nezná; úloha před první fází ani počet.
        $this->assertSame('Converting documents: 40', $cards->jobProgress(PageFixture::recordsJob(phase: Job::PHASE_RECORDS, done: 40)));
        $this->assertSame('Checking documents…', $cards->jobProgress(PageFixture::recordsJob(Job::MODE_CHECK)));

        $item = $cards->item($area, null, null, [], [], PageFixture::recordsJob(phase: Job::PHASE_RECORDS, done: 1, total: 5));
        $this->assertSame("Converting documents: 1 / 5 · From the source · {$counts}", $item->meta);
        $this->assertNull($item->action);
    }

    public function testOutOfScopeCardNamesTheAreasAndOffersTheWizard(): void
    {
        $areas = [
            PageFixture::area('places', AreaState::Done, AreaMode::Skip),
            PageFixture::area('documents', AreaState::Done, AreaMode::Skip),
        ];
        $scope = PageFixture::recordAction(PageActions::SCOPE, 'Change the choice');

        $card = self::cards()->outOfScope('outOfScope', $areas, $scope);
        $this->assertSame(['outOfScope', 'Out of scope', true, false, false, null], [
            $card->id, $card->title, $card->muted, $card->open, $card->lazy, $card->action,
        ]);
        // Tlumená karta tlačítka v hlavičce nemá — průvodce otevírá akce v těle.
        $blocks = $card->body?->content['blocks'] ?? [];
        $this->assertSame(['text', 'actions'], array_column($blocks, 'type'));
        $this->assertSame('Not converted: Places, Documents.', $blocks[0]['text']);
        $this->assertSame([PageActions::SCOPE, 'Add to the conversion', 'record_action', 'secondary'], [
            $blocks[1]['items'][0]['id'], $blocks[1]['items'][0]['label'], $blocks[1]['items'][0]['kind'], $blocks[1]['items'][0]['variant'],
        ]);
        $this->assertSame('outOfScope', PageContract::result(new PageResult(title: 'Data conversion', cards: [$card]))['cards'][0]['id']);

        // Kdo rozsah měnit nesmí, vidí jen seznam.
        $plain = self::cards()->outOfScope('outOfScope', $areas, null);
        $this->assertSame(['text'], array_column($plain->body?->content['blocks'] ?? [], 'type'));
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
