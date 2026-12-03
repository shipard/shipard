<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\RecordLineage;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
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
 */
final class EntryDecisions
{
    private readonly MapStore $store;
    private readonly ConversionPlan $plan;

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly TargetTables $targets,
        private readonly ?ConfigRuntime $config = null,
        ?ConversionPlan $plan = null,
    ) {
        $this->store = new MapStore($db);
        // Pravidlu „jen ke čtení“ stačí oblasti plánu podle id.
        $this->plan = $plan ?? ConversionPlan::fromConfig($config);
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
            if (!$this->store->createsFromMap((int) ($entry['map'] ?? 0), $this->plan)) {
                throw new DecisionRefused(self::notBuiltText($this->config));
            }
            $problem = self::createProblem($entry);
            if ($problem !== null) {
                throw new DecisionRefused(Texts::t($this->config, ...$problem));
            }
            $this->store->updateEntry((int) $entry['id'], $approved + ['target_ref' => null]);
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
        return ['action' => $action->value, 'target' => $ref];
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
        return Texts::t($config, 'entry.derived', 'The first converted year decides which years are converted (Initial setup).');
    }

    /**
     * Proč „založit“ nejde v oblasti, kterou převod nestaví (#185 D86) —
     * jedna věta pro akce; formulář položky ji říká česky sám
     * ({@see MapEntryDocument}).
     */
    public static function notBuiltText(?ConfigRuntime $config): string
    {
        return Texts::t(
            $config,
            'create.notBuilt',
            'Nothing is created in an area filled manually or with the Shipard defaults — map the entry to an existing record, or do not convert it.',
        );
    }

    /** @param string $reason důvod z {@see MapStore::readOnlyReason()} */
    public static function readOnlyText(?ConfigRuntime $config, string $reason): string
    {
        return $reason === MapStore::READ_ONLY_DERIVED ? self::derivedText($config) : self::lockedText($config);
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
            'state' => EntryState::Approved->value,
            'proposed_by' => EntryProposer::User->value,
            'reason' => null,
            'approved_by' => $userId,
            'approved_at' => new \DateTimeImmutable(),
        ]);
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

        $proposal = ProposalRules::propose(
            $policy,
            // V oblasti, kterou převod nestaví, se „založit“ nenavrhuje (D86).
            ($definition?->proposeCreate ?? false) && $this->store->createsFromMap((int) $map['id'], $this->plan),
            $used,
            $candidate,
            $exists,
            is_array($entry['create_values'] ?? null) && $entry['create_values'] !== [],
            $proposeUnused,
        );
        $this->store->updateEntry((int) $entry['id'], $proposal->columns());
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
