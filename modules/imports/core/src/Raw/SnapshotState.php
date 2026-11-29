<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

/**
 * Stav snímku (#185 D20) — hodnoty číselníku `imports.core.snapshotStates`.
 *
 *   loading ──▶ active ──▶ dropped
 *      └──────▶ failed
 *
 * Konečné stavy (`failed`, `dropped`) se nemění; přechody hlídá
 * {@see RawRegistry} přes {@see canBecome()}.
 */
enum SnapshotState: string
{
    case Loading = 'loading';
    case Active = 'active';
    case Failed = 'failed';
    case Dropped = 'dropped';

    public function canBecome(self $next): bool
    {
        return match ($this) {
            self::Loading => $next === self::Active || $next === self::Failed,
            self::Active => $next === self::Dropped,
            self::Failed, self::Dropped => false,
        };
    }

    /** Snímek, ke kterému může existovat surová databáze. */
    public function mayHaveDatabase(): bool
    {
        return $this === self::Loading || $this === self::Active;
    }
}
