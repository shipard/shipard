<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

use Shipard\Module\Docs\Core\DocRowCalculator;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\Texts;

/**
 * Řádky prodeje kasy (#222 U16, U19, U20): ze vstupu prodejní obrazovky,
 * řádků uložených na serveru a dnešního stavu položek udělá **potvrzené
 * řádky** s textem, jednotkou, cenou a částkou. Bez databáze — stav položek
 * dává {@see ButtonAvailability}, tlačítka kasy volající.
 *
 * Řádek nese **klíč od prohlížeče**. Podle něj se pozná řádek, který server
 * už zná:
 *
 *  - **známý řádek** si drží položku, text, jednotku i cenu z okamžiku, kdy
 *    vznikl — cena se do konce prodeje nemění, ani když se mezitím změní na
 *    položce nebo položka přestane být prodejná (U16, D7). Měnit jde jen
 *    množství a cena, tu jen kdo smí;
 *  - **nový řádek** dostane cenu položky k dnešku (u plátce s DPH, u neplátce
 *    jedinou cenu — jako tlačítka) a položka musí jít prodat.
 *
 * **Cenu od obsluhy** server přijme jen na kase, kde obsluha smí cenu měnit,
 * u tlačítka s dotazem na cenu a u položky bez ceny; jinak vstup odmítne
 * (U16). **Nový řádek bez tlačítka** (z hledání a čtečky) přijme jen kasa se
 * zapnutým hledáním (U25). Řádek, kterému cenu jednou dala obsluha, ji smí dostat znovu.
 *
 * Množství je kladné a má nejvýš tři desetinná místa (U20); částku řádku
 * počítá {@see DocRowCalculator::computePrice()}, ne vlastní násobení.
 */
final class SaleRows
{
    public const int MAX_ROWS = 100;
    public const float MAX_QUANTITY = 99999.999;
    public const float MAX_PRICE = 9999999.99;
    public const int QUANTITY_DECIMALS = 3;
    public const int PRICE_DECIMALS = 2;

    /** Cena položky k okamžiku přidání řádku. */
    public const string SOURCE_ITEM = 'item';

    /** Cenu zadala obsluha. */
    public const string SOURCE_OPERATOR = 'operator';

    private const string KEY_PATTERN = '/^[A-Za-z0-9_-]{1,36}$/D';

    /**
     * @param array<int, array{item: int, label: string, ask: string}> $buttons tlačítka kasy podle id
     */
    public function __construct(
        private readonly ButtonAvailability $availability,
        private readonly array $buttons,
        private readonly bool $allowPriceChange,
        private readonly Texts $texts,
        /** Kasa s vypnutým hledáním prodává jen z tlačítek (U25). */
        private readonly bool $allowItemSearch = true,
    ) {}

    /**
     * @param mixed $input řádky z prodejní obrazovky: `{key, item, quantity, button?, price?}`
     * @param list<array<string, mixed>> $stored řádky uložené na serveru ({@see normalize()})
     */
    public function confirm(mixed $input, array $stored): SaleRowsResult
    {
        if (!is_array($input) || !array_is_list($input)) {
            return self::failed('rows', 'invalid', 'Rows must be a list.');
        }
        if (count($input) > self::MAX_ROWS) {
            return self::failed('rows', 'too_many_rows', $this->texts->t(
                'sale.tooManyRows',
                'A sale can have at most {max} rows.',
                ['max' => self::MAX_ROWS],
            ));
        }

        $known = [];
        foreach ($stored as $row) {
            $known[(string) $row['key']] = $row;
        }

        // Položky nových řádků jedním dotazem — známé řádky stav položky nečtou.
        $newItems = [];
        foreach ($input as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = is_string($row['key'] ?? null) ? $row['key'] : '';
            $itemId = self::positiveInt($row['item'] ?? null);
            if ($itemId !== null && !isset($known[$key])) {
                $newItems[] = $itemId;
            }
        }
        $this->availability->preload($newItems);

        $rows = [];
        $errors = [];
        $seen = [];
        foreach ($input as $index => $row) {
            $path = 'rows.' . $index;
            if (!is_array($row)) {
                $errors[] = self::error($path, 'invalid', 'A row must be an object.');
                continue;
            }
            $key = is_string($row['key'] ?? null) ? $row['key'] : '';
            if (preg_match(self::KEY_PATTERN, $key) !== 1) {
                $errors[] = self::error($path . '.key', 'invalid', 'The row key is missing or has an invalid shape.');
                continue;
            }
            if (isset($seen[$key])) {
                $errors[] = self::error($path . '.key', 'duplicate', 'The row key is used twice.');
                continue;
            }
            $seen[$key] = true;

            $confirmed = isset($known[$key])
                ? $this->knownRow($path, $row, $known[$key], $errors)
                : $this->newRow($path, $key, $row, $errors);
            if ($confirmed !== null) {
                $rows[] = $confirmed;
            }
        }

        if ($errors !== []) {
            return new SaleRowsResult([], 0.0, $errors);
        }
        return new SaleRowsResult($rows, self::total($rows), []);
    }

    /**
     * Řádky uložené v JSON v typech, se kterými se počítá — a jen pole,
     * která řádek má.
     *
     * @param array<mixed> $rows
     * @return list<array<string, mixed>>
     */
    public static function normalize(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['key'] ?? null) || $row['key'] === '') {
                continue;
            }
            $out[] = self::row(
                $row['key'],
                (int) ($row['item'] ?? 0),
                isset($row['button']) ? (int) $row['button'] : null,
                (string) ($row['text'] ?? ''),
                (string) ($row['unit'] ?? ''),
                (float) ($row['quantity'] ?? 0),
                (float) ($row['unitPrice'] ?? 0),
                ($row['priceSource'] ?? null) === self::SOURCE_OPERATOR ? self::SOURCE_OPERATOR : self::SOURCE_ITEM,
            );
        }
        return $out;
    }

    /**
     * Mají dva prodeje stejné řádky? Pořadí, klíč, položka, množství a cena —
     * podle toho se pozná opakované uložení téhož stavu (U14).
     *
     * @param list<array<string, mixed>> $a
     * @param list<array<string, mixed>> $b
     */
    public static function same(array $a, array $b): bool
    {
        $signature = static fn (array $rows): array => array_map(
            static fn (array $row): array => [
                (string) $row['key'],
                (int) $row['item'],
                (int) round((float) $row['quantity'] * 1000),
                (int) round((float) $row['unitPrice'] * 100),
            ],
            $rows,
        );
        return $signature($a) === $signature($b);
    }

    /** @param list<array<string, mixed>> $rows */
    public static function total(array $rows): float
    {
        return round(array_sum(array_map(static fn (array $row): float => (float) $row['amount'], $rows)), 2);
    }

    // ── Řádek, který server zná ─────────────────────────────────────────────

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $known
     * @param list<array{field: string, code: string, message: string}> $errors
     * @return array<string, mixed>|null
     */
    private function knownRow(string $path, array $row, array $known, array &$errors): ?array
    {
        if (self::positiveInt($row['item'] ?? null) !== (int) $known['item']) {
            $errors[] = self::error($path . '.item', 'item_changed', 'The item of an existing row cannot be changed.');
            return null;
        }
        $quantity = $this->quantity($path, $row, $errors);
        if ($quantity === null) {
            return null;
        }

        $price = (float) $known['unitPrice'];
        $source = (string) $known['priceSource'];
        if (($row['price'] ?? null) !== null) {
            $given = $this->price($path, $row['price'], $errors);
            if ($given === null) {
                return null;
            }
            if (!self::samePrice($given, $price)) {
                if (!$this->allowPriceChange && $source !== self::SOURCE_OPERATOR) {
                    $errors[] = $this->priceNotAllowed($path);
                    return null;
                }
                $price = $given;
                $source = self::SOURCE_OPERATOR;
            }
        }

        return self::row(
            (string) $known['key'],
            (int) $known['item'],
            $known['button'] !== null ? (int) $known['button'] : null,
            (string) $known['text'],
            (string) $known['unit'],
            $quantity,
            $price,
            $source,
        );
    }

    // ── Nový řádek ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $row
     * @param list<array{field: string, code: string, message: string}> $errors
     * @return array<string, mixed>|null
     */
    private function newRow(string $path, string $key, array $row, array &$errors): ?array
    {
        $itemId = self::positiveInt($row['item'] ?? null);
        if ($itemId === null) {
            $errors[] = self::error($path . '.item', 'required', 'The item is required.');
            return null;
        }

        $buttonId = null;
        $label = '';
        $ask = 'none';
        if (($row['button'] ?? null) !== null) {
            $buttonId = self::positiveInt($row['button']);
            $button = $buttonId !== null ? ($this->buttons[$buttonId] ?? null) : null;
            if ($button === null || (int) $button['item'] !== $itemId) {
                $errors[] = self::error($path . '.button', 'invalid', 'The button does not belong to this register or item.');
                return null;
            }
            $label = trim((string) $button['label']);
            $ask = (string) $button['ask'];
        } elseif (!$this->allowItemSearch) {
            $errors[] = self::error($path . '.button', 'button_required', $this->texts->t(
                'sale.buttonRequired',
                'This register sells only from its buttons.',
            ));
            return null;
        }

        // Dotaz na cenu = položka cenu mít nemusí; jestli cenu má, nebo ji musí
        // dát obsluha, se řeší níž.
        $state = $this->availability->of($itemId, ButtonAvailability::ASK_PRICE);
        if ($state->reason !== null) {
            $errors[] = self::error($path . '.item', 'item_' . $state->reason, $this->texts->t(
                'sale.itemUnavailable',
                'The item cannot be sold: {reason}.',
                ['reason' => ButtonAvailability::reasonLabel($this->texts, $state->reason)],
            ));
            return null;
        }

        $quantity = $this->quantity($path, $row, $errors);
        if ($quantity === null) {
            return null;
        }

        $itemPrice = $state->price !== null ? round($state->price, self::PRICE_DECIMALS) : null;
        if (($row['price'] ?? null) === null) {
            if ($itemPrice === null) {
                $errors[] = self::error($path . '.price', 'price_required', $this->texts->t(
                    'sale.priceRequired',
                    'The item has no price — enter it.',
                ));
                return null;
            }
            $price = $itemPrice;
            $source = self::SOURCE_ITEM;
        } else {
            $given = $this->price($path, $row['price'], $errors);
            if ($given === null) {
                return null;
            }
            if ($itemPrice !== null && self::samePrice($given, $itemPrice)) {
                $price = $itemPrice;
                $source = self::SOURCE_ITEM;
            } elseif ($this->allowPriceChange || $ask === ButtonAvailability::ASK_PRICE || $itemPrice === null) {
                $price = $given;
                $source = self::SOURCE_OPERATOR;
            } else {
                $errors[] = $this->priceNotAllowed($path);
                return null;
            }
        }

        return self::row($key, $itemId, $buttonId, $label !== '' ? $label : $state->name, $state->unit, $quantity, $price, $source);
    }

    // ── Hodnoty ─────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $row
     * @param list<array{field: string, code: string, message: string}> $errors
     */
    private function quantity(string $path, array $row, array &$errors): ?float
    {
        $quantity = self::number($row['quantity'] ?? null, self::QUANTITY_DECIMALS);
        if ($quantity === null || $quantity <= 0 || $quantity > self::MAX_QUANTITY) {
            $errors[] = self::error($path . '.quantity', 'invalid_quantity', $this->texts->t(
                'sale.quantityInvalid',
                'The quantity must be positive with at most 3 decimal places.',
            ));
            return null;
        }
        return $quantity;
    }

    /** @param list<array{field: string, code: string, message: string}> $errors */
    private function price(string $path, mixed $value, array &$errors): ?float
    {
        $price = self::number($value, self::PRICE_DECIMALS);
        if ($price === null || $price <= 0 || $price > self::MAX_PRICE) {
            $errors[] = self::error($path . '.price', 'invalid_price', $this->texts->t(
                'sale.priceInvalid',
                'The price must be positive with at most 2 decimal places.',
            ));
            return null;
        }
        return $price;
    }

    /** @return array{field: string, code: string, message: string} */
    private function priceNotAllowed(string $path): array
    {
        return self::error($path . '.price', 'price_not_allowed', $this->texts->t(
            'sale.priceNotAllowed',
            'The price of this item cannot be changed on this register.',
        ));
    }

    /**
     * Číslo ze vstupu (číslo nebo číselný řetězec) s nejvýš `$decimals`
     * desetinnými místy; cokoli jiného `null`.
     */
    private static function number(mixed $value, int $decimals): ?float
    {
        if (is_string($value)) {
            $value = trim($value);
            if (preg_match('/^-?[0-9]+(\.[0-9]+)?$/D', $value) !== 1) {
                return null;
            }
            $value = (float) $value;
        } elseif (is_int($value)) {
            $value = (float) $value;
        } elseif (!is_float($value) || !is_finite($value)) {
            return null;
        }
        $rounded = round($value, $decimals);
        return abs($value - $rounded) < 1e-9 ? $rounded : null;
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value) === 1) {
            return (int) $value;
        }
        return is_int($value) && $value > 0 ? $value : null;
    }

    private static function samePrice(float $a, float $b): bool
    {
        return (int) round($a * 100) === (int) round($b * 100);
    }

    /** @return array<string, mixed> */
    private static function row(
        string $key,
        int $item,
        ?int $button,
        string $text,
        string $unit,
        float $quantity,
        float $unitPrice,
        string $source,
    ): array {
        $quantity = round($quantity, self::QUANTITY_DECIMALS);
        $unitPrice = round($unitPrice, self::PRICE_DECIMALS);

        return [
            'key'         => $key,
            'item'        => $item,
            'button'      => $button,
            'text'        => $text,
            'unit'        => $unit,
            'quantity'    => $quantity,
            'unitPrice'   => $unitPrice,
            'amount'      => DocRowCalculator::computePrice(['quantity' => $quantity, 'unit_price' => $unitPrice])['net_total'],
            'priceSource' => $source,
        ];
    }

    /** @return array{field: string, code: string, message: string} */
    private static function error(string $field, string $code, string $message): array
    {
        return ['field' => $field, 'code' => $code, 'message' => $message];
    }

    private static function failed(string $field, string $code, string $message): SaleRowsResult
    {
        return new SaleRowsResult([], 0.0, [self::error($field, $code, $message)]);
    }
}
