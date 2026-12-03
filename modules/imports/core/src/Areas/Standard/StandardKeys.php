<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

/**
 * Plnič výchozích dat, který umí říct **všechny klíče, které výchozí data
 * mají** (#185 D91) — bez ohledu na to, co už v cíli je. Ve způsobu
 * „výchozí Shipardu“ smí položka mapy dostat „založit“ (vlastní záznam
 * navíc); „založit“ na klíč výchozích dat by ale po doplnění řádků byl
 * konflikt. Podle klíčů se taková „založit“ při vstupu do způsobu vracejí
 * na návrh a formulář položky na ně upozorní.
 *
 * Rozhraní má plnič, který může být **vlastním plničem oblasti s mapou**
 * (`standard` v plánu) — dnes výchozí osnova. Plnič bez něj klíče nedává:
 * „založit“ zůstanou a případnou kolizi ukáže Převést jako konflikt.
 */
interface StandardKeys
{
    /**
     * Klíče výchozích dat v podobě přirozeného klíče cílové tabulky — jen
     * čte, levně (seed jednou za proces). Plnič, který doplnit nemůže
     * (chybí druh osnovy), vrací prázdný seznam.
     *
     * @return list<string>
     */
    public function keys(StandardContext $context): array;
}
