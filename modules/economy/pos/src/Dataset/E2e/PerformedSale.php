<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Dataset\E2e;

use Shipard\Module\Economy\Pos\Sale\Payables;

/**
 * Jeden prodej, který scénář kasy v prohlížeči provedl (#224 U19) — tak, jak
 * ho zapsal do `walkthrough.json` → `performed.sales[]`: kasa, úhrada,
 * zaplacená částka, číslo a id prodejky z obrazovky a řádky s položkou,
 * množstvím a cenou.
 */
final readonly class PerformedSale
{
    /**
     * @param string $step krok scénáře (`pos:cash`)
     * @param string $register kód kasy
     * @param string $method `Payables::CASH` | `Payables::CARD`
     * @param float $amount zaplacená částka (hotově po zaokrouhlení)
     * @param ?int $docId id prodejky z obrazovky; `null` = obrazovka ho neřekla
     * @param list<array{item: string, quantity: float, price: float}> $rows
     */
    public function __construct(
        public string $step,
        public string $register,
        public string $method,
        public float $amount,
        public string $number,
        public ?int $docId,
        public array $rows,
    ) {}

    /**
     * @param array<string, mixed> $data
     * @throws \InvalidArgumentException zápis prodeje nemá tvar, který scénář píše
     */
    public static function fromArray(array $data, int $index): self
    {
        $at = "performed.sales[{$index}]";
        $text = static function (string $key) use ($data, $at): string {
            $value = $data[$key] ?? null;
            if (!is_string($value) || trim($value) === '') {
                throw new \InvalidArgumentException("{$at}.{$key} musí být neprázdný text");
            }
            return $value;
        };
        $number = static function (mixed $value, string $path): float {
            if (!is_int($value) && !is_float($value)) {
                throw new \InvalidArgumentException("{$path} musí být číslo");
            }
            return (float) $value;
        };

        $method = $text('method');
        if (!isset(Payables::METHOD_CODES[$method])) {
            throw new \InvalidArgumentException("{$at}.method musí být cash nebo card");
        }
        $docId = $data['docId'] ?? null;
        if ($docId !== null && (!is_int($docId) || $docId < 1)) {
            throw new \InvalidArgumentException("{$at}.docId musí být kladné celé číslo nebo null");
        }
        if (!is_array($data['rows'] ?? null) || !array_is_list($data['rows'])) {
            throw new \InvalidArgumentException("{$at}.rows musí být seznam řádků");
        }
        $rows = [];
        foreach ($data['rows'] as $i => $row) {
            if (!is_array($row) || !is_string($row['item'] ?? null) || $row['item'] === '') {
                throw new \InvalidArgumentException("{$at}.rows[{$i}].item musí být kód položky");
            }
            $rows[] = [
                'item'     => $row['item'],
                'quantity' => $number($row['quantity'] ?? null, "{$at}.rows[{$i}].quantity"),
                'price'    => $number($row['price'] ?? null, "{$at}.rows[{$i}].price"),
            ];
        }

        return new self(
            $text('step'),
            $text('register'),
            $method,
            $number($data['amount'] ?? null, "{$at}.amount"),
            $text('number'),
            $docId,
            $rows,
        );
    }

    /** Jak prodej jmenuje nález: krok scénáře a číslo prodejky. */
    public function label(): string
    {
        return "{$this->step} ({$this->number})";
    }
}
