<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\RecalculateResult;
use Shipard\Core\Form\TableForm;

class ItemKindsForm extends TableForm
{
    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $hasSystemCode = !empty($data['system_code']);

        $basic = $this->tab('basic', 'Základní údaje')
            ->section()
                ->col()
                    // Kód nového druhu se navrhuje z názvu (recalculate).
                    ->input('name', required: true, triggers: $isNew ? 'reload' : null)
                    // Systémový druh má kód pevný — rovný systémovému kódu.
                    ->input('code', readOnly: $hasSystemCode)
                    ->select('item_type',
                        options: $this->resolveItemTypeOptions(),
                        required: true,
                        readOnly: !$isNew,
                    )
                    ->date('valid_from')
                    ->date('valid_to')
                    ->input('system_code', readOnly: true, hidden: !$hasSystemCode)
            ->build();

        return new FormDefinition(
            table: $this->table,
            title: 'Druh položky',
            titleNew: 'Nový druh položky',
            tabs: [$basic, $this->attachmentsTab()],
        );
    }

    /**
     * Nový druh dostane návrh kódu, jakmile má název (#185 D105) — dokud
     * je kód prázdný. Vyplněný kód se nepřepisuje; prázdný při uložení
     * doplní `ItemKindDocument`.
     */
    public function recalculate(string $changedColumn, array $data): RecalculateResult
    {
        $isNew = empty($data['id']);
        if ($isNew && $changedColumn === 'name'
            && trim((string) ($data['code'] ?? '')) === ''
            && trim((string) ($data['name'] ?? '')) !== ''
            && $this->db !== null
        ) {
            $data['code'] = (new ItemKindCodeGenerator($this->db->getDibiConnection()))
                ->generate(['id' => null] + $data);
        }
        return new RecalculateResult($this->buildFormDefinition($data, $isNew), $data);
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function resolveItemTypeOptions(): array
    {
        if ($this->config === null) {
            return [];
        }
        $cfgData = $this->config->cfgItem('economy.items.itemTypes');
        if (!is_array($cfgData)) {
            return [];
        }
        $options = [];
        foreach ($cfgData as $key => $entry) {
            if (is_array($entry) && isset($entry['name'])) {
                $options[] = ['value' => (int) $key, 'label' => (string) $entry['name']];
            }
        }
        return $options;
    }
}
