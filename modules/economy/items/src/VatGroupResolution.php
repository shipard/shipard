<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

/**
 * Výsledek převodu daňové skupiny na kód DPH (#223 D3, D12): kód, nebo
 * důvod, proč žádný není. Jiný kód se nedosazuje.
 */
final readonly class VatGroupResolution
{
    /** Skupina k zemi a datu žádný kód nemá. */
    public const NO_CODE = 'noCode';
    /** Skupina s tímto id neexistuje. */
    public const UNKNOWN_GROUP = 'unknownGroup';

    private function __construct(
        public ?string $code,
        public ?string $reason,
    ) {}

    public static function code(string $code): self
    {
        return new self($code, null);
    }

    public static function none(string $reason): self
    {
        return new self(null, $reason);
    }

    public function hasCode(): bool
    {
        return $this->code !== null;
    }
}
