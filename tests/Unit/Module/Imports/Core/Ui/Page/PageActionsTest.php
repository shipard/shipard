<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Ui\Page;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Areas\TargetChoice;
use Shipard\Module\Imports\Core\Overview\AreaAdvice;
use Shipard\Module\Imports\Core\Overview\MapCounts;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Ui\Page\PageActions;

/**
 * Výběr akcí stránky Převod dat (#185 D96–D98): rada pro oblast se mění
 * na tlačítko jen z akcí, které uživateli dal kontext stránky.
 */
class PageActionsTest extends TestCase
{
    /** @param list<array<string, mixed>> $sourceActions */
    private static function actions(array $sourceActions = []): PageActions
    {
        return new PageActions($sourceActions, PageFixture::telling(), PageFixture::texts());
    }

    /** @return list<array<string, mixed>> */
    private static function sourceActions(): array
    {
        return [
            PageFixture::recordAction(PageActions::FETCH, 'Fetch a new snapshot', RawRegistry::SOURCES),
            PageFixture::recordAction(AreaAdvice::ACTION_REBUILD, 'Rebuild from decisions', RawRegistry::SOURCES, 'danger'),
            PageFixture::recordAction(PageActions::START_OVER, 'Start from the beginning', RawRegistry::SOURCES, 'danger'),
            PageFixture::recordAction(AreaAdvice::ACTION_REFRESH_MAPS, 'Refresh maps', RawRegistry::SOURCES),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function areaActions(): array
    {
        return [
            PageFixture::recordAction(AreaAdvice::ACTION_MODE, 'Mode'),
            PageFixture::recordAction(AreaAdvice::ACTION_CONVERT, 'Convert'),
            PageFixture::recordAction(AreaAdvice::ACTION_LOCK, 'Done'),
        ];
    }

    public function testSourceActionBecomesThePrimaryButtonAndLeavesTheMenu(): void
    {
        $actions = self::actions(self::sourceActions());

        $fetch = $actions->source(PageActions::FETCH);
        $this->assertSame('primary', $fetch['variant']);
        $this->assertSame('Fetch a new snapshot', $fetch['label']);
        // Nevratná akce zůstává nevratnou i jako hlavní tlačítko (#196 D146: i Začít od začátku).
        $this->assertSame('danger', $actions->source(AreaAdvice::ACTION_REBUILD)['variant']);
        $this->assertSame(['danger', 'Start from the beginning'], [$actions->source(PageActions::START_OVER)['variant'], $actions->source(PageActions::START_OVER)['label']]);
        // Akce, kterou uživatel nemá, se nenabízí.
        $this->assertNull($actions->source(PageActions::SCOPE));

        $this->assertSame(
            [AreaAdvice::ACTION_REBUILD, PageActions::START_OVER, AreaAdvice::ACTION_REFRESH_MAPS],
            array_column($actions->sourceMenu($fetch), 'id'),
        );
        $this->assertCount(4, $actions->sourceMenu(null));
    }

    public function testAdviceBecomesTheActionOfTheAreaOrOfTheSource(): void
    {
        $actions = self::actions(self::sourceActions());
        $area = PageFixture::area('centers', AreaState::ToConvert, groups: ['create' => 1], row: ['id' => 7]);

        $convert = $actions->forAdvice(AreaAdvice::Convert, $area, self::areaActions());
        $this->assertSame([AreaAdvice::ACTION_CONVERT, 'primary', 'record_action'], [$convert['id'], $convert['variant'], $convert['kind']]);
        $this->assertSame(AreaAdvice::ACTION_LOCK, $actions->forAdvice(AreaAdvice::Lock, $area, self::areaActions())['id']);
        $this->assertSame(AreaAdvice::ACTION_MODE, $actions->forAdvice(AreaAdvice::ChooseMode, $area, self::areaActions())['id']);

        // Rada na zdroji převodu bere akci zdroje, ne oblasti.
        $refresh = $actions->forAdvice(AreaAdvice::RefreshMaps, $area, self::areaActions());
        $this->assertSame(RawRegistry::SOURCES, $refresh['target']['table']);
        $this->assertSame('danger', $actions->forAdvice(AreaAdvice::Rebuild, $area, [])['variant']);

        // Akce nedostupná uživateli a hotová oblast: tlačítko není.
        $this->assertNull($actions->forAdvice(AreaAdvice::Convert, $area, []));
        $this->assertNull($actions->forAdvice(AreaAdvice::TakeSetup, $area, self::areaActions()));
        $this->assertNull($actions->forAdvice(null, $area, self::areaActions()));
    }

    /**
     * Schválit návrhy a položky bez návrhu (#225 D11): hlavní tlačítko jde
     * před Převést i Hotovo; dokud jde o položky, na které převod nečeká,
     * je vedle vedlejší Převést nebo „Hotovo i bez nich“.
     */
    public function testOfferedEntriesComeFirstAndTheAreaCanGoOnWithoutThem(): void
    {
        $actions = self::actions();
        $areaActions = [
            ...self::areaActions(),
            PageFixture::recordAction(AreaAdvice::ACTION_APPROVE_PROPOSED, 'Approve proposals (5)'),
        ];
        $area = static fn (AreaState $state, array $proposed, int $unmapped): AreaStatus => PageFixture::area(
            'centers',
            $state,
            row: ['id' => 7],
            counts: new MapCounts(offeredProposed: $proposed, offeredUnmapped: $unmapped),
        );

        // Hotová k označení, ale s nabízenými návrhy: nejdřív Schválit návrhy, vedle Hotovo i bez nich.
        $ready = $area(AreaState::Ready, ['create' => 3, 'unused' => 2], 4);
        $advice = AreaAdvice::ofArea($ready);
        $this->assertSame(AreaAdvice::ApproveProposals, $advice);
        $main = $actions->forAdvice($advice, $ready, $areaActions);
        $this->assertSame([AreaAdvice::ACTION_APPROVE_PROPOSED, 'primary'], [$main['id'], $main['variant']]);
        $besides = $actions->besides($advice, $ready, $areaActions);
        $this->assertSame([AreaAdvice::ACTION_LOCK, 'Done even without them', 'secondary'], [$besides['id'], $besides['label'], $besides['variant']]);
        // Vedlejší tlačítko se v menu neopakuje, hlavní také ne.
        $menu = array_column($actions->areaMenu($ready, $areaActions, $main, $besides), 'id');
        $this->assertNotContains(AreaAdvice::ACTION_LOCK, $menu);
        $this->assertNotContains(AreaAdvice::ACTION_APPROVE_PROPOSED, $menu);
        $this->assertContains(AreaAdvice::ACTION_CONVERT, $menu);

        // Po návrzích položky bez návrhu: odkaz na záložku K výběru.
        $toChoose = $area(AreaState::Ready, [], 4);
        $advice = AreaAdvice::ofArea($toChoose);
        $this->assertSame(AreaAdvice::Choose, $advice);
        $main = $actions->forAdvice($advice, $toChoose, $areaActions);
        $this->assertSame(['chooseTargets', 'Decide (4)', 'primary'], [$main['id'], $main['label'], $main['variant']]);
        $this->assertSame('toChoose', $main['target']['tab']);
        $this->assertSame(AreaAdvice::ACTION_LOCK, $actions->besides($advice, $toChoose, $areaActions)['id']);

        // Oblast k převedení: vedle je Převést pod svým jménem.
        $toConvert = $area(AreaState::ToConvert, ['create' => 3], 0);
        $besides = $actions->besides(AreaAdvice::ofArea($toConvert), $toConvert, $areaActions);
        $this->assertSame([AreaAdvice::ACTION_CONVERT, 'Convert'], [$besides['id'], $besides['label']]);

        // Oblast, která na rozhodnutí čeká, vedlejší tlačítko nemá; bez nabízených položek je rada jako dřív.
        $toDecide = $area(AreaState::ToDecide, ['create' => 3], 0);
        $this->assertNull($actions->besides(AreaAdvice::ofArea($toDecide), $toDecide, $areaActions));
        $this->assertSame(AreaAdvice::Lock, AreaAdvice::ofArea($area(AreaState::Ready, [], 0)));
        $this->assertNull($actions->besides(AreaAdvice::Lock, $ready, $areaActions));
        // Zamčená oblast nabízené položky nečte.
        $this->assertNull(AreaAdvice::ofArea($area(AreaState::Done, ['create' => 3], 4)));
    }

    public function testDecidingOpensTheEntriesThatWaitAndSettingsOpenTheArea(): void
    {
        $actions = self::actions();
        $area = PageFixture::area('centers', AreaState::ToDecide, groups: ['toDecide' => 3], row: ['id' => 7]);

        $decide = $actions->forAdvice(AreaAdvice::Decide, $area, self::areaActions());
        $this->assertSame(['decideEntries', 'open_viewer', 'primary'], [$decide['id'], $decide['kind'], $decide['variant']]);
        // Seznam se otevře na první neprázdné záložce — S návrhem, pak K výběru (#225 D10).
        $this->assertSame(['viewerId' => 'imports.core.mapEntries', 'filters' => ['map' => '31']], $decide['target']);

        // Parametry se rozhodují v Nastavení — rada vede do detailu oblasti.
        $settings = PageFixture::area('parameters', AreaState::ToDecide, AreaMode::Manual, row: ['id' => 3], settings: true);
        $open = $actions->forAdvice(AreaAdvice::Decide, $settings, []);
        $this->assertSame(['openArea', 'primary'], [$open['id'], $open['variant']]);
        $this->assertSame(['viewerId' => 'imports.core.areas', 'recordId' => 3], $open['target']);

        // Oblast bez řádku evidence nemá kam vést.
        $this->assertNull($actions->openArea(PageFixture::area('parameters', AreaState::ToDecide, settings: true)));
    }

    /** Položky bez cíle (#195 D152): tlačítko vede na položky s filtrem „Cíl neexistuje“, u hotové oblasti na Odemknout. */
    public function testEntriesWithoutATargetOpenTheFilteredEntriesOrUnlockTheArea(): void
    {
        $actions = self::actions();
        $area = PageFixture::area('centers', AreaState::ToDecide, groups: ['targetMissing' => 2, 'unchanged' => 1], row: ['id' => 7]);

        $entries = $actions->forAdvice(AreaAdvice::TargetMissing, $area, self::areaActions());
        $this->assertSame(['targetMissingEntries', 'open_viewer', 'primary', 'Entries without a target (2)'], [$entries['id'], $entries['kind'], $entries['variant'], $entries['label']]);
        $this->assertSame(['viewerId' => 'imports.core.mapEntries', 'filters' => ['map' => '31', 'targetMissing' => '1']], $entries['target']);
        $this->assertContains('targetMissingEntries', array_column($actions->areaMenu($area, self::areaActions(), null), 'id'));

        $locked = PageFixture::area('centers', AreaState::LockedToConvert, groups: ['targetMissing' => 2], row: ['id' => 7]);
        $unlock = PageFixture::recordAction(AreaAdvice::ACTION_UNLOCK, 'Unlock');
        $unlockButton = $actions->forAdvice(AreaAdvice::TargetMissingLocked, $locked, [...self::areaActions(), $unlock]);
        $this->assertSame([AreaAdvice::ACTION_UNLOCK, 'primary'], [$unlockButton['id'], $unlockButton['variant']]);
        // Bez akce Odemknout tlačítko není; položky bez cíle jsou v menu jako vedlejší akce.
        $this->assertNull($actions->forAdvice(AreaAdvice::TargetMissingLocked, $locked, self::areaActions()));
        $this->assertSame('secondary', $actions->areaMenu($locked, [], null)[0]['variant']);
        $this->assertSame('targetMissingEntries', $actions->areaMenu($locked, [], null)[0]['id']);

        // Dokud má Převést co dělat, akce položek bez cíle není.
        $busy = PageFixture::area('centers', AreaState::ToConvert, groups: ['targetMissing' => 2, 'create' => 1], row: ['id' => 7]);
        $this->assertNotContains('targetMissingEntries', array_column($actions->areaMenu($busy, [], null), 'id'));
    }

    public function testRecordsAreaIsCheckedConvertedAndItsFindingsOpenTheRecords(): void
    {
        $actions = self::actions();
        $areaActions = [
            PageFixture::recordAction(AreaAdvice::ACTION_CHECK_RECORDS, 'Check'),
            PageFixture::recordAction(AreaAdvice::ACTION_CONVERT, 'Convert'),
        ];

        $unchecked = PageFixture::recordsArea(PageFixture::records(), row: ['id' => 9]);
        $this->assertSame(AreaAdvice::ACTION_CHECK_RECORDS, $actions->forAdvice(AreaAdvice::CheckRecords, $unchecked, $areaActions)['id']);
        // Bez výsledků není co otevírat.
        $this->assertSame(
            [AreaAdvice::ACTION_CHECK_RECORDS, AreaAdvice::ACTION_CONVERT, 'openArea'],
            array_column($actions->areaMenu($unchecked, $areaActions, null), 'id'),
        );

        $toConvert = PageFixture::recordsArea(
            PageFixture::records([[RecordState::Ready, 'FV', 3], [RecordState::Unresolved, 'FP', 2]]),
            row: ['id' => 9],
        );
        $convert = $actions->forAdvice(AreaAdvice::ConvertRecords, $toConvert, $areaActions);
        $this->assertSame([AreaAdvice::ACTION_CONVERT, 'primary'], [$convert['id'], $convert['variant']]);
        $this->assertSame(
            [AreaAdvice::ACTION_CHECK_RECORDS, 'recordFindings', 'openRecords', 'openArea'],
            array_column($actions->areaMenu($toConvert, $areaActions, $convert), 'id'),
        );

        // Zbývají jen nálezy: hlavní tlačítko vede do záznamů s nálezem.
        $stuck = PageFixture::recordsArea(
            PageFixture::records([[RecordState::Converted, 'FV', 3], [RecordState::Unresolved, 'FP', 2]]),
            row: ['id' => 9],
        );
        $findings = $actions->forAdvice(AreaAdvice::ResolveRecords, $stuck, $areaActions);
        $this->assertSame(['recordFindings', 'open_viewer', 'primary', 'Findings (2)'], [$findings['id'], $findings['kind'], $findings['variant'], $findings['label']]);
        $this->assertSame(
            ['viewerId' => 'imports.core.records', 'filters' => ['area' => 'documents', 'finding' => '1']],
            $findings['target'],
        );
        $menu = $actions->areaMenu($stuck, $areaActions, $findings);
        $this->assertSame([AreaAdvice::ACTION_CHECK_RECORDS, AreaAdvice::ACTION_CONVERT, 'openRecords', 'openArea'], array_column($menu, 'id'));
        $this->assertSame(['viewerId' => 'imports.core.records', 'filters' => ['area' => 'documents']], $menu[2]['target']);
    }

    /**
     * Rozhodnout účty (#225 D9): oblast s výběrem cíle v řádku má v menu
     * odkaz na položky, které se nabízejí a návrh nemají — s popiskem
     * z plánu. Počet bere nabízené (`need > 0`), ne jen čekající: bez
     * Dokladů převod na účty nečeká, a přesto se vybírají.
     */
    public function testAreaWithATargetChoiceLinksToTheEntriesWithoutAProposal(): void
    {
        $actions = self::actions();
        $status = static fn (int $unmapped, bool $locked = false, ?TargetChoice $choice = new TargetChoice('Decide accounts'), int $waiting = 0): AreaStatus => new AreaStatus(
            area: new PlanArea('accounts', 'Accounts', 'economy_accounting_accounts', 'chart', targetChoice: $choice),
            row: ['id' => 5],
            mode: AreaMode::Standard,
            locked: $locked,
            map: ['id' => 31],
            hasDefinition: true,
            stale: false,
            diff: null,
            state: $locked ? AreaState::Done : ($waiting > 0 ? AreaState::ToDecide : AreaState::Ready),
            counts: new MapCounts(pendingUnmapped: $waiting, pending: $waiting, offeredUnmapped: $unmapped),
        );
        $link = static function (AreaStatus $area) use ($actions): ?array {
            foreach ($actions->areaMenu($area, [], null) as $action) {
                if ($action['id'] === 'chooseTargets') {
                    return $action;
                }
            }
            return null;
        };

        $action = $link($status(12));
        $this->assertSame(['Decide accounts (12)', 'open_viewer', 'secondary'], [$action['label'], $action['kind'], $action['variant']]);
        $this->assertSame(['viewerId' => 'imports.core.mapEntries', 'filters' => ['map' => '31'], 'tab' => 'toChoose'], $action['target']);

        // Čeká-li převod jen na část, odkaz dál počítá všechny nabízené.
        $this->assertSame('Decide accounts (12)', $link($status(12, waiting: 5))['label']);

        // Nic se nenabízí, nebo je oblast hotová — odkaz není.
        $this->assertNull($link($status(0)));
        $this->assertNull($link($status(12, locked: true)));
        // Plán popisek nedává: obecné „Rozhodnout“ (#225 D11).
        $this->assertSame('Decide (12)', $link($status(12, choice: new TargetChoice()))['label']);
        $this->assertSame('Decide (12)', $link($status(12, choice: null))['label']);
    }

    /** #225 D12, D16: konflikty s počtem, rozdíly před „Převést změny“ a odemčení hotové oblasti k dorozhodnutí. */
    public function testConflictsChangesAndReopeningHaveTheirButtons(): void
    {
        $actions = self::actions();

        $conflict = PageFixture::area('centers', AreaState::Conflict, groups: ['conflict' => 2], row: ['id' => 7]);
        $resolve = $actions->forAdvice(AreaAdvice::ResolveConflicts, $conflict, []);
        $this->assertSame(['conflictEntries', 'Resolve the conflict (2)', 'primary'], [$resolve['id'], $resolve['label'], $resolve['variant']]);
        $this->assertSame('conflicts', $resolve['target']['tab']);

        // Oblast, kterou Převést už jednou zapsal: vedle „Převést změny“ jdou rozdíly ukázat.
        $changed = PageFixture::area('centers', AreaState::ToConvert, groups: ['update' => 2], row: ['id' => 7, 'converted_at' => '2026-11-03 09:30:00'], changed: ['name']);
        $show = $actions->besides(AreaAdvice::Convert, $changed, self::areaActions());
        $this->assertSame(
            ['showChanges', 'Show the differences', 'open_detail', ['viewerId' => 'imports.core.areas', 'recordId' => 7, 'tabId' => 'plan']],
            [$show['id'], $show['label'], $show['kind'], $show['target']],
        );
        $first = PageFixture::area('centers', AreaState::ToConvert, groups: ['create' => 2], row: ['id' => 7]);
        $this->assertNull($actions->besides(AreaAdvice::Convert, $first, self::areaActions()));

        // Hotová oblast s novými hodnotami: Odemknout pod jménem, které říká proč.
        $unlock = [PageFixture::recordAction(AreaAdvice::ACTION_UNLOCK, 'Unlock')];
        $reopen = PageFixture::area('centers', AreaState::Done, groups: ['toDecide' => 2], row: ['id' => 7]);
        $button = $actions->reopen($reopen, $unlock);
        $this->assertSame([AreaAdvice::ACTION_UNLOCK, 'Unlock and decide', 'primary'], [$button['id'], $button['label'], $button['variant']]);
        $this->assertNull($actions->reopen(PageFixture::area('centers', AreaState::Done, row: ['id' => 7]), $unlock));
        $this->assertNull($actions->reopen($reopen, []));
    }

    /**
     * #225 D19: konflikt kódu má tlačítko bez ohledu na ostatní nálezy —
     * hlavní, když Převést nemá co zapsat, vedlejší vedle Převést; nálezy,
     * které převést nejdou, ukáže plán převodu oblasti.
     */
    public function testConflictsAndFindingsHaveAButtonNextToAnyOtherWork(): void
    {
        $actions = self::actions();
        $row = ['id' => 7];

        // Konflikt vedle blokace: Vyřešit konflikt, vedle něj co nejde převést.
        $both = PageFixture::area('centers', AreaState::Conflict, groups: ['conflict' => 1, 'blocked' => 2], row: $row);
        $main = $actions->forAdvice(AreaAdvice::ResolveConflicts, $both, []);
        $this->assertSame(['conflictEntries', 'Resolve the conflict (1)', 'primary'], [$main['id'], $main['label'], $main['variant']]);
        $besides = $actions->besides(AreaAdvice::ResolveConflicts, $both, []);
        $this->assertSame(
            ['showFindings', 'Show what cannot be converted (2)', 'open_detail', 'secondary', ['viewerId' => 'imports.core.areas', 'recordId' => 7, 'tabId' => 'plan']],
            [$besides['id'], $besides['label'], $besides['kind'], $besides['variant'], $besides['target']],
        );
        $only = PageFixture::area('centers', AreaState::Conflict, groups: ['conflict' => 2], row: $row);
        $this->assertNull($actions->besides(AreaAdvice::ResolveConflicts, $only, []));

        // Je co zapsat: hlavní Převést, konflikt vedlejší — i před prvním Převést a s předností před rozdíly.
        $first = PageFixture::area('centers', AreaState::ToConvert, groups: ['create' => 3, 'conflict' => 2], row: $row);
        $this->assertSame(AreaAdvice::ACTION_CONVERT, $actions->forAdvice(AreaAdvice::Convert, $first, self::areaActions())['id']);
        $conflict = $actions->besides(AreaAdvice::Convert, $first, self::areaActions());
        $this->assertSame(['conflictEntries', 'Resolve the conflict (2)', 'secondary'], [$conflict['id'], $conflict['label'], $conflict['variant']]);
        $changed = PageFixture::area(
            'centers',
            AreaState::ToConvert,
            groups: ['update' => 3, 'conflict' => 2],
            row: $row + ['converted_at' => '2026-11-03 09:30:00'],
            changed: ['name'],
        );
        $convert = $actions->forAdvice(AreaAdvice::Convert, $changed, self::areaActions());
        $beside = $actions->besides(AreaAdvice::Convert, $changed, self::areaActions());
        $this->assertSame('conflictEntries', $beside['id']);
        // Ukázat rozdíly zůstává v menu, tlačítka se v něm neopakují.
        $menu = array_column($actions->areaMenu($changed, self::areaActions(), $convert, $beside), 'id');
        $this->assertContains('showChanges', $menu);
        $this->assertNotContains('conflictEntries', $menu);
        $this->assertNotContains(AreaAdvice::ACTION_CONVERT, $menu);
        // Konflikt jiného důvodu okno Vyřešit konflikt neumí — tlačítko konfliktu nedostane.
        $keyChanged = PageFixture::area(
            'centers',
            AreaState::ToConvert,
            groups: ['create' => 3, 'conflict' => 1],
            row: $row,
            reasons: ['conflict' => AreaDiffItem::REASON_KEY_CHANGED],
        );
        $this->assertNull($actions->besides(AreaAdvice::Convert, $keyChanged, self::areaActions()));
        $this->assertContains('showFindings', array_column($actions->areaMenu($keyChanged, self::areaActions(), null), 'id'));

        // Zbývají jen nálezy: hlavní tlačítko otevře plán převodu oblasti.
        $stuck = PageFixture::area('centers', AreaState::Findings, groups: ['blocked' => 1, 'unresolved' => 1, 'unchanged' => 4], row: $row);
        $show = $actions->forAdvice(AreaAdvice::ShowFindings, $stuck, []);
        $this->assertSame(['showFindings', 'Show what cannot be converted (2)', 'primary'], [$show['id'], $show['label'], $show['variant']]);
        $this->assertSame('plan', $show['target']['tabId']);
        $this->assertNull($actions->besides(AreaAdvice::ShowFindings, $stuck, []));
        // Oblast bez řádku evidence detail nemá — tlačítko ji aspoň otevře… a když ani to nejde, není.
        $this->assertNull($actions->forAdvice(AreaAdvice::ShowFindings, PageFixture::area('centers', AreaState::Findings, groups: ['blocked' => 1]), []));
    }

    public function testAreaMenuHoldsTheOtherActionsOnce(): void
    {
        $actions = self::actions();
        $area = PageFixture::area('centers', AreaState::ToDecide, groups: ['toDecide' => 3], row: ['id' => 7]);
        $main = $actions->forAdvice(AreaAdvice::Decide, $area, self::areaActions());

        $menu = $actions->areaMenu($area, [...self::areaActions(), PageFixture::recordAction('imports.core.resetArea', 'Reset', variant: 'danger')], $main);

        $this->assertSame(
            [AreaAdvice::ACTION_MODE, AreaAdvice::ACTION_CONVERT, AreaAdvice::ACTION_LOCK, 'imports.core.resetArea', 'openEntries', 'openArea'],
            array_column($menu, 'id'),
        );
        $this->assertSame(['secondary', 'secondary', 'secondary', 'danger', 'secondary', 'secondary'], array_column($menu, 'variant'));

        // Hlavní akce oblasti v menu není; bez mapy a řádku zbydou jen akce záznamu.
        $convert = $actions->forAdvice(AreaAdvice::Convert, $area, self::areaActions());
        $this->assertNotContains(AreaAdvice::ACTION_CONVERT, array_column($actions->areaMenu($area, self::areaActions(), $convert), 'id'));
        $this->assertContains('decideEntries', array_column($actions->areaMenu($area, self::areaActions(), $convert), 'id'));
        $bare = PageFixture::area('parameters', AreaState::Ready, settings: true);
        $this->assertSame([AreaAdvice::ACTION_LOCK], array_column($actions->areaMenu($bare, [self::areaActions()[2]], null), 'id'));
    }
}
