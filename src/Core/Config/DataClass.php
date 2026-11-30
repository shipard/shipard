<?php

declare(strict_types=1);

namespace Shipard\Core\Config;

/**
 * Třída dat zdroje dat (#126 D6): `free` = ukázková, seedovaná nebo
 * testovací data — Claude i periodické úlohy s nimi smějí pracovat volně;
 * `realCopy` = kopie skutečných dat (import ze starého Shipardu, obnova
 * zálohy) — mutace jen po schválení, bez serverového AI připojení (D9).
 *
 * Žije v `config/main.json` (`dataClass`), ne ve `state.json`: stav se čte
 * fail-closed a chybná hodnota by zdroj dat zavřela. Tady platí fail-safe —
 * cokoli jiného než přesně řetězec `'free'` se bere jako `realCopy` a zdroj
 * dat dál běží; neplatnou hodnotu ukáže `ds-class` a `ds-list` (U6).
 */
enum DataClass: string
{
    case Free = 'free';
    case RealCopy = 'realCopy';

    /** Třída z hodnoty v `main.json`: jen přesně `'free'` je Free, vše ostatní RealCopy. */
    public static function fromConfig(mixed $raw): self
    {
        return $raw === self::Free->value ? self::Free : self::RealCopy;
    }

    /**
     * Zda aplikace nad zdrojem dat ukazuje stav „Kopie reálných dat“
     * (#126 D12): jen na vývojovém serveru a jen u třídy `realCopy` včetně
     * výchozí; v produkci nikdy. Jediné místo podmínky — čte ji veřejné
     * `/_app/info` i položka stavového řádku (#128).
     */
    public static function showsRealCopy(?ServerConfig $serverConfig, DataSourceConfig $dsConfig): bool
    {
        return $serverConfig?->getMode() === 'development' && !$dsConfig->isFree();
    }

    /** Hodnota je jedna z platných tříd (přesně `'free'` nebo `'realCopy'`). */
    public static function isValidConfigValue(mixed $raw): bool
    {
        return is_string($raw) && self::tryFrom($raw) !== null;
    }
}
