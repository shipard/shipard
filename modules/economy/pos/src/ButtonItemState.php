<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

/**
 * Položka tlačítka dnes (#222 U9): jde prodat, nebo proč ne, a za kolik.
 *
 * `price` je cena, za kterou kasa prodává — u plátce cena s DPH (zadaná,
 * jinak dopočtená z ceny bez DPH dnešní sazbou skupiny), u neplátce jediná
 * cena položky. `null` = položka cenu nemá a tlačítko se na ni musí ptát.
 */
final readonly class ButtonItemState
{
    public function __construct(
        public int $itemId,
        public bool $exists,
        public string $name,
        public string $code,
        public ?float $price,
        /** Důvod z {@see ButtonAvailability}::REASONS, `null` = jde prodat. */
        public ?string $reason,
        /** Zkratka jednotky položky — na řádek prodeje. */
        public string $unit = '',
    ) {}

    public function isAvailable(): bool
    {
        return $this->reason === null;
    }
}
