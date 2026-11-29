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
    case Ai = 'ai';
    case User = 'user';

    /**
     * Návrh heuristiky obnovy — přepočítává se při každé obnově. Návrh AI
     * a rozhodnutí člověka obnova nechává být.
     */
    public function isHeuristic(): bool
    {
        return $this === self::SameCode || $this === self::Unused || $this === self::Create;
    }
}
