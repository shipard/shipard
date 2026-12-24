<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

/**
 * Prodej, jak je uložený na serveru (#222 U13) — to, co prodejní obrazovka
 * dostane jako potvrzený stav.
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
        );
    }

    public function isOpen(): bool
    {
        return $this->state === SaleState::OPEN;
    }

    /**
     * Stav prodeje pro prodejní obrazovku.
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
}
