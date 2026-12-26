<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\Form\EnumOptionsHelper;
use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\FormTab;
use Shipard\Core\Form\RecalculateResult;
use Shipard\Core\Form\TableForm;

/**
 * Formulář kasy (#222 D2, D3): Základní údaje a záložka Tlačítka se
 * sub-tabulkou skupin. Skupina se otevírá v dialogu, který má vlastní
 * sub-tabulku tlačítek ({@see GroupsForm}) — kasa → skupiny → tlačítka.
 *
 * Skupiny a tlačítka jdou měnit jen u kasy v Konceptu a V opravě (U8);
 * u kasy V pořádku je celý formulář i s oběma sub-tabulkami jen ke čtení.
 */
class RegistersForm extends TableForm
{
    public const string GROUPS_TAB = 'groups';
    public const string GROUPS_FORM_ID = 'economy.pos.groups';

    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $basic = $this->tab('basic', 'Základní údaje')
            ->section()
                ->col()
                    // Kód nové kasy se navrhuje z názvu (recalculate).
                    ->input('name', required: true, triggers: $isNew ? 'reload' : null)
                    ->input('code', hint: $this->formText(
                        'economy.pos.formTexts',
                        'register.codeHint',
                        'Unique code of the register — data sets refer to the register by it. Left empty, it is filled in from the name on save; renaming the register does not change it.',
                    ))
                    ->lookup(
                        'cash_desk',
                        table: 'economy_codebooks_cash_desks',
                        required: true,
                        hint: $this->formText('economy.pos.formTexts', 'register.cashDeskHint', 'Sales of the register go to this cash desk. It must be in the home currency; one cash desk may serve several registers.'),
                    )
                    ->input('notice')
                    ->number('sort_order')

            ->section(title: 'Úhrady')
                ->col()
                    ->checkbox('pay_cash')
                    ->checkbox('pay_card')
                    // Zaškrtávací pole nápovědu nekreslí — jde pod ně jako blok obsahu.
                    ->content([[
                        'type' => 'hint',
                        'text' => $this->formText('economy.pos.formTexts', 'register.payCardHint', 'Card payment needs the default payment terminal of the cash desk — confirmed and with a balance partner.'),
                    ]])
                    ->checkbox('show_payment_buttons')
                    ->content([[
                        'type' => 'hint',
                        'text' => $this->formText('economy.pos.formTexts', 'register.paymentButtonsHint', 'Without the buttons, payment opens by tapping the amount.'),
                    ]])

            ->section(title: 'Prodej')
                ->col()
                    ->checkbox('allow_item_search')
                    ->checkbox('allow_price_change')
                    ->select('receipt_print', options: $this->cfgOptions(RegisterDocument::RECEIPT_PRINT_CFG), required: true)
                    ->select(
                        'receipt_width',
                        options: $this->cfgOptions(RegisterDocument::RECEIPT_WIDTH_CFG, 'enumInt'),
                        required: true,
                        hint: $this->formText('economy.pos.formTexts', 'register.receiptWidthHint', 'Width of the receipt shown on the register and printed from a browser. A printer in the Shipard app follows its own profile.'),
                    )
                    ->checkbox('open_drawer')
                    ->content([[
                        'type' => 'hint',
                        'text' => $this->formText('economy.pos.formTexts', 'register.printHint', 'In the Shipard app the receipt prints on the receipt printer of the device. In a browser it prints through the print dialog of the browser; the drawer opens only in the app.'),
                    ]])
            ->build();

        $groups = $this->subtableTab(
            self::GROUPS_TAB,
            'Tlačítka',
            GroupDocument::TABLE,
            GroupDocument::REGISTER_COLUMN,
            self::GROUPS_FORM_ID,
            orderColumn: 'order_pos',
        );

        return new FormDefinition(
            table: $this->table,
            title: 'Kasa',
            titleNew: 'Nová kasa',
            tabs: [$basic, $groups],
        );
    }

    /**
     * Nová kasa dostane návrh kódu, jakmile má název — dokud je kód prázdný.
     * Vyplněný kód se nepřepisuje; prázdný při uložení doplní
     * `RegisterDocument`.
     */
    public function recalculate(string $changedColumn, array $data): RecalculateResult
    {
        $isNew = empty($data['id']);
        if ($isNew && $changedColumn === 'name'
            && trim((string) ($data['code'] ?? '')) === ''
            && trim((string) ($data['name'] ?? '')) !== ''
            && $this->db !== null
        ) {
            $data['code'] = new RegisterCodeGenerator($this->db->getDibiConnection())
                ->generate(['id' => null] + $data);
        }
        return new RecalculateResult($this->buildFormDefinition($data, $isNew), $data);
    }

    /** Skupiny kasy: název a počet tlačítek — počty jedním dotazem. */
    public function renderSubtable(FormTab $tab, array $rows, array $parentData): array
    {
        if ($tab->id !== self::GROUPS_TAB) {
            return parent::renderSubtable($tab, $rows, $parentData);
        }
        $counts = $this->buttonCounts(array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $rows));

        $out = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $out[] = ['id' => $id, 'cells' => [
                'name'    => (string) ($row['name'] ?? ''),
                'buttons' => (string) ($counts[$id] ?? 0),
            ]];
        }

        return [
            'columns' => [
                ['id' => 'name', 'label' => $this->subtableLabel(GroupDocument::TABLE, 'name', 'Název'), 'grow' => true],
                [
                    'id'    => 'buttons',
                    'label' => $this->formText('economy.pos.formTexts', 'groups.buttonCount', 'Buttons'),
                    'align' => 'right',
                    'width' => 100,
                ],
            ],
            'rows'         => $out,
            'order_column' => 'order_pos',
            'title_column' => null,
        ];
    }

    /**
     * Počty tlačítek skupin (přepsatelné v testech).
     *
     * @param list<int> $groupIds
     * @return array<int, int> id skupiny → počet
     */
    protected function buttonCounts(array $groupIds): array
    {
        if ($this->db === null || $groupIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT `button_group`, COUNT(*) AS cnt FROM `' . ButtonDocument::TABLE . '`'
            . ' WHERE `button_group` IN %in GROUP BY `button_group`',
            $groupIds,
        ) as $row) {
            $out[(int) $row['button_group']] = (int) $row['cnt'];
        }
        return $out;
    }

    /**
     * @param 'enumInt'|'enumString' $type
     * @return list<array{value: int|string, label: string}>
     */
    private function cfgOptions(string $cfgItem, string $type = 'enumString'): array
    {
        $cfg = $this->config?->cfgItem($cfgItem);
        return is_array($cfg) ? EnumOptionsHelper::fromCfgData($cfg, $type, $cfgItem) : [];
    }
}
