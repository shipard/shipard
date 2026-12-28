<?php

declare(strict_types=1);

namespace Shipard\Core\RecordAction;

use Shipard\Core\Viewer\Detail\DetailContent;

/**
 * Bloky obsahu, které akce záznamu posílá mimo pole dialogu — obsah
 * výsledku (#220 D7) a pravý sloupec dialogu (#225 D1). Stejná pravidla
 * jako u stránky modulu (`PageContract`): jen sdílené typy
 * ({@see DetailContent::SHARED_TYPES}) a navíc bez bloku `actions` — obsah
 * akce další akci nespouští.
 */
final class RecordActionContent
{
    private function __construct()
    {
    }

    /**
     * @param array<mixed> $content
     * @param string $what čí obsah to je, do textu výjimky (`Record action result content`)
     *
     * @throws \InvalidArgumentException obsah mimo kontrakt
     */
    public static function assert(array $content, string $what): void
    {
        if (!array_is_list($content)) {
            throw new \InvalidArgumentException("{$what} must be a list of blocks");
        }
        foreach ($content as $idx => $block) {
            $where = "{$what}[{$idx}]";
            if (!is_array($block)) {
                throw new \InvalidArgumentException("{$where} must be an array");
            }
            $unshared = DetailContent::unsharedTypes($block);
            if ($unshared !== []) {
                throw new \InvalidArgumentException(
                    "{$where} uses type '{$unshared[0]}' (allowed: " . implode(', ', DetailContent::SHARED_TYPES) . ')',
                );
            }
            if (in_array('actions', DetailContent::types($block), true)) {
                throw new \InvalidArgumentException("{$where} uses type 'actions' — it does not start another action");
            }
            $problems = DetailContent::blockProblems($block);
            if ($problems !== []) {
                throw new \InvalidArgumentException("{$where}: {$problems[0]}");
            }
        }
    }
}
