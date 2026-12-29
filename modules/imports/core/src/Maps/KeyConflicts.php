<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Texts;

/**
 * Konflikty položek mapy a **volný klíč** pro záznam, který se kvůli
 * konfliktu zakládá pod jiným klíčem (#225 D12).
 *
 * Co je konflikt, tu není: říká to plán převodu mapy ({@see AreaDiff}) —
 * třída ho jen přečte, jednou na mapu, a položkám přiřadí jejich nález.
 * Plán se čte tam, kde ho čte i stav oblasti (způsob „ze zdroje“
 * a „výchozí Shipardu“ bez dat z jiného způsobu); jinde konflikt není.
 *
 * Volný klíč = nedrží ho žádný řádek cílové tabulky (ani v koši — unikátní
 * index koš nerozlišuje) a nezakládá pod ním jiná položka map zdroje nad
 * touž tabulkou. Porovnává se bez ohledu na velikost písmen, jako databáze.
 */
final class KeyConflicts
{
    public const string PROBLEM_EMPTY = 'empty';
    public const string PROBLEM_SHAPE = 'shape';
    public const string PROBLEM_TOO_LONG = 'tooLong';
    public const string PROBLEM_TAKEN = 'taken';
    public const string PROBLEM_TAKEN_BY_ENTRY = 'takenByEntry';

    /** Nejvyšší pořadí návrhu `klíč-N`, než se návrh vzdá. */
    private const int MAX_SUFFIX = 999;

    private readonly MapStore $store;
    /** @var array<int, AreaDiff|null> plán převodu podle id mapy */
    private array $diffs = [];

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly TargetTables $targets,
        private readonly ConversionPlan $plan,
        private readonly ImportConnectors $connectors,
        private readonly ?ConfigRuntime $config = null,
    ) {
        $this->store = new MapStore($db);
    }

    /**
     * Konflikty plánu převodu mapy — všechny důvody.
     *
     * @param array<string, mixed> $map řádek mapy
     * @return array<int, AreaDiffItem> id položky → nález
     */
    public function ofMap(array $map): array
    {
        $conflicts = [];
        foreach ($this->diff($map)?->items(AreaDiffGroup::Conflict) ?? [] as $item) {
            if ($item->entryId !== null) {
                $conflicts[$item->entryId] = $item;
            }
        }
        return $conflicts;
    }

    /**
     * Konflikt klíče položky: klíč, pod kterým se má založit, drží jiný
     * záznam cíle, nebo ho v témže běhu zakládá jiná položka.
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $map
     */
    public function keyTaken(array $entry, array $map): ?AreaDiffItem
    {
        $conflict = $this->ofMap($map)[(int) ($entry['id'] ?? 0)] ?? null;
        return $conflict?->reason === AreaDiffItem::REASON_KEY_TAKEN ? $conflict : null;
    }

    /**
     * Položka téhož běhu, která klíč konfliktu zakládá — jen když ho v cíli
     * zatím nikdo nedrží.
     *
     * @param array<string, mixed> $map
     */
    public function creator(array $map, AreaDiffItem $conflict): ?AreaDiffItem
    {
        if ($conflict->targetId !== null) {
            return null;
        }
        foreach ($this->diff($map)?->items(AreaDiffGroup::Create) ?? [] as $item) {
            if ($item->key === $conflict->key && $item->entryId !== $conflict->entryId) {
                return $item;
            }
        }
        return null;
    }

    /**
     * Smí záznam oblasti dostat jiný klíč? Oblast to dovoluje
     * ({@see PlanArea::allowsRenameKey()}) a klíč cílové tabulky je text.
     *
     * @param array<string, mixed> $map
     */
    public function renamable(array $map): bool
    {
        return $this->plan->area((string) ($map['area'] ?? ''))?->allowsRenameKey() === true
            && $this->maxLength((string) $map['target_table']) !== null;
    }

    /**
     * Návrh volného klíče: původní a `-2`, `-3`…, zkrácený na délku sloupce.
     *
     * @param array<string, mixed> $map
     * @return string|null `null` = oblast klíč měnit nedovoluje, nebo se volný nenašel
     */
    public function suggest(array $map, string $key, int $entryId): ?string
    {
        $max = $this->maxLength((string) $map['target_table']);
        $key = trim($key);
        if ($max === null || $key === '') {
            return null;
        }
        for ($n = 2; $n <= self::MAX_SUFFIX; $n++) {
            $suffix = '-' . $n;
            $candidate = mb_substr($key, 0, max(1, $max - strlen($suffix))) . $suffix;
            if ($this->problem($map, $candidate, $entryId) === null) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Proč položka klíč dostat nemůže (`PROBLEM_*`); `null` = klíč je volný.
     *
     * @param array<string, mixed> $map
     * @param int $entryId položka, která klíč dostává — sama sobě nepřekáží
     */
    public function problem(array $map, string $key, int $entryId): ?string
    {
        $table = (string) $map['target_table'];
        $keyColumn = $this->targets->keyColumn($table);
        $max = $this->maxLength($table);
        $key = trim($key);
        if ($key === '' || $keyColumn === null || $max === null) {
            return self::PROBLEM_EMPTY;
        }
        // Klíč jde do reference `"@klíč"`: zavináč na začátku a dvojtečka by ji změnily.
        if (str_starts_with($key, '@') || str_contains($key, ':') || preg_match('/[\x00-\x1f]/', $key) === 1) {
            return self::PROBLEM_SHAPE;
        }
        if (mb_strlen($key) > $max) {
            return self::PROBLEM_TOO_LONG;
        }
        if ($this->db->fetchSingle('SELECT 1 FROM %n WHERE %n = %s LIMIT 1', $table, $keyColumn, $key) !== null) {
            return self::PROBLEM_TAKEN;
        }
        $taken = $this->db->fetchSingle(
            'SELECT 1 FROM [' . MapStore::ENTRIES . '] e JOIN [' . MapStore::MAPS . '] m ON m.[id] = e.[map]'
            . ' WHERE m.[source] = %i AND m.[target_table] = %s AND e.[id] <> %i AND e.[present] = 1 AND e.[action] = %s'
            . ' AND LOWER(COALESCE(NULLIF(TRIM(e.[' . MapStore::CREATE_KEY . ']), \'\'), TRIM(JSON_UNQUOTE(JSON_EXTRACT(e.[create_values], %s))))) = LOWER(%s)'
            . ' LIMIT 1',
            (int) $map['source'],
            $table,
            $entryId,
            EntryAction::Create->value,
            '$."' . $keyColumn . '"',
            $key,
        );
        return $taken !== null ? self::PROBLEM_TAKEN_BY_ENTRY : null;
    }

    /**
     * Věta k důvodu z {@see problem()}.
     *
     * @param array<string, mixed> $map
     */
    public function problemText(array $map, string $problem, string $key): string
    {
        $params = ['key' => trim($key) === '' ? '–' : trim($key), 'max' => (int) $this->maxLength((string) $map['target_table'])];
        return match ($problem) {
            self::PROBLEM_SHAPE => Texts::t($this->config, 'conflict.key.shape', 'The key {key} must not start with @ and must not contain a colon.', $params),
            self::PROBLEM_TOO_LONG => Texts::t($this->config, 'conflict.key.tooLong', 'The key {key} is too long — the target table takes at most {max} characters.', $params),
            self::PROBLEM_TAKEN => Texts::t($this->config, 'conflict.key.taken', 'The key {key} is already held by a record of the data source.', $params),
            self::PROBLEM_TAKEN_BY_ENTRY => Texts::t($this->config, 'conflict.key.takenByEntry', 'The key {key} is already created by another entry of the map.', $params),
            default => Texts::t($this->config, 'conflict.key.empty', 'Enter the key the record is created under.', $params),
        };
    }

    /** Délka textového sloupce klíče cílové tabulky; `null` = klíč text není. */
    private function maxLength(string $table): ?int
    {
        $keyColumn = $this->targets->keyColumn($table);
        foreach (($this->targets->tables()[$table] ?? null)?->columns ?? [] as $column) {
            if ($column->id === $keyColumn) {
                return $column->type === 'varchar' && $column->length !== null ? $column->length : null;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $map */
    private function diff(array $map): ?AreaDiff
    {
        $mapId = (int) ($map['id'] ?? 0);
        if (array_key_exists($mapId, $this->diffs)) {
            return $this->diffs[$mapId];
        }
        $area = $this->plan->area((string) ($map['area'] ?? ''));
        $kind = $this->store->sourceKindOf($mapId);
        $diff = null;
        if ($area !== null && $area->kind === PlanArea::KIND_TABLE && $kind !== null) {
            $mode = (new AreaStore($this->db))->mode($area->id);
            $reader = new AreaDiffReader($this->db, $this->targets->tables(), $this->config);
            try {
                // Totéž pravidlo, podle kterého plán čte stav oblasti ({@see \Shipard\Module\Imports\Core\Areas\PlanStatus}).
                $reads = $mode === AreaMode::Source || ($mode === AreaMode::Standard && $reader->lineageRows($map, $kind, true) === 0);
                $diff = $reads ? $reader->read($map, $kind, $area, $this->connectors->map($kind, (string) $map['map_id']), $this->plan) : null;
            } catch (\LogicException) {
                // Cílová tabulka ve zdroji dat převést nejde — plán ani konflikt není.
                $diff = null;
            }
        }
        return $this->diffs[$mapId] = $diff;
    }
}
