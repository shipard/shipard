<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

/**
 * Průběh přenosu snímku (#185 D60, task U3) — co {@see RawFetcher} a přenos
 * hlásí ven. Konzole z něj vypisuje řádky, úloha na pozadí zapisuje fázi
 * a průběh do evidence úloh.
 *
 * Volání nesmí běh shodit: příjemce si chyby zápisu řeší sám.
 */
interface FetchProgress
{
    /** Řádek pro člověka — i text ze zdrojového serveru, bez formátování. */
    public function message(string $message): void;

    /** Běh vstoupil do fáze (krok {@see RawFetcher}: `check`, `package`, …). */
    public function phase(string $phase): void;

    /**
     * Staženo `$done` bajtů z `$total` v právě běžící fázi; `null` = celek
     * není znám. Volá se často — příjemce si zápis ředí.
     */
    public function bytes(int $done, ?int $total): void;
}
