<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\RecordLineage;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Texts;

/**
 * Rozhodnutí člověka o položce mapy (#185 D23, D35, task U7): schválit
 * návrh, nepřevádět, vrátit k návrhu. Sdílí je akce na položce i hromadná
 * schválení na mapě. Co tu vznikne, obnova map už nepřepíše.
 *
 * **Rozhodnutí do cíle nezapisuje** (D68): schválené „založit“ zůstává
 * `action = create` bez `target_ref` a záznam v cíli vznikne až akcí
 * Převést ({@see \Shipard\Module\Imports\Core\Areas\AreaDiff}).
 *
 * **Vstupy založení** (D127): „založit“ na mapě se vstupy jde schválit, jen
 * když položka má všechny povinné ({@see CreateInputs}) — definici mapy
 * dává konektor zdroje. Bez konektoru vstupy ověřit nejdou a „založit“ se
 * neschválí. „Nepřevádět“ a zrušení rozhodnutí vstupy mažou.
 *
 * **Potřeba položek** (#225 D4): rozhodnutí položky mapy, jejíž oblast
 * odkazuje na jiné oblasti, mění, které položky odkazovaných map převod
 * potřebuje — po každém rozhodnutí je přepočítá {@see NeededEntries}.
 * Hromadné rozhodování obal do {@see deferNeed()}, přepočet pak běží
 * jednou na konci.
 */
final class EntryDecisions
{
    private readonly MapStore $store;
    private readonly ConversionPlan $plan;
    private readonly ImportConnectors $connectors;
    private readonly NeededEntries $needs;
    /** Odložený přepočet potřeby: `null` = hned, jinak zdroje převodu, které na něj čekají. */
    private ?array $deferred = null;
    private ?KeyConflicts $keyConflicts = null;

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly TargetTables $targets,
        private readonly ?ConfigRuntime $config = null,
        ?ConversionPlan $plan = null,
        ?ImportConnectors $connectors = null,
    ) {
        $this->store = new MapStore($db);
        // Pravidlu „jen ke čtení“ stačí oblasti plánu podle id.
        $this->plan = $plan ?? ConversionPlan::fromConfig($config);
        $this->connectors = $connectors ?? ImportConnectors::fromConfig($config);
        $this->needs = new NeededEntries($db, $this->plan, $this->connectors);
    }

    /**
     * Provede víc rozhodnutí a potřebu položek přepočítá jednou na konci —
     * i když práce skončí výjimkou (co se stihlo rozhodnout, platí).
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function deferNeed(callable $work): mixed
    {
        if ($this->deferred !== null) {
            return $work();
        }
        $this->deferred = [];
        try {
            return $work();
        } finally {
            $sources = array_keys($this->deferred);
            $this->deferred = null;
            foreach ($sources as $sourceId) {
                $this->needs->recompute((int) $sourceId);
            }
        }
    }

    /**
     * Po rozhodnutí položky: má-li oblast její mapy odkazy do jiných
     * oblastí (nebo do sebe — strom), přepočítá potřebu položek zdroje.
     *
     * @param array<string, mixed> $entry
     */
    private function decided(array $entry): void
    {
        $map = $this->store->map((int) ($entry['map'] ?? 0));
        $area = $map === null ? null : $this->plan->area((string) ($map['area'] ?? ''));
        if ($area === null || ($area->references === [] && $area->treeColumn === null)) {
            return;
        }
        $sourceId = (int) $map['source'];
        if ($this->deferred !== null) {
            $this->deferred[$sourceId] = true;
            return;
        }
        $this->needs->recompute($sourceId);
    }

    /**
     * Schválí navrženou položku. U akce „založit“ jen ověří, že položku
     * založit půjde (konektor dodal hodnoty a klíč se vejde do původu
     * záznamu) — v cíli nic nevzniká.
     *
     * @param array<string, mixed> $entry položka z {@see MapStore::entry()}
     * @param array<string, mixed> $map řádek mapy
     * @return array{action: string, target: ?string} co se schválilo
     * @throws DecisionRefused
     */
    public function approve(array $entry, array $map, ?int $userId): array
    {
        $this->refuseLocked($entry);
        $action = EntryAction::tryFrom((string) ($entry['action'] ?? ''));
        if ((string) $entry['state'] !== EntryState::Proposed->value || $action === null) {
            throw new DecisionRefused(Texts::t($this->config, 'approve.notProposed', 'The entry has no proposal to approve.'));
        }
        $table = (string) $map['target_table'];
        $approved = [
            'state' => EntryState::Approved->value,
            'approved_by' => $userId,
            'approved_at' => new \DateTimeImmutable(),
        ];

        if ($action === EntryAction::Create) {
            if (!$this->store->allowsCreate((int) ($entry['map'] ?? 0), $this->plan)) {
                throw new DecisionRefused(self::notBuiltText($this->config));
            }
            $problem = self::createProblem($entry);
            if ($problem !== null) {
                throw new DecisionRefused(Texts::t($this->config, ...$problem));
            }
            $this->refuseInputs($entry, $map);
            $this->store->updateEntry((int) $entry['id'], $approved + ['target_ref' => null]);
            $this->decided($entry);
            return ['action' => $action->value, 'target' => null];
        }

        $ref = null;
        if ($action === EntryAction::Map) {
            $ref = (string) ($entry['target_ref'] ?? '');
            if ($ref === '' || $this->targets->refProblem($table, $ref) !== null) {
                throw new DecisionRefused(Texts::t(
                    $this->config,
                    'approve.targetMissing',
                    'The target {target} does not exist in the data source.',
                    ['target' => $ref === '' ? '–' : $ref],
                ));
            }
        }
        $this->store->updateEntry((int) $entry['id'], $approved);
        $this->decided($entry);
        return ['action' => $action->value, 'target' => $ref];
    }

    /**
     * Vstupy založení položky (D127): chybějící povinný vstup, hodnota,
     * která neplatí, nebo konektor, bez kterého je nejde ověřit.
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $map
     * @throws DecisionRefused {@see InputsMissing} u chybějícího povinného vstupu
     */
    private function refuseInputs(array $entry, array $map): void
    {
        $definition = $this->definitionOf($map);
        if ($definition === null) {
            throw new DecisionRefused(self::noConnectorText($this->config));
        }
        if ($definition->createInputs === []) {
            return;
        }
        $inputs = CreateInputs::stored($entry);
        $missing = CreateInputs::missing($definition, $inputs);
        if ($missing !== []) {
            throw new InputsMissing(
                Texts::t(
                    $this->config,
                    'create.inputMissing',
                    'Fill in {columns} in the entry — the record cannot be created without it.',
                    ['columns' => $this->columnNames($definition, $missing)],
                ),
                $missing,
            );
        }
        $problems = CreateInputs::problems($definition, $inputs, $this->targets, $this->config);
        if ($problems !== []) {
            throw new DecisionRefused(Texts::t(
                $this->config,
                'create.inputInvalid',
                'The value of {columns} is not valid any more — correct it in the entry.',
                ['columns' => $this->columnNames($definition, array_keys($problems))],
            ));
        }
    }

    /**
     * Definice mapy od konektoru zdroje; `null` = konektor není k dispozici
     * nebo mapu už nemá.
     *
     * @param array<string, mixed> $map řádek mapy
     */
    public function definitionOf(array $map): ?MapDefinition
    {
        $kind = $this->store->sourceKindOf((int) ($map['id'] ?? 0));
        return $kind === null ? null : $this->connectors->map($kind, (string) ($map['map_id'] ?? ''));
    }

    /**
     * Sloupce cílové tabulky slovy — pro hlášku i souhrn hromadného schválení.
     *
     * @param list<string> $columns
     */
    public function columnNames(MapDefinition $definition, array $columns): string
    {
        $tables = $this->targets->tables();
        return implode(', ', array_map(
            static fn (string $column): string => ConvertTelling::columnName($tables, $definition->targetTable, $column),
            $columns,
        ));
    }

    /** Proč „založit“ nejde bez konektoru zdroje — jedna věta pro akce. */
    public static function noConnectorText(?ConfigRuntime $config): string
    {
        return Texts::t(
            $config,
            'create.noConnector',
            'The connector of the import source is not available, so the record cannot be created — map the entry to an existing record, or do not convert it.',
        );
    }

    /**
     * Položky mapy zamčené oblasti (Hotovo, #185 D67) a mapy, o jejíchž
     * položkách rozhoduje plán převodu (etapa 3b), jdou jen číst.
     *
     * @param array<string, mixed> $entry
     * @throws DecisionRefused
     */
    private function refuseLocked(array $entry): void
    {
        $reason = $this->store->readOnlyReason((int) ($entry['map'] ?? 0), $this->plan);
        if ($reason !== null) {
            throw new DecisionRefused(self::readOnlyText($this->config, $reason));
        }
    }

    /** Proč položku zamčené oblasti nejde měnit — jedna věta pro akce i formulář. */
    public static function lockedText(?ConfigRuntime $config): string
    {
        return Texts::t($config, 'entry.locked', 'The area of this map is marked as done — its entries are read-only. Unlock the area to change the decisions.');
    }

    /** Proč o položce nerozhoduje člověk — jedna věta pro akce i formulář. */
    public static function derivedText(?ConfigRuntime $config): string
    {
        return Texts::t($config, 'entry.derived', 'The first converted year decides which years are converted (action Change the selection).');
    }

    /**
     * Proč „založit“ nejde v oblasti plněné ručně (#185 D86, D91) — jedna
     * věta pro akce; formulář položky ji říká česky sám
     * ({@see MapEntryDocument}).
     */
    public static function notBuiltText(?ConfigRuntime $config): string
    {
        return Texts::t(
            $config,
            'create.notBuilt',
            'Nothing is created in an area filled manually — map the entry to an existing record, or do not convert it.',
        );
    }

    /** @param string $reason důvod z {@see MapStore::readOnlyReason()} */
    public static function readOnlyText(?ConfigRuntime $config, string $reason): string
    {
        return $reason === MapStore::READ_ONLY_DERIVED ? self::derivedText($config) : self::lockedText($config);
    }

    /**
     * „Zmapovat“ na záznam, který vybral člověk (#225 D9) — rozhodnutí bez
     * ohledu na návrh, rovnou schválené. Cíl je reference `@klíč`, nikdy
     * id (D29): rozhodnutí musí přežít přestavbu zdroje dat.
     *
     * @param array<string, mixed> $entry položka z {@see MapStore::entry()}
     * @param array<string, mixed> $map řádek mapy
     * @param string $ref reference `@klíč` do cílové tabulky mapy
     * @throws DecisionRefused oblast je jen ke čtení, nebo cíl neexistuje
     */
    public function mapTo(array $entry, array $map, string $ref, ?int $userId): void
    {
        $this->refuseLocked($entry);
        if ($ref === '' || $this->targets->refProblem((string) $map['target_table'], $ref) !== null) {
            throw new DecisionRefused(Texts::t(
                $this->config,
                'approve.targetMissing',
                'The target {target} does not exist in the data source.',
                ['target' => $ref === '' ? '–' : $ref],
            ));
        }
        // Výběr téhož cíle, jaký návrh dal, je schválení návrhu — navrhovatel zůstává.
        $proposed = (string) ($entry['action'] ?? '') === EntryAction::Map->value && (string) ($entry['target_ref'] ?? '') === $ref;
        $this->store->updateEntry((int) $entry['id'], [
            'action' => EntryAction::Map->value,
            'target_ref' => $ref,
            CreateInputs::COLUMN => null,
            MapStore::CREATE_KEY => null,
            'state' => EntryState::Approved->value,
            'approved_by' => $userId,
            'approved_at' => new \DateTimeImmutable(),
        ] + ($proposed ? [] : ['proposed_by' => EntryProposer::User->value, 'reason' => null]));
        $this->decided($entry);
    }

    /**
     * „Založit“, které vybral člověk (#225 D13) — rozhodnutí bez ohledu na
     * návrh, rovnou schválené: položka se v cíli založí jako vlastní
     * záznam místo zmapování na existující. Záznam vznikne až akcí Převést
     * (D68).
     *
     * @param array<string, mixed> $entry položka z {@see MapStore::entry()}
     * @param array<string, mixed> $map řádek mapy
     * @throws DecisionRefused oblast je jen ke čtení, v oblasti se z mapy
     *         nezakládá, nebo položku založit nejde (konektor nedal hodnoty,
     *         založení blokuje, chybí povinný vstup)
     */
    public function create(array $entry, array $map, ?int $userId): void
    {
        $this->refuseLocked($entry);
        if (!$this->store->allowsCreate((int) ($entry['map'] ?? 0), $this->plan)) {
            throw new DecisionRefused(self::notBuiltText($this->config));
        }
        $problem = self::createProblem($entry);
        if ($problem !== null) {
            throw new DecisionRefused(Texts::t($this->config, ...$problem));
        }
        $this->refuseInputs($entry, $map);
        // „Založit“, které návrh dal, je schválení návrhu — navrhovatel zůstává.
        $proposed = (string) ($entry['action'] ?? '') === EntryAction::Create->value;
        $this->store->updateEntry((int) $entry['id'], [
            'action' => EntryAction::Create->value,
            'target_ref' => null,
            'state' => EntryState::Approved->value,
            'approved_by' => $userId,
            'approved_at' => new \DateTimeImmutable(),
        ] + ($proposed ? [] : ['proposed_by' => EntryProposer::User->value, 'reason' => null]));
        $this->decided($entry);
    }

    /**
     * Záznam schváleného „založit“ se založí **pod jiným klíčem** (#225
     * D12) — řešení konfliktu klíče. Klíč je rozhodnutí člověka: uloží se
     * k položce, obnova map ho nemění a přestavba ho zachová. Položka
     * zůstává „založit“; odkazy z jiných map vedou přes položku, ne klíč.
     *
     * @param array<string, mixed> $entry položka z {@see MapStore::entry()}
     * @param array<string, mixed> $map řádek mapy
     * @return string uložený klíč
     * @throws DecisionRefused oblast je jen ke čtení nebo klíč měnit
     *         nedovoluje, položka není schválené „založit“, klíč není volný
     */
    public function renameKey(array $entry, array $map, string $key, ?int $userId): string
    {
        $this->refuseLocked($entry);
        $conflicts = $this->keyConflicts();
        if (!$conflicts->renamable($map)) {
            throw new DecisionRefused(Texts::t(
                $this->config,
                'conflict.renameNotAllowed',
                'Records of this area cannot be created under another key — map the entry to an existing record, or do not convert it.',
            ));
        }
        if ((string) ($entry['state'] ?? '') !== EntryState::Approved->value || (string) ($entry['action'] ?? '') !== EntryAction::Create->value) {
            throw new DecisionRefused(Texts::t(
                $this->config,
                'conflict.notCreate',
                'Only an entry approved to be created can get another key.',
            ));
        }
        $problem = $conflicts->problem($map, $key, (int) $entry['id']);
        if ($problem !== null) {
            throw new DecisionRefused($conflicts->problemText($map, $problem, $key));
        }
        $key = trim($key);
        $this->store->updateEntry((int) $entry['id'], [
            MapStore::CREATE_KEY => $key,
            'approved_by' => $userId,
            'approved_at' => new \DateTimeImmutable(),
        ]);
        // Rozhodnutí zůstává „založit“ — potřeba položek jiných map se nemění.
        return $key;
    }

    /** Konflikty klíče a volný klíč nad týmž plánem a konektory. */
    public function keyConflicts(): KeyConflicts
    {
        return $this->keyConflicts ??= new KeyConflicts($this->db, $this->targets, $this->plan, $this->connectors, $this->config);
    }

    /**
     * „Nepřevádět“ — rozhodnutí člověka bez ohledu na návrh.
     *
     * @param array<string, mixed> $entry
     */
    public function skip(array $entry, ?int $userId): void
    {
        $this->refuseLocked($entry);
        $this->store->updateEntry((int) $entry['id'], [
            'action' => EntryAction::Skip->value,
            'target_ref' => null,
            CreateInputs::COLUMN => null,
            MapStore::CREATE_KEY => null,
            'state' => EntryState::Approved->value,
            'proposed_by' => EntryProposer::User->value,
            'reason' => null,
            'approved_by' => $userId,
            'approved_at' => new \DateTimeImmutable(),
        ]);
        $this->decided($entry);
    }

    /**
     * Zruší rozhodnutí: položka dostane návrh, jaký by jí dala obnova map
     * (pravidla U6 nad statistikou a kandidátem z poslední obnovy).
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $map
     * @param MapDefinition|null $definition definice mapy; bez konektoru se „založit“ nenavrhuje
     */
    public function reset(array $entry, array $map, ?MapDefinition $definition): Proposal
    {
        $this->refuseLocked($entry);
        $policy = MapPolicy::tryFrom((string) $map['policy']) ?? MapPolicy::Block;
        $used = (int) ($entry['used_in_period'] ?? 0) === 1;
        $candidate = $entry['same_code_candidate'] ?? null;
        $candidate = is_string($candidate) && $candidate !== '' ? $candidate : null;
        $proposeUnused = $definition?->proposeUnused ?? true;
        // Řádek, který převodník založil z téže položky, kandidát není —
        // návrh „převést na vlastní řádek“ by Převést vzápětí archivovalo.
        $exists = $policy->proposes() && ($used || !$proposeUnused) && $candidate !== null
            && $this->targets->candidateExists(
                (string) $map['target_table'],
                $candidate,
                $this->store->sourceKindOf((int) $map['id']),
                (string) ($entry['source_key'] ?? ''),
            );

        // Jediný záznam pod předponou klíče (#225 D5) — totéž pravidlo jako obnova map.
        $area = $this->plan->area((string) ($map['area'] ?? ''));
        $prefixTarget = !$policy->proposes() || $exists || $area === null ? null : PrefixProposals::load(
            $this->targets,
            $area,
            (new AreaStore($this->db))->mode($area->id),
            (string) $map['target_table'],
            $this->store->sourceKindOf((int) $map['id']),
            $this->config,
        )->targetFor($candidate, (string) ($entry['source_key'] ?? ''));

        $proposal = ProposalRules::propose(
            $policy,
            // V oblasti, kterou převod nestaví, se „založit“ nenavrhuje (D86, D91).
            ($definition?->proposeCreate ?? false) && $this->store->proposesCreate((int) $map['id'], $this->plan),
            $used,
            $candidate,
            $exists,
            is_array($entry['create_values'] ?? null) && $entry['create_values'] !== [],
            $proposeUnused,
            $prefixTarget,
            // Hodnota doplněná u odkazujících záznamů (#225 D15) — totéž pravidlo jako obnova map.
            !$policy->proposes() || $area === null || $exists ? null : FilledInProposals::load(
                $this->db,
                $this->targets,
                $this->plan,
                (new AreaStore($this->db))->mode(...),
                $map,
                (string) $this->store->sourceKindOf((int) $map['id']),
                $this->config,
            )->targetFor((string) ($entry['source_key'] ?? '')),
            // Jediný záznam se stejnou hodnotou sloupce (#225 D18) — totéž pravidlo jako obnova map.
            !$policy->proposes() || $exists || $area?->proposeByColumn === null ? null : ColumnProposals::load(
                $this->targets,
                $area,
                (new AreaStore($this->db))->mode($area->id),
                (string) $map['target_table'],
                $this->store->sourceKindOf((int) $map['id']),
                $this->config,
            )->targetFor(is_array($entry['create_values'] ?? null) ? $entry['create_values'] : null, (string) ($entry['source_key'] ?? '')),
        );
        // Vstupy založení i klíč od člověka patřily ke zrušenému rozhodnutí (D127, #225 D12).
        $this->store->updateEntry((int) $entry['id'], $proposal->columns() + [CreateInputs::COLUMN => null, MapStore::CREATE_KEY => null]);
        $this->decided($entry);
        return $proposal;
    }

    /**
     * Proč položku nejde založit v cíli: konektor k ní nedodal hodnoty,
     * nebo se její klíč nevejde do původu záznamu (D70).
     *
     * @param array<string, mixed> $entry
     * @return array{string, string, array<string, scalar>}|null klíč textu, anglický text a parametry
     */
    public static function createProblem(array $entry): ?array
    {
        $values = $entry['create_values'] ?? null;
        $values = is_string($values) ? json_decode($values, true) : $values;
        if (!is_array($values) || $values === []) {
            return ['create.noValues', 'The connector gave no values to create the record from.', []];
        }
        $key = (string) ($entry['source_key'] ?? '');
        if ($key === '' || strlen($key) > RecordLineage::REF_LENGTH) {
            return [
                'create.keyTooLong',
                'The source key {key} cannot be stored as the record lineage — it must have 1 to {max} characters.',
                ['key' => $key === '' ? '–' : $key, 'max' => RecordLineage::REF_LENGTH],
            ];
        }
        return null;
    }
}
