<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\FormTab;
use Shipard\Core\Form\SubtableCellFormatter;
use Shipard\Core\Form\TableForm;
use Shipard\Core\Settings\SettingsStore;

/**
 * Skupina tlačítek (#222 D3) — dialog sub-tabulky ve formuláři kasy
 * s vlastní sub-tabulkou tlačítek. Nová skupina proto po Přidat zůstane
 * otevřená a tlačítka se zakládají hned pod ní.
 *
 * Řádek tlačítka: kód položky, text (vlastní, jinak název položky), položka,
 * cena, dotaz, barva a štítek, když položku dnes prodat nejde (U9). Cenu
 * a důvod dává {@see ButtonAvailability} pro všechna tlačítka najednou.
 */
class GroupsForm extends TableForm
{
    public const string BUTTONS_TAB = 'buttons';
    public const string BUTTONS_FORM_ID = 'economy.pos.buttons';

    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $basic = $this->tab('basic', 'Skupina')
            ->section()
                ->col()
                    ->input(
                        'name',
                        required: true,
                        hint: $isNew
                            ? $this->formText('economy.pos.formTexts', 'group.newHint', 'After adding the group stays open — its buttons are added on the Buttons tab.')
                            : null,
                    )
            ->build();

        $buttons = $this->subtableTab(
            self::BUTTONS_TAB,
            'Tlačítka',
            ButtonDocument::TABLE,
            ButtonDocument::GROUP_COLUMN,
            self::BUTTONS_FORM_ID,
            orderColumn: 'order_pos',
        );

        return new FormDefinition(
            table: $this->table,
            title: 'Skupina tlačítek',
            titleNew: 'Nová skupina tlačítek',
            tabs: [$basic, $buttons],
        );
    }

    public function renderSubtable(FormTab $tab, array $rows, array $parentData): array
    {
        if ($tab->id !== self::BUTTONS_TAB) {
            return parent::renderSubtable($tab, $rows, $parentData);
        }
        $table = ButtonDocument::TABLE;
        $availability = $this->availability();
        $availability?->preload(array_column($rows, 'item'));
        $texts = Texts::of($this->config);

        $out = [];
        foreach ($rows as $row) {
            $ask = (string) ($row['ask'] ?? ButtonDocument::ASK_NONE);
            $state = $availability?->of((int) ($row['item'] ?? 0), $ask);
            $ownLabel = trim((string) ($row['label'] ?? ''));
            $itemName = (string) ($state?->name ?? '');

            $cells = [
                'code'  => (string) ($state?->code ?? ''),
                // Text převzatý z položky je tlumený — vlastní text tlačítko nemá.
                'label' => $ownLabel !== '' ? $ownLabel : ['text' => $itemName, 'class' => 'muted'],
                // Název položky jen vedle vlastního textu; jinak ho už nese text tlačítka.
                'item'  => $ownLabel !== '' ? $itemName : '',
                'price' => SubtableCellFormatter::money($state?->price) ?? '',
                'ask'   => $ask === ButtonDocument::ASK_NONE ? '' : $this->cfgItemLabel(ButtonDocument::ASKS_CFG, $ask),
                'color' => $this->cfgItemLabel(ButtonDocument::COLORS_CFG, (string) ($row['color'] ?? ButtonDocument::COLOR_DEFAULT)),
            ];
            if ($state?->reason !== null) {
                $cells['state'] = ['text' => ButtonAvailability::reasonLabel($texts, $state->reason), 'badge' => 'warning'];
            }
            $out[] = ['id' => (int) ($row['id'] ?? 0), 'cells' => $cells];
        }

        $priceLabel = $availability?->isVatPayer() === false
            ? $this->formText('economy.pos.formTexts', 'buttons.price', 'Price')
            : $this->formText('economy.pos.formTexts', 'buttons.priceWithVat', 'Price incl. VAT');

        return [
            'columns' => [
                // Kód položky první: úzká sub-tabulka dává text tlačítka na vlastní
                // linku a potřebuje před ním sloupec (`title_column`, #209 D174).
                ['id' => 'code', 'label' => $this->subtableLabel('economy_items', 'code', 'Kód'), 'width' => 130],
                ['id' => 'label', 'label' => $this->subtableLabel($table, 'label', 'Text tlačítka'), 'grow' => true],
                ['id' => 'item', 'label' => $this->subtableLabel($table, 'item', 'Položka'), 'grow' => true],
                ['id' => 'price', 'label' => $priceLabel, 'align' => 'right', 'width' => 110],
                ['id' => 'ask', 'label' => $this->subtableLabel($table, 'ask', 'Dotaz'), 'width' => 100],
                ['id' => 'color', 'label' => $this->subtableLabel($table, 'color', 'Barva'), 'width' => 100],
                ['id' => 'state', 'label' => $this->formText('economy.pos.formTexts', 'buttons.state', 'Cannot be sold'), 'width' => 190],
            ],
            'rows'         => $out,
            'order_column' => 'order_pos',
            'title_column' => 'label',
        ];
    }

    /** Prodejnost položek k dnešku (přepsatelné v testech); `null` bez databáze nebo konfigurace. */
    protected function availability(): ?ButtonAvailability
    {
        if ($this->db === null || $this->config === null) {
            return null;
        }
        return ButtonAvailability::create($this->db, $this->config, $this->dsConfig, new SettingsStore($this->db), date('Y-m-d'));
    }
}
