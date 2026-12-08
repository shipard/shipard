<?php

declare(strict_types=1);

namespace Shipard\Module\Docs\Core;

use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\RecalculateResult;
use Shipard\Core\Form\TableForm;

/**
 * Formulář druhu dokladu (#197 D7, U3). Typ dokladu jde vybrat jen při
 * založení; kód nového druhu se navrhuje z názvu.
 */
class DocKindForm extends TableForm
{
    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $basic = $this->tab('basic', $this->defaultGeneralTabLabel())
            ->section()
                ->col()
                    // Kód nového druhu se navrhuje z názvu (recalculate).
                    ->input('name', required: true, triggers: $isNew ? 'reload' : null)
                    ->input('code', hint: $this->formText(
                        'docs.core.formTexts',
                        'docKind.codeHint',
                        'Unique code of the kind — data sets, imports and scripts refer to the kind by it. Left empty, it is filled in from the name on save.',
                    ))
                    ->select(
                        'doc_type',
                        options: $this->docTypeOptions(),
                        required: true,
                        readOnly: !$isNew,
                    )
                    ->textarea('notice')
            ->build();

        return new FormDefinition(
            table: $this->table,
            title: 'Druh dokladu',
            titleNew: 'Nový druh dokladu',
            tabs: [$basic, $this->attachmentsTab()],
        );
    }

    /**
     * Nový druh dostane návrh kódu, jakmile má název — dokud je kód
     * prázdný. Vyplněný kód se nepřepisuje; prázdný při uložení doplní
     * `DocKindDocument`.
     */
    public function recalculate(string $changedColumn, array $data): RecalculateResult
    {
        $isNew = empty($data['id']);
        if ($isNew && $changedColumn === 'name'
            && trim((string) ($data['code'] ?? '')) === ''
            && trim((string) ($data['name'] ?? '')) !== ''
            && $this->db !== null
        ) {
            $data['code'] = (new DocKindCodeGenerator($this->db->getDibiConnection()))
                ->generate(['id' => null] + $data);
        }
        return new RecalculateResult($this->buildFormDefinition($data, $isNew), $data);
    }

    /** @return list<array{value: string, label: string}> */
    private function docTypeOptions(): array
    {
        $cfg = $this->config?->cfgItem('docs.core.docTypes');
        if (!is_array($cfg)) {
            return [];
        }
        $options = [];
        foreach ($cfg as $key => $entry) {
            if (is_array($entry) && isset($entry['name'])) {
                $options[] = ['value' => (string) $key, 'label' => (string) $entry['name']];
            }
        }
        return $options;
    }
}
