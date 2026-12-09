<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer\Detail;

use Shipard\Core\RecordAction\RecordActionDescriptor;

/**
 * Blok obsahu `actions` (#197 U21) — řada tlačítek s běžnými akcemi
 * uvnitř obsahu detailu, stránky modulu a dalších hostitelů. Akce má tvar
 * akce detailu:
 *
 * ```json
 * {"type": "actions",
 *  "items": [{"id": "economy.accounting.addRule", "label": "Přidat pravidlo",
 *             "kind": "open_form", "variant": "primary", "icon": "add",
 *             "target": {"table": "economy_accounting_rules", "mode": "create", "preset": {"item_kind": 5}}}]}
 * ```
 *
 * Klik provede hostitel (`onAction` komponenty `ContentBlock`) stejně jako
 * tlačítko v hlavičce detailu; hostitel bez `onAction` (prvek `content`
 * formuláře, read-only náhled) blok nevykreslí — stejné pravidlo jako
 * buňka-odkaz tabulky. Tvar cíle podle druhu akce pomocník nehlídá, to je
 * věc hostitele (docs/frontend.md → Akce detailu).
 */
final class ActionsContent
{
    public const TYPE = 'actions';

    /** Druhy akcí, které smí blok nést. */
    public const KINDS = [
        'open_form', 'open_detail', 'open_viewer', 'open_panel', 'open_report', 'open_page', 'record_action',
    ];

    /** Varianty tlačítek — tytéž jako u akcí detailu. */
    public const VARIANTS = RecordActionDescriptor::VARIANTS;

    private function __construct()
    {
    }

    /**
     * @param list<array<string, mixed>> $items akce `{id, label, kind, target?, variant?, icon?, confirm?}`
     * @return array{type: string, items: list<array<string, mixed>>}
     */
    public static function block(array $items): array
    {
        if ($items === [] || !array_is_list($items)) {
            throw new \InvalidArgumentException('Actions content: items must be a non-empty list');
        }
        $checked = [];
        foreach ($items as $i => $item) {
            $checked[] = self::checkedItem($item, "items[{$i}]");
        }
        return ['type' => self::TYPE, 'items' => $checked];
    }

    /**
     * @return array<string, mixed>
     */
    private static function checkedItem(mixed $item, string $path): array
    {
        if (!is_array($item)) {
            throw new \InvalidArgumentException("Actions content: {$path} must be an object");
        }
        foreach (['id', 'label'] as $key) {
            if (!is_string($item[$key] ?? null) || trim($item[$key]) === '') {
                throw new \InvalidArgumentException("Actions content: {$path}.{$key} must be a non-empty string");
            }
        }
        $kind = $item['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException(
                "Actions content: {$path}.kind must be one of: " . implode(', ', self::KINDS),
            );
        }
        if (array_key_exists('target', $item) && !is_array($item['target'])) {
            throw new \InvalidArgumentException("Actions content: {$path}.target must be an object");
        }
        if (array_key_exists('variant', $item) && !in_array($item['variant'], self::VARIANTS, true)) {
            throw new \InvalidArgumentException(
                "Actions content: {$path}.variant must be one of: " . implode(', ', self::VARIANTS),
            );
        }
        foreach (['icon', 'confirm'] as $key) {
            if (array_key_exists($key, $item) && $item[$key] !== null
                && (!is_string($item[$key]) || trim($item[$key]) === '')) {
                throw new \InvalidArgumentException("Actions content: {$path}.{$key} must be a non-empty string or null");
            }
        }
        return $item;
    }
}
