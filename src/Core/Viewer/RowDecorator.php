<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer;

use Shipard\Core\Module\ModuleExtensionContext;

/**
 * Štítky řádku z modulu (`rowDecorators` v `module.jsonc`, #172 D18,
 * #187) — bod rozšíření pro seznam a strom tabulky, kterou modul
 * nevlastní. V layoutu `list` se spany přidají na konec pole `t2` řádku,
 * v layoutu `tree` na konec stromové buňky (první sloupec stromu); layout
 * `grid` štítky nemá.
 *
 * Třída vzniká bez argumentů konstruktoru a volá se **jednou na odpověď**
 * — v seznamu se stránkou řádků, ve stromu se všemi uzly najednou včetně
 * předků dotažených jako kontext (strom mívá stovky uzlů). Co potřebuje
 * z databáze, načte jedním dotazem pro všechna id, ne dotazem na řádek.
 *
 * Výjimka i výsledek mimo kontrakt znamená zalogování a přeskočení
 * poskytovatele — řádky se vykreslí bez něj (D19).
 */
interface RowDecorator
{
    /**
     * @param list<array<string, mixed>> $rawRows řádky odpovědi, jak je vrátil viewer:
     *        `selectRows()` v seznamu, `selectTreeRows()` a `selectTreeRowsByIds()` ve stromu
     * @return array<int, list<array{text: string, class?: string, badge?: string}>>
     *         id řádku → spany; řádek bez štítku se neuvádí
     */
    public function decorate(string $table, array $rawRows, ModuleExtensionContext $context): array;
}
