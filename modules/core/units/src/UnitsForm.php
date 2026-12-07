<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Units;

use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\RecalculateResult;
use Shipard\Core\Form\TableForm;

class UnitsForm extends TableForm
{
    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $hasSystemCode = !empty($data['system_code']);

        $basic = $this->tab('basic', 'Základní údaje')
            ->section()
                ->col()
                    // Kód nové jednotky se navrhuje ze zkratky, bez ní
                    // z názvu (recalculate).
                    ->input('name', required: true, triggers: $isNew ? 'reload' : null)
                    ->input('shortcut', required: true, triggers: $isNew ? 'reload' : null)
                    // Systémová jednotka má kód pevný — rovný systémovému kódu.
                    ->input('code', readOnly: $hasSystemCode)
                    ->input('system_code', readOnly: true, hidden: !$hasSystemCode)
                    ->select('quantity', options: $this->resolveQuantityOptions(), required: true)
                    ->number('coefficient',
                        hint: 'Koeficient k základní jednotce. Prázdné = nepřevoditelné.',
                    )
                    ->checkbox('is_base')
            ->build();

        return new FormDefinition(
            table: $this->table,
            title: 'Měrná jednotka',
            titleNew: 'Nová měrná jednotka',
            tabs: [$basic, $this->attachmentsTab()],
        );
    }

    /**
     * Nová jednotka dostane návrh kódu, jakmile má zkratku nebo název
     * (#185 D138) — dokud je kód prázdný. Vyplněný kód se nepřepisuje;
     * prázdný při uložení doplní `UnitDocument`.
     */
    public function recalculate(string $changedColumn, array $data): RecalculateResult
    {
        $isNew = empty($data['id']);
        if ($isNew && in_array($changedColumn, ['shortcut', 'name'], true)
            && trim((string) ($data['code'] ?? '')) === ''
            && trim((string) ($data['shortcut'] ?? '') . (string) ($data['name'] ?? '')) !== ''
            && $this->db !== null
        ) {
            $data['code'] = (new UnitCodeGenerator($this->db->getDibiConnection()))
                ->generate(['id' => null] + $data);
        }
        return new RecalculateResult($this->buildFormDefinition($data, $isNew), $data);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function resolveQuantityOptions(): array
    {
        if ($this->config === null) {
            return [];
        }

        $cfgData = $this->config->cfgItem('core.units.quantities');
        if (!is_array($cfgData)) {
            return [];
        }

        $options = [];
        foreach ($cfgData as $key => $entry) {
            if (is_array($entry) && isset($entry['name'])) {
                $options[] = ['value' => (string) $key, 'label' => (string) $entry['name']];
            }
        }
        return $options;
    }
}
