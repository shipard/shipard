<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Overview\MapCounts;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Úložiště map převodu a jejich položek (#185 D23, task U3) — jediný zápis
 * tabulek `imports_core_maps` a `imports_core_map_entries` mimo formulář.
 * Pravidla (kdy se návrh smí přepsat, co je rozhodnutí člověka) tu nejsou:
 * drží je {@see MapRefresher}, {@see ProposalRules} a {@see EntryDecisions}.
 */
final class MapStore
{
    /** Sloupce položky ukládané jako JSON. */
    private const JSON_COLUMNS = ['stats', 'create_values', 'create_children', CreateInputs::COLUMN];

    public const MAPS = 'imports_core_maps';
    public const ENTRIES = 'imports_core_map_entries';
    /**
     * Sloupec položky s klíčem, pod kterým se má záznam založit místo klíče
     * z hodnot konektoru (#225 D12) — rozhodnutí člověka, patří jen ke
     * schválenému „založit“.
     */
    public const string CREATE_KEY = 'create_key';

    /** Položky mapy jdou jen číst: oblast je označená Hotovo. */
    public const READ_ONLY_LOCKED = 'locked';
    /** Položky mapy jdou jen číst: rozhoduje o nich plán převodu (`decisions`). */
    public const READ_ONLY_DERIVED = 'derived';

    public function __construct(private readonly DataSourceConnection $db)
    {
    }

    // ── Mapy ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    public function map(int $mapId): ?array
    {
        return $this->db->fetchRow('SELECT * FROM [' . self::MAPS . '] WHERE [id] = %i', $mapId);
    }

    /**
     * Druh zdroje převodu, kterému mapa patří (`source_kind` zdroje = id
     * konektoru) — podle něj se zapisuje původ založených záznamů (D70).
     */
    public function sourceKindOf(int $mapId): ?string
    {
        $kind = $this->db->fetchSingle(
            'SELECT s.[source_kind] FROM [' . self::MAPS . '] m'
            . ' JOIN [' . RawRegistry::SOURCES . '] s ON s.[id] = m.[source]'
            . ' WHERE m.[id] = %i',
            $mapId,
        );
        return is_string($kind) && $kind !== '' ? $kind : null;
    }

    /** @return array<string, mixed>|null */
    public function findMap(int $sourceId, string $mapKey): ?array
    {
        return $this->db->fetchRow(
            'SELECT * FROM [' . self::MAPS . '] WHERE [source] = %i AND [map_id] = %s',
            $sourceId,
            $mapKey,
        );
    }

    /**
     * Mapy, jejichž oblast převodu je zamčená (Hotovo, #185 D67) — položky
     * takové mapy jdou jen číst. Vazbu drží sloupec `area` mapy.
     *
     * @param int|null $sourceId jen mapy zdroje; `null` = všechny
     * @return array<int, true> id mapy → true
     */
    public function lockedMapIds(?int $sourceId = null): array
    {
        $sql = 'SELECT m.[id] FROM [' . self::MAPS . '] m'
            . ' JOIN [' . AreaStore::TABLE . '] a ON a.[area] = m.[area]'
            . ' WHERE a.[locked] = 1';
        $rows = $sourceId === null
            ? $this->db->fetchAll($sql)
            : $this->db->fetchAll($sql . ' AND m.[source] = %i', $sourceId);
        $locked = [];
        foreach ($rows as $row) {
            $locked[(int) $row['id']] = true;
        }
        return $locked;
    }

    public function isMapLocked(int $mapId): bool
    {
        return (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM [' . self::MAPS . '] m'
            . ' JOIN [' . AreaStore::TABLE . '] a ON a.[area] = m.[area]'
            . ' WHERE a.[locked] = 1 AND m.[id] = %i',
            $mapId,
        ) > 0;
    }

    /**
     * Mapy, jejichž položky jdou **jen číst**, s důvodem: oblast je zamčená
     * (`READ_ONLY_LOCKED`), nebo o jejích položkách rozhoduje plán převodu
     * místo člověka (`READ_ONLY_DERIVED`, etapa 3b). Zámek má přednost —
     * dokud oblast někdo neodemkne, nezmění se nic.
     *
     * @param int|null $sourceId jen mapy zdroje; `null` = všechny
     * @return array<int, string> id mapy → důvod
     */
    public function readOnlyMaps(ConversionPlan $plan, ?int $sourceId = null): array
    {
        $sql = 'SELECT m.[id], m.[area], a.[locked] FROM [' . self::MAPS . '] m'
            . ' LEFT JOIN [' . AreaStore::TABLE . '] a ON a.[area] = m.[area]';
        $rows = $sourceId === null
            ? $this->db->fetchAll($sql)
            : $this->db->fetchAll($sql . ' WHERE m.[source] = %i', $sourceId);
        $readOnly = [];
        foreach ($rows as $row) {
            $reason = self::readOnlyOf($plan, $row['area'] ?? null, (int) ($row['locked'] ?? 0) === 1);
            if ($reason !== null) {
                $readOnly[(int) $row['id']] = $reason;
            }
        }
        return $readOnly;
    }

    /** Proč položky mapy jdou jen číst (`READ_ONLY_*`), nebo `null`. */
    public function readOnlyReason(int $mapId, ConversionPlan $plan): ?string
    {
        $row = $this->db->fetchRow(
            'SELECT m.[area], a.[locked] FROM [' . self::MAPS . '] m'
            . ' LEFT JOIN [' . AreaStore::TABLE . '] a ON a.[area] = m.[area] WHERE m.[id] = %i',
            $mapId,
        );
        return $row === null ? null : self::readOnlyOf($plan, $row['area'] ?? null, (int) ($row['locked'] ?? 0) === 1);
    }

    private static function readOnlyOf(ConversionPlan $plan, mixed $areaId, bool $locked): ?string
    {
        return match (true) {
            $locked => self::READ_ONLY_LOCKED,
            $plan->hasDerivedDecisions(is_string($areaId) ? $areaId : null) => self::READ_ONLY_DERIVED,
            default => null,
        };
    }

    /**
     * Smí položka mapy dostat schválené „založit“
     * ({@see \Shipard\Module\Imports\Core\Areas\PlanArea::allowsCreate()},
     * #185 D86, D91)? Mapa bez oblasti v plánu ano.
     */
    public function allowsCreate(int $mapId, ConversionPlan $plan): bool
    {
        [$area, $mode] = $this->areaOf($mapId, $plan);
        return $area === null || $area->allowsCreate($mode);
    }

    /**
     * Navrhuje se položkám mapy „založit“
     * ({@see \Shipard\Module\Imports\Core\Areas\PlanArea::proposesCreate()},
     * #185 D86, D91)? Mapa bez oblasti v plánu ano.
     */
    public function proposesCreate(int $mapId, ConversionPlan $plan): bool
    {
        [$area, $mode] = $this->areaOf($mapId, $plan);
        return $area === null || $area->proposesCreate($mode);
    }

    /**
     * Mapy oblastí, ve kterých se z mapy nezakládá (způsob „ručně“) —
     * schválené „založit“ tam neplatí a položka čeká na rozhodnutí
     * ({@see PendingEntries}). Jeden dotaz.
     *
     * @return list<int> id map
     */
    public function mapsWithoutCreate(ConversionPlan $plan): array
    {
        $maps = [];
        foreach ($this->db->fetchAll(
            'SELECT m.[id], m.[area], a.[mode] FROM [' . self::MAPS . '] m'
            . ' LEFT JOIN [' . AreaStore::TABLE . '] a ON a.[area] = m.[area]',
        ) as $row) {
            $area = is_string($row['area'] ?? null) ? $plan->area($row['area']) : null;
            if ($area !== null && !$area->allowsCreate(AreaStore::modeOf($row))) {
                $maps[] = (int) $row['id'];
            }
        }
        return $maps;
    }

    /**
     * Povinné vstupy založení podle map (#185 D127) — pro podmínku
     * {@see PendingEntries::condition()}. Vstupy říká definice mapy
     * konektoru; mapa bez konektoru nebo bez povinného vstupu tu není.
     * Jeden dotaz.
     *
     * @return array<int, list<string>> id mapy → sloupce
     */
    public function requiredCreateInputs(ImportConnectors $connectors): array
    {
        $required = [];
        foreach ($this->db->fetchAll(
            'SELECT m.[id], m.[map_id], s.[source_kind] FROM [' . self::MAPS . '] m'
            . ' JOIN [' . RawRegistry::SOURCES . '] s ON s.[id] = m.[source]',
        ) as $row) {
            $columns = [];
            foreach ($connectors->map((string) $row['source_kind'], (string) $row['map_id'])?->createInputs ?? [] as $input) {
                if ($input->required) {
                    $columns[] = $input->column;
                }
            }
            if ($columns !== []) {
                $required[(int) $row['id']] = $columns;
            }
        }
        return $required;
    }

    /**
     * Oblast plánu, které mapa patří, a její způsob. Mapa bez oblasti
     * v plánu dává `null`.
     *
     * @return array{0: PlanArea|null, 1: AreaMode}
     */
    public function areaOf(int $mapId, ConversionPlan $plan): array
    {
        $row = $this->db->fetchRow(
            'SELECT m.[area], a.[mode] FROM [' . self::MAPS . '] m'
            . ' LEFT JOIN [' . AreaStore::TABLE . '] a ON a.[area] = m.[area] WHERE m.[id] = %i',
            $mapId,
        );
        $area = $row === null || !is_string($row['area'] ?? null) ? null : $plan->area($row['area']);
        return [$area, AreaStore::modeOf($row)];
    }

    /**
     * Vrátí schválená „založit“ mapy mezi nerozhodnuté — oblast přešla do
     * způsobu, ve kterém „založit“ neplatí (D86). Ostatní rozhodnutí
     * zůstávají; návrh platný v novém způsobu dá položkám obnova mapy.
     *
     * S klíči (D91, vstup do způsobu „výchozí Shipardu“) vrátí jen
     * „založit“, jehož přirozený klíč z hodnot konektoru v seznamu je —
     * záznam, který by kolidoval s výchozími daty. Ostatní „založit“
     * (vlastní záznamy navíc) zůstávají schválená.
     *
     * @param string|null $keyColumn sloupec přirozeného klíče cílové tabulky
     * @param list<string>|null $keys klíče, jejichž „založit“ se vrací;
     *        `null` = všechna
     * @return int počet vrácených položek
     */
    public function revertApprovedCreates(int $mapId, ?string $keyColumn = null, ?array $keys = null): int
    {
        // Klíč od člověka patřil ke zrušenému „založit“ (#225 D12).
        $unmapped = Proposal::unmapped()->columns() + [self::CREATE_KEY => null, 'updated' => new \DateTimeImmutable()];
        if ($keys === null) {
            $this->db->execute(
                'UPDATE %n SET %a WHERE [map] = %i AND [state] = %s AND [action] = %s',
                self::ENTRIES,
                $unmapped,
                $mapId,
                EntryState::Approved->value,
                EntryAction::Create->value,
            );
            return $this->db->getAffectedRows();
        }
        if ($keys === [] || $keyColumn === null || $keyColumn === '') {
            return 0;
        }

        $wanted = array_fill_keys(array_map(static fn (string $key): string => trim($key), $keys), true);
        $ids = [];
        foreach ($this->db->fetchAll(
            'SELECT [id], [create_values], [' . self::CREATE_KEY . '] FROM %n WHERE [map] = %i AND [state] = %s AND [action] = %s',
            self::ENTRIES,
            $mapId,
            EntryState::Approved->value,
            EntryAction::Create->value,
        ) as $row) {
            $values = is_string($row['create_values'] ?? null) ? json_decode($row['create_values'], true) : null;
            // Položka přejmenovaná při řešení konfliktu se zakládá pod svým klíčem.
            $key = self::createKeyOf($row) ?? (is_array($values) ? trim((string) ($values[$keyColumn] ?? '')) : '');
            if ($key !== '' && isset($wanted[$key])) {
                $ids[] = (int) $row['id'];
            }
        }
        if ($ids === []) {
            return 0;
        }
        $this->db->execute('UPDATE %n SET %a WHERE [id] IN %in', self::ENTRIES, $unmapped, $ids);
        return count($ids);
    }

    /** @return list<array<string, mixed>> */
    public function mapsOf(int $sourceId): array
    {
        return $this->db->fetchAll('SELECT * FROM [' . self::MAPS . '] WHERE [source] = %i ORDER BY [id]', $sourceId);
    }

    /**
     * Co by Začít od začátku zahodilo (#196 D148): mapy zdroje, jejich
     * položky, schválená rozhodnutí a návrhy AI v jakémkoli stavu — dva
     * dotazy pro dialog a výpis příkazu.
     *
     * @return array{maps: int, entries: int, approved: int, aiProposals: int}
     */
    public function discardCounts(int $sourceId): array
    {
        $maps = (int) $this->db->fetchSingle('SELECT COUNT(*) FROM [' . self::MAPS . '] WHERE [source] = %i', $sourceId);
        $row = $this->db->fetchRow(
            'SELECT COUNT(*) AS [entries],'
            . ' SUM(CASE WHEN e.[state] = %s THEN 1 ELSE 0 END) AS [approved],'
            . ' SUM(CASE WHEN e.[proposed_by] = %s THEN 1 ELSE 0 END) AS [ai]'
            . ' FROM [' . self::ENTRIES . '] e JOIN [' . self::MAPS . '] m ON m.[id] = e.[map]'
            . ' WHERE m.[source] = %i',
            EntryState::Approved->value,
            EntryProposer::Ai->value,
            $sourceId,
        );
        return [
            'maps' => $maps,
            'entries' => (int) ($row['entries'] ?? 0),
            'approved' => (int) ($row['approved'] ?? 0),
            'aiProposals' => (int) ($row['ai'] ?? 0),
        ];
    }

    /**
     * Smaže mapy zdroje i s položkami — rozhodnutí člověka, návrhy, vstupy
     * založení (#196 D148, jen {@see Areas\ConversionDiscard}). Mapy
     * ostatních zdrojů převodu (zamčených) zůstávají.
     *
     * @return array{maps: int, entries: int} počty smazaných řádků
     */
    public function deleteMapsOf(int $sourceId): array
    {
        $this->db->deleteWhere(self::ENTRIES, '[map] IN (SELECT [id] FROM [' . self::MAPS . '] WHERE [source] = %i)', $sourceId);
        $entries = $this->db->getAffectedRows();
        $this->db->deleteWhere(self::MAPS, '[source] = %i', $sourceId);
        return ['maps' => $this->db->getAffectedRows(), 'entries' => $entries];
    }

    /**
     * Klíče uložených položek ostatních map zdroje nad stejnou cílovou
     * tabulkou — podklad kontroly společných klíčů při obnově jedné mapy
     * (#185 D93). I položky mimo snímek: mapa položky nemaže a oblast je
     * dál páruje.
     *
     * @param string $exceptMapKey id mapy konektoru, která se obnovuje
     * @return array<string, list<string>> id mapy konektoru → klíče;
     *         jen mapy, které nějakou položku mají
     */
    public function keysOfOtherMaps(int $sourceId, string $targetTable, string $exceptMapKey): array
    {
        $keys = [];
        foreach ($this->db->fetchAll(
            'SELECT m.[map_id], e.[source_key] FROM [' . self::ENTRIES . '] e'
            . ' JOIN [' . self::MAPS . '] m ON m.[id] = e.[map]'
            . ' WHERE m.[source] = %i AND m.[target_table] = %s AND m.[map_id] <> %s'
            . ' ORDER BY m.[id], e.[id]',
            $sourceId,
            $targetTable,
            $exceptMapKey,
        ) as $row) {
            $keys[(string) $row['map_id']][] = (string) $row['source_key'];
        }
        return $keys;
    }

    /**
     * Založí řádek mapy s výchozí politikou konektoru, nebo existujícímu
     * srovná cílovou tabulku a oblast plánu převodu. Politiku a výchozí cíl
     * existující mapy nemění — to je rozhodnutí člověka.
     *
     * @return array<string, mixed>
     */
    public function ensureMap(int $sourceId, MapDefinition $definition): array
    {
        $now = new \DateTimeImmutable();
        $map = $this->findMap($sourceId, $definition->id);
        $declared = ['target_table' => $definition->targetTable, 'area' => $definition->areaId()];
        if ($map === null) {
            $this->db->insertRow(self::MAPS, $declared + [
                'source' => $sourceId,
                'map_id' => $definition->id,
                'policy' => $definition->defaultPolicy->value,
                'created' => $now,
                'updated' => $now,
            ]);
        } elseif ((string) $map['target_table'] !== $declared['target_table'] || (string) ($map['area'] ?? '') !== $declared['area']) {
            $this->db->updateWhere(self::MAPS, $declared + ['updated' => $now], '[id] = %i', (int) $map['id']);
        } else {
            return $map;
        }

        $map = $this->findMap($sourceId, $definition->id);
        if ($map === null) {
            throw new \RuntimeException("Map '{$definition->id}' could not be registered");
        }
        return $map;
    }

    /**
     * Politika mapy podle způsobu její oblasti — „nepřevádí se“ a návrat
     * z něj (D67). Pravidlo, kdy se smí měnit, drží `Areas\AreaModes`;
     * jinak politiku ukládá formulář mapy.
     */
    public function setPolicy(int $mapId, MapPolicy $policy): void
    {
        $this->db->updateWhere(self::MAPS, ['policy' => $policy->value, 'updated' => new \DateTimeImmutable()], '[id] = %i', $mapId);
    }

    /** Zapíše čas obnovy a období, za které je statistika spočítaná. */
    public function markRefreshed(int $mapId, ?string $periodFrom): void
    {
        $now = new \DateTimeImmutable();
        $this->db->updateWhere(
            self::MAPS,
            ['period_from' => $periodFrom, 'refreshed_at' => $now, 'updated' => $now],
            '[id] = %i',
            $mapId,
        );
    }

    /**
     * Označí všechny mapy zdroje dat za neaktuální (`refreshed_at` = NULL) —
     * podklad map se změnil mimo obnovu: po resetu zdroje dat (Přestavět z rozhodnutí,
     * #185 D72) návrhy a cíle položek neodpovídají cíli, dokud mapy
     * neprojdou obnovou. Reset se týká celého zdroje dat, proto mapy všech
     * zdrojů převodu. Položky ani rozhodnutí se nemění.
     */
    public function markStale(): void
    {
        $this->db->updateWhere(self::MAPS, ['refreshed_at' => null, 'updated' => new \DateTimeImmutable()], '[id] > %i', 0);
    }

    // ── Položky ────────────────────────────────────────────────────────────

    /**
     * Klíč, pod kterým se má záznam položky založit, dal-li ho člověk
     * ({@see CREATE_KEY}); `null` = platí klíč z hodnot konektoru.
     *
     * @param array<string, mixed> $entry
     */
    public static function createKeyOf(array $entry): ?string
    {
        $key = $entry[self::CREATE_KEY] ?? null;
        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    /** @return array<string, mixed>|null položka s dekódovanými sloupci JSON */
    public function entry(int $entryId): ?array
    {
        $row = $this->db->fetchRow('SELECT * FROM [' . self::ENTRIES . '] WHERE [id] = %i', $entryId);
        return $row === null ? null : self::decode($row);
    }

    /**
     * Všechny položky mapy podle klíče ve zdroji — podklad obnovy.
     *
     * @return array<string, array<string, mixed>>
     */
    public function entriesOf(int $mapId): array
    {
        $entries = [];
        foreach ($this->db->fetchAll('SELECT * FROM [' . self::ENTRIES . '] WHERE [map] = %i ORDER BY [id]', $mapId) as $row) {
            $entries[(string) $row['source_key']] = self::decode($row);
        }
        return $entries;
    }

    /**
     * Položky mapy s návrhem, které se nabízejí ke schválení (`need > 0`).
     *
     * @param EntryProposer|null $proposer druh návrhu; `null` = všechny druhy
     *        najednou (#225 D11) — pak jen položky ve snímku, tedy přesně
     *        záložka „S návrhem“ ({@see EntryTabs::PROPOSED})
     * @return list<array<string, mixed>>
     */
    /**
     * Kolik návrhů „zmapovat“, které Schválit návrhy schválí, nese ve
     * zdroji závislé záznamy (#225 D20) — ty se se zmapováním nepřevedou.
     * Táž podmínka jako {@see proposedBy()} bez navrhovatele: položky ve
     * snímku s návrhem, které se nabízejí.
     */
    public function proposedMapsWithChildren(int $mapId): int
    {
        return (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM [' . self::ENTRIES . '] WHERE [map] = %i AND [state] = %s AND [present] = 1'
            . ' AND [' . NeededEntries::COLUMN . '] > ' . NeededEntries::NONE
            . ' AND [action] = %s AND [create_children] IS NOT NULL AND [create_children] NOT IN (%s, %s, %s, %s)',
            $mapId,
            EntryState::Proposed->value,
            EntryAction::Map->value,
            '',
            'null',
            '[]',
            '{}',
        );
    }

    public function proposedBy(int $mapId, ?EntryProposer $proposer): array
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM [' . self::ENTRIES . '] WHERE [map] = %i AND [state] = %s'
            . ($proposer === null ? ' AND [present] = 1' : ' AND [proposed_by] = %s')
            . ' AND [' . NeededEntries::COLUMN . '] > ' . NeededEntries::NONE . ' ORDER BY [source_key]',
            ...[$mapId, EntryState::Proposed->value, ...($proposer === null ? [] : [$proposer->value])],
        );
        return array_map(self::decode(...), $rows);
    }

    /**
     * Položky zdroje s návrhem daného druhu (`null` = všech druhů, #225 D11)
     * napříč mapami — pro hromadná schválení na zdroji. Vynechá mapy s politikou `skip`, mapy, jejichž
     * položky jdou jen číst ({@see readOnlyMaps()}), položky, které
     * v aktivním snímku chybí (nepřevádějí se, rozhodnutí nepotřebují),
     * a položky, které výběr nepotřebuje (`need = 0`, #225 D4).
     *
     * @return list<array{map: array<string, mixed>, entries: list<array<string, mixed>>}> jen mapy s položkami
     */
    public function pendingBySource(int $sourceId, ?EntryProposer $proposer, ConversionPlan $plan): array
    {
        $maps = [];
        $readOnly = $this->readOnlyMaps($plan, $sourceId);
        foreach ($this->mapsOf($sourceId) as $map) {
            // Mapa, která se nepřevádí, a mapa s položkami jen ke čtení se neschvalují.
            if ((string) $map['policy'] !== MapPolicy::Skip->value && !isset($readOnly[(int) $map['id']])) {
                $maps[(int) $map['id']] = ['map' => $map, 'entries' => []];
            }
        }
        if ($maps === []) {
            return [];
        }
        foreach ($this->db->fetchAll(
            'SELECT * FROM [' . self::ENTRIES . '] WHERE [map] IN %in AND [state] = %s'
            . ($proposer === null ? '' : ' AND [proposed_by] = %s') . ' AND [present] = 1'
            . ' AND [' . NeededEntries::COLUMN . '] > ' . NeededEntries::NONE
            . ' ORDER BY [map], [source_key]',
            ...[array_keys($maps), EntryState::Proposed->value, ...($proposer === null ? [] : [$proposer->value])],
        ) as $row) {
            $maps[(int) $row['map']]['entries'][] = self::decode($row);
        }
        return array_values(array_filter($maps, static fn (array $group): bool => $group['entries'] !== []));
    }

    /**
     * Počty položek čekajících na schválení podle druhu návrhu — jeden dotaz
     * pro všechna hromadná schválení mapy.
     *
     * @return array<string, int> druh návrhu → počet
     */
    public function proposedCounts(int $mapId): array
    {
        $counts = [];
        foreach ($this->db->fetchAll(
            'SELECT [proposed_by], COUNT(*) AS [cnt] FROM [' . self::ENTRIES . ']'
            . ' WHERE [map] = %i AND [state] = %s AND [proposed_by] IS NOT NULL'
            . ' AND [' . NeededEntries::COLUMN . '] > ' . NeededEntries::NONE . ' GROUP BY [proposed_by]',
            $mapId,
            EntryState::Proposed->value,
        ) as $row) {
            $counts[(string) $row['proposed_by']] = (int) $row['cnt'];
        }
        return $counts;
    }

    /**
     * Počty položek všech map zdroje podle stavu, akce, druhu návrhu,
     * přítomnosti ve snímku a potřeby (#225 D4) — jeden dotaz pro přehled převodu, tab Mapy
     * i hromadné akce na zdroji.
     *
     * @return array<int, MapCounts> id mapy → počty; mapa bez položek tu není
     */
    public function entryCounts(int $sourceId): array
    {
        $rows = [];
        foreach ($this->db->fetchAll(
            'SELECT e.[map], e.[state], e.[action], e.[proposed_by], e.[present], e.[' . NeededEntries::COLUMN . '], COUNT(*) AS [cnt]'
            . ' FROM [' . self::ENTRIES . '] e JOIN [' . self::MAPS . '] m ON m.[id] = e.[map]'
            . ' WHERE m.[source] = %i'
            . ' GROUP BY e.[map], e.[state], e.[action], e.[proposed_by], e.[present], e.[' . NeededEntries::COLUMN . ']',
            $sourceId,
        ) as $row) {
            $rows[(int) $row['map']][] = $row;
        }
        return array_map(MapCounts::fromRows(...), $rows);
    }

    /**
     * Počty položek map zdroje z poslední obnovy pro průvodce rozsahem
     * (#225 D1): položky přítomné ve snímku a z nich použité v období, pro
     * které mapa statistiku počítala (`periodFrom`, `null` = celá historie).
     * Jeden dotaz; mapa, kterou obnova ještě nezaložila, tu není.
     *
     * @return array<string, array{total: int, used: int, periodFrom: ?string, refreshed: bool}> klíč mapy → počty
     */
    public function usageCounts(int $sourceId): array
    {
        $counts = [];
        foreach ($this->db->fetchAll(
            'SELECT m.[map_id], m.[period_from], m.[refreshed_at], COUNT(e.[id]) AS [total], COALESCE(SUM(e.[used_in_period]), 0) AS [used]'
            . ' FROM [' . self::MAPS . '] m LEFT JOIN [' . self::ENTRIES . '] e ON e.[map] = m.[id] AND e.[present] = 1'
            . ' WHERE m.[source] = %i GROUP BY m.[id], m.[map_id], m.[period_from], m.[refreshed_at]',
            $sourceId,
        ) as $row) {
            $from = $row['period_from'] ?? null;
            $counts[(string) $row['map_id']] = [
                'total' => (int) $row['total'],
                'used' => (int) $row['used'],
                'periodFrom' => match (true) {
                    $from instanceof \DateTimeInterface => $from->format('Y-m-d'),
                    $from === null || $from === '' => null,
                    default => substr((string) $from, 0, 10),
                },
                'refreshed' => ($row['refreshed_at'] ?? null) !== null,
            ];
        }
        return $counts;
    }

    /**
     * Jednorázová úprava dat z doby před D68 (#185): schválení „založit“
     * tehdy záznam v cíli rovnou založilo a položku přepnulo na převod
     * (`action = map`, `proposed_by = create`). Schválené „založit“ má
     * zůstat `create` bez cíle — cíl se dohledá podle původu záznamu.
     *
     * **Po etapě 3a smazat** i s voláním v {@see MapRefresher}: jakmile
     * každý zdroj převodu jednou obnoví mapy, nic už nenajde.
     *
     * @return int počet vrácených položek
     */
    public function revertLegacyCreates(int $mapId): int
    {
        $this->db->execute(
            'UPDATE %n SET [action] = %s, [target_ref] = NULL, [updated] = %dt'
            . ' WHERE [map] = %i AND [action] = %s AND [state] = %s AND [proposed_by] = %s',
            self::ENTRIES,
            EntryAction::Create->value,
            new \DateTimeImmutable(),
            $mapId,
            EntryAction::Map->value,
            EntryState::Approved->value,
            EntryProposer::Create->value,
        );
        return $this->db->getAffectedRows();
    }

    /** @param array<string, mixed> $values sloupce položky (pole se uloží jako JSON) */
    public function insertEntry(int $mapId, string $sourceKey, array $values): int
    {
        $now = new \DateTimeImmutable();
        return $this->db->insertRow(self::ENTRIES, self::encode($values) + [
            'map' => $mapId,
            'source_key' => $sourceKey,
            'created' => $now,
            'updated' => $now,
        ]);
    }

    /** @param array<string, mixed> $values sloupce položky (pole se uloží jako JSON) */
    public function updateEntry(int $entryId, array $values): void
    {
        if ($values === []) {
            return;
        }
        $this->db->updateWhere(
            self::ENTRIES,
            self::encode($values) + ['updated' => new \DateTimeImmutable()],
            '[id] = %i',
            $entryId,
        );
    }

    /**
     * Id položek mapy, jejichž schválený cíl „zmapovat“ v cílové tabulce
     * není (#195 D151, D153) — jeden dotaz na mapu podmínkou
     * {@see TargetTables::targetMissingCondition()} nad aliasem `e`.
     *
     * @param array{0: string, 1: list<mixed>} $condition SQL a parametry podmínky
     * @param EntryProposer|null $proposedBy jen položky s tímto navrhovatelem
     * @return array<int, true> id položky → true
     */
    public function targetMissingIds(int $mapId, array $condition, ?EntryProposer $proposedBy = null): array
    {
        [$sql, $args] = $condition;
        $ids = [];
        foreach ($this->db->fetchAll(
            'SELECT e.[id] FROM [' . self::ENTRIES . '] e WHERE e.[map] = %i'
            . ($proposedBy === null ? '' : ' AND e.[proposed_by] = %s')
            . ' AND ' . $sql,
            ...[$mapId, ...($proposedBy === null ? [] : [$proposedBy->value]), ...$args],
        ) as $row) {
            $ids[(int) $row['id']] = true;
        }
        return $ids;
    }

    /**
     * Položky, které v aktivním snímku chybí — zůstávají v evidenci (D23).
     *
     * @param list<int> $entryIds
     */
    public function markAbsent(array $entryIds): void
    {
        if ($entryIds === []) {
            return;
        }
        $this->db->updateWhere(
            self::ENTRIES,
            ['present' => 0, 'updated' => new \DateTimeImmutable()],
            '[id] IN %in AND [present] = 1',
            $entryIds,
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        foreach (self::JSON_COLUMNS as $column) {
            $value = $row[$column] ?? null;
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                $value = is_array($decoded) ? $decoded : null;
            }
            $row[$column] = is_array($value) ? $value : null;
        }
        return $row;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function encode(array $values): array
    {
        foreach (self::JSON_COLUMNS as $column) {
            if (is_array($values[$column] ?? null)) {
                $values[$column] = json_encode(
                    $values[$column],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                );
            }
        }
        return $values;
    }
}
