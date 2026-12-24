<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Device;

use Shipard\Core\Form\FormTab;
use Shipard\Core\Form\ModuleFormTab;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Module\Economy\Pos\RegisterDocument;
use Shipard\Module\Economy\Pos\Texts;

/**
 * Záložka Kasa ve formuláři zařízení (#222 U22): výběr kasy, která se na
 * zařízení otevře. Sloupec `pos_register` přidává zařízení extension
 * doplňku a ukládá ho běžné uložení formuláře; že kasa patří pokladně
 * zařízení, hlídá {@see DeviceRegisterHandler}.
 *
 * Nabízí kasy mimo archiv a koš; právě vybraná kasa zůstává v nabídce,
 * i když už prodávat nejde, aby šla vidět a odebrat. Kasa, na které teď
 * prodávat nejde (Koncept, archiv), to má v popisku. Bez jediné kasy se
 * záložka nezobrazí.
 */
class DeviceRegisterFormTab extends ModuleFormTab
{
    public function build(array $data, bool $isNew, ModuleExtensionContext $context): ?FormTab
    {
        $selected = (int) ($data[DeviceSettings::REGISTER_COLUMN] ?? 0);
        $t = Texts::of($context->config);

        $options = [];
        foreach ($this->loadRegisters($context, $selected) as $register) {
            $label = (string) $register['name'];
            $cashDesk = trim((string) ($register['cash_desk_name'] ?? ''));
            if ($cashDesk !== '') {
                $label .= ' — ' . $cashDesk;
            }
            if (!in_array((int) $register['docState'], RegisterDocument::SELLING_STATES, true)) {
                $label .= ' ' . $t->t('device.notSelling', '(not selling now)');
            }
            $options[] = ['value' => (int) $register['id'], 'label' => $label];
        }
        if ($options === []) {
            return null;
        }

        return $this->tab($context, 'register', $t->t('device.tab', 'Point of sale'), 'cash-register')
            ->section()
                ->col()
                    ->select(
                        DeviceSettings::REGISTER_COLUMN,
                        options: $options,
                        hint: $t->t(
                            'device.registerHint',
                            'The point of sale on this device opens this register and no other can be picked. Left empty, the operator picks — from the registers of the device\'s cash desk, or from all of them when the device has no cash desk.',
                        ),
                    )
            ->build();
    }

    /**
     * Kasy mimo archiv a koš a právě vybraná kasa (přepsatelné v testech).
     *
     * @return list<array<string, mixed>>
     */
    protected function loadRegisters(ModuleExtensionContext $context, int $selected): array
    {
        return $context->db->fetchAll(
            'SELECT r.[id], r.[name], r.[docState], d.[name] AS cash_desk_name'
            . ' FROM %n r LEFT JOIN [economy_codebooks_cash_desks] d ON d.[id] = r.[cash_desk]'
            . ' WHERE r.[docState] IN %in OR r.[id] = %i'
            . ' ORDER BY r.[sort_order], r.[name], r.[id]',
            RegisterDocument::TABLE,
            RegisterDocument::LIVE_STATES,
            $selected,
        );
    }
}
