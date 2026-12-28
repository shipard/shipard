<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;

/**
 * **Účetní položky bez účtu** (#225 D9) — jediné místo pravidla: živá
 * položka typu Účetní, která nemá účet v účetnictví. Ptá se ho filtr
 * „Účetní bez účtu“ seznamu Položky, výběr účtu v řádku i karta převodu
 * Doplnit účty položek — proto ukazují stejný počet.
 *
 * Sloupec účtu přidává položce rozšíření modulu účetnictví; ve zdroji dat
 * bez něj pravidlo neplatí ({@see applies()}).
 */
final class ItemsWithoutAccount
{
    public const TABLE = 'economy_items';
    /** Účet položky — sloupec z rozšíření modulu účetnictví. */
    public const COLUMN = 'accounting_account';
    /** Typ „účetní položka“ (`economy.items.itemTypes`). */
    public const TYPE_ACCOUNTING = 2;
    /** Stavy živé položky: Koncept, V pořádku, V opravě — ne archiv ani koš. */
    public const LIVE_STATES = [10, 40, 80];

    private function __construct()
    {
    }

    /**
     * Má tabulka položek ve zdroji dat sloupec účtu?
     *
     * @param array<string, TableDefinition> $tables
     */
    public static function applies(array $tables): bool
    {
        foreach (($tables[self::TABLE] ?? null)?->columns ?? [] as $column) {
            if ($column->id === self::COLUMN) {
                return true;
            }
        }
        return false;
    }

    /**
     * Podmínka SQL „účetní položka bez účtu“ nad tabulkou položek.
     *
     * @param string $alias alias tabulky položek včetně tečky (`i.`), nebo prázdný
     */
    public static function condition(string $alias = ''): string
    {
        return '(' . $alias . '`item_type` = ' . self::TYPE_ACCOUNTING
            . ' AND COALESCE(' . $alias . '`' . self::COLUMN . '`, 0) = 0'
            . ' AND ' . $alias . '`docState` IN (' . implode(', ', self::LIVE_STATES) . '))';
    }

    /** Kolik účetních položek účet nemá. */
    public static function count(DataSourceConnection $db): int
    {
        return (int) $db->fetchSingle('SELECT COUNT(*) FROM `' . self::TABLE . '` WHERE ' . self::condition());
    }

    /**
     * Smí položka účet dostat výběrem v řádku? Jen živá účetní položka —
     * archiv a koš se nejdřív obnovují, jiný typ položky účet nenese.
     *
     * @param array<string, mixed> $item řádek položky
     */
    public static function accepts(array $item): bool
    {
        return (int) ($item['item_type'] ?? -1) === self::TYPE_ACCOUNTING
            && in_array((int) ($item['docState'] ?? 0), self::LIVE_STATES, true);
    }
}
