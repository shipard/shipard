<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\Form\EnumOptionsHelper;
use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\SubtableCellFormatter;
use Shipard\Core\Form\TableForm;
use Shipard\Core\Settings\SettingsStore;

/**
 * Tlačítko kasy (#222 D3, U5–U7) — dialog sub-tabulky ve formuláři skupiny:
 * položka, vlastní text, dotaz a barva.
 *
 * Pod položkou formulář rovnou říká, za kolik se dnes prodá, nebo proč ji
 * na tlačítko dát nejde ({@see ButtonAvailability}) — uložení by to odmítlo
 * stejným důvodem. Položku jde z pole upravit (chybějící cena, daňová
 * skupina), nová se odtud nezakládá.
 */
class ButtonsForm extends TableForm
{
    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $ask = (string) ($data['ask'] ?? ButtonDocument::ASK_NONE);
        $itemId = (int) ($data['item'] ?? 0);

        $col = $this->tab('basic', 'Tlačítko')
            ->section()
                ->col()
                    ->lookup(
                        'item',
                        table: 'economy_items',
                        required: true,
                        triggers: 'reload',
                        editForm: true,
                        editTriggers: true,
                    );

        $blocks = $itemId > 0 ? $this->itemBlocks($itemId, $ask) : [];
        if ($blocks !== []) {
            $col = $col->content($blocks);
        }

        $tab = $col
            ->input(
                'label',
                hint: $this->formText('economy.pos.formTexts', 'button.labelHint', 'Left empty, the button shows the item name.'),
            )
            ->select(
                'ask',
                options: $this->cfgOptions(ButtonDocument::ASKS_CFG),
                required: true,
                triggers: 'reload',
                hint: $this->formText('economy.pos.formTexts', 'button.askHint', 'What the button asks for when pressed. An item without a price needs the price question.'),
            )
            ->select('color', options: $this->cfgOptions(ButtonDocument::COLORS_CFG), required: true)
            ->build();

        return new FormDefinition(
            table: $this->table,
            title: 'Tlačítko',
            titleNew: 'Nové tlačítko',
            tabs: [$tab],
        );
    }

    /** Nové tlačítko: šedá, bez dotazu — výchozí hodnoty sloupců výslovně, aby je formulář ukázal. */
    public function applyNewRecordDefaults(array &$data): void
    {
        $data['color'] ??= ButtonDocument::COLOR_DEFAULT;
        $data['ask'] ??= ButtonDocument::ASK_NONE;
    }

    /**
     * Co o položce platí dnes: cena, nebo důvod, proč ji prodat nejde.
     *
     * @return list<array<string, mixed>>
     */
    private function itemBlocks(int $itemId, string $ask): array
    {
        $availability = $this->availability();
        if ($availability === null) {
            return [];
        }
        $state = $availability->of($itemId, $ask);
        if ($state->reason !== null) {
            return [[
                'type' => 'notice',
                'tone' => 'warning',
                'text' => ButtonAvailability::refusal(Texts::of($this->config), $state->reason),
            ]];
        }
        if ($state->price === null) {
            return [[
                'type' => 'hint',
                'text' => $this->formText('economy.pos.formTexts', 'button.noPrice', 'The item has no price — the button asks for it.'),
            ]];
        }
        $price = (string) SubtableCellFormatter::money($state->price);
        return [[
            'type' => 'hint',
            'text' => $availability->isVatPayer()
                ? $this->formText('economy.pos.formTexts', 'button.priceWithVat', 'Price today: {price} incl. VAT.', ['price' => $price])
                : $this->formText('economy.pos.formTexts', 'button.price', 'Price today: {price}.', ['price' => $price]),
        ]];
    }

    /** Prodejnost položek k dnešku (přepsatelné v testech); `null` bez databáze nebo konfigurace. */
    protected function availability(): ?ButtonAvailability
    {
        if ($this->db === null || $this->config === null) {
            return null;
        }
        return ButtonAvailability::create($this->db, $this->config, $this->dsConfig, new SettingsStore($this->db), date('Y-m-d'));
    }

    /** @return list<array{value: int|string, label: string}> */
    private function cfgOptions(string $cfgItem): array
    {
        $cfg = $this->config?->cfgItem($cfgItem);
        return is_array($cfg) ? EnumOptionsHelper::fromCfgData($cfg, 'enumString', $cfgItem) : [];
    }
}
