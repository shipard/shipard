<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Form\FormDefinition;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Formulář položky mapy (#185 task U7, U9): ruční rozhodnutí — akce a cíl.
 * Cíl je reference přirozeným klíčem do cílové tabulky mapy; pole nabízí
 * její záznamy s našeptávačem a klíč jde napsat i ručně. Uložení změny
 * položku schválí (`Maps\MapEntryDocument`).
 */
class MapEntryForm extends ImportsFormBase
{
    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $map = $this->row(MapStore::MAPS, (int) ($data['map'] ?? 0));
        $source = $this->row(RawRegistry::SOURCES, (int) ($map['source'] ?? 0));
        $table = (string) ($map['target_table'] ?? '');

        // „Založit v cíli“ jen tam, kde k tomu konektor dodal hodnoty — a jen
        // v oblasti, kterou staví převod (ne ručně a výchozími daty, D86).
        $createValues = $data['create_values'] ?? null;
        $createValues = is_string($createValues) ? json_decode($createValues, true) : $createValues;
        $canCreate = is_array($createValues) && $createValues !== []
            && ($this->db === null || $map === null
                || (new MapStore($this->db))->createsFromMap((int) $map['id'], ConversionPlan::fromConfig($this->config)));
        $actions = array_values(array_filter(
            $this->enumOptions('imports.core.entryActions'),
            static fn (array $option): bool => $canCreate || $option['value'] !== EntryAction::Create->value,
        ));

        $basic = $this->tab('basic', $this->defaultGeneralTabLabel())
            ->section()
                ->col()
                    ->content([self::properties([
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
                    ])])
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
                    )
            ->build();

        return new FormDefinition(
            table: $this->table,
            title: 'Položka mapy',
            titleNew: 'Položka mapy',
            tabs: [$basic],
        );
    }
}
