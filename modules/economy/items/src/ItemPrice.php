<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

/**
 * Přepočet ceny položky mezi cenou bez DPH a s DPH (#223 D6, U8) — čistý
 * výpočet bez databáze. Cena s DPH se zaokrouhluje na 2 desetinná místa,
 * cena bez DPH na 4 (přesnost sloupce), takže 35,00 s DPH při 12 % dá
 * 31,2500 a zpět zase 35,00.
 *
 * Dopočtená cena se nikam neukládá — formulář ji jen ukáže.
 */
final class ItemPrice
{
    public const WITH_VAT_DECIMALS = 2;
    public const NO_VAT_DECIMALS = 4;

    public static function withVat(float $noVat, float $pct): float
    {
        return round($noVat * (1 + $pct / 100), self::WITH_VAT_DECIMALS);
    }

    public static function noVat(float $withVat, float $pct): float
    {
        return round($withVat / (1 + $pct / 100), self::NO_VAT_DECIMALS);
    }

    /**
     * Odpovídají si obě zadané ceny při sazbě? Stačí shoda jedním směrem:
     * z ceny bez DPH vyjde cena s DPH, nebo z ceny s DPH vyjde cena bez DPH
     * zaokrouhlená na haléře (kdo si drží 28,93 a 35,00 při 21 %, nemá chybu).
     */
    public static function matches(float $noVat, float $withVat, float $pct): bool
    {
        $cents = self::WITH_VAT_DECIMALS;
        return self::same(self::withVat($noVat, $pct), round($withVat, $cents))
            || self::same(round(self::noVat($withVat, $pct), $cents), round($noVat, $cents));
    }

    private static function same(float $a, float $b): bool
    {
        return abs($a - $b) < 0.00005;
    }
}
