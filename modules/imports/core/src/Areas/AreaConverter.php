<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Module\Core\Exchange\Common\TransactionlessTableGateway;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Texts;

/**
 * **Převést** (#185 D68, D72, task U5): srovná cílovou tabulku oblasti
 * s rozhodnutími položek její mapy podle plánu převodu ({@see AreaDiff}).
 * Jediné místo, kde převodník zapisuje do tabulek nastavení.
 *
 * Každý zápis jde **cestou Document třídy cílové tabulky** (D35) — její
 * validace a hooky, jako uložení formuláře:
 *
 * - **založit** — hodnoty konektoru, přirozený klíč a původ záznamu (D70),
 *   rovnou V pořádku,
 * - **aktualizovat** — jen sloupce, které se liší; klíč nikdy,
 * - **archivovat / obnovit** — přechod stavu po povolené cestě sady stavů
 *   ({@see StatePath}); obnova zároveň srovná hodnoty,
 * - **konflikt** — nic se nezapíše, nález řekne proč.
 *
 * Oblast je **jedna transakce**: selže-li zápis kteréhokoli řádku, vrátí
 * se celá a výsledek nese nálezy všech řádků, které selhaly. Konflikt
 * oblast nevrací. Opakované spuštění nad srovnaným cílem nic nezapisuje.
 */
final class AreaConverter
{
    /** Stav „V pořádku“ — převedený záznam je hned použitelné nastavení. */
    private const STATE_OK = 40;

    private readonly AreaDiffReader $reader;
    private readonly AreaStore $areas;

    /** @param array<string, TableDefinition> $tables aktivní tabulky zdroje dat */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DocumentRegistry $documents,
        private readonly ConfigRuntime $config,
        private readonly DataSourceConfig $dsConfig,
        private readonly array $tables,
        private readonly ConversionPlan $plan,
        private readonly ImportConnectors $connectors,
        private readonly ?DocumentEventDispatcher $dispatcher = null,
    ) {
        $this->reader = new AreaDiffReader($db, $tables, $config);
        $this->areas = new AreaStore($db);
    }

    /** Stav plánu převodu zdroje — podklad podmínek i přehledu. */
    public function status(array $source): PlanStatus
    {
        return PlanStatus::load(
            $this->db,
            $this->plan,
            $this->connectors,
            $this->reader,
            $source,
            ConversionStatus::load($this->db, $this->connectors, $source),
        );
    }

    /**
     * Převede jednu oblast zdroje převodu.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     * @param bool $dryRun jen plán převodu, nic se nezapíše
     * @throws AreaRuleException oblast v plánu není
     */
    public function convert(array $source, string $areaId, bool $dryRun = false): AreaConvertResult
    {
        $status = $this->status($source);
        $area = $status->area($areaId);
        $step = $status->stepOf($areaId);
        if ($area === null || $step === null) {
            throw new AreaRuleException(AreaRuleException::UNKNOWN_AREA, "Conversion plan has no area '{$areaId}'.", ['area' => $areaId]);
        }
        return $this->convertArea($source, $area, $step, $dryRun);
    }

    /**
     * **Převést vše**: oblasti ve způsobu „ze zdroje“ v odemčených krocích
     * v pořadí plánu. Zamčené oblasti a zamčené kroky se přeskočí; každá
     * oblast má vlastní transakci a chyba jedné ostatní nezastaví.
     *
     * @param array<string, mixed> $source
     * @return list<AreaConvertResult> výsledky převáděných oblastí (přeskočené chybí)
     */
    public function convertAll(array $source, bool $dryRun = false): array
    {
        $results = [];
        foreach ($this->status($source)->steps as $step) {
            foreach ($step->areas as $area) {
                if (AreaConvertRules::violation($area, $step) === null) {
                    $results[] = $this->convertArea($source, $area, $step, $dryRun);
                }
            }
        }
        return $results;
    }

    /** @param array<string, mixed> $source */
    private function convertArea(array $source, AreaStatus $area, StepStatus $step, bool $dryRun): AreaConvertResult
    {
        $rule = AreaConvertRules::violation($area, $step);
        if ($rule !== null) {
            return AreaConvertResult::refused($area->area, $rule, $dryRun);
        }
        $map = $area->map ?? throw new \LogicException('A convertible area has a map');
        $kind = (string) $source['source_kind'];
        if ($dryRun) {
            $diff = $area->diff ?? $this->reader->read($map, $kind);
            return new AreaConvertResult($area->area, dryRun: true, counts: $diff->counts(), findings: $this->conflicts($diff));
        }

        $failed = null;
        try {
            return NestedTransaction::run($this->db->getDibiConnection(), function () use ($area, $map, $kind, &$failed): AreaConvertResult {
                // Plán se čte znovu uvnitř transakce — rozhoduje stav v okamžiku zápisu.
                $diff = $this->reader->read($map, $kind);
                $findings = $this->apply($map, $kind, $diff);
                if ($findings !== []) {
                    $failed = new AreaConvertResult($area->area, counts: $diff->counts(), findings: [...$findings, ...$this->conflicts($diff)]);
                    throw new \RuntimeException('Area conversion rolled back');
                }
                $findings = $this->conflicts($diff);
                if ($diff->operations() > 0) {
                    // Dokument cíle mohl hodnotu při uložení přepsat (normalizace) —
                    // pak by se stejný rozdíl hlásil při každém běhu.
                    $findings = [...$findings, ...$this->unsettled($this->reader->read($map, $kind))];
                }
                $this->areas->markConverted($area->area->id);
                return new AreaConvertResult($area->area, written: true, counts: $diff->counts(), findings: $findings);
            });
        } catch (\RuntimeException $e) {
            if ($failed === null) {
                throw $e;
            }
            return $failed;
        }
    }

    /**
     * Zapíše plán převodu do cílové tabulky.
     *
     * @param array<string, mixed> $map
     * @return list<AreaConvertFinding> řádky, jejichž zápis selhal
     */
    private function apply(array $map, string $kind, AreaDiff $diff): array
    {
        if ($diff->operations() === 0) {
            return [];
        }
        $table = (string) $map['target_table'];
        $definition = $this->tables[$table];
        $keyColumn = (string) $definition->exchangeKey;
        $gateway = TransactionlessTableGateway::forTable(
            $table,
            $this->db->getDibiConnection(),
            $this->documents,
            $this->config,
            $this->dsConfig,
            $this->tables,
            $this->dispatcher,
        );
        $states = $definition->docStates === null
            ? null
            : DocStateConfig::fromCfgItem($this->config->cfgItem($definition->docStates->cfgItem));
        $stateColumn = $definition->docStates?->stateColumn;

        $findings = [];
        foreach ($diff->items(AreaDiffGroup::Create) as $item) {
            $payload = $item->values;
            unset($payload['id']);
            $payload[$keyColumn] = $item->key;
            // Původ dává převodník, ne hodnoty konektoru (D70).
            $payload[RecordLineage::KIND_COLUMN] = RecordLineage::importKind($kind);
            $payload[RecordLineage::REF_COLUMN] = $item->sourceKey;
            if ($stateColumn !== null) {
                $payload[$stateColumn] = self::STATE_OK;
            }
            $problem = $this->save($gateway, $payload);
            if ($problem !== null) {
                $findings[] = $this->failed($item, 'create.invalid', 'The record {key} cannot be created: {problems}', $problem);
            }
        }

        foreach ($diff->items(AreaDiffGroup::Update) as $item) {
            $problem = $this->saveRow($gateway, $table, (int) $item->targetId, $item->values);
            if ($problem !== null) {
                $findings[] = $this->failed($item, 'convert.invalidUpdate', 'The record {key} cannot be updated: {problems}', $problem);
            }
        }

        $archive = $states?->getViewGroupStates('archive')[0] ?? null;
        foreach ($diff->items(AreaDiffGroup::Archive) as $item) {
            $problem = $states === null || $stateColumn === null || $archive === null
                ? Texts::t($this->config, 'convert.noArchive', 'the table {table} has no archive state', ['table' => $table])
                : $this->move($gateway, $table, $stateColumn, $states, $item, $archive, []);
            if ($problem !== null) {
                $findings[] = $this->failed($item, 'convert.invalidArchive', 'The record {key} cannot be archived: {problems}', $problem);
            }
        }

        foreach ($diff->items(AreaDiffGroup::Restore) as $item) {
            $problem = $states === null || $stateColumn === null
                ? Texts::t($this->config, 'convert.noArchive', 'the table {table} has no archive state', ['table' => $table])
                : $this->move($gateway, $table, $stateColumn, $states, $item, self::STATE_OK, $item->values);
            if ($problem !== null) {
                $findings[] = $this->failed($item, 'convert.invalidRestore', 'The record {key} cannot be restored: {problems}', $problem);
            }
        }
        return $findings;
    }

    /**
     * Převede řádek do stavu po povolené cestě; hodnoty se zapíšou
     * s posledním přechodem.
     *
     * @param array<string, mixed> $values
     * @return string|null proč to nejde
     */
    private function move(
        TableGateway $gateway,
        string $table,
        string $stateColumn,
        DocStateConfig $states,
        AreaDiffItem $item,
        int $to,
        array $values,
    ): ?string {
        $from = (int) $item->targetState;
        $path = StatePath::find($states, $from, $to);
        if ($path === null) {
            return Texts::t(
                $this->config,
                'convert.noPath',
                'the state {from} does not lead to the state {to}',
                ['from' => self::stateName($states, $from), 'to' => self::stateName($states, $to)],
            );
        }
        if ($path === []) {
            return $values === [] ? null : $this->saveRow($gateway, $table, (int) $item->targetId, $values);
        }
        foreach ($path as $index => $state) {
            $last = $index === count($path) - 1;
            $problem = $this->saveRow($gateway, $table, (int) $item->targetId, [$stateColumn => $state] + ($last ? $values : []));
            if ($problem !== null) {
                return $problem;
            }
        }
        return null;
    }

    /**
     * Uloží změnu existujícího řádku tak, jak by ho uložil formulář — celý
     * řádek se změněnými sloupci (dokument cíle validuje všechna pole).
     *
     * @param array<string, mixed> $changes
     */
    private function saveRow(TableGateway $gateway, string $table, int $id, array $changes): ?string
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', $table, $id);
        if ($row === null) {
            return Texts::t($this->config, 'convert.rowGone', 'the record no longer exists');
        }
        return $this->save($gateway, $changes + $row);
    }

    /**
     * @param array<string, mixed> $payload
     * @return string|null problémy uložení jedním textem
     */
    private function save(TableGateway $gateway, array $payload): ?string
    {
        try {
            $result = $gateway->saveDocument($payload);
        } catch (\Dibi\UniqueConstraintViolationException) {
            return Texts::t($this->config, 'convert.unique', 'the key is taken by another record');
        }
        if ($result->isSuccess()) {
            return null;
        }
        $problems = [];
        foreach ($result->getValidation()?->getErrors() ?? [] as $error) {
            $problems[] = $error->column . ': ' . $error->message;
        }
        return $problems !== [] ? implode('; ', $problems) : (string) $result->getErrorMessage();
    }

    private function failed(AreaDiffItem $item, string $textKey, string $fallback, string $problems): AreaConvertFinding
    {
        return new AreaConvertFinding(
            AreaConvertFinding::FAILED,
            $item->sourceKey,
            $item->label,
            Texts::t($this->config, $textKey, $fallback, ['key' => (string) ($item->key ?? $item->sourceKey), 'problems' => $problems]),
        );
    }

    /** @return list<AreaConvertFinding> konflikty plánu převodu slovy */
    private function conflicts(AreaDiff $diff): array
    {
        $findings = [];
        foreach ($diff->items(AreaDiffGroup::Conflict) as $item) {
            $key = (string) ($item->key ?? '');
            $message = match ($item->reason) {
                AreaDiffItem::REASON_KEY_CHANGED => Texts::t(
                    $this->config,
                    'convert.keyChanged',
                    'The record created from this entry no longer has the key {key} — the key is never changed. Change it back in the data source, or map the entry to another record.',
                    ['key' => $key],
                ),
                AreaDiffItem::REASON_NO_VALUES => Texts::t($this->config, 'create.noValues', 'The connector gave no values to create the record from.'),
                default => Texts::t(
                    $this->config,
                    'convert.keyTaken',
                    'The key {key} is already taken by another record of the data source. Map the entry to that record, or delete the record.',
                    ['key' => $key],
                ),
            };
            $findings[] = new AreaConvertFinding(AreaConvertFinding::CONFLICT, $item->sourceKey, $item->label, $message);
        }
        return $findings;
    }

    /** @return list<AreaConvertFinding> řádky, které se po zápisu stále liší */
    private function unsettled(AreaDiff $after): array
    {
        $findings = [];
        foreach (AreaDiffGroup::operations() as $group) {
            foreach ($after->items($group) as $item) {
                $findings[] = new AreaConvertFinding(
                    AreaConvertFinding::UNSETTLED,
                    $item->sourceKey,
                    $item->label,
                    Texts::t(
                        $this->config,
                        'convert.unsettled',
                        'The record {key} still differs from the source after the conversion ({columns}) — the connector has to give the values in the form the data source stores.',
                        ['key' => (string) ($item->key ?? $item->sourceKey), 'columns' => implode(', ', array_keys($item->values)) ?: $group->value],
                    ),
                );
            }
        }
        return $findings;
    }

    private static function stateName(DocStateConfig $states, int $state): string
    {
        $name = $states->getState($state)['stateName'] ?? null;
        return is_string($name) && $name !== '' ? $name : (string) $state;
    }
}
