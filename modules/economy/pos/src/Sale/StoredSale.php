<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

/**
 * Prodej, jak je uložený na serveru (#222 U13) — to, co prodejní obrazovka
 * dostane jako potvrzený stav.
 *
 * Dokončený prodej (U33) nese výsledek úhrady: prodejku, způsob úhrady,
 * zaplacenou částku a čas. Rozpracovaný je má prázdné.
 */
final readonly class StoredSale
{
    /** @param list<array<string, mixed>> $rows potvrzené řádky */
    public function __construct(
        public string $uuid,
        public int $register,
        public string $state,
        public array $rows,
        public int $revision,
        public float $total,
        public ?int $doc = null,
        /** Číslo prodejky; `null` i u dokončeného prodeje, jehož doklad zmizel (reset). */
        public ?string $docNumber = null,
        public ?string $paymentMethod = null,
        public ?float $paidAmount = null,
        /** Okamžik úhrady, místní čas zdroje dat `Y-m-d H:i:s`. */
        public ?string $completedAt = null,
    ) {}

    /**
     * Z řádku tabulky; `sale_rows` je JSON, který generická vrstva nedekóduje.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $rows = $row['sale_rows'] ?? null;
        if (is_string($rows)) {
            $rows = json_decode($rows, true);
        }

        return new self(
            (string) $row['sale_uuid'],
            (int) $row['register'],
            (string) $row['state'],
            SaleRows::normalize(is_array($rows) ? $rows : []),
            (int) $row['revision'],
            round((float) ($row['total'] ?? 0), 2),
            isset($row['doc']) ? (int) $row['doc'] : null,
            isset($row['doc_number']) && $row['doc_number'] !== '' ? (string) $row['doc_number'] : null,
            isset($row['payment_method']) ? (string) $row['payment_method'] : null,
            isset($row['paid_amount']) ? round((float) $row['paid_amount'], 2) : null,
            self::dateTime($row['completed_at'] ?? null),
        );
    }

    /** Dokončený prodej po úhradě — stav, který se právě zapsal. */
    public function completed(int $doc, ?string $docNumber, string $method, float $paidAmount, \DateTimeImmutable $now): self
    {
        return new self(
            $this->uuid,
            $this->register,
            SaleState::DONE,
            $this->rows,
            $this->revision,
            $this->total,
            $doc,
            $docNumber,
            $method,
            round($paidAmount, 2),
            $now->format('Y-m-d H:i:s'),
        );
    }

    public function isOpen(): bool
    {
        return $this->state === SaleState::OPEN;
    }

    /**
     * Stav rozpracovaného prodeje pro prodejní obrazovku.
     *
     * @return array{uuid: string, state: string, revision: int, rows: list<array<string, mixed>>, total: float}
     */
    public function toArray(): array
    {
        return [
            'uuid'     => $this->uuid,
            'state'    => $this->state,
            'revision' => $this->revision,
            'rows'     => $this->rows,
            'total'    => $this->total,
        ];
    }

    /**
     * Dokončený prodej pro prodejní obrazovku (U34, U39): bez řádků, s tím,
     * co úhrada založila. Přijatou hotovost server nezná (D10).
     *
     * @return array{uuid: string, state: string, paid: array{docId: ?int, docNumber: ?string, method: ?string, amount: ?float, completedAt: ?string}}
     */
    public function toPaidArray(): array
    {
        return [
            'uuid'  => $this->uuid,
            'state' => $this->state,
            'paid'  => [
                'docId'       => $this->doc,
                'docNumber'   => $this->docNumber,
                'method'      => $this->paymentMethod,
                'amount'      => $this->paidAmount,
                'completedAt' => $this->completedAt,
            ],
        ];
    }

    /** Čas z databáze jako `Y-m-d H:i:s` — generická vrstva ho vrací i jako objekt nebo s `T`. */
    public static function dateTime(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        // Připojení zdroje dat vrací čas s `T` a půlnoc jen jako datum.
        $value = str_replace('T', ' ', $value);
        return strlen($value) === 10 ? $value . ' 00:00:00' : $value;
    }
}
