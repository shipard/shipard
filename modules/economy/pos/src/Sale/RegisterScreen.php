<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\Texts;

/**
 * Co prodejní obrazovka potřebuje k otevření kasy (#222 D6, U9, U17, U24):
 * nastavení kasy, skupiny s tlačítky, která dnes jdou prodat, a rozpracovaný
 * prodej tohoto prohlížeče.
 *
 * **Tlačítko s neprodejnou položkou se neposílá** (U9) — jestli jde prodat
 * a za kolik, říká jen {@see ButtonAvailability}; skupina bez tlačítek
 * zmizí s nimi. Cena tlačítka je cena k dnešku: u plátce s DPH, u neplátce
 * jediná cena položky; `null` = tlačítko se na cenu ptá.
 */
final class RegisterScreen
{
    public function __construct(
        private readonly Registers $registers,
        private readonly SaleStore $store,
        private readonly ButtonAvailability $availability,
        private readonly Texts $texts,
    ) {}

    /**
     * Kasy k výběru. Která kasa je pro zařízení pevná, doplní task s kasou
     * na zařízení (U22, U23) — do té doby žádná.
     *
     * @return array{registers: list<array<string, mixed>>, fixed: ?int}
     */
    public function registers(): array
    {
        $list = [];
        foreach ($this->registers->sellableList() as $row) {
            $list[] = [
                'id'       => (int) $row['id'],
                'name'     => (string) $row['name'],
                'cashDesk' => (string) ($row['cash_desk_name'] ?? ''),
            ];
        }
        return ['registers' => $list, 'fixed' => null];
    }

    /**
     * @param ?string $saleUuid prodej, který si prohlížeč pamatuje
     * @return array<string, mixed>
     */
    public function open(int $registerId, ?string $saleUuid, string $currency, string $today): array
    {
        $register = $this->registers->sellable($registerId)
            ?? throw MiniAppInputException::field('register', 'register_unavailable', $this->texts->t(
                'sale.registerUnavailable',
                'This register cannot be used for selling right now.',
            ));

        return [
            'register' => [
                'id'                 => (int) $register['id'],
                'name'               => (string) $register['name'],
                'payCash'            => !empty($register['pay_cash']),
                'payCard'            => !empty($register['pay_card']),
                'showPaymentButtons' => !empty($register['show_payment_buttons']),
                'allowItemSearch'    => !empty($register['allow_item_search']),
                'allowPriceChange'   => !empty($register['allow_price_change']),
            ],
            'vatPayer' => $this->availability->isVatPayer(),
            'currency' => $currency,
            'today'    => $today,
            'groups'   => $this->groups($registerId),
            'sale'     => $this->sale($registerId, $saleUuid),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function groups(int $registerId): array
    {
        $buttons = $this->registers->buttons($registerId);
        $this->availability->preload(array_column($buttons, 'item'));

        $byGroup = [];
        foreach ($buttons as $button) {
            $ask = (string) ($button['ask'] ?? 'none');
            $state = $this->availability->of((int) $button['item'], $ask);
            if (!$state->isAvailable()) {
                continue;
            }
            $label = trim((string) ($button['label'] ?? ''));
            $byGroup[(int) $button['button_group']][] = [
                'id'    => (int) $button['id'],
                'item'  => (int) $button['item'],
                'text'  => $label !== '' ? $label : $state->name,
                'unit'  => $state->unit,
                'color' => (string) ($button['color'] ?? 'gray'),
                'ask'   => $ask,
                'price' => $state->price !== null ? round($state->price, SaleRows::PRICE_DECIMALS) : null,
            ];
        }

        $groups = [];
        foreach ($this->registers->groups($registerId) as $group) {
            $id = (int) $group['id'];
            if (isset($byGroup[$id])) {
                $groups[] = ['id' => $id, 'name' => (string) $group['name'], 'buttons' => $byGroup[$id]];
            }
        }
        return $groups;
    }

    /**
     * Rozpracovaný prodej prohlížeče. Prodej jiné kasy a prodej, který server
     * nezná, je `null`; dokončený se vrací bez řádků, aby ho prohlížeč
     * přestal nabízet.
     *
     * @return array<string, mixed>|null
     */
    private function sale(int $registerId, ?string $saleUuid): ?array
    {
        $stored = $saleUuid !== null ? $this->store->find($saleUuid) : null;
        if ($stored === null || $stored->register !== $registerId) {
            return null;
        }
        if (!$stored->isOpen()) {
            return ['uuid' => $stored->uuid, 'state' => $stored->state];
        }
        return $stored->toArray();
    }
}
