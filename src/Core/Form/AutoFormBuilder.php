<?php

declare(strict_types=1);

namespace Shipard\Core\Form;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\ColumnDefinition;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\StructuredFields\StructuredFieldFormBuilder;
use Shipard\Core\StructuredFields\StructuredSchema;

/**
 * Generates a default FormDefinition for tables without an explicit form file.
 * The output is intentionally minimalist: per columnGroup → one tab with a single
 * section containing a single column listing every field vertically.
 */
class AutoFormBuilder
{
    private const SKIP_COLUMNS = ['id', 'created', 'modified'];

    public function build(TableDefinition $tableDef, ?ConfigRuntime $config = null, string $tableId = ''): FormDefinition
    {
        $grouped = [];
        foreach ($tableDef->columns as $col) {
            if ($this->shouldSkip($col)) {
                continue;
            }
            $groupId = $col->group ?? '__general__';
            $grouped[$groupId][] = $col;
        }

        $groupLabels = [];
        $groupOrder  = [];
        foreach ($tableDef->columnGroups as $group) {
            $groupLabels[$group['id']] = $group['name'] ?? $group['id'];
            $groupOrder[] = $group['id'];
        }

        $tabs = [];

        if (isset($grouped['__general__'])) {
            $generalLabel = $this->resolveGeneralTabLabel($config);
            $tabs[] = $this->buildTab('general', $generalLabel, $grouped['__general__'], $config);
        }

        foreach ($groupOrder as $groupId) {
            if (isset($grouped[$groupId])) {
                $label = $groupLabels[$groupId] ?? $groupId;
                $tabs[] = $this->buildTab($groupId, $label, $grouped[$groupId], $config);
            }
        }

        foreach ($grouped as $groupId => $columns) {
            if ($groupId === '__general__' || isset($groupLabels[$groupId])) {
                continue;
            }
            $tabs[] = $this->buildTab((string) $groupId, (string) $groupId, $columns, $config);
        }

        $dbName = $tableId !== '' ? $tableId : $tableDef->name;
        return new FormDefinition(
            table: $dbName,
            title: $tableDef->name,
            titleNew: $tableDef->name,
            tabs: $tabs,
        );
    }

    private function resolveGeneralTabLabel(?ConfigRuntime $config): string
    {
        $defaults = $config?->cfgItem('core.system.formDefaults');
        return $defaults['generalTabLabel']['name'] ?? 'General';
    }

    /** @param ColumnDefinition[] $columns */
    private function buildTab(string $id, string $label, array $columns, ?ConfigRuntime $config): FormTab
    {
        $elements = [];
        $structuredSections = [];
        $structuredBuilder = new StructuredFieldFormBuilder($config);

        foreach ($columns as $col) {
            // Strukturované pole (#74) dostane vlastní sekci s titulkem podle
            // sloupce — do jednoho svislého seznamu s ostatními poli by se
            // schéma se skupinami nevešlo čitelně.
            if ($col->schema !== null) {
                $schema = StructuredSchema::fromCfgItem($config, $col->schema);
                $structured = $schema !== null
                    ? $structuredBuilder->elements($schema, $col->id)
                    : [];
                if ($structured !== []) {
                    $structuredSections[] = new FormSection(
                        [new FormColumn($structured)],
                        title: $col->formLabel ?? $col->name,
                    );
                }
                continue;
            }
            $elements[] = $this->buildElement($col, $config);
        }

        $sections = [];
        if ($elements !== []) {
            $sections[] = new FormSection([new FormColumn($elements)]);
        }
        foreach ($structuredSections as $section) {
            $sections[] = $section;
        }

        return new FormTab(
            id: $id,
            label: $label,
            sections: $sections,
        );
    }

    private function buildElement(ColumnDefinition $col, ?ConfigRuntime $config): FormElement
    {
        $isEnum = in_array($col->type, ['enumInt', 'enumString'], true);

        if ($isEnum) {
            // Select: the empty option always means NULL → required whenever
            // the column is NOT NULL, regardless of default (issue #61).
            // Same rule as TabBuilder::select() and JsoncFormLoader.
            return new FormElement(
                type: 'select',
                column: $col->id,
                label: $col->name,
                required: !$col->nullable,
                options: $this->resolveEnumOptions($col, $config),
            );
        }

        return new FormElement(
            type: 'input',
            column: $col->id,
            label: $col->name,
            required: $this->isRequired($col),
            inputType: $this->deriveInputType($col),
            template: $col->format === ColumnDefinition::FORMAT_MARKDOWN_TEMPLATE,
        );
    }

    private function isRequired(ColumnDefinition $col): bool
    {
        return !$col->nullable && $col->default === null;
    }

    private function shouldSkip(ColumnDefinition $col): bool
    {
        if ($col->system || $col->sensitive) {
            return true;
        }
        if (in_array($col->id, self::SKIP_COLUMNS, true)) {
            return true;
        }
        if (str_contains($col->id, 'password')) {
            return true;
        }
        return false;
    }

    private function deriveInputType(ColumnDefinition $col): string
    {
        // Sloupec s formátem Markdown (#192 D5) dostane editor.
        if ($col->format !== null) {
            return 'markdown';
        }
        return match ($col->type) {
            'boolean'                                                  => 'checkbox',
            'date'                                                     => 'date',
            'datetime'                                                 => 'datetime',
            'time'                                                     => 'time',
            'text', 'longtext'                                         => 'textarea',
            'int', 'smallint', 'bigint', 'tinyint', 'numeric', 'float' => 'number',
            default                                                    => 'text',
        };
    }

    private function resolveEnumOptions(ColumnDefinition $col, ?ConfigRuntime $config): array
    {
        if ($config === null || $col->cfgItem === null) {
            return [];
        }

        $cfgData = $config->cfgItem($col->cfgItem);
        if (!is_array($cfgData)) {
            return [];
        }

        return EnumOptionsHelper::fromCfgData($cfgData, $col->type, $col->cfgItem);
    }
}
