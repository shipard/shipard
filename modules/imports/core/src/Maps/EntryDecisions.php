<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Texts;

/**
 * Rozhodnutí člověka o položce mapy (#185 D23, D35, task U7): schválit
 * návrh, nepřevádět, vrátit k návrhu. Sdílí je akce na položce i hromadná
 * schválení na mapě. Co tu vznikne, obnova map už nepřepíše.
 */
final class EntryDecisions
{
    private readonly MapStore $store;

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly TargetTables $targets,
        private readonly ?TargetCreator $creator = null,
        private readonly ?ConfigRuntime $config = null,
    ) {
        $this->store = new MapStore($db);
    }

    /**
     * Schválí navrženou položku. U akce „založit“ nejdřív založí cílový
     * záznam (nebo najde existující se stejným klíčem) a položku na něj
     * namapuje — obojí v jedné transakci.
     *
     * @param array<string, mixed> $entry položka z {@see MapStore::entry()}
     * @param array<string, mixed> $map řádek mapy
     * @return array{action: string, target: ?string, created: bool} co se stalo
     * @throws DecisionRefused
     */
    public function approve(array $entry, array $map, ?int $userId): array
    {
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
            $creator = $this->creator ?? throw new \LogicException('Approving a create proposal needs the target creator');
            // Původ založeného záznamu: druh zdroje převodu a klíč položky (D70).
            $sourceKind = $this->store->sourceKindOf((int) $map['id'])
                ?? throw new \LogicException('The map has no import source');
            return NestedTransaction::run($this->db->getDibiConnection(), function () use ($creator, $entry, $table, $approved, $sourceKind): array {
                $target = $creator->ensure(
                    $table,
                    $entry['create_values'] ?? null,
                    $sourceKind,
                    (string) ($entry['source_key'] ?? ''),
                );
                $ref = '@' . $target['key'];
                $this->store->updateEntry((int) $entry['id'], $approved + [
                    'action' => EntryAction::Map->value,
                    'target_ref' => $ref,
                ]);
                return ['action' => EntryAction::Create->value, 'target' => $ref, 'created' => $target['created']];
            });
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
        return ['action' => $action->value, 'target' => $ref, 'created' => false];
    }

    /**
     * „Nepřevádět“ — rozhodnutí člověka bez ohledu na návrh.
     *
     * @param array<string, mixed> $entry
     */
    public function skip(array $entry, ?int $userId): void
    {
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
        $policy = MapPolicy::tryFrom((string) $map['policy']) ?? MapPolicy::Block;
        $used = (int) ($entry['used_in_period'] ?? 0) === 1;
        $candidate = $entry['same_code_candidate'] ?? null;
        $candidate = is_string($candidate) && $candidate !== '' ? $candidate : null;
        $exists = $policy->proposes() && $used && $candidate !== null
            && $this->targets->exists((string) $map['target_table'], $candidate);

        $proposal = ProposalRules::propose(
            $policy,
            $definition?->proposeCreate ?? false,
            $used,
            $candidate,
            $exists,
            is_array($entry['create_values'] ?? null) && $entry['create_values'] !== [],
        );
        $this->store->updateEntry((int) $entry['id'], $proposal->columns());
        return $proposal;
    }
}
