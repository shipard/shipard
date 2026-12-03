<?php

declare(strict_types=1);

namespace Shipard\Core\Page;

/**
 * Stránka modulu skládaná serverem (#194 D1): modul ji deklaruje polem
 * `pages` v `module.jsonc` a třída s tímto rozhraním řekne, co na ní je —
 * hlavička, akce, hlášky a karty s položkami. Kreslí ji jedna komponenta
 * frontendu pro všechny stránky; stránka sama HTML ani vlastní komponentu
 * neposílá.
 *
 * Třída se vytváří bez argumentů konstruktoru a jen čte: co se má stát,
 * říká akcemi (`record_action`, `open_viewer`, `open_detail`, `open_page`),
 * které provede sdílený spouštěč akcí. Výjimka z obou metod se zaloguje
 * a stránka (nebo tělo karty) dostane chybovou hlášku — zbytek aplikace
 * tím nepadá (D5).
 *
 * Co stránka vrátí, projde před odesláním kontrolou {@see PageContract}.
 */
interface ContentPage
{
    /** Celá stránka; tělo karty smí nechat na {@see cardBody()} (karta s `lazy: true`). */
    public function build(PageContext $ctx): PageResult;

    /**
     * Tělo karty načítané líně (D3) — volá se pro kartu s `lazy`, když ji
     * uživatel rozbalí. `null` = stránka takovou kartu nemá (404).
     */
    public function cardBody(PageContext $ctx, string $cardId): ?PageCardBody;
}
