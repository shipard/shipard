<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Imports\Core;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * In-memory databáze pro testy evidence úloh převodu: tabulka
 * `imports_core_jobs` a kódy zdrojů. Interpretuje jen SQL, které posílá
 * `JobLog` — neznámý dotaz je `LogicException`, aby test nezačal tiše
 * procházet nad dotazem, kterému fixture nerozumí.
 */
final class InMemoryJobsDb extends DataSourceConnection
{
    /** False = zdroj dat tabulku ještě nemá (před `ds-upgrade`). */
    public bool $tableExists = true;

    /** @var array<int, string> id zdroje převodu → kód */
    public array $sources = [];

    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    private int $nextId = 1;
    private int $affected = 0;

    /** @param array<int, string> $sources */
    public static function create(array $sources = [1 => 'testSystem-1']): self
    {
        /** @var self $db */
        $db = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $db->tableExists = true;
        $db->sources = $sources;
        $db->rows = [];
        $db->nextId = 1;
        $db->affected = 0;
        return $db;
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
        return $table === JobLog::TABLE && $this->tableExists ? ['id' => 'int(11)'] : [];
    }

    public function getAffectedRows(): int
    {
        return $this->affected;
    }

    public function insertRow(string $table, array $data): int
    {
        $this->assertTable($table);
        $id = $this->nextId++;
        $this->rows[$id] = ['id' => $id] + $data + [
            'mode' => null, 'area' => null, 'user' => null, 'os_user' => null, 'taken_at' => null, 'finished_at' => null,
            'phase' => null, 'progress_done' => null, 'progress_total' => null, 'progress_at' => null,
            'snapshot' => null, 'att_state' => null, 'message' => null, 'output_tail' => null,
        ];
        return $id;
    }

    public function updateWhere(string $table, array $data, string $where, mixed ...$whereParams): void
    {
        $this->assertTable($table);
        if ($where === '[kind] = %s') {
            // Přejmenování druhu v celé evidenci (JobLog::renameKind, #196 D146).
            $this->affected = 0;
            foreach ($this->rows as $id => $row) {
                if ($row['kind'] === $whereParams[0]) {
                    $this->rows[$id] = array_merge($row, $data);
                    $this->affected++;
                }
            }
            return;
        }
        $id = (int) $whereParams[0];
        $row = $this->rows[$id] ?? null;
        $matches = match ($where) {
            '[id] = %i' => $row !== null,
            '[id] = %i AND [state] = %s AND [taken_at] IS NULL' => $row !== null && $row['state'] === $whereParams[1] && $row['taken_at'] === null,
            default => throw new \LogicException("InMemoryJobsDb: unsupported WHERE '{$where}'"),
        };
        $this->affected = $matches ? 1 : 0;
        if ($matches) {
            $this->rows[$id] = array_merge($this->rows[$id], $data);
        }
    }

    public function fetchRow(mixed ...$args): ?array
    {
        $sql = (string) $args[0];
        if (str_contains($sql, '[' . RawRegistry::SOURCES . '] WHERE [id] = %i FOR UPDATE')) {
            $id = (int) $args[1];
            return isset($this->sources[$id]) ? ['id' => $id] : null;
        }
        if (str_ends_with($sql, 'WHERE [j.id] = %i')) {
            $row = $this->rows[(int) $args[1]] ?? null;
            return $row === null ? null : $this->withCode($row);
        }
        if (str_ends_with($sql, 'WHERE [j.source] = %i AND [j.kind] = %s ORDER BY [j.id] DESC LIMIT 1')) {
            foreach (array_reverse($this->rows, true) as $row) {
                if ($row['source'] === (int) $args[1] && $row['kind'] === $args[2]) {
                    return $this->withCode($row);
                }
            }
            return null;
        }
        if (str_ends_with($sql, 'WHERE [j.source] = %i AND [j.kind] IN %in ORDER BY [j.id] DESC LIMIT 1')) {
            // Poslední úloha z několika druhů (JobLog::lastOfKinds, #196 D146).
            foreach (array_reverse($this->rows, true) as $row) {
                if ($row['source'] === (int) $args[1] && in_array($row['kind'], (array) $args[2], true)) {
                    return $this->withCode($row);
                }
            }
            return null;
        }
        throw new \LogicException("InMemoryJobsDb: unsupported query '{$sql}'");
    }

    public function fetchAll(mixed ...$args): array
    {
        $sql = (string) $args[0];
        $newestFirst = array_map($this->withCode(...), array_values(array_reverse($this->rows, true)));

        if (str_ends_with($sql, 'WHERE [j.source] = %i ORDER BY [j.id] DESC LIMIT %i')) {
            $ofSource = array_values(array_filter($newestFirst, static fn (array $row): bool => $row['source'] === (int) $args[1]));
            return array_slice($ofSource, 0, (int) $args[2]);
        }
        if (str_ends_with($sql, 'WHERE [j.source] = %i AND [j.state] = %s ORDER BY [j.id] DESC')) {
            return array_values(array_filter(
                $newestFirst,
                static fn (array $row): bool => $row['source'] === (int) $args[1] && $row['state'] === $args[2],
            ));
        }
        if (str_ends_with($sql, 'WHERE [j.state] = %s ORDER BY [j.id] DESC')) {
            return array_values(array_filter($newestFirst, static fn (array $row): bool => $row['state'] === $args[1]));
        }
        throw new \LogicException("InMemoryJobsDb: unsupported query '{$sql}'");
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withCode(array $row): array
    {
        return $row + ['source_code' => $this->sources[(int) $row['source']] ?? null];
    }

    private function assertTable(string $table): void
    {
        if ($table !== JobLog::TABLE) {
            throw new \LogicException("InMemoryJobsDb: unexpected table '{$table}'");
        }
    }
}
