<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\Device\DeviceSettings;
use Shipard\Module\Economy\Pos\RegisterDocument;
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
        private readonly Payables $payables,
        private readonly ?DeviceSettings $devices = null,
    ) {}

    /**
     * Kasy k výběru podle zařízení (U22–U24).
     *
     * - **Kasa zařízení**, na které jde prodávat, je pevná (`fixed`)
     *   a nabídka nese jen ji.
     * - Kasa zařízení, na které prodávat nejde (Koncept, archiv, koš,
     *   zmizela resetem), platí jako nevyplněná a odpověď to říká
     *   (`fixedUnavailable`).
     * - **Pokladna zařízení** kasu nepřebíjí: bez kasy jen zúží nabídku na
     *   své kasy (`deviceCashDesk` = název pokladny, i když žádnou nemá).
     * - Zařízení, které server nezná, nabídku nemění — `deviceId` je
     *   nápověda, ne oprávnění.
     *
     * @return array{registers: list<array<string, mixed>>, fixed: ?int, fixedUnavailable: bool, deviceCashDesk: ?string}
     */
    public function registers(mixed $deviceId = null): array
    {
        $rows = $this->registers->sellableList();
        $device = $this->devices?->of($deviceId);
        $fixed = null;
        $fixedUnavailable = false;
        $deviceCashDesk = null;

        if ($device !== null && $device->register > 0) {
            $own = array_values(array_filter(
                $rows,
                static fn (array $row): bool => (int) $row['id'] === $device->register,
            ));
            if ($own !== []) {
                $rows = $own;
                $fixed = $device->register;
            } else {
                $fixedUnavailable = true;
            }
        }
        if ($device !== null && $fixed === null && $device->cashDesk > 0) {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => (int) ($row['cash_desk'] ?? 0) === $device->cashDesk,
            ));
            $deviceCashDesk = $device->cashDeskName;
        }

        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'id'       => (int) $row['id'],
                'name'     => (string) $row['name'],
                'cashDesk' => (string) ($row['cash_desk_name'] ?? ''),
            ];
        }
        return [
            'registers'        => $list,
            'fixed'            => $fixed,
            'fixedUnavailable' => $fixedUnavailable,
            'deviceCashDesk'   => $deviceCashDesk,
        ];
    }

    /**
     * @param ?string $saleUuid prodej, který si prohlížeč pamatuje
     * @param list<int|float> $quickCash rychlé bankovky měny kasy (U31), prázdné = měna je nemá
     * @return array<string, mixed>
     */
    public function open(int $registerId, ?string $saleUuid, string $currency, string $today, array $quickCash = []): array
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
                // Kasa kartu přijímá, ale platit jí teď nejde — důvod slovy (U32).
                'cardRefusal'        => !empty($register['pay_card']) ? $this->payables->cardRefusal($register) : null,
                'showPaymentButtons' => !empty($register['show_payment_buttons']),
                'allowItemSearch'    => !empty($register['allow_item_search']),
                'allowPriceChange'   => !empty($register['allow_price_change']),
                'receiptPrint'       => (string) ($register['receipt_print'] ?? 'onRequest'),
                // Šířka papíru v mm pro zobrazení a tisk z prohlížeče (U49).
                'receiptWidth'       => (int) ($register['receipt_width'] ?? 0) ?: RegisterDocument::RECEIPT_WIDTH_DEFAULT,
                'openDrawer'         => !empty($register['open_drawer']),
            ],
            'vatPayer' => $this->availability->isVatPayer(),
            'currency' => $currency,
            'today'    => $today,
            'quickCash' => array_values(array_map('floatval', $quickCash)),
            'groups'   => $this->groups($registerId),
            'sale'     => $this->sale($register, $saleUuid),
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
     * Prodej prohlížeče. Prodej jiné kasy a prodej, který server nezná, je
     * `null`. Rozpracovaný nese částky k úhradě (`payables`, U30); dokončený
     * se vrací bez řádků s výsledkem úhrady (`paid`) — po obnovení stránky se
     * tak otevře s výsledkem, ne jako prázdný (U34).
     *
     * @param array<string, mixed> $register
     * @return array<string, mixed>|null
     */
    private function sale(array $register, ?string $saleUuid): ?array
    {
        $stored = $saleUuid !== null ? $this->store->find($saleUuid) : null;
        if ($stored === null || $stored->register !== (int) $register['id']) {
            return null;
        }
        if (!$stored->isOpen()) {
            return $stored->toPaidArray();
        }
        return $stored->toArray() + ['payables' => $this->payables->of($register, $stored->total)];
    }
}
