<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;

/**
 * Co stránka Převod dat načetla a akce záznamu, kterých se při skládání ptá
 * (`recordActions` zdroje převodu a oblastí), sdílejí (#185 D95): stav plánu
 * převodu a definice tabulek zdroje dat. Bez sdílení si stav plánu načte
 * každá třída akce znovu a definice tabulek z modulů každá, která je
 * potřebuje — kontext akce při vykreslení nese jen definici své tabulky.
 *
 * Sdílí se jen uvnitř {@see self::during()} a jen pro totéž připojení (stav
 * plánu i pro týž zdroj převodu). Čtení uvnitř nesmí do evidence převodu ani
 * do cíle zapisovat — stav by přestal platit; provedení akce (`execute()`)
 * běží mimo sdílení a čte si stav samo.
 */
final class PlanShare
{
    private static ?self $open = null;

    /** @param array<string, TableDefinition> $tables */
    private function __construct(
        private readonly DataSourceConnection $db,
        private readonly int $sourceId,
        private readonly PlanStatus $status,
        private readonly array $tables,
    ) {
    }

    /**
     * @template T
     * @param array<string, mixed> $source řádek zdroje převodu, kterému stav patří
     * @param array<string, TableDefinition> $tables definice tabulek zdroje dat; prázdné = nesdílejí se
     * @param callable(): T $read čtení, po jehož dobu se sdílí
     * @return T
     */
    public static function during(DataSourceConnection $db, array $source, PlanStatus $status, array $tables, callable $read): mixed
    {
        $previous = self::$open;
        self::$open = new self($db, (int) ($source['id'] ?? 0), $status, $tables);
        try {
            return $read();
        } finally {
            self::$open = $previous;
        }
    }

    /**
     * @param array<string, mixed> $source
     * @return PlanStatus|null sdílený stav plánu zdroje; `null` = nic se nesdílí, stav si volající načte
     */
    public static function statusOf(DataSourceConnection $db, array $source): ?PlanStatus
    {
        $open = self::$open;
        return $open !== null && $open->db === $db && $open->sourceId === (int) ($source['id'] ?? 0)
            ? $open->status
            : null;
    }

    /** @return array<string, TableDefinition>|null sdílené definice tabulek; `null` = volající si je načte */
    public static function tablesOf(DataSourceConnection $db): ?array
    {
        $open = self::$open;
        return $open !== null && $open->db === $db && $open->tables !== [] ? $open->tables : null;
    }
}
