<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

/**
 * Sazba DPH položky k zemi a datu (#223 U8, U13): procento, nebo důvod,
 * proč se ceny nepřepočítávají. `code` je kód DPH, ze kterého sazba je
 * (i když k datu sazbu nemá).
 */
final readonly class ItemVatRateResult
{
    /** Skupina k datu žádný kód nemá (D12). */
    public const NO_CODE = 'noCode';
    /** Kód skupiny k datu nemá sazbu (U13). */
    public const NO_RATE = 'noRate';
    /** Skupina položky neexistuje. */
    public const UNKNOWN_GROUP = 'unknownGroup';

    public function __construct(
        public ?float $pct,
        public ?string $code,
        public ?string $reason,
        /** Sazba je ze skupiny položky; `false` = položka skupinu nemá a jde o základní sazbu (D4). */
        public bool $fromGroup,
    ) {}

    public function hasRate(): bool
    {
        return $this->pct !== null;
    }
}
