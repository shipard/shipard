<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

/**
 * Handler přechodu zdroje dat do ostrého provozu (`goLiveHandlers`
 * v `module.jsonc`, #56 D13, U12) — modul sám řekne, co přechod znamená pro
 * jeho data, a uzavře, co patří režimu, který končí. Jádro tak modul
 * nejmenuje a stejné nálezy ukáže konzole i aplikace.
 *
 * Handlery běží pro moduly aktivní ve zdroji dat, v pořadí resolveru
 * a `order` v modulu ({@see GoLiveHandlers}). Platí:
 *
 *  - {@see check()} **jen čte**. Běží při sestavení plánu a znovu pod zámkem
 *    zdroje dat těsně před přechodem;
 *  - {@see finishPrevious()} běží jednou, v údržbě a **pod starým režimem**
 *    (konfigurace v kontextu je ještě ta stará): uzavře fronty a rozdělanou
 *    práci tak, aby po změně režimu nic z doby před ní neodešlo ven. Co
 *    uzavřít nejde, vrátí jako blok — přechod pak skončí před změnou režimu;
 *  - texty nálezů jsou z katalogu modulu v jazyce kontextu, v CLI anglicky;
 *  - třída jde vytvořit bez argumentů konstruktoru, vše dostane v kontextu.
 *
 * Výjimka z obou metod je **blokující nález** (fail-closed) — handler chybu
 * databáze nechytá.
 */
interface GoLiveHandler
{
    /** @return list<GoLiveFinding> prázdné = modul k přechodu nic neříká */
    public function check(GoLiveContext $context): array;

    /** @return list<GoLiveFinding> prázdné = uzavřeno; blok = něco zůstalo */
    public function finishPrevious(GoLiveContext $context): array;
}
