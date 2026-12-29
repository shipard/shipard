<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Kdo položce mapy navrhl akci a cíl (#185 task U3, U6) — sloupec
 * `proposed_by`, texty v cfgItem `imports.core.entryProposers`.
 */
enum EntryProposer: string
{
    case SameCode = 'sameCode';
    case Unused = 'unused';
    case Create = 'create';
    /** Jediný živý záznam cíle pod předponou klíče ({@see PrefixProposals}, #225 D5). */
    case SamePrefix = 'samePrefix';
    /** Hodnota doplněná ručně u odkazujících záznamů ({@see FilledInProposals}, #225 D15). */
    case FilledIn = 'filledIn';
    /** Jediný živý záznam cíle se stejnou hodnotou sloupce ({@see ColumnProposals}, #225 D18). */
    case SameType = 'sameType';
    case Ai = 'ai';
    case User = 'user';
    /** Rozhodnutí odvozené z prvního převáděného roku ({@see FirstYearDecisions}). */
    case FirstYear = 'firstYear';

    /**
     * Návrh heuristiky obnovy — přepočítává se při každé obnově. Návrh AI
     * a rozhodnutí člověka obnova nechává být; odvozené rozhodnutí
     * (`firstYear`) přepočítává vlastním pravidlem.
     */
    public function isHeuristic(): bool
    {
        return in_array($this, [self::SameCode, self::Unused, self::Create, self::SamePrefix, self::FilledIn, self::SameType], true);
    }
}
