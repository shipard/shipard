<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Areas\ValueReferences;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Které položky map převod **potřebuje rozhodnout** (#225 D4) — jediné
 * místo, které počítá a zapisuje sloupec `need` položek:
 *
 * | Hodnota | Význam |
 * |---|---|
 * | 0 | výběr ji nepotřebuje — neblokuje a nepočítá se k rozhodnutí |
 * | 1 | odkazuje na ni jen něco, co smí vzniknout i bez ní — nabízí se, neblokuje |
 * | 2 | potřebná — čeká se na ni |
 *
 * Počítá se pro celý zdroj převodu:
 *
 * - zdroj bez vybraného rozsahu → všude 2,
 * - mapa oblasti, která je volba, doplněk nebo je v rozsahu vždy, a mapa
 *   s odvozenými rozhodnutími → 2,
 * - mapa **podkladu**, na jehož oblast odkazuje převáděná oblast záznamů
 *   (#225 D14): odkazy záznamů dopředu neznáme, ale známe statistiku
 *   použití — 2 dostane položka **použitá v období** (`used_in_period`),
 *   ostatní se řídí odkazy jako níže. Platí jen pro mapu, která statistiku
 *   použití má (`MapDefinition::$proposeUnused`); mapa bez ní je celá 2,
 * - jinak podle odkazů v uložených hodnotách položek map převáděných
 *   oblastí ({@see givesReferences()}): nejvyšší potřeba ze všech odkazů.
 *
 * Záznam, který na nepoužitou hodnotu přesto odkáže, zůstává nálezem
 * oblasti záznamů — hodnotu jde v mapě rozhodnout kdykoli.
 *
 * Odkaz vždy míří do dřívější oblasti plánu (nebo do vlastní mapy oblasti
 * se stromem), takže stačí jeden průchod od konce plánu. Mapa oblasti,
 * která nemá na co odkazovat, se nečte; zapisují se jen změněné řádky.
 *
 * **`need` je odvozená hodnota** — nikdy se podle ní nemaže ani nemění
 * rozhodnutí. Rozhodnutá položka s `need = 0` se převádí dál podle
 * rozhodnutí.
 *
 * Vedle potřeby se ukládá **`need_count`** (#225 D9): kolik položek
 * převáděných oblastí na položku odkazuje — seznam Položky map ho ukazuje
 * jako „Použito v“. Počítá se jen tam, kde se počítá potřeba z odkazů;
 * jinde je `NULL`.
 */
final class NeededEntries
{
    public const COLUMN = 'need';
    /** Kolik položek převáděných oblastí na položku odkazuje; `NULL` = nepočítá se. */
    public const COUNT_COLUMN = 'need_count';
    public const NONE = 0;
    public const OPTIONAL = 1;
    public const NEEDED = 2;

    /** Kolik id jde do jednoho zápisu. */
    private const CHUNK = 1000;

    private readonly MapStore $maps;
    private readonly AreaStore $areas;
    private readonly RawRegistry $registry;
    /** @var array<string, list<string>> oblast → oblasti, do kterých smí její odkaz teď zůstat prázdný (na jeden přepočet) */
    private array $soft = [];

    /**
     * @param ImportConnectors $connectors definice map — která mapa má
     *        statistiku použití. Povinné: dvě cesty přepočtu s různou
     *        znalostí konektorů by si potřebu přepisovaly.
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly ConversionPlan $plan,
        private readonly ImportConnectors $connectors,
    ) {
        $this->maps = new MapStore($db);
        $this->areas = new AreaStore($db);
        $this->registry = new RawRegistry($db);
    }

    /** Potřeba položky z řádku; řádek bez sloupce (starší čtení) je potřebný. */
    public static function of(array $row): int
    {
        return isset($row[self::COLUMN]) ? (int) $row[self::COLUMN] : self::NEEDED;
    }

    /**
     * Dává položka odkazy, které dělají odkazované položky potřebnými?
     * Jen položka ve snímku, kterou výběr sám potřebuje, konektor k ní
     * dodal hodnoty pro založení a není „zmapovat“ ani „nepřevádět“ —
     * taková se v cíli nezakládá a její odkazy se nikdy nevyhodnotí.
     *
     * @param array<string, mixed> $entry řádek položky
     * @param int $need potřeba položky samotné
     */
    public static function givesReferences(array $entry, int $need): bool
    {
        if ($need <= self::NONE || (int) ($entry['present'] ?? 0) !== 1) {
            return false;
        }
        $action = (string) ($entry['action'] ?? '');
        return $action !== EntryAction::Map->value
            && $action !== EntryAction::Skip->value
            && is_array($entry['create_values'] ?? null)
            && $entry['create_values'] !== [];
    }

    /**
     * Přepočítá potřebu položek všech zdrojů převodu, které mají mapy — po
     * změně, která není vázaná na jeden zdroj (způsob oblasti).
     *
     * @return int počet změněných položek
     */
    public function recomputeAll(): int
    {
        $changed = 0;
        foreach ($this->db->fetchAll('SELECT DISTINCT [source] FROM [' . MapStore::MAPS . ']') as $row) {
            $changed += $this->recompute((int) $row['source']);
        }
        return $changed;
    }

    /**
     * Přepočítá potřebu položek map jednoho zdroje převodu.
     *
     * @return int počet změněných položek
     */
    public function recompute(int $sourceId): int
    {
        $source = $this->registry->source($sourceId);
        $maps = $this->maps->mapsOf($sourceId);
        if ($source === null || $maps === []) {
            return 0;
        }
        if (!SourceScope::ofSource($source)->isChosen()) {
            return $this->force(array_map(static fn (array $map): int => (int) $map['id'], $maps));
        }

        $modes = AreaStore::modesOf($this->areas->rows());
        $mode = static fn (string $areaId): AreaMode => $modes[$areaId] ?? AreaMode::Undecided;
        $this->soft = [];

        // Mapy po oblastech; oblast mapy podle `map_id` kvůli odkazům.
        $byArea = [];
        $areaOfMap = [];
        $forced = [];
        $computed = [];
        // Oblasti, kde je základem potřeby použití v období (D14).
        $byUsage = [];
        $kind = (string) ($source['source_kind'] ?? '');
        foreach ($maps as $map) {
            $area = $this->plan->area((string) ($map['area'] ?? ''));
            if ($area === null) {
                // Mapa mimo plán zdroje dat se neposuzuje — zůstává potřebná.
                $forced[] = (int) $map['id'];
                continue;
            }
            $byArea[$area->id][] = $map;
            $areaOfMap[(string) $map['map_id']] = $area->id;
        }
        foreach ($byArea as $areaId => $areaMaps) {
            $area = $this->plan->area((string) $areaId);
            $records = $this->recordsNeed($area->id, $mode);
            if (!$area->scope->isUnderlay() || $area->hasDerivedDecisions() || ($records && !$this->hasUsage($kind, $areaMaps))) {
                array_push($forced, ...array_map(static fn (array $map): int => (int) $map['id'], $areaMaps));
                continue;
            }
            $computed[$area->id] = true;
            if ($records) {
                $byUsage[$area->id] = true;
            }
        }
        $changed = $this->force($forced);
        if ($computed === []) {
            return $changed;
        }

        // id oblasti → klíč položky → potřeba, kterou dávají odkazy pozdějších oblastí.
        $wanted = [];
        // id oblasti → klíč položky → kolik položek na ni odkazuje.
        $usedBy = [];
        $updates = [self::NONE => [], self::OPTIONAL => [], self::NEEDED => []];
        $countUpdates = [];
        foreach (array_reverse($this->plan->areas()) as $area) {
            $isComputed = isset($computed[$area->id]);
            // Odkazy, které něco mění: do oblasti s počítanou potřebou.
            $targets = array_values(array_filter(
                array_unique([...$area->references, ...($area->treeColumn !== null ? [$area->id] : [])]),
                static fn (string $id): bool => isset($computed[$id]),
            ));
            $gives = $targets !== [] && self::converts($area, $mode($area->id));
            if (!$isComputed && !$gives) {
                continue;
            }
            foreach ($byArea[$area->id] ?? [] as $map) {
                $rows = $this->entries((int) $map['id'], $gives);
                $usage = isset($byUsage[$area->id]);
                $need = [];
                foreach ($rows as $key => $row) {
                    $need[$key] = match (true) {
                        !$isComputed => self::NEEDED,
                        // Záznamy oblasti záznamů berou hodnoty použité v období.
                        $usage && (int) $row['used_in_period'] === 1 => self::NEEDED,
                        default => $wanted[$area->id][$key] ?? self::NONE,
                    };
                }
                if ($gives) {
                    // Fronta: položka se čte znovu, když jí potřebu zvedl odkaz z vlastní mapy (strom).
                    $queue = array_keys($need);
                    // Položka se do „Použito v“ počítá jednou, i když ji fronta čte znovu.
                    $counted = [];
                    while ($queue !== []) {
                        $key = (string) array_pop($queue);
                        if (!self::givesReferences($rows[$key], $need[$key])) {
                            continue;
                        }
                        $first = !isset($counted[$key]);
                        $counted[$key] = true;
                        $seen = [];
                        foreach (self::referencesOf($rows[$key]) as $reference) {
                            $to = $areaOfMap[(string) $reference->map] ?? null;
                            if ($to === null || !isset($computed[$to])) {
                                continue;
                            }
                            $level = $this->levelOf($area, $to, $mode);
                            $refKey = (string) $reference->key;
                            if ($first && !isset($seen[$to][$refKey])) {
                                $seen[$to][$refKey] = true;
                                $usedBy[$to][$refKey] = ($usedBy[$to][$refKey] ?? 0) + 1;
                            }
                            if ($to !== $area->id || (string) $reference->map !== (string) $map['map_id']) {
                                $wanted[$to][$refKey] = max($wanted[$to][$refKey] ?? self::NONE, $level);
                            } elseif (isset($need[$refKey]) && $need[$refKey] < $level) {
                                $need[$refKey] = $level;
                                $queue[] = $refKey;
                            }
                        }
                    }
                }
                if (!$isComputed) {
                    continue;
                }
                foreach ($rows as $key => $row) {
                    if ((int) $row[self::COLUMN] !== $need[$key]) {
                        $updates[$need[$key]][] = (int) $row['id'];
                    }
                    $count = $usedBy[$area->id][$key] ?? 0;
                    if ($row[self::COUNT_COLUMN] === null || (int) $row[self::COUNT_COLUMN] !== $count) {
                        $countUpdates[$count][] = (int) $row['id'];
                    }
                }
            }
        }
        // Počet použití potřebu nemění — do počtu změněných položek se nepočítá.
        foreach ($countUpdates as $count => $ids) {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $this->db->execute('UPDATE [' . MapStore::ENTRIES . '] SET [' . self::COUNT_COLUMN . '] = %i WHERE [id] IN %in', $count, $chunk);
            }
        }

        foreach ($updates as $level => $ids) {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $this->db->execute('UPDATE [' . MapStore::ENTRIES . '] SET [' . self::COLUMN . '] = %i WHERE [id] IN %in', $level, $chunk);
                $changed += count($chunk);
            }
        }
        return $changed;
    }

    /**
     * Zakládá převod v daném způsobu z položek mapy oblasti? Oblast, která
     * se nepřevádí, a oblast plněná ručně nezakládají nic — odkazy jejich
     * položek se nevyhodnotí.
     */
    private static function converts(PlanArea $area, AreaMode $mode): bool
    {
        return $mode !== AreaMode::Skip && $area->allowsCreate($mode);
    }

    /**
     * Odkazuje na oblast převáděná oblast záznamů? Co její záznamy
     * potřebují, se dopředu neví — potřebné jsou hodnoty použité v období,
     * u mapy bez statistiky použití celý podklad ({@see hasUsage()}).
     *
     * @param \Closure(string): AreaMode $mode
     */
    private function recordsNeed(string $areaId, \Closure $mode): bool
    {
        foreach ($this->plan->areas() as $area) {
            if ($area->isRecords() && $mode($area->id) !== AreaMode::Skip && in_array($areaId, $area->references, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Mají všechny mapy oblasti statistiku použití? Mapa, jejíž definici
     * konektor nedává (vypnutý konektor), ji nemá — zůstává celá potřebná.
     *
     * @param list<array<string, mixed>> $maps řádky map jedné oblasti
     */
    private function hasUsage(string $sourceKind, array $maps): bool
    {
        foreach ($maps as $map) {
            if ($this->connectors->map($sourceKind, (string) $map['map_id'])?->proposeUnused !== true) {
                return false;
            }
        }
        return true;
    }

    /**
     * Potřeba, kterou dává odkaz z oblasti do oblasti.
     *
     * @param \Closure(string): AreaMode $mode
     */
    private function levelOf(PlanArea $from, string $to, \Closure $mode): int
    {
        // Odkaz, který smí teď zůstat prázdný (#225 D7): položka se nabízí, převod na ni nečeká.
        $this->soft[$from->id] ??= $from->softReferences($mode);
        return in_array($to, $this->soft[$from->id], true) ? self::OPTIONAL : self::NEEDED;
    }

    /**
     * Odkazy přes rozhodnutí jiné mapy v hodnotách položky a jejích
     * závislých řádků. Odkaz přirozeným klíčem (`{"ref": "@…"}`) položku
     * mapy nepotřebuje.
     *
     * @param array<string, mixed> $entry
     * @return list<\Shipard\Module\Imports\Core\Connector\ValueReference>
     */
    private static function referencesOf(array $entry): array
    {
        $found = array_values(ValueReferences::referencesIn($entry['create_values'] ?? null));
        foreach (is_array($entry['create_children'] ?? null) ? $entry['create_children'] : [] as $rows) {
            foreach (is_array($rows) ? $rows : [] as $row) {
                array_push($found, ...array_values(ValueReferences::referencesIn(is_array($row) ? ($row['values'] ?? null) : null)));
            }
        }
        return array_values(array_filter($found, static fn ($reference): bool => $reference->isMap()));
    }

    /**
     * Položky mapy podle klíče — jen sloupce, které výpočet čte.
     *
     * @return array<string, array<string, mixed>>
     */
    private function entries(int $mapId, bool $withValues): array
    {
        $entries = [];
        foreach ($this->db->fetchAll(
            'SELECT [id], [source_key], [used_in_period], [' . self::COLUMN . '], [' . self::COUNT_COLUMN . ']'
            . ($withValues ? ', [present], [action], [create_values], [create_children]' : '')
            . ' FROM [' . MapStore::ENTRIES . '] WHERE [map] = %i ORDER BY [id]',
            $mapId,
        ) as $row) {
            foreach ($withValues ? ['create_values', 'create_children'] : [] as $json) {
                $row[$json] = is_string($row[$json] ?? null) ? json_decode($row[$json], true) : null;
            }
            $entries[(string) $row['source_key']] = $row;
        }
        return $entries;
    }

    /**
     * Všechny položky map potřebné — jedním zápisem, bez čtení.
     *
     * @param list<int> $mapIds
     */
    private function force(array $mapIds): int
    {
        if ($mapIds === []) {
            return 0;
        }
        $this->db->execute(
            'UPDATE [' . MapStore::ENTRIES . '] SET [' . self::COLUMN . '] = %i WHERE [map] IN %in AND [' . self::COLUMN . '] <> %i',
            self::NEEDED,
            $mapIds,
            self::NEEDED,
        );
        $changed = $this->db->getAffectedRows();
        // Kde se potřeba nepočítá z odkazů, není ani počet použití.
        $this->db->execute(
            'UPDATE [' . MapStore::ENTRIES . '] SET [' . self::COUNT_COLUMN . '] = NULL WHERE [map] IN %in AND [' . self::COUNT_COLUMN . '] IS NOT NULL',
            $mapIds,
        );
        return $changed;
    }
}
