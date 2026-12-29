<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Maps;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryProposer;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Maps\Proposal;
use Shipard\Module\Imports\Core\Maps\ProposalRules;

/**
 * Pravidla návrhů položek map (#185 task U5, U6): pořadí návrhů a co je
 * rozhodnutí, které obnova nepřepíše.
 */
class ProposalRulesTest extends TestCase
{
    private function propose(
        MapPolicy $policy = MapPolicy::Block,
        bool $proposeCreate = false,
        bool $used = true,
        ?string $candidate = null,
        bool $exists = false,
        bool $createValues = false,
        bool $proposeUnused = true,
        ?string $prefixTarget = null,
        ?string $filledInTarget = null,
        ?string $columnTarget = null,
    ): Proposal {
        return ProposalRules::propose($policy, $proposeCreate, $used, $candidate, $exists, $createValues, $proposeUnused, $prefixTarget, $filledInTarget, $columnTarget);
    }

    /**
     * Jediný záznam se stejnou hodnotou sloupce (#225 D18): za stejným kódem
     * a hodnotou doplněnou ručně, před předponou a založením.
     */
    public function testColumnTargetComesAfterTheSameCodeAndBeforeThePrefix(): void
    {
        $same = $this->propose(proposeCreate: true, candidate: 'goods-old', createValues: true, prefixTarget: 'goods-x', columnTarget: 'goods');
        $this->assertSame(
            [EntryState::Proposed, EntryAction::Map, '@goods', EntryProposer::SameType],
            [$same->state, $same->action, $same->targetRef, $same->proposedBy],
        );
        $this->assertSame(EntryProposer::SameCode, $this->propose(candidate: 'goods', exists: true, columnTarget: 'goods')->proposedBy);
        $this->assertSame(EntryProposer::FilledIn, $this->propose(filledInTarget: 'services', columnTarget: 'goods')->proposedBy);
        $this->assertSame(EntryProposer::Unused, $this->propose(used: false, columnTarget: 'goods')->proposedBy);
        $this->assertSame(EntryProposer::SameType, $this->propose(used: false, proposeUnused: false, columnTarget: 'goods')->proposedBy);
        // Nepřeváděná mapa nenavrhuje nic; prázdná hodnota návrh není.
        $this->assertEquals(Proposal::unmapped(), $this->propose(policy: MapPolicy::Skip, columnTarget: 'goods'));
        $this->assertEquals(Proposal::unmapped(), $this->propose(columnTarget: ''));
        // Heuristika jako ostatní: obnova ji přepočítává, dokud není schválená.
        $this->assertTrue(EntryProposer::SameType->isHeuristic());
    }

    /** Jediný záznam pod předponou klíče (#225 D5): za „stejný kód“, před „založit“. */
    public function testPrefixTargetComesAfterTheSameCodeAndBeforeCreate(): void
    {
        $prefix = $this->propose(proposeCreate: true, candidate: '518200', createValues: true, prefixTarget: '518100');
        $this->assertSame(EntryState::Proposed, $prefix->state);
        $this->assertSame(EntryAction::Map, $prefix->action);
        $this->assertSame('@518100', $prefix->targetRef);
        $this->assertSame(EntryProposer::SamePrefix, $prefix->proposedBy);

        // Přesná shoda kódu má přednost.
        $same = $this->propose(candidate: '518200', exists: true, prefixTarget: '518100');
        $this->assertSame('@518200', $same->targetRef);
        $this->assertSame(EntryProposer::SameCode, $same->proposedBy);

        // Nepoužitá hodnota se nepřevádí, i když pod předponou účet je.
        $this->assertSame(EntryProposer::Unused, $this->propose(used: false, candidate: '518200', prefixTarget: '518100')->proposedBy);
        // Nepřeváděná mapa nenavrhuje nic.
        $this->assertEquals(Proposal::unmapped(), $this->propose(policy: MapPolicy::Skip, candidate: '518200', prefixTarget: '518100'));
        // Bez jediného záznamu pod předponou jako dosud.
        $this->assertSame(EntryProposer::Create, $this->propose(proposeCreate: true, candidate: '518200', createValues: true)->proposedBy);
        $this->assertEquals(Proposal::unmapped(), $this->propose(candidate: '518200', prefixTarget: ''));
    }

    /**
     * Hodnota doplněná ručně u odkazujících záznamů (#225 D15): za stejným
     * kódem, před předponou a založením.
     */
    public function testFilledInTargetComesAfterTheSameCodeAndBeforeThePrefix(): void
    {
        $filled = $this->propose(proposeCreate: true, candidate: '518200', createValues: true, prefixTarget: '518100', filledInTarget: '518300');
        $this->assertSame(EntryState::Proposed, $filled->state);
        $this->assertSame(EntryAction::Map, $filled->action);
        $this->assertSame('@518300', $filled->targetRef);
        $this->assertSame(EntryProposer::FilledIn, $filled->proposedBy);

        // Přesná shoda kódu má přednost, nepoužitá hodnota se nepřevádí.
        $this->assertSame(EntryProposer::SameCode, $this->propose(candidate: '518200', exists: true, filledInTarget: '518300')->proposedBy);
        $this->assertSame(EntryProposer::Unused, $this->propose(used: false, candidate: '518200', filledInTarget: '518300')->proposedBy);
        // Mapa bez návrhu „nepoužito“ ji navrhne i nepoužité hodnotě.
        $this->assertSame(EntryProposer::FilledIn, $this->propose(used: false, proposeUnused: false, filledInTarget: '518300')->proposedBy);
        // Nepřeváděná mapa nenavrhuje nic; prázdná hodnota návrh není.
        $this->assertEquals(Proposal::unmapped(), $this->propose(policy: MapPolicy::Skip, filledInTarget: '518300'));
        $this->assertSame(EntryProposer::SamePrefix, $this->propose(candidate: '518200', prefixTarget: '518100', filledInTarget: '')->proposedBy);

        // Heuristika jako ostatní: obnova ji přepočítává, dokud není schválená.
        $this->assertTrue(EntryProposer::FilledIn->isHeuristic());
        $this->assertFalse(ProposalRules::isDecided(['state' => 'proposed', 'proposed_by' => 'filledIn']));
        $this->assertTrue(ProposalRules::isDecided(['state' => 'approved', 'proposed_by' => 'filledIn']));
        $this->assertFalse(ProposalRules::isStaleSameCode(
            ['state' => 'approved', 'action' => 'map', 'target_ref' => '@518300', 'proposed_by' => 'filledIn'],
            true,
        ));
    }

    public function testPrefixProposalIsAHeuristicTheRefreshMayRecompute(): void
    {
        $this->assertTrue(EntryProposer::SamePrefix->isHeuristic());
        $this->assertFalse(ProposalRules::isDecided(['state' => 'proposed', 'proposed_by' => 'samePrefix']));
        $this->assertTrue(ProposalRules::isDecided(['state' => 'approved', 'proposed_by' => 'samePrefix']));
        // Pravidlo D153 se na něj nevztahuje — zmizelý cíl je nález „cíl neexistuje“.
        $this->assertFalse(ProposalRules::isStaleSameCode(
            ['state' => 'approved', 'action' => 'map', 'target_ref' => '@518100', 'proposed_by' => 'samePrefix'],
            true,
        ));
    }

    public function testUnusedValueIsProposedToBeSkippedBeforeAnythingElse(): void
    {
        // Nepoužitá hodnota dostane „nepřevádět“, i když má v cíli stejný kód
        // a mapa navrhuje zakládání (D34).
        $proposal = $this->propose(proposeCreate: true, used: false, candidate: '100', exists: true, createValues: true);

        $this->assertSame(EntryState::Proposed, $proposal->state);
        $this->assertSame(EntryAction::Skip, $proposal->action);
        $this->assertNull($proposal->targetRef);
        $this->assertSame(EntryProposer::Unused, $proposal->proposedBy);
    }

    public function testMapWithoutTheUnusedProposalSkipsThatStep(): void
    {
        // Vlastní firma je „použitá“ v každém období (D78): nepoužitá
        // hodnota dostane stejný kód, založit, nebo nic — nikdy „nepřevádět“.
        $same = $this->propose(proposeCreate: true, used: false, candidate: '100', exists: true, createValues: true, proposeUnused: false);
        $this->assertSame(EntryAction::Map, $same->action);
        $this->assertSame('@100', $same->targetRef);
        $this->assertSame(EntryProposer::SameCode, $same->proposedBy);

        $create = $this->propose(proposeCreate: true, used: false, candidate: '100', createValues: true, proposeUnused: false);
        $this->assertSame(EntryAction::Create, $create->action);
        $this->assertSame(EntryProposer::Create, $create->proposedBy);

        $this->assertEquals(Proposal::unmapped(), $this->propose(used: false, proposeUnused: false));
        // Použitá hodnota se chová stejně jako v mapě s návrhem „nepoužito“.
        $this->assertEquals(
            $this->propose(proposeCreate: true, candidate: '100', exists: true, createValues: true),
            $this->propose(proposeCreate: true, candidate: '100', exists: true, createValues: true, proposeUnused: false),
        );
        // Nepřeváděná mapa nenavrhuje nic ani tady.
        $this->assertEquals(Proposal::unmapped(), $this->propose(MapPolicy::Skip, true, false, '100', true, true, false));
    }

    public function testSameCodeInTheTargetIsProposedAsAReference(): void
    {
        $proposal = $this->propose(proposeCreate: true, candidate: '518100', exists: true, createValues: true);

        $this->assertSame(EntryAction::Map, $proposal->action);
        $this->assertSame('@518100', $proposal->targetRef);
        $this->assertSame(EntryProposer::SameCode, $proposal->proposedBy);
        $this->assertSame(EntryState::Proposed, $proposal->state);
    }

    public function testMissingTargetIsProposedToBeCreatedOnlyWhenTheMapAsksForIt(): void
    {
        $create = $this->propose(proposeCreate: true, candidate: '200', exists: false, createValues: true);
        $this->assertSame(EntryAction::Create, $create->action);
        $this->assertSame(EntryProposer::Create, $create->proposedBy);
        $this->assertNull($create->targetRef);

        // Mapa to nenavrhuje, nebo konektor nedodal hodnoty → nezmapováno.
        foreach ([
            $this->propose(proposeCreate: false, candidate: '200', createValues: true),
            $this->propose(proposeCreate: true, candidate: '200', createValues: false),
            $this->propose(proposeCreate: false),
        ] as $proposal) {
            $this->assertEquals(Proposal::unmapped(), $proposal);
        }
    }

    public function testSkippedMapGetsNoProposals(): void
    {
        foreach ([[false, '100', true], [true, '100', true], [true, null, false]] as [$used, $candidate, $exists]) {
            $proposal = $this->propose(MapPolicy::Skip, true, $used, $candidate, $exists, true);
            $this->assertEquals(Proposal::unmapped(), $proposal);
        }
    }

    public function testProposalColumnsClearTracesOfAnEarlierDecision(): void
    {
        $this->assertSame([
            'state' => 'unmapped',
            'action' => null,
            'target_ref' => null,
            'proposed_by' => null,
            'reason' => null,
            'approved_by' => null,
            'approved_at' => null,
        ], Proposal::unmapped()->columns());

        $columns = (new Proposal(EntryState::Proposed, EntryAction::Map, '@100', EntryProposer::SameCode))->columns();
        $this->assertSame(['proposed', 'map', '@100', 'sameCode'], [$columns['state'], $columns['action'], $columns['target_ref'], $columns['proposed_by']]);
    }

    public function testHumanDecisionAndAiProposalAreNotRecomputed(): void
    {
        $this->assertTrue(ProposalRules::isDecided(['state' => 'approved', 'proposed_by' => 'sameCode']));
        $this->assertTrue(ProposalRules::isDecided(['state' => 'approved', 'proposed_by' => 'user']));
        $this->assertTrue(ProposalRules::isDecided(['state' => 'proposed', 'proposed_by' => 'user']));
        $this->assertTrue(ProposalRules::isDecided(['state' => 'proposed', 'proposed_by' => 'ai']));

        $this->assertFalse(ProposalRules::isDecided(['state' => 'unmapped', 'proposed_by' => null]));
        foreach (['sameCode', 'unused', 'create'] as $heuristic) {
            $this->assertFalse(ProposalRules::isDecided(['state' => 'proposed', 'proposed_by' => $heuristic]));
        }
    }

    /** Schválené „stejný kód“ bez cíle (#195 D153) — jediné rozhodnutí, které obnova vrací. */
    public function testOnlyAnApprovedSameCodeWithoutATargetIsStale(): void
    {
        $stale = ['state' => 'approved', 'action' => 'map', 'target_ref' => '@100', 'proposed_by' => 'sameCode'];
        $this->assertTrue(ProposalRules::isStaleSameCode($stale, true));
        // Cíl existuje — rozhodnutí platí.
        $this->assertFalse(ProposalRules::isStaleSameCode($stale, false));
        // Ruční cíl, návrh AI, odvozené rozhodnutí, „založit“, „nepřevádět“ a neschválený návrh zůstávají.
        foreach ([
            ['proposed_by' => 'user'], ['proposed_by' => 'ai'], ['proposed_by' => 'firstYear'], ['proposed_by' => null],
            ['action' => 'create', 'target_ref' => null], ['action' => 'skip', 'target_ref' => null],
            ['state' => 'proposed'], ['state' => 'unmapped'],
        ] as $change) {
            $this->assertFalse(ProposalRules::isStaleSameCode($change + $stale, true), (string) json_encode($change));
        }
        // Dál je to rozhodnutí — obnova ho smí přepsat jen tímto pravidlem.
        $this->assertTrue(ProposalRules::isDecided($stale));
    }
}
