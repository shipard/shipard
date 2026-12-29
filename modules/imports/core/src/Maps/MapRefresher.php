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
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Connector\AreaModeProposal;
use Shipard\Module\Imports\Core\Connector\AreaModeSource;
use Shipard\Module\Imports\Core\Connector\AreaModeSourceRules;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Connector\CreateInputRules;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\MapDefinitionRules;
use Shipard\Module\Imports\Core\Connector\PlanScope;
use Shipard\Module\Imports\Core\Connector\SourceArchiveRules;
use Shipard\Module\Imports\Core\Connector\SourceChildrenRules;
use Shipard\Module\Imports\Core\Connector\SourceReferenceRules;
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
 * - **Schválené „stejný kód“, jehož cíl v cílové tabulce už není, se vrací
 *   k rozhodnutí** (#195 D153, {@see ProposalRules::isStaleSameCode()}):
 *   souhlas platil pro záznam, který zmizel — položka dostane návrh jako
 *   nerozhodnutá (sameCode na zmizelý cíl znovu nevznikne, kandidát se
 *   hledá týmž pravidlem). Čtyři výjimky: zamčená oblast, oblast ve
 *   způsobu „výchozí Shipardu“ (cíl doplní až Převést), odvozená rozhodnutí
 *   a fáze `maps` přestavby (`$revertStaleSameCode = false` — po resetu
 *   ještě nejsou výchozí data ani systémové účty; co zbude, ukáže nález
 *   plánu D151). Položky mimo snímek se nevracejí.
 * - Položka, která ve snímku chybí, zůstává s `present = 0` — nemaže se.
 * - Mapa s politikou `skip` se obnovuje také, jen bez návrhů.
 * - **Celá** obnova (bez `$onlyMap`) uloží i návrhy způsobu volitelných
 *   oblastí od konektoru ({@see AreaModeSource}, D82) — oblasti, které
 *   konektor nenavrhl, mají návrh vymazaný. Způsob oblasti se nemění.
 * - **Stejný klíč ve dvou mapách nad jednou cílovou tabulkou je chyba
 *   obnovy** (D93, {@see MapKeyCollision}) — hlídá se dřív, než se cokoli
 *   zapíše: celá obnova porovná hodnoty, které konektor do takových map
 *   dodal, obnova jedné mapy její hodnoty s uloženými položkami ostatních
 *   map nad touž tabulkou (i s položkami mimo snímek).
 * - **Odkazy v hodnotách** (D102, D104) se ukládají, jak je konektor dal;
 *   obnova jen hlídá jejich pravidla ({@see SourceReferenceRules}) — proti
 *   všem mapám, které konektor deklaruje, i při obnově jedné mapy. Porušení
 *   je chyba obnovy a zápis mapy se vrátí.
 * - **Založit v archivu** (D142): příznak hodnoty se ukládá do položky
 *   (`create_archived`) jako ostatní podklady založení — jeho změna je
 *   změna hodnoty, rozhodnutí se nemění. Hodnota s příznakem v mapě nad
 *   tabulkou bez stavu archivu je chyba obnovy ({@see SourceArchiveRules}).
 *
 * Každá mapa se zapisuje ve vlastní transakci; chyba jedné mapy obnovu
 * ukončí a její rozpracovaný zápis vrátí, dříve obnovené mapy zůstávají.
 */
final class MapRefresher
{
    /** Kolik porušení pravidel odkazů chyba obnovy vypíše. */
    private const REFERENCE_VIOLATIONS_SHOWN = 5;

    private readonly RawRegistry $registry;
    private readonly MapStore $store;
    private readonly AreaStore $areas;

    /** Konfigurace zdroje dat — čte se, až když ji některá hodnota potřebuje. */
    private ConfigRuntime|false|null $runtime = null;

    /** @var array<string, bool> cílová tabulka → má stav archivu */
    private array $archives = [];

    /**
     * @param ConversionPlan $plan plán převodu, jak ho vidí zdroj dat — ze
     *        zkompilované konfigurace ({@see ConversionPlan::forDataSource()}),
     *        jinak v něm chybí kroky modulů a jejich mapy by obnova
     *        přeskočila (D125)
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DataSourceConfig $dsConfig,
        private readonly ImportConnectors $connectors,
        private readonly TargetTables $targets,
        private readonly ConversionPlan $plan,
    ) {
        $this->registry = new RawRegistry($db);
        $this->store = new MapStore($db);
        $this->areas = new AreaStore($db);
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
     * @throws \LogicException konektor porušuje pravidla definic map, návrhů
     *         způsobu, závislých záznamů nebo odkazů v hodnotách
     * @param bool $revertStaleSameCode vracet schválená „stejný kód“ bez cíle
     *        k rozhodnutí (D153); fáze `maps` přestavby předá `false`
     * @throws MapKeyCollision stejný klíč ve dvou mapách nad jednou tabulkou (D93)
     */
    public function refresh(SourceCode|string $code, ?string $onlyMap = null, bool $revertStaleSameCode = true): RefreshResult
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

            // Odkazy v hodnotách se hlídají proti všem mapám konektoru —
            // i při obnově jedné mapy.
            $allMaps = [];
            foreach ($connector->maps() as $definition) {
                $allMaps[$definition->id] = $definition;
            }
            // Mapu pro oblast, kterou plán zdroje dat nemá, obnova přeskočí
            // dřív, než cokoli čte nebo zapíše (D125): nezakládá její řádek,
            // neporovnává její klíče a uložené položky nemění.
            $definitions = PlanScope::maps($connector, $this->plan);
            $skipped = PlanScope::skippedMaps($connector, $this->plan);
            usort($definitions, static fn (MapDefinition $a, MapDefinition $b): int => [$a->order, $a->id] <=> [$b->order, $b->id]);
            if ($onlyMap !== null) {
                if (!isset($allMaps[$onlyMap])) {
                    throw new \InvalidArgumentException("Connector '{$kind}' has no map '{$onlyMap}'.");
                }
                $definitions = array_values(array_filter($definitions, static fn (MapDefinition $map): bool => $map->id === $onlyMap));
                $skipped = array_values(array_filter($skipped, static fn (array $map): bool => $map['map'] === $onlyMap));
            }

            // Statistika a návrhy běží nad používaným obdobím; o fiskálních
            // rocích rozhoduje první převáděný rok (#225 D6) — to jsou dvě data.
            $period = ImportPeriod::ofUsage($source, $reader->snapshotAt());
            $convertFrom = SourceScope::ofSource($source)->convertFrom;
            if ($definitions === [] && $onlyMap !== null) {
                // Jediná žádaná mapa je mimo plán — není co obnovit.
                return new RefreshResult(
                    source: $code->code(),
                    snapshotId: $reader->snapshotId(),
                    periodFrom: $period->from,
                    periodTo: $period->to,
                    maps: [],
                    seconds: microtime(true) - $started,
                    skipped: $skipped,
                );
            }
            // Návrh způsobu oblastí (D82) patří jen k celé obnově; pravidla
            // se hlídají dřív, než se cokoli zapíše.
            $modeProposals = $onlyMap === null ? $this->areaModeProposals($kind, $connector, $reader, $period) : null;
            // Kolize klíčů mezi mapami (D93) — také před jakýmkoli zápisem.
            $loaded = $this->valuesOfSharedTables((int) $source['id'], $definitions, $onlyMap !== null, $connector, $reader, $period);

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
                        $convertFrom,
                        $allMaps,
                        $loaded[$definition->id] ?? null,
                        $revertStaleSameCode,
                    ),
                );
            }

            // Které položky převod potřebuje (#225 D4): nové položky, nové
            // odkazy i nové návrhy mění potřebu položek odkazovaných map.
            (new NeededEntries($this->db, $this->plan, $this->connectors))->recompute((int) $source['id']);

            if ($modeProposals !== null) {
                // Jen oblasti plánu zdroje dat — řádek oblasti vypnutého
                // modulu si návrh nechává, jak byl.
                $this->areas->setModeProposals(
                    $modeProposals,
                    array_map(static fn (PlanArea $area): string => $area->id, $this->plan->areas()),
                );
            }

            return new RefreshResult(
                source: $code->code(),
                snapshotId: $reader->snapshotId(),
                periodFrom: $period->from,
                periodTo: $period->to,
                maps: $maps,
                seconds: microtime(true) - $started,
                areaModeProposals: $modeProposals === null ? null : count($modeProposals),
                skipped: $skipped,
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
        // Návrh pro oblast mimo plán zdroje dat se zahodí (D125).
        return PlanScope::modeProposals($proposals, $this->plan);
    }

    /**
     * Hodnoty map, které sdílejí cílovou tabulku s jinou mapou — načtené
     * předem kvůli kontrole společných klíčů (D93); obnova mapy je pak
     * vezme odsud a konektor je nečte podruhé. Mapa s vlastní tabulkou se
     * nenačítá a její hodnoty jdou proudem jako dřív.
     *
     * - celá obnova: mapy konektoru nad stejnou tabulkou mezi sebou,
     * - obnova jedné mapy: její hodnoty proti uloženým položkám ostatních
     *   map zdroje nad touž tabulkou — i položkám mimo snímek, mapa
     *   položky nemaže.
     *
     * @param list<MapDefinition> $definitions obnovované mapy
     * @return array<string, list<SourceValue>> id mapy → hodnoty
     * @throws MapKeyCollision
     */
    private function valuesOfSharedTables(
        int $sourceId,
        array $definitions,
        bool $single,
        ImportConnector $connector,
        RawSnapshotReader $reader,
        ImportPeriod $period,
    ): array {
        $tables = [];
        $keys = [];
        $load = [];
        if ($single) {
            $definition = $definitions[0];
            $stored = $this->store->keysOfOtherMaps($sourceId, $definition->targetTable, $definition->id);
            if ($stored === []) {
                return [];
            }
            $load[] = $definition;
            foreach ($stored as $map => $mapKeys) {
                $tables[$map] = $definition->targetTable;
                $keys[$map] = $mapKeys;
            }
        } else {
            $byTable = [];
            foreach ($definitions as $definition) {
                $byTable[$definition->targetTable][] = $definition;
            }
            foreach ($byTable as $shared) {
                if (count($shared) > 1) {
                    array_push($load, ...$shared);
                }
            }
        }

        $loaded = [];
        foreach ($load as $definition) {
            $values = [];
            $tables[$definition->id] = $definition->targetTable;
            $keys[$definition->id] = [];
            foreach ($connector->sourceValues($definition->id, $reader, $period) as $value) {
                if (!$value instanceof SourceValue) {
                    throw new \LogicException("Map '{$definition->id}': sourceValues() must yield SourceValue objects");
                }
                $values[] = $value;
                $keys[$definition->id][] = $value->key;
            }
            $loaded[$definition->id] = $values;
        }

        $collisions = MapKeyCollisions::find($tables, $keys, $single ? $definitions[0]->id : null);
        if ($collisions !== []) {
            throw new MapKeyCollision($collisions);
        }
        return $loaded;
    }

    /**
     * @param array<string, MapDefinition> $allMaps mapy konektoru podle id
     * @param list<SourceValue>|null $loaded hodnoty načtené předem ({@see valuesOfSharedTables()})
     * @param bool $revertStaleSameCode vracet schválená „stejný kód“ bez cíle k rozhodnutí (D153)
     */
    private function refreshMap(
        int $sourceId,
        string $kind,
        MapDefinition $definition,
        ImportConnector $connector,
        RawSnapshotReader $reader,
        ImportPeriod $period,
        ?string $convertFrom,
        array $allMaps,
        ?array $loaded = null,
        bool $revertStaleSameCode = true,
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
        // Kde se „založit“ nenavrhuje, smí oblast navrhnout jediný záznam
        // pod předponou klíče (#225 D5) — kandidáti jedním dotazem na mapu.
        $prefixes = $policy->proposes() && $area !== null
            ? self::prefixes($this->targets, $area, $this->areas->mode($area->id), $definition->targetTable, $kind, $this->runtime(...))
            : PrefixProposals::none();
        // …a jediný záznam se stejnou hodnotou sloupce (#225 D18).
        $byColumn = $policy->proposes() && $area?->proposeByColumn !== null && !$area->proposesCreate($this->areas->mode($area->id))
            ? ColumnProposals::load($this->targets, $area, $this->areas->mode($area->id), $definition->targetTable, $kind, $this->runtime())
            : ColumnProposals::none();
        // Hodnoty doplněné ručně u odkazujících záznamů (#225 D15) — jen kde
        // prázdný odkaz přestal platit; jedno načtení na mapu.
        $filledIn = $policy->proposes() && $area !== null
            && FilledInProposals::referringAreas($this->plan, $this->areas->mode(...), $area->id) !== []
            ? FilledInProposals::load($this->db, $this->targets, $this->plan, $this->areas->mode(...), $map, $kind, $this->runtime())
            : FilledInProposals::none();
        // O položkách oblasti rozhoduje první převáděný rok (etapa 3b):
        // obnova rozhodnutí zapisuje místo návrhu; zamčené oblasti je nechá.
        $derived = $area !== null && $area->decisions === PlanArea::DECISIONS_FIRST_YEAR;
        $locked = $area !== null && AreaStore::isLocked($this->areas->row($area->id));
        $years = $derived ? array_values($connector->fiscalYears($reader)) : [];
        $decide = $derived && !$locked
            ? static fn (string $key): array => ($policy->proposes()
                ? FirstYearDecisions::decide($key, $years, $convertFrom)
                : Proposal::unmapped())->columns()
            : null;
        // Schválená „stejný kód“ bez cíle se vracejí k rozhodnutí (D153) —
        // ne v zamčené oblasti, ne u odvozených rozhodnutí a ne ve způsobu
        // „výchozí Shipardu“, kde cíl stejného kódu doplní až Převést.
        // Jeden dotaz na mapu, než se cokoli zapíše.
        $stale = $revertStaleSameCode && !$locked && !$derived
            && ($area === null || $this->areas->mode($area->id) !== AreaMode::Standard)
            ? $this->store->targetMissingIds($mapId, $this->targets->targetMissingCondition($definition->targetTable, 'e'), EntryProposer::SameCode)
            : [];
        $created = 0;
        $updated = 0;
        $reverted = 0;
        $seen = [];
        $childKeys = [];
        $byState = [];
        $byAction = [];

        foreach ($loaded ?? $connector->sourceValues($definition->id, $reader, $period) as $value) {
            if (!$value instanceof SourceValue) {
                throw new \LogicException("Map '{$definition->id}': sourceValues() must yield SourceValue objects");
            }
            if (isset($seen[$value->key])) {
                throw new \LogicException("Map '{$definition->id}': source key '{$value->key}' is not unique");
            }
            $seen[$value->key] = true;
            $value = $this->checkChildren($definition, $value, $area, $childKeys);
            $this->checkReferences($definition, $value, $area, $allMaps);
            $this->checkArchive($definition, $value);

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
                // Založit v archivu (D142) — jen s hodnotami pro založení.
                'create_archived' => $createValues !== null && $value->createArchived ? 1 : 0,
            ];
            if ($derived) {
                // Nová položka zamčené oblasti zůstává bez rozhodnutí.
                $values += $decide !== null ? $decide($value->key) : ($entry === null ? Proposal::unmapped()->columns() : []);
            } elseif ($entry === null || !ProposalRules::isDecided($entry) || ProposalRules::isStaleSameCode($entry, isset($stale[(int) $entry['id']]))) {
                // Návrh maže i stopy schválení (`approved_by`, `approved_at`).
                $values += $this->proposal($kind, $definition, $policy, $value, $values['create_values'] !== null, $proposeCreate, $prefixes, $filledIn, $byColumn)->columns();
                if ($entry !== null && isset($stale[(int) $entry['id']])) {
                    $reverted++;
                }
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
            revertedSameCode: $reverted,
        );
    }

    /**
     * Závislé záznamy hodnoty proti plánu a jedinečnost jejich klíčů
     * v tabulce přes celou mapu — z klíče se stane `source_ref` řádku.
     * Řádky tabulky, kterou plán zdroje dat vypustil kvůli modulu, se
     * nejdřív zahodí ({@see PlanScope::children()}, D157).
     *
     * @param array<string, array<string, string>> $childKeys tabulka → klíč
     *        řádku → klíč hodnoty, která ho nese
     * @return SourceValue hodnota bez zahozených řádků — s ní obnova pokračuje
     * @throws \LogicException konektor porušuje kontrakt závislých záznamů
     */
    private function checkChildren(MapDefinition $definition, SourceValue $value, ?PlanArea $area, array &$childKeys): SourceValue
    {
        $value = PlanScope::children($value, $area);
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
        return $value;
    }

    /**
     * Odkazy v hodnotě proti plánu převodu a definicím tabulek (D104).
     *
     * @param array<string, MapDefinition> $allMaps
     * @throws \LogicException konektor porušuje pravidla odkazů — se jménem
     *         mapy a nejvýš {@see REFERENCE_VIOLATIONS_SHOWN} porušeními
     */
    private function checkReferences(MapDefinition $definition, SourceValue $value, ?PlanArea $area, array $allMaps): void
    {
        $violations = [
            ...SourceReferenceRules::violations($value, $area, $this->targets->tables(), $allMaps, $this->plan),
            // Sloupec vstupu založení dává člověk, ne konektor (D127).
            ...CreateInputRules::valueViolations($value, $definition),
        ];
        if ($violations === []) {
            return;
        }
        $more = count($violations) - self::REFERENCE_VIOLATIONS_SHOWN;
        throw new \LogicException(
            "Map '{$definition->id}': " . implode('; ', array_slice($violations, 0, self::REFERENCE_VIOLATIONS_SHOWN))
            . ($more > 0 ? " (+{$more} more)" : ''),
        );
    }

    /**
     * Hodnota „založit v archivu“ jen nad tabulkou se stavem archivu (D142).
     * Sadu stavů říká konfigurace zdroje dat — čte se jednou a jen tehdy,
     * když konektor takovou hodnotu dodá.
     *
     * @throws \LogicException tabulka mapy stav archivu nemá
     */
    private function checkArchive(MapDefinition $definition, SourceValue $value): void
    {
        if (!$value->createArchived) {
            return;
        }
        $table = $definition->targetTable;
        if (!isset($this->archives[$table])) {
            $this->archives[$table] = SourceArchiveRules::tableHasArchive(
                $this->targets->tables()[$table] ?? null,
                $this->runtime(),
            );
        }
        $violations = SourceArchiveRules::violations($value, $table, $this->archives[$table]);
        if ($violations !== []) {
            throw new \LogicException("Map '{$definition->id}': " . implode('; ', $violations));
        }
    }

    /**
     * Zkompilovaná konfigurace zdroje dat — sady stavů cílových tabulek.
     * Čte se jednou a jen tehdy, když ji obnova potřebuje; bez ní (zdroj
     * dat před `ds-upgrade`) platí výchozí stavy archivu a koše.
     */
    private function runtime(): ?ConfigRuntime
    {
        if ($this->runtime === null) {
            try {
                $this->runtime = ConfigRuntime::load($this->dsConfig->getDataSourceDir(), $this->dsConfig->getDefaultLanguage());
            } catch (\Throwable) {
                $this->runtime = false;
            }
        }
        return $this->runtime === false ? null : $this->runtime;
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

    /**
     * Kandidáti návrhu podle předpony — konfigurace (sada stavů cíle) se
     * čte jen u oblasti, která pravidlo má a ve způsobu, kde platí.
     *
     * @param \Closure(): ?ConfigRuntime $config
     */
    private static function prefixes(TargetTables $targets, PlanArea $area, AreaMode $mode, string $table, string $kind, \Closure $config): PrefixProposals
    {
        return $area->proposeByPrefix === null || $area->proposesCreate($mode)
            ? PrefixProposals::none()
            : PrefixProposals::load($targets, $area, $mode, $table, $kind, $config());
    }

    /** @param bool $proposeCreate mapa „založit“ navrhuje a způsob oblasti to dovoluje */
    private function proposal(
        string $kind,
        MapDefinition $definition,
        MapPolicy $policy,
        SourceValue $value,
        bool $hasCreateValues,
        bool $proposeCreate,
        PrefixProposals $prefixes,
        FilledInProposals $filledIn,
        ColumnProposals $byColumn,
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
            // Předpona až po „stejný kód“: přesná shoda má přednost.
            $exists ? null : $prefixes->targetFor($candidate, $value->key),
            $filledIn->targetFor($value->key),
            $exists ? null : $byColumn->targetFor($value->createValues, $value->key),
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
