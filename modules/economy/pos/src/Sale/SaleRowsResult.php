<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

/**
 * Výsledek potvrzení řádků prodeje ({@see SaleRows::confirm()}): potvrzené
 * řádky s celkovou částkou, nebo chyby vstupu. S chybou se nic neukládá.
 */
final readonly class SaleRowsResult
{
    /**
     * @param list<array<string, mixed>> $rows potvrzené řádky v pořadí vstupu
     * @param list<array{field: string, code: string, message: string}> $errors
     */
    public function __construct(
        public array $rows,
        public float $total,
        public array $errors,
    ) {}

    public function isValid(): bool
    {
        return $this->errors === [];
    }
}
