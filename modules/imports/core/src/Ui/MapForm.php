<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Form\FormDefinition;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Formulář mapy převodu (#185 D33, task U9): politika pro hodnoty bez
 * schváleného cíle a výchozí cíl politiky „Použít výchozí cíl“ — reference
 * přirozeným klíčem do cílové tabulky mapy, s našeptávačem jejích záznamů.
 */
class MapForm extends ImportsFormBase
{
    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $table = (string) ($data['target_table'] ?? '');
        $source = $this->row(RawRegistry::SOURCES, (int) ($data['source'] ?? 0));

        $basic = $this->tab('basic', $this->defaultGeneralTabLabel())
            ->section()
                ->col()
                    ->content([self::properties([
                        [
                            'label' => $this->formText('imports.core.formTexts', 'label.map', 'Map'),
                            'value' => $this->mapName((string) ($source['source_kind'] ?? ''), (string) ($data['map_id'] ?? '')),
                        ],
                        [
                            'label' => $this->formText('imports.core.formTexts', 'label.source', 'Import source'),
                            'value' => (string) ($source['code'] ?? ''),
                        ],
                        [
                            'label' => $this->formText('imports.core.formTexts', 'label.targetTable', 'Target table'),
                            'value' => $this->tableName($table),
                        ],
                    ])])
                    ->select('policy', options: $this->enumOptions('imports.core.mapPolicies'), required: true)
                    ->select(
                        'default_target',
                        options: $this->targetOptions($table),
                        allowCustom: true,
                        hint: $this->formText(
                            'imports.core.formTexts',
                            'map.defaultTargetHint',
                            'Used only with the policy Use the default target. Pick a record of the target table or type its key with the at sign.',
                        ),
                    )
            ->build();

        return new FormDefinition(
            table: $this->table,
            title: 'Mapa převodu',
            titleNew: 'Mapa převodu',
            tabs: [$basic],
        );
    }
}
