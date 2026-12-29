<?php

declare(strict_types=1);

namespace Shipard\Core\RecordAction;

use Shipard\Core\Viewer\Detail\DetailContent;

/**
 * Bloky obsahu, které akce záznamu posílá mimo pole dialogu — obsah
 * výsledku (#220 D7) a pravý sloupec dialogu (#225 D1). Stejná pravidla
 * jako u stránky modulu (`PageContract`): jen sdílené typy
 * ({@see DetailContent::SHARED_TYPES}) a navíc bez bloku `actions` — obsah
 * akce další akci nespouští. Jediné, co z něj jde otevřít, je **náhled
 * jiného záznamu**: řádek bloku `table` smí nést `_action` druhu
 * `open_detail` (`{viewerId, recordId, tabId?}`) — dialog ho otevře jen ke
 * čtení nad sebou a rozepsané hodnoty zůstávají. Jiný druh je chyba.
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
            $problems = [...DetailContent::blockProblems($block), ...self::linkProblems($block)];
            if ($problems !== []) {
                throw new \InvalidArgumentException("{$where}: {$problems[0]}");
            }
        }
    }

    /**
     * Odkazy řádků tabulek (`rows[]._action`) včetně vnořených bloků: jen
     * náhled záznamu `open_detail` s viewerem a záznamem.
     *
     * @param array<mixed> $block
     * @return list<string>
     */
    private static function linkProblems(array $block): array
    {
        $problems = [];
        foreach (is_array($block['blocks'] ?? null) ? $block['blocks'] : [] as $inner) {
            if (is_array($inner)) {
                $problems = [...$problems, ...self::linkProblems($inner)];
            }
        }
        if (($block['type'] ?? null) !== 'table') {
            return $problems;
        }
        foreach (is_array($block['rows'] ?? null) ? $block['rows'] : [] as $idx => $row) {
            if (!is_array($row) || !array_key_exists('_action', $row)) {
                continue;
            }
            $action = $row['_action'];
            $target = is_array($action) ? ($action['target'] ?? null) : null;
            if (!is_array($action) || ($action['kind'] ?? null) !== 'open_detail') {
                $problems[] = "table rows[{$idx}]._action must be an open_detail action — the content only opens a preview of a record";
            } elseif (!is_array($target)
                || !is_string($target['viewerId'] ?? null) || $target['viewerId'] === ''
                || !is_int($target['recordId'] ?? null) || $target['recordId'] <= 0
            ) {
                $problems[] = "table rows[{$idx}]._action needs a target {viewerId, recordId}";
            }
        }
        return $problems;
    }
}
