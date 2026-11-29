<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Core\Module;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleChangeLog;

/**
 * In-memory databáze pro testy evidence změn modulů: jediná tabulka
 * `core_system_module_changes`. Interpretuje jen SQL, které posílá
 * `ModuleChangeLog` — neznámý dotaz je `LogicException`, aby test nezačal
 * tiše procházet nad dotazem, kterému fixture nerozumí.
 */
final class InMemoryModuleChangesDb extends DataSourceConnection
{
    /** False = zdroj dat tabulku ještě nemá (před prvním `ds-upgrade`). */
    public bool $tableExists = true;

    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    private int $nextId = 1;

    public static function create(): self
    {
        /** @var self $db */
        $db = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $db->tableExists = true;
        $db->rows = [];
        $db->nextId = 1;
        return $db;
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        return array_values($this->rows);
    }

    /** @return array<string, mixed>|null */
    public function row(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    /** @param array<string, mixed> $data */
    public function patch(int $id, array $data): void
    {
        $this->rows[$id] = array_merge($this->rows[$id], $data);
    }

    public function getTableColumns(string $table): array
    {
        return $table === ModuleChangeLog::TABLE && $this->tableExists ? ['id' => 'int(11)'] : [];
    }

    public function insertRow(string $table, array $data): int
    {
        $this->assertTable($table);
        $id = $this->nextId++;
        $this->rows[$id] = ['id' => $id] + $data + [
            'user' => null, 'os_user' => null, 'config_written' => 0, 'forced' => 0, 'findings' => null,
            'message' => null, 'output_tail' => null, 'finished' => null, 'completed_later' => null,
        ];
        return $id;
    }

    public function updateWhere(string $table, array $data, string $where, mixed ...$whereParams): void
    {
        $this->assertTable($table);
        if ($where !== 'id = %i') {
            throw new \LogicException("InMemoryModuleChangesDb: unsupported WHERE '{$where}'");
        }
        $id = (int) $whereParams[0];
        if (isset($this->rows[$id])) {
            $this->rows[$id] = array_merge($this->rows[$id], $data);
        }
    }

    public function fetchRow(mixed ...$args): ?array
    {
        $sql = (string) $args[0];
        if (str_ends_with($sql, 'WHERE id = %i')) {
            return $this->rows[(int) $args[1]] ?? null;
        }
        if (str_contains($sql, 'WHERE module = %s AND id <> %i ORDER BY id DESC LIMIT 1')) {
            foreach (array_reverse($this->rows, true) as $id => $row) {
                if ($row['module'] === $args[1] && $id !== (int) $args[2]) {
                    return $row;
                }
            }
            return null;
        }
        throw new \LogicException("InMemoryModuleChangesDb: unsupported query '{$sql}'");
    }

    public function fetchAll(mixed ...$args): array
    {
        $sql = (string) $args[0];
        $newestFirst = array_values(array_reverse($this->rows, true));

        if (str_ends_with($sql, 'ORDER BY id DESC LIMIT %i')) {
            return array_slice($newestFirst, 0, (int) $args[1]);
        }
        if (str_ends_with($sql, 'WHERE state = %s ORDER BY id DESC')) {
            return array_values(array_filter($newestFirst, static fn (array $row): bool => $row['state'] === $args[1]));
        }
        if (str_contains($sql, 'WHERE completed_later IS NULL AND (state = %s OR (state = %s AND config_written = 1))')) {
            return array_values(array_filter(
                array_values($this->rows),
                static fn (array $row): bool => $row['completed_later'] === null
                    && ($row['state'] === $args[1] || ($row['state'] === $args[2] && (int) $row['config_written'] === 1)),
            ));
        }
        throw new \LogicException("InMemoryModuleChangesDb: unsupported query '{$sql}'");
    }

    private function assertTable(string $table): void
    {
        if ($table !== ModuleChangeLog::TABLE) {
            throw new \LogicException("InMemoryModuleChangesDb: unexpected table '{$table}'");
        }
    }
}
