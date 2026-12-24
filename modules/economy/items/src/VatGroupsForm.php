<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\FormTab;
use Shipard\Core\Form\RecalculateResult;
use Shipard\Core\Form\SubtableCellFormatter;
use Shipard\Core\Form\TableForm;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Daňová skupina (#223 D1, U1): vlastní skupina má záložku Kódy DPH se
 * sub-tabulkou řádků (země, platnost, kód), základní skupina tamtéž jen
 * přehled přiřazení z konfigurace země — to se tady nemění.
 */
class VatGroupsForm extends TableForm
{
    public const ROWS_TAB = 'rows';
    public const ROWS_FORM_ID = 'economy.items.vatGroupRows';

    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $isBase = VatGroupCodeGenerator::systemCode($data) !== null;

        $basic = $this->tab('basic', 'Základní údaje')
            ->section()
                ->col()
                    // Kód nové skupiny se navrhuje z názvu (recalculate).
                    ->input('name', required: true, triggers: $isNew ? 'reload' : null)
                    // Základní skupina má kód pevný — rovný systémovému kódu.
                    ->input('code', readOnly: $isBase)
                    ->input('notice')
                    ->number('sort_order')
                    ->input('system_code', readOnly: true, hidden: !$isBase)
            ->build();

        $codes = $isBase
            ? $this->baseCodesTab((string) $data['system_code'])
            : $this->subtableTab(
                self::ROWS_TAB,
                'Kódy DPH',
                VatGroupRowDocument::TABLE,
                'vat_group',
                self::ROWS_FORM_ID,
                sort: 'country:asc,valid_from:asc',
            );

        return new FormDefinition(
            table: $this->table,
            title: 'Daňová skupina',
            titleNew: 'Nová daňová skupina',
            tabs: [$basic, $codes],
        );
    }

    /**
     * Nová skupina dostane návrh kódu, jakmile má název — dokud je kód
     * prázdný. Vyplněný kód se nepřepisuje; prázdný při uložení doplní
     * `VatGroupDocument`.
     */
    public function recalculate(string $changedColumn, array $data): RecalculateResult
    {
        $isNew = empty($data['id']);
        if ($isNew && $changedColumn === 'name'
            && trim((string) ($data['code'] ?? '')) === ''
            && trim((string) ($data['name'] ?? '')) !== ''
            && $this->db !== null
        ) {
            $data['code'] = (new VatGroupCodeGenerator($this->db->getDibiConnection()))
                ->generate(['id' => null] + $data);
        }
        return new RecalculateResult($this->buildFormDefinition($data, $isNew), $data);
    }

    /** Řádky vlastní skupiny: země, kód se jménem, platnost. */
    public function renderSubtable(FormTab $tab, array $rows, array $parentData): array
    {
        if ($tab->id !== self::ROWS_TAB) {
            return parent::renderSubtable($tab, $rows, $parentData);
        }
        $table = VatGroupRowDocument::TABLE;
        $texts = $this->codeTexts();

        $out = [];
        foreach ($rows as $row) {
            $country = strtolower((string) ($row['country'] ?? ''));
            $code = (string) ($row['vat_code'] ?? '');
            $out[] = ['id' => (int) ($row['id'] ?? 0), 'cells' => [
                'country'    => $this->countryName($country),
                'vat_code'   => $texts?->titled($country, $code) ?? $code,
                'valid_from' => SubtableCellFormatter::date($row['valid_from'] ?? null, $this->language) ?? '',
                'valid_to'   => SubtableCellFormatter::date($row['valid_to'] ?? null, $this->language) ?? '',
            ]];
        }

        return [
            'columns' => [
                ['id' => 'country', 'label' => $this->subtableLabel($table, 'country', 'Země'), 'width' => 140],
                ['id' => 'vat_code', 'label' => $this->subtableLabel($table, 'vat_code', 'Kód DPH'), 'grow' => true],
                ['id' => 'valid_from', 'label' => $this->subtableLabel($table, 'valid_from', 'Platnost od'), 'width' => 110],
                ['id' => 'valid_to', 'label' => $this->subtableLabel($table, 'valid_to', 'Platnost do'), 'width' => 110],
            ],
            'rows'         => $out,
            'order_column' => null,
            'title_column' => null,
        ];
    }

    /**
     * Přiřazení kódů základní skupiny ze všech zemí, které ji v konfiguraci
     * mají — jen ke čtení.
     */
    private function baseCodesTab(string $systemCode): FormTab
    {
        $table = VatGroupRowDocument::TABLE;
        $rates = $this->rates();
        $texts = $this->codeTexts();

        $rows = [];
        foreach ($rates?->countries() ?? [] as $country) {
            foreach ($rates->getItemVatGroups($country)[$systemCode]['codes'] ?? [] as $entry) {
                $rows[] = [
                    'country'    => $this->countryName($country),
                    'vat_code'   => $texts->titled($country, $entry['code']),
                    'valid_from' => $this->formatDate($entry['validFrom']) ?? '',
                    'valid_to'   => $this->formatDate($entry['validTo']) ?? '',
                ];
            }
        }

        $blocks = [[
            'type' => 'hint',
            'text' => $this->formText(
                'economy.items.formTexts',
                'vatGroup.baseHint',
                'A basic group is supplied by Shipard: its VAT codes follow the legislation and cannot be changed here. For a different assignment create your own group.',
            ),
        ]];
        $blocks[] = $rows === []
            ? [
                'type' => 'empty',
                'text' => $this->formText('economy.items.formTexts', 'vatGroup.baseEmpty', 'Shipard has no VAT codes for this group.'),
            ]
            : [
                'type'    => 'table',
                'columns' => [
                    ['id' => 'country', 'label' => $this->subtableLabel($table, 'country', 'Země')],
                    ['id' => 'vat_code', 'label' => $this->subtableLabel($table, 'vat_code', 'Kód DPH')],
                    ['id' => 'valid_from', 'label' => $this->subtableLabel($table, 'valid_from', 'Platnost od')],
                    ['id' => 'valid_to', 'label' => $this->subtableLabel($table, 'valid_to', 'Platnost do')],
                ],
                'rows' => $rows,
            ];

        return $this->tab('codes', 'Kódy DPH')
            ->section()
                ->col()
                    ->content($blocks)
            ->build();
    }

    private function countryName(string $country): string
    {
        $names = $this->config?->cfgItem('world.base.countries');
        return (string) (is_array($names) ? ($names[$country]['name'] ?? $country) : $country);
    }

    private function rates(): ?VatRateResolver
    {
        return $this->config !== null ? new VatRateResolver($this->config) : null;
    }

    private function codeTexts(): ?VatCodeTexts
    {
        $rates = $this->rates();
        return $rates !== null ? new VatCodeTexts($rates, $this->language) : null;
    }
}
