<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Document\DocStateConfig;

/**
 * Cesta mezi dvěma stavy záznamu po povolených přechodech sady stavů
 * (#185 task U5). `TableGateway` přechody nehlídá — hlídá je formulář —
 * takže si je převodník ohlídá sám: z archivu se do „V pořádku“ jde přes
 * „V opravě“, stejně jako by to udělal člověk.
 */
final class StatePath
{
    /** Skupiny pohledů, ze kterých se skládá sada stavů. */
    private const VIEW_GROUPS = ['active', 'archive', 'trash'];

    /**
     * Nejkratší cesta povolenými přechody.
     *
     * @return list<int>|null stavy, kterými záznam postupně projde (bez
     *         výchozího, včetně cílového); prázdné = už v cíli; null = cesta není
     */
    public static function find(DocStateConfig $states, int $from, int $to): ?array
    {
        if ($from === $to) {
            return [];
        }
        $known = [];
        foreach (self::VIEW_GROUPS as $group) {
            foreach ($states->getViewGroupStates($group) as $state) {
                $known[$state] = true;
            }
        }
        if (!isset($known[$to])) {
            return null;
        }

        $paths = [$from => []];
        $queue = [$from];
        while ($queue !== []) {
            $current = array_shift($queue);
            foreach (array_keys($known) as $next) {
                if (isset($paths[$next]) || !$states->isTransitionAllowed($current, $next)) {
                    continue;
                }
                $paths[$next] = [...$paths[$current], $next];
                if ($next === $to) {
                    return $paths[$next];
                }
                $queue[] = $next;
            }
        }
        return null;
    }
}
