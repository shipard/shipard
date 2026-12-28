<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * **Výběr cíle položky mapy v řádku** (#225 D9) — pravidlo, které sdílí
 * seznam Položky map (buňka sloupce Cíl) a akce `chooseTarget`: která
 * položka výběr má a jak vypadá jeho lookup.
 */
final class TargetChoices
{
    private function __construct()
    {
    }

    /**
     * Má položka výběr cíle? Oblast mapy ho musí mít v plánu
     * (`targetChoice` — cílová tabulka má lookup), položky jdou rozhodovat
     * (oblast není zamčená a rozhodnutí nedává plán), položka je ve snímku
     * a nemá schválené „založit“ ani „nepřevádět“ — to se nejdřív ruší.
     *
     * @param array<string, mixed> $entry řádek položky
     * @param bool $readOnly položky mapy jdou jen číst ({@see MapStore::readOnlyReason()})
     */
    public static function offered(?PlanArea $area, array $entry, bool $readOnly): bool
    {
        if ($area?->targetChoice === null || $readOnly || (int) ($entry['present'] ?? 1) !== 1) {
            return false;
        }
        return (string) ($entry['state'] ?? '') !== EntryState::Approved->value
            || (string) ($entry['action'] ?? '') === EntryAction::Map->value;
    }

    /**
     * Lookup výběru: cílová tabulka mapy; oblast s návrhem podle předpony
     * (`proposeByPrefix`) omezuje výběr podmínkou pravidla a nabídce po
     * otevření dává přednost záznamům pod předponou kandidáta (filtr
     * lookupu `<sloupec klíče>_prefix`). Filtr, který lookup nezná, server
     * zahodí.
     *
     * @param string|null $candidate kandidát „stejný kód“ položky
     * @return array{table: string, filter?: array<string, int|string>, prefer?: array<string, string>}
     */
    public static function lookup(PlanArea $area, TargetTables $targets, string $table, ?string $candidate): array
    {
        $lookup = ['table' => $table];
        $rule = $area->proposeByPrefix;
        if ($rule === null) {
            return $lookup;
        }
        if ($rule->where !== []) {
            $lookup['filter'] = $rule->where;
        }
        $keyColumn = $targets->keyColumn($table);
        if ($keyColumn !== null && $candidate !== null && mb_strlen($candidate) > $rule->length) {
            $lookup['prefer'] = [$keyColumn . '_prefix' => mb_substr($candidate, 0, $rule->length)];
        }
        return $lookup;
    }
}
