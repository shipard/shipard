<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Settings\KeyValueStore;
use Shipard\Module\Economy\Items\ItemPrice;
use Shipard\Module\Economy\Items\ItemVatRate;
use Shipard\Module\Economy\Items\ItemVatRateResult;
use Shipard\Module\Economy\Items\VatGroupResolver;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Jde položka tlačítka dnes prodat? (#222 U9, D13) — **jediné místo**,
 * které to říká: seznam tlačítek ve formuláři kasy, uložení tlačítka,
 * převzetí tlačítek a později prodejní obrazovka.
 *
 * Položka jde prodat, když žije (Koncept, V pořádku, V opravě), dnešek je
 * v její platnosti, u plátce má daňovou skupinu, která dnes dává kód DPH se
 * sazbou, a má cenu — nebo se tlačítko na cenu ptá. Neplátce skupinu neřeší.
 * První nesplněná podmínka je důvod; pořadí je pořadí konstant.
 *
 * Kasa položce v ničem nebrání: tlačítko s neprodejnou položkou zůstává,
 * jen má v seznamu štítek a prodej ho nenabídne.
 *
 * Položky a jejich skupiny se čtou hromadně ({@see preload()}): seznam
 * tlačítek stojí tři dotazy, ne dotaz na tlačítko. Dnešek a plátcovství
 * dává volající (#179 D4).
 */
class ButtonAvailability
{
    public const string ITEM_MISSING = 'itemMissing';
    public const string ITEM_TRASHED = 'itemTrashed';
    public const string ITEM_ARCHIVED = 'itemArchived';
    public const string NOT_YET_VALID = 'notYetValid';
    public const string EXPIRED = 'expired';
    public const string NO_VAT_GROUP = 'noVatGroup';
    public const string NO_VAT_CODE = 'noVatCode';
    public const string NO_VAT_RATE = 'noVatRate';
    public const string NO_PRICE = 'noPrice';

    public const array REASONS = [
        self::ITEM_MISSING, self::ITEM_TRASHED, self::ITEM_ARCHIVED, self::NOT_YET_VALID, self::EXPIRED,
        self::NO_VAT_GROUP, self::NO_VAT_CODE, self::NO_VAT_RATE, self::NO_PRICE,
    ];

    /** Dotaz tlačítka na cenu — položka pak cenu mít nemusí (U5). */
    public const string ASK_PRICE = 'price';

    private const int STATE_ARCHIVE = 70;
    private const int STATE_TRASH = 90;

    /** @var array<int, array<string, mixed>|null> položky podle id, `null` = neexistuje */
    private array $items = [];

    public function __construct(
        private readonly ?DataSourceConnection $db,
        private readonly VatGroupResolver $groups,
        private readonly ItemVatRate $rates,
        private readonly bool $vatPayer,
        private readonly string $country,
        private readonly string $today,
    ) {}

    /**
     * Služba nad zdrojem dat: plátce = `economy.vatAgenda` není výslovně
     * vypnutá, země zdroje dat, dnešek od volajícího.
     */
    public static function create(
        DataSourceConnection $db,
        ConfigRuntime $config,
        ?DataSourceConfig $dsConfig,
        ?KeyValueStore $settings,
        string $today,
    ): self {
        $rates = new VatRateResolver($config);
        $groups = new VatGroupResolver($db, $rates);
        return new self(
            $db,
            $groups,
            new ItemVatRate($groups, $rates),
            $settings?->get('economy.vatAgenda') !== false,
            $dsConfig?->getCountry() ?? 'cz',
            $today,
        );
    }

    /** Plátce DPH — cena tlačítka je cena s DPH; neplátce má jedinou cenu. */
    public function isVatPayer(): bool
    {
        return $this->vatPayer;
    }

    /**
     * Načte položky, které instance ještě nezná, a jejich daňové skupiny.
     *
     * @param list<int|string|null> $itemIds
     */
    public function preload(array $itemIds): void
    {
        $missing = [];
        foreach ($itemIds as $id) {
            $id = (int) $id;
            if ($id > 0 && !array_key_exists($id, $this->items)) {
                $missing[$id] = true;
            }
        }
        if ($missing === []) {
            return;
        }
        $ids = array_keys($missing);
        foreach ($ids as $id) {
            $this->items[$id] = null;
        }
        $groupIds = [];
        foreach ($this->loadItems($ids) as $row) {
            $this->items[(int) $row['id']] = $row;
            if ((int) ($row['vat_group'] ?? 0) > 0) {
                $groupIds[] = (int) $row['vat_group'];
            }
        }
        if ($this->vatPayer && $groupIds !== []) {
            $this->groups->preload(array_values(array_unique($groupIds)));
        }
    }

    /**
     * Stav položky pro tlačítko s daným dotazem.
     *
     * @param string $ask `economy.pos.buttonAsks` — s dotazem na cenu položka cenu mít nemusí
     */
    public function of(int $itemId, string $ask = 'none'): ButtonItemState
    {
        $this->preload([$itemId]);
        $item = $this->items[$itemId] ?? null;
        if ($item === null) {
            return new ButtonItemState($itemId, false, '', '', null, self::ITEM_MISSING);
        }
        $name = (string) ($item['name'] ?? '');
        $noVat = self::priceOrNull($item['sales_price_no_vat'] ?? null);
        $withVat = self::priceOrNull($item['sales_price_with_vat'] ?? null);

        $reason = $this->lifeReason($item);
        $price = $noVat ?? $withVat;

        if ($this->vatPayer) {
            $rate = $this->rateOf($item);
            $price = $withVat ?? ($noVat !== null && $rate?->pct !== null ? ItemPrice::withVat($noVat, $rate->pct) : null);
            $reason ??= self::vatReasonOf($rate);
        }
        if ($price === null && $ask !== self::ASK_PRICE) {
            $reason ??= self::NO_PRICE;
        }

        return new ButtonItemState(
            $itemId,
            true,
            $name,
            trim((string) ($item['code'] ?? '')),
            $price,
            $reason,
            trim((string) ($item['unit_shortcut'] ?? '')),
        );
    }

    /**
     * Důvod, proč položka dnes nemá sazbu DPH (`NO_VAT_GROUP`, `NO_VAT_CODE`,
     * `NO_VAT_RATE`) — **bez ohledu na ostatní důvody** neprodejnosti; `null`
     * = sazbu má, položka neexistuje, nebo zdroj dat není plátce. Úhrada jím
     * hlídá řádek, který v prodeji už je (U37): archiv ani konec platnosti
     * úhradě nebrání, ztracená daňová skupina ano.
     */
    public function vatReason(int $itemId): ?string
    {
        if (!$this->vatPayer) {
            return null;
        }
        $this->preload([$itemId]);
        $item = $this->items[$itemId] ?? null;

        return $item === null ? null : self::vatReasonOf($this->rateOf($item));
    }

    /**
     * Dnešní sazba daňové skupiny položky; `null` = položka skupinu nemá.
     *
     * @param array<string, mixed> $item
     */
    private function rateOf(array $item): ?ItemVatRateResult
    {
        $groupId = (int) ($item['vat_group'] ?? 0);

        return $groupId > 0 ? $this->rates->at($groupId, $this->country, $this->today) : null;
    }

    private static function vatReasonOf(?ItemVatRateResult $rate): ?string
    {
        return match (true) {
            $rate === null => self::NO_VAT_GROUP,
            $rate->hasRate() => null,
            $rate->reason === ItemVatRateResult::NO_RATE => self::NO_VAT_RATE,
            default => self::NO_VAT_CODE,
        };
    }

    /** Krátký štítek důvodu do seznamu tlačítek. */
    public static function reasonLabel(Texts $texts, string $reason): string
    {
        return match ($reason) {
            self::ITEM_MISSING => $texts->t('reason.itemMissing', 'item does not exist'),
            self::ITEM_TRASHED => $texts->t('reason.itemTrashed', 'item deleted'),
            self::ITEM_ARCHIVED => $texts->t('reason.itemArchived', 'item archived'),
            self::NOT_YET_VALID => $texts->t('reason.notYetValid', 'item not valid yet'),
            self::EXPIRED => $texts->t('reason.expired', 'item validity ended'),
            self::NO_VAT_GROUP => $texts->t('reason.noVatGroup', 'no VAT group'),
            self::NO_VAT_CODE => $texts->t('reason.noVatCode', 'VAT group has no code today'),
            self::NO_VAT_RATE => $texts->t('reason.noVatRate', 'VAT code has no rate today'),
            self::NO_PRICE => $texts->t('reason.noPrice', 'no price'),
            default => $reason,
        };
    }

    /** Celá věta důvodu — proč položku na tlačítko dát nejde. */
    public static function refusal(Texts $texts, string $reason): string
    {
        return match ($reason) {
            self::ITEM_MISSING => $texts->t('refuse.itemMissing', 'The item does not exist.'),
            self::ITEM_TRASHED => $texts->t('refuse.itemTrashed', 'The item is deleted — it cannot be put on a button.'),
            self::ITEM_ARCHIVED => $texts->t('refuse.itemArchived', 'The item is archived — it cannot be put on a button.'),
            self::NOT_YET_VALID => $texts->t('refuse.notYetValid', 'The item is not valid yet — it cannot be put on a button.'),
            self::EXPIRED => $texts->t('refuse.expired', 'The validity of the item has ended — it cannot be put on a button.'),
            self::NO_VAT_GROUP => $texts->t('refuse.noVatGroup', 'The item has no VAT group — set it on the item first.'),
            self::NO_VAT_CODE => $texts->t('refuse.noVatCode', 'The VAT group of the item has no VAT code today.'),
            self::NO_VAT_RATE => $texts->t('refuse.noVatRate', 'The VAT code of the item has no rate today.'),
            self::NO_PRICE => $texts->t('refuse.noPrice', 'The item has no price — such a button must ask for the price.'),
            default => $reason,
        };
    }

    /**
     * Stav a platnost položky — to, co s daní ani cenou nesouvisí.
     *
     * @param array<string, mixed> $item
     */
    private function lifeReason(array $item): ?string
    {
        $docState = (int) ($item['docState'] ?? 0);
        if ($docState === self::STATE_TRASH) {
            return self::ITEM_TRASHED;
        }
        if ($docState === self::STATE_ARCHIVE) {
            return self::ITEM_ARCHIVED;
        }
        $from = self::dateOrNull($item['valid_from'] ?? null);
        if ($from !== null && $this->today < $from) {
            return self::NOT_YET_VALID;
        }
        $to = self::dateOrNull($item['valid_to'] ?? null);
        if ($to !== null && $this->today > $to) {
            return self::EXPIRED;
        }
        return null;
    }

    /** Cena položky; prázdná a nulová = položka cenu nemá. */
    private static function priceOrNull(mixed $value): ?float
    {
        return (float) ($value ?? 0) !== 0.0 ? (float) $value : null;
    }

    private static function dateOrNull(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $text = trim((string) ($value ?? ''));
        return $text === '' || str_starts_with($text, '0000') ? null : substr($text, 0, 10);
    }

    // ── DB přístup (přepsatelné v testech) ──────────────────────────────────

    /**
     * Položky podle id — jedním dotazem, se zkratkou jednotky pro řádek prodeje.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    protected function loadItems(array $ids): array
    {
        if ($this->db === null || $ids === []) {
            return [];
        }
        return $this->db->fetchAll(
            'SELECT i.`id`, i.`code`, i.`name`, i.`vat_group`, i.`sales_price_no_vat`, i.`sales_price_with_vat`,'
            . ' i.`valid_from`, i.`valid_to`, i.`docState`, u.`shortcut` AS `unit_shortcut`'
            . ' FROM `economy_items` i LEFT JOIN `core_units` u ON u.`id` = i.`unit`'
            . ' WHERE i.`id` IN %in',
            $ids,
        );
    }
}
