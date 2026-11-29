<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Statistika použití hodnoty zdroje (#185 D34, task U2). `count`, `amount`,
 * `firstUse` a `lastUse` platí v převáděném období; `countTotal`
 * a `lastUseTotal` za celou historii — podle nich člověk pozná, že hodnota
 * mimo období žila.
 */
final readonly class SourceStats
{
    public function __construct(
        public int $count = 0,
        public int $countTotal = 0,
        public ?float $amount = null,
        public ?string $firstUse = null,
        public ?string $lastUse = null,
        public ?string $lastUseTotal = null,
    ) {
        if ($count < 0 || $countTotal < 0) {
            throw new \InvalidArgumentException('Source stats: counts must not be negative');
        }
        foreach (['firstUse' => $firstUse, 'lastUse' => $lastUse, 'lastUseTotal' => $lastUseTotal] as $field => $date) {
            if ($date !== null && !ImportPeriod::isDate($date)) {
                throw new \InvalidArgumentException("Source stats: {$field} must be a date YYYY-MM-DD");
            }
        }
    }

    /** Je hodnota v převáděném období použitá? */
    public function usedInPeriod(): bool
    {
        return $this->count > 0;
    }

    /** @return array<string, int|float|string> tvar sloupce `stats` (bez prázdných hodnot) */
    public function toArray(): array
    {
        return array_filter([
            'count' => $this->count,
            'countTotal' => $this->countTotal,
            'amount' => $this->amount,
            'firstUse' => $this->firstUse,
            'lastUse' => $this->lastUse,
            'lastUseTotal' => $this->lastUseTotal,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @param array<string, mixed> $data uložený sloupec `stats` */
    public static function fromArray(array $data): self
    {
        $date = static fn (string $key): ?string
            => is_string($data[$key] ?? null) && ImportPeriod::isDate($data[$key]) ? $data[$key] : null;
        return new self(
            count: max(0, (int) ($data['count'] ?? 0)),
            countTotal: max(0, (int) ($data['countTotal'] ?? 0)),
            amount: is_numeric($data['amount'] ?? null) ? (float) $data['amount'] : null,
            firstUse: $date('firstUse'),
            lastUse: $date('lastUse'),
            lastUseTotal: $date('lastUseTotal'),
        );
    }
}
