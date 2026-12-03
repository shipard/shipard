<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaModes;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Connector\AreaModeProposal;
use Shipard\Module\Imports\Core\Connector\AreaModeSource;
use Shipard\Module\Imports\Core\Connector\AreaModeSourceRules;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\MapDefinitionRules;
use Shipard\Module\Imports\Core\Connector\SourceChildrenRules;
use Shipard\Module\Imports\Core\Connector\SourceValue;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Obnova map zdroje převodu (#185 D23, D34, task U5, U6): z aktivního
 * snímku a konektoru založí mapy a jejich položky, aktualizuje popisky
 * a statistiku v převáděném období a položkám bez rozhodnutí přepočítá
 * návrh.
 *
 * - Politika mapy se nastaví jen při založení; pak je to rozhodnutí člověka.
 *   Výjimka: mapa oblasti ve způsobu „nepřevádí se“ má vždy politiku `skip`.
 * - **Rozhodnutí člověka se nepřepisuje** ({@see ProposalRules::isDecided()}).
 *   Výjimka: položkám mapy oblasti s `decisions: "firstYear"` zapisuje
 *   rozhodnutí obnova sama podle prvního převáděného roku
 *   ({@see FirstYearDecisions}) — i položkám mimo snímek a přes dřívější
 *   rozhodnutí člověka. U **zamčené** oblasti se rozhodnutí nemění.
 * - Položka, která ve snímku chybí, zůstává s `present = 0` — nemaže se.
 * - Mapa s politikou `skip` se obnovuje také, jen bez návrhů.
 * - **Celá** obnova (bez `$onlyMap`) uloží i návrhy způsobu volitelných
 *   oblastí od konektoru ({@see AreaModeSource}, D82) — oblasti, které
 *   konektor nenavrhl, mají návrh vymazaný. Způsob oblasti se nemění.
 *
 * Každá mapa se zapisuje ve vlastní transakci; chyba jedné mapy obnovu
 * ukončí a její rozpracovaný zápis vrátí, dříve obnovené mapy zůstávají.
 */
final class MapRefresher
{
    private readonly RawRegistry $registry;
    private readonly MapStore $store;
    private readonly AreaStore $areas;
    private readonly ConversionPlan $plan;

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DataSourceConfig $dsConfig,
        private readonly ImportConnectors $connectors,
        private readonly TargetTables $targets,
        ?ConversionPlan $plan = null,
    ) {
        $this->registry = new RawRegistry($db);
        $this->store = new MapStore($db);
        $this->areas = new AreaStore($db);
        // Pravidlům map stačí id a tabulky oblastí — bez předaného plánu
        // se čte plán zdroje dat s anglickými názvy.
        $this->plan = $plan ?? ConversionPlan::forDataSource(null, $dsConfig);
    }

    /**
     * Produkční zapojení: konektory z konfigurace zdroje dat, definice
     * tabulek od volajícího, jinak z modulů.
     *
     * @param array<string, TableDefinition>|null $tables
     */
    public static function forDataSource(
        DataSourceConnection $db,
        DataSourceConfig $dsConfig,
        ?ConfigRuntime $config,
        ?array $tables = null,
    ): self {
        return new self(
            $db,
            $dsConfig,
            ImportConnectors::fromConfig($config),
            TargetTables::forDataSource($db, $dsConfig, $tables),
            ConversionPlan::forDataSource($config, $dsConfig),
        );
    }

    /**
     * @param string|null $onlyMap jen tato mapa konektoru
     * @throws RawSnapshotUnavailable zdroj neexistuje nebo nemá aktivní snímek
     * @throws ConnectorMissing druh zdroje nemá ve zdroji dat konektor
     * @throws \InvalidArgumentException neznámá mapa nebo neplatný kód zdroje
     * @throws \LogicException konektor porušuje pravidla definic map nebo návrhů způsobu
     */
    public function refresh(SourceCode|string $code, ?string $onlyMap = null): RefreshResult
    {
        $started = microtime(true);
        $code = is_string($code) ? SourceCode::parse($code) : $code;

        $reader = RawSnapshotReader::forSource($this->db, $this->dsConfig, $code);
        try {
            $source = $this->registry->findSource($code);
            if ($source === null) {
                throw new RawSnapshotUnavailable("Raw layer has no source {$code}.");
            }
            $kind = (string) $source['source_kind'];
            $connector = $this->connectors->get($kind) ?? throw ConnectorMissing::forKind($kind);

            $violations = MapDefinitionRules::violations($kind, $connector, $this->targets->tables(), $this->plan);
            if ($violations !== []) {
                throw new \LogicException(implode('; ', $violations));
            }

            $definitions = $connector->maps();
            usort($definitions, static fn (MapDefinition $a, MapDefinition $b): int => [$a->order, $a->id] <=> [$b->order, $b->id]);
            if ($onlyMap !== null) {
                $definitions = array_values(array_filter($definitions, static fn (MapDefinition $map): bool => $map->id === $onlyMap));
                if ($definitions === []) {
                    throw new \InvalidArgumentException("Connector '{$kind}' has no map '{$onlyMap}'.");
                }
            }

            $period = ImportPeriod::ofSource($source, $reader->snapshotAt());
            // Návrh způsobu oblastí (D82) patří jen k celé obnově; pravidla
            // se hlídají dřív, než se cokoli zapíše.
            $modeProposals = $onlyMap === null ? $this->areaModeProposals($kind, $connector, $reader, $period) : null;

            $maps = [];
            foreach ($definitions as $definition) {
                $maps[] = NestedTransaction::run(
                    $this->db->getDibiConnection(),
                    fn (): MapRefreshResult => $this->refreshMap(
                        (int) $source['id'],
                        $kind,
                        $definition,
                        $connector,
                        $reader,
                        $period,
                        $period->from,
                    ),
                );
            }

            if ($modeProposals !== null) {
                $this->areas->setModeProposals($modeProposals);
            }

            return new RefreshResult(
                source: $code->code(),
                snapshotId: $reader->snapshotId(),
                periodFrom: $period->from,
                periodTo: $period->to,
                maps: $maps,
                seconds: microtime(true) - $started,
                areaModeProposals: $modeProposals === null ? null : count($modeProposals),
            );
        } finally {
            $reader->disconnect();
        }
    }

    /**
     * Návrhy způsobu oblastí od konektoru; konektor bez rozhraní nenavrhuje
     * nic — a dřívější návrhy se tím vymažou.
     *
     * @return list<AreaModeProposal>
     * @throws \LogicException návrhy porušují `AreaModeSourceRules`
     */
    private function areaModeProposals(string $kind, ImportConnector $connector, RawSnapshotReader $reader, ImportPeriod $period): array
    {
        if (!$connector instanceof AreaModeSource) {
            return [];
        }
        $proposals = $connector->areaModeProposals($reader, $period);
        $mapAreas = array_map(static fn (MapDefinition $map): string => $map->areaId(), $connector->maps());
        $violations = AreaModeSourceRules::violations($kind, $proposals, $this->plan, $mapAreas);
        if ($violations !== []) {
            throw new \LogicException(implode('; ', $violations));
        }
        return $proposals;
    }

    private function refreshMap(
        int $sourceId,
        string $kind,
        MapDefinition $definition,
        ImportConnector $connector,
        RawSnapshotReader $reader,
        ImportPeriod $period,
        ?string $convertFrom,
    ): MapRefreshResult {
        $map = $this->store->ensureMap($sourceId, $definition);
        $mapId = (int) $map['id'];
        $policy = MapPolicy::tryFrom((string) $map['policy']) ?? MapPolicy::Block;
        // Oblast, která se nepřevádí, drží politiku mapy `skip` (D67) —
        // i u mapy založené až po volbě způsobu. Opačným směrem politiku
        // vrací jen změna způsobu ({@see AreaModes}).
        if ($policy !== MapPolicy::Skip && $this->areas->mode($definition->areaId()) === AreaMode::Skip) {
            $policy = MapPolicy::Skip;
            $this->store->setPolicy($mapId, $policy);
        }
        // Jednorázová úprava (D68): dřívější schválení „založit“ položku
        // přepnulo na převod na založený záznam. Po etapě 3a jde smazat.
        $this->store->revertLegacyCreates($mapId);
        $existing = $this->store->entriesOf($mapId);

        $area = $this->plan->area($definition->areaId());
        // V oblasti, kterou převod nestaví (ručně, výchozí Shipardu), se
        // „založit“ nenavrhuje (D86) — ve výchozích datech o vlastním
        // záznamu rozhoduje člověk (D91).
        $proposeCreate = $definition->proposeCreate
            && ($area === null || $area->proposesCreate($this->areas->mode($area->id)));
        // O položkách oblasti rozhoduje první převáděný rok (etapa 3b):
        // obnova rozhodnutí zapisuje místo návrhu; zamčené oblasti je nechá.
        $derived = $area !== null && $area->decisions === PlanArea::DECISIONS_FIRST_YEAR;
        $years = $derived ? array_values($connector->fiscalYears($reader)) : [];
        $decide = $derived && !AreaStore::isLocked($this->areas->row($area->id))
            ? static fn (string $key): array => ($policy->proposes()
                ? FirstYearDecisions::decide($key, $years, $convertFrom)
                : Proposal::unmapped())->columns()
            : null;
        $created = 0;
        $updated = 0;
        $seen = [];
        $childKeys = [];
        $byState = [];
        $byAction = [];

        foreach ($connector->sourceValues($definition->id, $reader, $period) as $value) {
            if (!$value instanceof SourceValue) {
                throw new \LogicException("Map '{$definition->id}': sourceValues() must yield SourceValue objects");
            }
            if (isset($seen[$value->key])) {
                throw new \LogicException("Map '{$definition->id}': source key '{$value->key}' is not unique");
            }
            $seen[$value->key] = true;
            $this->checkChildren($definition, $value, $area, $childKeys);

            $entry = $existing[$value->key] ?? null;
            $createValues = $definition->canCreate && $value->createValues !== null && $value->createValues !== []
                ? $value->createValues
                : null;
            $values = [
                'source_label' => mb_substr($value->label, 0, 250),
                'stats' => $value->stats->toArray(),
                'used_in_period' => $value->stats->usedInPeriod() ? 1 : 0,
                'present' => 1,
                'same_code_candidate' => $value->sameCodeCandidate,
                'create_values' => $createValues,
                // Závislé záznamy jdou jen s nadřazeným (etapa 3b); tabulku
                // bez řádků položka nenese — druhá obnova nic nezapíše.
                'create_children' => $createValues !== null ? self::children($value) : null,
                'create_blocked' => $definition->canCreate && $value->createBlocked !== null
                    ? mb_substr(trim($value->createBlocked), 0, 200)
                    : null,
            ];
            if ($derived) {
                // Nová položka zamčené oblasti zůstává bez rozhodnutí.
                $values += $decide !== null ? $decide($value->key) : ($entry === null ? Proposal::unmapped()->columns() : []);
            } elseif ($entry === null || !ProposalRules::isDecided($entry)) {
                $values += $this->proposal($kind, $definition, $policy, $value, $values['create_values'] !== null, $proposeCreate)->columns();
            }

            if ($entry === null) {
                $this->store->insertEntry($mapId, $value->key, $values);
                $created++;
            } else {
                $this->store->updateEntry((int) $entry['id'], self::changed($entry, $values));
                $updated++;
            }
            $final = $values + ($entry ?? []);
            self::count($byState, (string) ($final['state'] ?? EntryState::Unmapped->value));
            self::count($byAction, (string) ($final['action'] ?? '') ?: 'none');
        }

        $absent = [];
        foreach ($existing as $key => $entry) {
            if (isset($seen[$key])) {
                continue;
            }
            $absent[] = (int) $entry['id'];
            if ($decide !== null) {
                // Odvozené rozhodnutí platí i pro položku mimo snímek.
                $decision = $decide((string) $key);
                $this->store->updateEntry((int) $entry['id'], self::changed($entry, $decision));
                $entry = $decision + $entry;
            }
            self::count($byState, (string) $entry['state']);
            self::count($byAction, (string) ($entry['action'] ?? '') ?: 'none');
        }
        $this->store->markAbsent($absent);
        $this->store->markRefreshed($mapId, $period->from);

        return new MapRefreshResult(
            mapId: $definition->id,
            targetTable: $definition->targetTable,
            policy: $policy->value,
            created: $created,
            updated: $updated,
            vanished: count($absent),
            byState: $byState,
            byAction: $byAction,
        );
    }

    /**
     * Závislé záznamy hodnoty proti plánu a jedinečnost jejich klíčů
     * v tabulce přes celou mapu — z klíče se stane `source_ref` řádku.
     *
     * @param array<string, array<string, string>> $childKeys tabulka → klíč
     *        řádku → klíč hodnoty, která ho nese
     * @throws \LogicException konektor porušuje kontrakt závislých záznamů
     */
    private function checkChildren(MapDefinition $definition, SourceValue $value, ?PlanArea $area, array &$childKeys): void
    {
        $violations = SourceChildrenRules::violations($value, $area, $this->targets->tables());
        if ($violations !== []) {
            throw new \LogicException("Map '{$definition->id}': " . implode('; ', $violations));
        }
        foreach ($value->createChildren ?? [] as $table => $rows) {
            foreach ($rows as $row) {
                $other = $childKeys[$table][$row['key']] ?? null;
                if ($other !== null) {
                    throw new \LogicException(
                        "Map '{$definition->id}': key '{$row['key']}' of '{$table}' is not unique (source values '{$other}' and '{$value->key}')",
                    );
                }
                $childKeys[$table][$row['key']] = $value->key;
            }
        }
    }

    /**
     * Závislé záznamy v podobě pro uložení: jen tabulky s řádky, řádek
     * jako `{key, values}`.
     *
     * @return array<string, list<array{key: string, values: array<string, mixed>}>>|null
     */
    private static function children(SourceValue $value): ?array
    {
        $children = [];
        foreach ($value->createChildren ?? [] as $table => $rows) {
            if ($rows === []) {
                continue;
            }
            $children[$table] = array_map(
                static fn (array $row): array => ['key' => $row['key'], 'values' => $row['values']],
                $rows,
            );
        }
        return $children === [] ? null : $children;
    }

    /** @param bool $proposeCreate mapa „založit“ navrhuje a způsob oblasti to dovoluje */
    private function proposal(
        string $kind,
        MapDefinition $definition,
        MapPolicy $policy,
        SourceValue $value,
        bool $hasCreateValues,
        bool $proposeCreate,
    ): Proposal
    {
        $used = $value->stats->usedInPeriod();
        $candidate = $value->sameCodeCandidate;
        // Do cíle se dotazuje jen tehdy, když na odpovědi návrh závisí —
        // u nepoužité hodnoty jen v mapě bez návrhu „nepoužito“.
        // Řádek založený převodníkem z téže hodnoty kandidát není (D68).
        $exists = $policy->proposes() && ($used || !$definition->proposeUnused) && $candidate !== null
            && $this->targets->candidateExists($definition->targetTable, $candidate, $kind, $value->key);

        return ProposalRules::propose(
            $policy,
            $proposeCreate,
            $used,
            $candidate,
            $exists,
            $hasCreateValues,
            $definition->proposeUnused,
        );
    }

    /**
     * Sloupce, které se proti uložené položce opravdu mění — druhá obnova
     * nad stejným snímkem nic nezapisuje.
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function changed(array $entry, array $values): array
    {
        $changed = [];
        foreach ($values as $column => $value) {
            $current = $entry[$column] ?? null;
            $same = is_array($value) || is_array($current)
                ? $value == $current
                : self::scalar($value) === self::scalar($current);
            if (!$same) {
                $changed[$column] = $value;
            }
        }
        return $changed;
    }

    private static function scalar(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : (string) $value;
    }

    /** @param array<string, int> $counts */
    private static function count(array &$counts, string $key): void
    {
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }
}
