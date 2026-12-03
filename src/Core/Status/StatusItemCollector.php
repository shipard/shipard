<?php

declare(strict_types=1);

namespace Shipard\Core\Status;

use Shipard\Core\Logging\ErrorLogger;

/**
 * Sběr položek stavového řádku (#128 D6): projde poskytovatele v pořadí
 * registrace a složí odpověď `GET /_ui/status-items`.
 *
 * Izolace per poskytovatel (vzor `OverviewCollector`): výjimka jednoho
 * poskytovatele — i z konstruktoru {@see StatusItem} — se zaloguje,
 * poskytovatel se vynechá celý a ostatní položky zůstanou. Položka
 * s `id`, které už přišlo, se vynechá s varováním; akce mimo navigační
 * druhy feedu (U3) se z položky vynechá, položka zůstává. Pořadí v řádku
 * určuje klient (skupina → tón → `order` → `id`).
 */
final class StatusItemCollector
{
    /**
     * Navigační druhy akcí feedu a klíč cíle, bez kterého akce nikam
     * nevede (docs/alerts.md §9).
     */
    public const ACTION_KINDS = [
        'open_viewer' => 'viewerId',
        'open_panel'  => 'panelId',
        'open_report' => 'reportId',
        'open_page'   => 'pageId',
    ];

    /** @return list<array<string, mixed>> položky ve tvaru `StatusItem::toArray()` */
    public function collect(StatusContext $context, StatusItemRegistry $registry): array
    {
        /** @var array<string, array<string, mixed>> $out */
        $out = [];
        foreach ($registry->entries() as $entry) {
            try {
                $items = $entry['provider']->collect($context);
            } catch (\Throwable $e) {
                ErrorLogger::logException($e, 'Status item provider failed: ' . $entry['id']);
                continue;
            }

            foreach ($items as $item) {
                if (!$item instanceof StatusItem) {
                    ErrorLogger::warn('Status item provider returned a value that is not a StatusItem', [
                        'provider' => $entry['id'],
                    ]);
                    continue;
                }
                if (isset($out[$item->id])) {
                    ErrorLogger::warn('Status item id is already taken, item skipped', [
                        'provider' => $entry['id'], 'item' => $item->id,
                    ]);
                    continue;
                }
                $row            = $item->toArray();
                $row['actions'] = $this->validActions($item, $entry['id']);
                $out[$item->id] = $row;
            }
        }

        return array_values($out);
    }

    /** @return list<array<string, mixed>> */
    private function validActions(StatusItem $item, string $providerId): array
    {
        $actions = [];
        foreach ($item->actions as $action) {
            $problem = self::actionProblem($action);
            if ($problem !== null) {
                ErrorLogger::warn('Status item action skipped: ' . $problem, [
                    'provider' => $providerId, 'item' => $item->id,
                ]);
                continue;
            }
            $actions[] = [
                'id'     => $action['id'],
                'label'  => $action['label'],
                'kind'   => $action['kind'],
                'target' => $action['target'],
            ];
        }
        return $actions;
    }

    /** Proč akce do řádku nepatří; `null` = akce je v pořádku. */
    public static function actionProblem(mixed $action): ?string
    {
        if (!is_array($action)) {
            return 'action is not an object';
        }
        foreach (['id', 'label'] as $key) {
            if (!is_string($action[$key] ?? null) || trim($action[$key]) === '') {
                return "action has no {$key}";
            }
        }
        $kind = $action['kind'] ?? null;
        if (!is_string($kind) || !isset(self::ACTION_KINDS[$kind])) {
            return 'action kind is not a navigation kind';
        }
        $target    = $action['target'] ?? null;
        $targetKey = self::ACTION_KINDS[$kind];
        if (!is_array($target) || !is_string($target[$targetKey] ?? null) || $target[$targetKey] === '') {
            return "action target has no {$targetKey}";
        }
        return null;
    }
}
