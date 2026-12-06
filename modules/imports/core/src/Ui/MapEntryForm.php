<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\TabBuilder;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Standard\StandardReader;
use Shipard\Module\Imports\Core\Connector\CreateInputRules;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Maps\CreateInputs;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Formulář položky mapy (#185 task U7, U9): ruční rozhodnutí — akce a cíl.
 * Cíl je reference přirozeným klíčem do cílové tabulky mapy; pole nabízí
 * její záznamy s našeptávačem a klíč jde napsat i ručně. Uložení změny
 * položku schválí (`Maps\MapEntryDocument`).
 *
 * Ve způsobu „výchozí Shipardu“ (D91) jde položce schválit „založit“ —
 * vlastní záznam navíc k výchozím datům. Položka, jejíž klíč výchozí data
 * mají, dostane nápovědu: po Převést by „založit“ byl konflikt.
 *
 * **Vstupy založení** (D127): hodnoty, které při „založit“ doplní člověk,
 * protože je zdroj nemá. Jsou to virtuální pole `_input_<sloupec>`
 * ({@see virtualFields()}) pod cílem — jedno na vstup, který mapa
 * konektoru vyjmenuje; do sloupce `create_inputs` je skládá dokument.
 */
class MapEntryForm extends ImportsFormBase
{
    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $map = $this->row(MapStore::MAPS, (int) ($data['map'] ?? 0));
        $source = $this->row(RawRegistry::SOURCES, (int) ($map['source'] ?? 0));
        $table = (string) ($map['target_table'] ?? '');

        // „Založit v cíli“ jen tam, kde k tomu konektor dodal hodnoty — a ne
        // v oblasti plněné ručně (D86, D91).
        $createValues = $data['create_values'] ?? null;
        $createValues = is_string($createValues) ? json_decode($createValues, true) : $createValues;
        [$area, $mode] = $this->db === null || $map === null
            ? [null, AreaMode::Undecided]
            : (new MapStore($this->db))->areaOf((int) $map['id'], ConversionPlan::fromConfig($this->config));
        $canCreate = is_array($createValues) && $createValues !== [] && ($area === null || $area->allowsCreate($mode));
        $actions = array_values(array_filter(
            $this->enumOptions('imports.core.entryActions'),
            static fn (array $option): bool => $canCreate || $option['value'] !== EntryAction::Create->value,
        ));

        $context = [self::properties([
            [
                'label' => $this->formText('imports.core.formTexts', 'label.sourceKey', 'Source key'),
                'value' => (string) ($data['source_key'] ?? ''),
            ],
            [
                'label' => $this->formText('imports.core.formTexts', 'label.sourceLabel', 'Source label'),
                'value' => (string) ($data['source_label'] ?? ''),
            ],
            [
                'label' => $this->formText('imports.core.formTexts', 'label.map', 'Map'),
                'value' => $this->mapName((string) ($source['source_kind'] ?? ''), (string) ($map['map_id'] ?? '')),
            ],
        ])];
        if ($canCreate && $area !== null && $mode === AreaMode::Standard && $this->hasDefaultKey($area, $table, $createValues)) {
            $context[] = ['type' => 'hint', 'text' => $this->formText(
                'imports.core.formTexts',
                'entry.defaultKeyHint',
                'The Shipard defaults have this key — map the entry to it.',
            )];
        }

        $basic = $this->tab('basic', $this->defaultGeneralTabLabel())
            ->section()
                ->col()
                    ->content($context)
                    ->select('action', options: $actions, required: true)
                    ->select(
                        'target_ref',
                        options: $this->targetOptions($table),
                        allowCustom: true,
                        hint: $this->formText(
                            'imports.core.formTexts',
                            'entry.targetHint',
                            'Fill in with the action Map to the target: pick a record of the target table or type its key with the at sign. Saving a change approves the entry.',
                        ),
                    );
        if ($canCreate) {
            $this->addCreateInputs($basic, $this->mapDefinition($map, $source));
        }
        $basic = $basic->build();

        return new FormDefinition(
            table: $this->table,
            title: 'Položka mapy',
            titleNew: 'Položka mapy',
            tabs: [$basic],
        );
    }

    /**
     * Hodnoty vstupů založení jako pole formuláře — všechny vstupy mapy,
     * nevyplněný `null`. Data bez mapy nebo bez sloupce vstupů (uložení
     * posílá jen pole formuláře) se doplní z uložené položky.
     */
    public function virtualFields(array $data): array
    {
        $entry = $data;
        if ((int) ($entry['map'] ?? 0) === 0 || !array_key_exists(CreateInputs::COLUMN, $entry)) {
            $entry += $this->row(MapStore::ENTRIES, (int) ($data['id'] ?? 0)) ?? [];
        }
        $map = $this->row(MapStore::MAPS, (int) ($entry['map'] ?? 0));
        $definition = $this->mapDefinition($map, $this->row(RawRegistry::SOURCES, (int) ($map['source'] ?? 0)));
        $stored = CreateInputs::stored($entry);

        $fields = [];
        foreach ($definition?->createInputs ?? [] as $input) {
            $fields[CreateInputs::field($input->column)] = $stored[$input->column] ?? null;
        }
        return $fields;
    }

    /**
     * Pole vstupů založení pod cílem: enum jako výběr z číselníku sloupce,
     * odkaz jako výběr záznamu odkazované tabulky (klíč jde napsat ručně,
     * stejně jako u cíle). Vstup, který tabulka zdroje dat neumí, pole nemá.
     */
    private function addCreateInputs(TabBuilder $tab, ?MapDefinition $definition): void
    {
        $tables = $this->targets()?->tables() ?? [];
        $table = $definition === null ? null : ($tables[$definition->targetTable] ?? null);
        if ($definition === null || $table === null) {
            return;
        }
        $hint = $this->formText(
            'imports.core.formTexts',
            'entry.inputHint',
            'Fill in with the action Create in the target — the source does not have this value.',
        );
        $empty = $this->formText('imports.core.formTexts', 'entry.inputEmpty', 'not filled in');
        foreach ($definition->createInputs as $input) {
            $column = CreateInputRules::column($table, $input->column);
            $kind = CreateInputs::kindOf($definition, $table, $tables, $input->column);
            if ($column === null || $kind === null) {
                continue;
            }
            $reference = $kind === CreateInputRules::KIND_REFERENCE;
            $tab->select(
                CreateInputs::field($input->column),
                label: ConvertTelling::columnName($tables, $definition->targetTable, $input->column),
                options: $reference
                    ? $this->targetOptions((string) $column->reference)
                    // Hodnota vstupu je klíč číselníku jako text — i u číselného enumu.
                    : $this->enumOptions((string) $column->cfgItem),
                required: $input->required,
                hint: $hint,
                // Prázdná volba i u povinného vstupu — jinak by výběr ukazoval
                // první hodnotu číselníku, kterou položka nemá.
                placeholder: $empty,
                allowCustom: $reference,
            );
        }
    }

    /**
     * Definice mapy od konektoru zdroje — `null` bez konektoru (vstupy pak
     * formulář nenabízí a „založit“ uložit nejde).
     *
     * @param array<string, mixed>|null $map řádek mapy
     * @param array<string, mixed>|null $source řádek zdroje převodu
     */
    private function mapDefinition(?array $map, ?array $source): ?MapDefinition
    {
        return $map === null || $source === null
            ? null
            : $this->connectors()->map((string) $source['source_kind'], (string) $map['map_id']);
    }

    /**
     * Mají výchozí data oblasti klíč, se kterým by položka zakládala
     * (`StandardReader::keysOf()` — klíče vlastního plniče oblasti)?
     *
     * @param array<string, mixed> $createValues
     */
    private function hasDefaultKey(PlanArea $area, string $table, array $createValues): bool
    {
        $column = $this->targets()?->keyColumn($table);
        $key = $column === null ? '' : trim((string) ($createValues[$column] ?? ''));
        return $key !== '' && $this->db !== null
            && in_array($key, (new StandardReader($this->db, $this->dsConfig, $this->standardFills()))->keysOf($area), true);
    }
}
