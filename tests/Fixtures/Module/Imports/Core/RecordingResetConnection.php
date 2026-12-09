<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Imports\Core;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Falešná databáze pro reset v testech úloh Přestavět z rozhodnutí a Začít od začátku (#185 D72, #196): tváří
 * se, že má dané tabulky, a `DROP TABLE` jen zaznamená. Skutečný reset by
 * sdílený zdroj dat testů smazal — `DataSourceReset` nad touto třídou
 * projde stejným kódem a na databázi nesáhne.
 */
final class RecordingResetConnection extends DataSourceConnection
{
    /** @var list<string> */
    public array $executed = [];

    /** @var list<string> */
    private array $tables = [];
    private ?string $failWith = null;
    private ?\Closure $onDrop = null;

    /**
     * @param list<string> $tables tabulky, které „má“ databáze
     * @param string|null $failWith zpráva výjimky, kterou mazání skončí
     * @param \Closure|null $onDrop zavolá se ve chvíli mazání (kontrola stavu úlohy)
     */
    public static function create(array $tables, ?string $failWith = null, ?\Closure $onDrop = null): self
    {
        /** @var self $db */
        $db = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $db->executed = [];
        $db->tables = $tables;
        $db->failWith = $failWith;
        $db->onDrop = $onDrop;
        return $db;
    }

    public function getAllTableNames(): array
    {
        return $this->tables;
    }

    public function executeSQL(string $sql): void
    {
        $this->executed[] = $sql;
        if ($this->onDrop !== null) {
            ($this->onDrop)($sql);
        }
        if ($this->failWith !== null) {
            throw new \RuntimeException($this->failWith);
        }
    }

    public function fetchAll(mixed ...$args): array
    {
        return [];
    }
}
