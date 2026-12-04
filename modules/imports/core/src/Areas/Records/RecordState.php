<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

/**
 * Výsledek převodu jednoho záznamu oblasti záznamů (#185 D116, D117) —
 * sloupec `state` tabulky `imports_core_records`, texty a styl v cfgItem
 * `imports.core.recordStates`.
 */
enum RecordState: string
{
    /** Kontrola prošla, záznam ještě v cíli není. */
    case Ready = 'ready';
    /** Záznam je v cíli a odpovídá zdroji. */
    case Converted = 'converted';
    /** Nepřevádí se podle `skipWhenNotConverted` — není nález. */
    case Skipped = 'skipped';
    /** Aplikátor záznam odmítl, nebo zápis selhal. */
    case Failed = 'failed';
    /** Konektor záznam převést neumí. */
    case Blocked = 'blocked';
    /** Povinný odkaz nejde vyřešit. */
    case Unresolved = 'unresolved';
    /** Záznam v cíli je, ve zdroji se od převodu změnil. */
    case Changed = 'changed';
    /** Záznam v cíli je, ve zdroji už ne. */
    case Gone = 'gone';

    /** Stav sám je nález — drží oblast mimo hotovo (D119). */
    public function isFinding(): bool
    {
        return match ($this) {
            self::Failed, self::Blocked, self::Unresolved, self::Changed, self::Gone => true,
            self::Ready, self::Converted, self::Skipped => false,
        };
    }

    /** Záznam je vyřízený: převedený, nebo se nepřevádí. */
    public function isSettled(): bool
    {
        return $this === self::Converted || $this === self::Skipped;
    }

    /** Záznam má protějšek v cíli (`target_id`). */
    public function hasTarget(): bool
    {
        return $this === self::Converted || $this === self::Changed || $this === self::Gone;
    }

    /** @return list<string> hodnoty stavů, které jsou nálezem */
    public static function findingValues(): array
    {
        return array_values(array_map(
            static fn (self $state): string => $state->value,
            array_filter(self::cases(), static fn (self $state): bool => $state->isFinding()),
        ));
    }
}
