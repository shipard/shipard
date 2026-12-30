<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Texts;

/**
 * **Kdo hodnotu mapy používá** (#225 D22) — jediné místo, které to říká:
 * potvrzení akce Nepřevádět, volba Nepřevádět v okně konfliktu a sloupec
 * „Použito u“ seznamu Položky map.
 *
 * - `items` — kolik položek převáděných oblastí na hodnotu odkazuje
 *   (`need_count`, počítá {@see NeededEntries}),
 * - `records` — kolikrát je hodnota v dokladech převáděného období
 *   (`stats.count` konektoru; podle hodnoty řádky nebo doklady, proto
 *   „N×“), ale jen když se převádí oblast záznamů, která na oblast mapy
 *   odkazuje — bez Dokladů na hodnotu žádný doklad nečeká,
 * - `soft` — na hodnotu odkazuje jen to, co smí vzniknout i bez ní
 *   (potřeba {@see NeededEntries::OPTIONAL}, `emptyReferences` plánu):
 *   bez hodnoty se odkazující záznamy převedou, jen s prázdným odkazem.
 *
 * Nic nerozhoduje a nic nezakazuje — jen říká, co Nepřevádět udělá.
 */
final readonly class EntryUsage
{
    public function __construct(public int $items, public int $records, public bool $soft = false)
    {
    }

    /**
     * @param array<string, mixed> $entry řádek položky mapy (`stats` jako pole nebo uložený JSON)
     * @param PlanArea|null $area oblast mapy položky
     * @param array<string, AreaMode> $modes způsoby oblastí ({@see modes()})
     */
    public static function of(array $entry, ?PlanArea $area, ConversionPlan $plan, array $modes): self
    {
        return new self(
            max(0, (int) ($entry[NeededEntries::COUNT_COLUMN] ?? 0)),
            $area !== null && self::recordsWait($area, $plan, $modes) ? self::statsCount($entry) : 0,
            NeededEntries::of($entry) === NeededEntries::OPTIONAL,
        );
    }

    /**
     * Způsoby oblastí pro {@see of()} — jedno čtení evidence oblastí.
     *
     * @return array<string, AreaMode>
     */
    public static function modes(AreaStore $areas): array
    {
        return AreaStore::modesOf($areas->rows());
    }

    /**
     * Převádí se oblast záznamů, která na oblast odkazuje?
     *
     * @param array<string, AreaMode> $modes
     */
    public static function recordsWait(PlanArea $area, ConversionPlan $plan, array $modes): bool
    {
        foreach ($plan->areas() as $other) {
            if ($other->isRecords()
                && in_array($area->id, $other->references, true)
                && ($modes[$other->id] ?? AreaMode::Undecided) === AreaMode::Source) {
                return true;
            }
        }
        return false;
    }

    public function isUsed(): bool
    {
        return $this->items > 0 || $this->records > 0;
    }

    /**
     * Věta, kdo hodnotu používá a co s tím Nepřevádět udělá; `null`, když
     * ji nikdo nepoužívá. Nulová část se vynechá.
     *
     * @param string $name popisek hodnoty, jak ji člověk zná
     * @param bool $ask připojit otázku (potvrzení akce)
     */
    public function sentence(?ConfigRuntime $config, string $name, bool $ask = false): ?string
    {
        if (!$this->isUsed()) {
            return null;
        }
        $params = ['name' => $name, 'items' => $this->items, 'records' => $this->records];
        $parts = [match (true) {
            $this->items > 0 && $this->records > 0 => Texts::t(
                $config,
                'usage.both',
                'The value {name} is used by other converted records ({items}) and by documents ({records}×).',
                $params,
            ),
            $this->items > 0 => Texts::t($config, 'usage.items', 'The value {name} is used by other converted records ({items}).', $params),
            default => Texts::t($config, 'usage.records', 'The value {name} is used by documents ({records}×).', $params),
        }];
        $parts[] = $this->soft
            ? Texts::t($config, 'usage.soft', 'They are converted without it.')
            : Texts::t($config, 'usage.hard', 'They are not converted without it.');
        if ($ask) {
            $parts[] = Texts::t($config, 'usage.ask', 'Really not convert it?');
        }
        return implode(' ', $parts);
    }

    /** @param array<string, mixed> $entry */
    private static function statsCount(array $entry): int
    {
        $stats = $entry['stats'] ?? null;
        if (is_string($stats)) {
            $stats = json_decode($stats, true);
        }
        return is_array($stats) ? max(0, (int) ($stats['count'] ?? 0)) : 0;
    }
}
