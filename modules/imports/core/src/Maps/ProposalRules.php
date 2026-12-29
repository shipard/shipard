<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Pravidla návrhů položek map (#185 D5, D34, task U5, U6) — jediné místo,
 * které říká, **co je rozhodnutí člověka** a jaký návrh dostane položka bez
 * něj. Čisté funkce: existenci kandidáta v cíli zjišťuje volající.
 */
final class ProposalRules
{
    /**
     * Nese položka rozhodnutí, které obnova map nesmí přepsat? Schválená
     * položka a ruční zásah člověka ano; návrh AI obnova také nechává být
     * (heuristika by ho při každé obnově zahodila).
     *
     * @param array<string, mixed> $entry
     */
    public static function isDecided(array $entry): bool
    {
        if ((string) ($entry['state'] ?? '') === EntryState::Approved->value) {
            return true;
        }
        $proposer = EntryProposer::tryFrom((string) ($entry['proposed_by'] ?? ''));
        return $proposer !== null && !$proposer->isHeuristic();
    }

    /**
     * Schválený návrh „stejný kód“, jehož cíl v cílové tabulce už není
     * (#195 D153): obnova map ho vrací k rozhodnutí jako jediné „rozhodnutí“,
     * které smí přepsat — ten souhlas platil pro záznam, který zmizel
     * (přestavba ve způsobu „ze zdroje“ smazala výchozí data). Ruční cíl
     * (`user`), návrh AI, „založit“ i neschválený návrh zůstávají, jak jsou;
     * existenci cíle zjišťuje volající ({@see TargetTables::targetMissingCondition()}).
     * Kdy se pravidlo vůbec uplatní (zamčená oblast, způsob „výchozí
     * Shipardu“, odvozená rozhodnutí, fáze `maps` přestavby), rozhoduje
     * {@see MapRefresher}.
     *
     * @param array<string, mixed> $entry
     * @param bool $targetMissing cíl položky v cílové tabulce není
     */
    public static function isStaleSameCode(array $entry, bool $targetMissing): bool
    {
        return $targetMissing
            && (string) ($entry['state'] ?? '') === EntryState::Approved->value
            && (string) ($entry['action'] ?? '') === EntryAction::Map->value
            && (string) ($entry['proposed_by'] ?? '') === EntryProposer::SameCode->value;
    }

    /**
     * Návrh pro položku bez rozhodnutí, v pořadí U6: nepoužito v období →
     * stejný kód v cíli → hodnota doplněná u odkazujících záznamů (#225
     * D15) → jediný záznam se stejnou hodnotou sloupce (#225 D18) → jediný
     * záznam pod předponou klíče (#225 D5) → založit v cíli →
     * nezmapováno. U nepřeváděné mapy
     * se nenavrhuje nic — statistika zůstává podkladem pro rozhodnutí.
     * Mapa bez návrhu „nepoužito“ ({@see \Shipard\Module\Imports\Core\Connector\MapDefinition::$proposeUnused})
     * první krok přeskočí.
     *
     * @param bool $proposeCreate mapa navrhuje „založit“ u hodnot bez shody
     * @param string|null $candidate hodnota přirozeného klíče cíle se stejným kódem
     * @param bool $candidateExists kandidát v cílové tabulce existuje
     * @param bool $hasCreateValues konektor dodal hodnoty pro založení
     * @param bool $proposeUnused mapa navrhuje „nepřevádět“ u nepoužitých hodnot
     * @param string|null $prefixTarget klíč jediného živého záznamu cíle pod
     *        předponou kandidáta ({@see PrefixProposals::targetFor()});
     *        `null` = mapa pravidlo nemá, nebo takový záznam není
     * @param string|null $filledInTarget klíč záznamu cíle, který mají
     *        vyplněný odkazující záznamy položky
     *        ({@see FilledInProposals::targetFor()}); `null` = nemají ho,
     *        nebo se liší
     * @param string|null $columnTarget klíč jediného živého záznamu cíle se
     *        stejnou hodnotou sloupce ({@see ColumnProposals::targetFor()});
     *        `null` = mapa pravidlo nemá, nebo takový záznam není
     */
    public static function propose(
        MapPolicy $policy,
        bool $proposeCreate,
        bool $usedInPeriod,
        ?string $candidate,
        bool $candidateExists,
        bool $hasCreateValues,
        bool $proposeUnused = true,
        ?string $prefixTarget = null,
        ?string $filledInTarget = null,
        ?string $columnTarget = null,
    ): Proposal {
        if (!$policy->proposes()) {
            return Proposal::unmapped();
        }
        if ($proposeUnused && !$usedInPeriod) {
            return new Proposal(EntryState::Proposed, EntryAction::Skip, null, EntryProposer::Unused);
        }
        if ($candidate !== null && $candidate !== '' && $candidateExists) {
            return new Proposal(EntryState::Proposed, EntryAction::Map, '@' . $candidate, EntryProposer::SameCode);
        }
        // Co člověk doplnil ručně, má přednost před odhadem z předpony.
        if ($filledInTarget !== null && $filledInTarget !== '') {
            return new Proposal(EntryState::Proposed, EntryAction::Map, '@' . $filledInTarget, EntryProposer::FilledIn);
        }
        if ($columnTarget !== null && $columnTarget !== '') {
            return new Proposal(EntryState::Proposed, EntryAction::Map, '@' . $columnTarget, EntryProposer::SameType);
        }
        if ($prefixTarget !== null && $prefixTarget !== '') {
            return new Proposal(EntryState::Proposed, EntryAction::Map, '@' . $prefixTarget, EntryProposer::SamePrefix);
        }
        if ($proposeCreate && $hasCreateValues) {
            return new Proposal(EntryState::Proposed, EntryAction::Create, null, EntryProposer::Create);
        }
        return Proposal::unmapped();
    }
}
