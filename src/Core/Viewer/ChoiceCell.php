<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer;

use Shipard\Core\Module\ModuleUiExtensions;

/**
 * Buňka s výběrem (#225 D9) — buňka gridu vieweru nebo sloupce bloku
 * `table`, která místo textu nese výběr záznamu z velké tabulky:
 *
 *     {"choice": {
 *         "action": {"id": "<globální id akce>", "target": {"table": "…", "recordId": 15}},
 *         "field": "target",
 *         "lookup": {"table": "…", "filter": {…}, "prefer": {…}},
 *         "value": null, "resolved": null, "placeholder": "Vyber účet"
 *     }}
 *
 * Výběr **nic nezapisuje sám**: frontend zavolá akci záznamu `action`
 * s hodnotami `{<field>: <id>}` — práva, validace i log jsou tytéž jako
 * u akce spuštěné z detailu. `lookup.filter` platí vždy, `lookup.prefer`
 * jen pro prázdné hledání (nabídka po otevření); klíče mimo povolené
 * filtry lookupu server zahodí jako u pole formuláře.
 *
 * Kdo výběr nedostane (zdroj dat jen ke čtení, akce není mezi akcemi
 * aktivních modulů, akce jen pro správce), dostane od vieweru nebo stránky
 * prostý text — rozhoduje {@see self::offered()}.
 */
final class ChoiceCell
{
    public const string KEY = 'choice';

    private function __construct()
    {
    }

    /**
     * Smí uživatel výběr dostat? Zdroj dat jen ke čtení a akce, kterou by
     * endpoint odmítl (neznámá, jen pro správce), výběr nemají.
     */
    public static function offered(
        ?ModuleUiExtensions $extensions,
        string $table,
        string $actionId,
        bool $isAdmin,
        bool $readOnly,
    ): bool {
        if ($readOnly || $extensions === null) {
            return false;
        }
        $extension = $extensions->recordAction($table, $actionId);
        return $extension !== null && (!$extension->admin || $isAdmin);
    }

    /**
     * Buňka s výběrem; tvar hlídá {@see self::problems()}.
     *
     * @param string $actionId globální id akce záznamu `<id modulu>.<id>`
     * @param string $field id pole akce, do kterého jde vybrané id
     * @param array{table: string, filter?: array<string, scalar>, prefer?: array<string, scalar>} $lookup
     * @param ?int $value id vybraného záznamu
     * @param array{primary: string, secondary?: ?string}|null $resolved popis vybraného záznamu
     * @return array{choice: array<string, mixed>}
     */
    public static function cell(
        string $actionId,
        string $table,
        int $recordId,
        string $field,
        array $lookup,
        ?int $value = null,
        ?array $resolved = null,
        ?string $placeholder = null,
    ): array {
        $cell = [self::KEY => [
            'action' => ['id' => $actionId, 'target' => ['table' => $table, 'recordId' => $recordId]],
            'field' => $field,
            'lookup' => $lookup,
            'value' => $value,
            'resolved' => $value !== null ? $resolved : null,
            'placeholder' => $placeholder,
        ]];

        $problems = self::problems($cell);
        if ($problems !== []) {
            throw new \InvalidArgumentException('Choice cell: ' . $problems[0]);
        }
        return $cell;
    }

    /** Je hodnota buňky výběr (nese klíč `choice`)? */
    public static function isChoice(mixed $cell): bool
    {
        return is_array($cell) && array_key_exists(self::KEY, $cell);
    }

    /**
     * Co na buňce s výběrem neodpovídá kontraktu — prázdný seznam =
     * v pořádku. Výběr bez akce, pole nebo lookupu je chyba.
     *
     * @return list<string>
     */
    public static function problems(mixed $cell): array
    {
        $choice = is_array($cell) ? ($cell[self::KEY] ?? null) : null;
        if (!is_array($choice)) {
            return ['choice must be an object'];
        }

        $problems = [];
        $action = $choice['action'] ?? null;
        $target = is_array($action) ? ($action['target'] ?? null) : null;
        if (!is_array($action) || !is_string($action['id'] ?? null) || $action['id'] === '') {
            $problems[] = 'choice needs an action with an id';
        } elseif (!is_array($target)
            || !is_string($target['table'] ?? null) || $target['table'] === ''
            || !is_int($target['recordId'] ?? null) || $target['recordId'] <= 0
        ) {
            $problems[] = 'choice action needs a target {table, recordId}';
        }

        $field = $choice['field'] ?? null;
        if (!is_string($field) || preg_match('/^[a-z][a-zA-Z0-9_]*$/', $field) !== 1) {
            $problems[] = 'choice needs the id of the action field';
        }

        $lookup = $choice['lookup'] ?? null;
        if (!is_array($lookup) || !is_string($lookup['table'] ?? null) || $lookup['table'] === '') {
            $problems[] = 'choice needs a lookup with a table';
        } else {
            foreach (['filter', 'prefer'] as $key) {
                if (!array_key_exists($key, $lookup)) {
                    continue;
                }
                if (!is_array($lookup[$key]) || ($lookup[$key] !== [] && array_is_list($lookup[$key]))) {
                    $problems[] = "choice lookup.{$key} must be an object";
                    continue;
                }
                foreach ($lookup[$key] as $name => $filterValue) {
                    if (!is_scalar($filterValue)) {
                        $problems[] = "choice lookup.{$key}.{$name} must be a scalar";
                    }
                }
            }
        }

        $value = $choice['value'] ?? null;
        if ($value !== null && (!is_int($value) || $value <= 0)) {
            $problems[] = 'choice value must be a positive record id or null';
        }
        $resolved = $choice['resolved'] ?? null;
        if ($resolved !== null && (!is_array($resolved) || !is_string($resolved['primary'] ?? null))) {
            $problems[] = 'choice resolved must be {primary, secondary?} or null';
        }
        $placeholder = $choice['placeholder'] ?? null;
        if ($placeholder !== null && !is_string($placeholder)) {
            $problems[] = 'choice placeholder must be a string or null';
        }

        return $problems;
    }

    /**
     * Problémy výběrů v buňkách řádku gridu (`cells`) nebo řádku bloku
     * `table` — s cestou k buňce.
     *
     * @param array<string, mixed> $cells
     * @return list<string>
     */
    public static function problemsIn(array $cells, string $where): array
    {
        $problems = [];
        foreach ($cells as $columnId => $cell) {
            if (!self::isChoice($cell)) {
                continue;
            }
            foreach (self::problems($cell) as $problem) {
                $problems[] = "{$where}.{$columnId}: {$problem}";
            }
        }
        return $problems;
    }

    /**
     * Problémy výběrů v bloku `table`: buňka řádku je skalár, nebo výběr.
     *
     * @param array<mixed> $block
     * @return list<string>
     */
    public static function tableProblems(array $block): array
    {
        $problems = [];
        foreach (is_array($block['rows'] ?? null) ? $block['rows'] : [] as $idx => $row) {
            if (!is_array($row)) {
                continue;
            }
            $problems = [...$problems, ...self::problemsIn($row, "table rows[{$idx}]")];
        }
        return $problems;
    }
}
