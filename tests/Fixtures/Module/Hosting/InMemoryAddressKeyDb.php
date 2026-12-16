<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Hosting;

use Dibi\UniqueConstraintViolationException;
use Shipard\Core\Database\DataSourceConnection;

/**
 * In-memory náhrada DataSourceConnection pro testy registru adresních
 * klíčů (AddressKeyRegistry, AddressKeyAudit, provisioner, příkaz
 * hosting-address-keys). Interpretuje jen SQL, které registr a vlastníci
 * jádra posílají (match podle podřetězců); unikátní index `unq_key`
 * simuluje výjimkou Dibi při vložení obsazeného klíče. Instancuje se přes
 * ReflectionClass::newInstanceWithoutConstructor().
 */
class InMemoryAddressKeyDb extends DataSourceConnection
{
    /** @var array<int, array{id: int, key: string, kind: string, owner: string, owner_id: int, created: string}> */
    public array $keys = [];
    /** @var array<int, array> hosting_core_data_sources (id, ds_id, web_id, docState) */
    public array $dataSources = [];
    private int $nextId = 1;

    public static function create(): self
    {
        $ref = new \ReflectionClass(self::class);
        /** @var self $db */
        $db = $ref->newInstanceWithoutConstructor();
        return $db;
    }

    public function addKey(string $owner, int $ownerId, string $kind, string $key): int
    {
        return $this->insertRow('hosting_core_address_keys', [
            'key' => $key, 'kind' => $kind, 'owner' => $owner, 'owner_id' => $ownerId, 'created' => '2026-12-13 10:00:00',
        ]);
    }

    public function addDataSource(array $row): int
    {
        $id = $this->nextId++;
        $this->dataSources[$id] = $row + ['id' => $id, 'web_id' => null, 'docState' => 40];
        return $id;
    }

    /** @return list<array{key: string, kind: string, owner: string, owner_id: int}> seřazené podle klíče */
    public function keyRows(): array
    {
        $out = array_map(static fn (array $r): array => [
            'key' => $r['key'], 'kind' => $r['kind'], 'owner' => $r['owner'], 'owner_id' => $r['owner_id'],
        ], array_values($this->keys));
        usort($out, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));
        return $out;
    }

    public function fetchRow(mixed ...$args): ?array
    {
        $sql = (string) $args[0];
        if (str_contains($sql, 'hosting_core_address_keys') && str_contains($sql, '`key` = %s')) {
            foreach ($this->keys as $row) {
                if ($row['key'] === $args[1]) {
                    return $row;
                }
            }
            return null;
        }
        throw new \LogicException("InMemoryAddressKeyDb: unexpected fetchRow: {$sql}");
    }

    public function fetchAll(mixed ...$args): array
    {
        $sql = (string) $args[0];

        if (str_contains($sql, 'hosting_core_address_keys')) {
            if (str_contains($sql, '`key` IN %in AND NOT')) {
                $keys = (array) $args[1];
                return array_values(array_filter($this->keys, static fn (array $r): bool => in_array($r['key'], $keys, true)
                    && !($r['owner'] === $args[2] && $r['owner_id'] === (int) $args[3])));
            }
            if (str_contains($sql, 'WHERE `owner` = %s AND `owner_id` = %i')) {
                return array_values(array_filter($this->keys, static fn (array $r): bool => $r['owner'] === $args[1] && $r['owner_id'] === (int) $args[2]));
            }
            if (str_contains($sql, 'ORDER BY `owner`, `owner_id`, `key`')) {
                $rows = array_values($this->keys);
                usort($rows, static fn (array $a, array $b): int => [$a['owner'], $a['owner_id'], $a['key']] <=> [$b['owner'], $b['owner_id'], $b['key']]);
                return $rows;
            }
        }
        if (str_contains($sql, 'hosting_core_data_sources') && str_contains($sql, '`docState` <> 90')) {
            return array_values(array_filter($this->dataSources, static fn (array $r): bool => (int) $r['docState'] !== 90));
        }
        throw new \LogicException("InMemoryAddressKeyDb: unexpected fetchAll: {$sql}");
    }

    public function insertRow(string $table, array $data): int
    {
        if ($table !== 'hosting_core_address_keys') {
            throw new \LogicException("InMemoryAddressKeyDb: unexpected insert into {$table}");
        }
        foreach ($this->keys as $row) {
            if ($row['key'] === $data['key']) {
                throw new UniqueConstraintViolationException("Duplicate entry '{$data['key']}' for key 'unq_key'", 1062);
            }
        }
        $id = $this->nextId++;
        $this->keys[$id] = [
            'id' => $id,
            'key' => (string) $data['key'],
            'kind' => (string) $data['kind'],
            'owner' => (string) $data['owner'],
            'owner_id' => (int) $data['owner_id'],
            'created' => (string) $data['created'],
        ];
        return $id;
    }

    public function updateWhere(string $table, array $data, string $where, mixed ...$whereParams): void
    {
        if ($table !== 'hosting_core_address_keys' || $where !== '`id` = %i') {
            throw new \LogicException("InMemoryAddressKeyDb: unexpected update of {$table} where {$where}");
        }
        $id = (int) $whereParams[0];
        if (isset($this->keys[$id])) {
            $this->keys[$id] = array_merge($this->keys[$id], $data);
        }
    }

    public function deleteWhere(string $table, string $where, mixed ...$whereParams): void
    {
        if ($table !== 'hosting_core_address_keys') {
            throw new \LogicException("InMemoryAddressKeyDb: unexpected delete from {$table}");
        }
        if ($where === '`id` = %i') {
            unset($this->keys[(int) $whereParams[0]]);
            return;
        }
        if ($where === '`owner` = %s AND `owner_id` = %i') {
            $this->keys = array_filter($this->keys, static fn (array $r): bool => !($r['owner'] === $whereParams[0] && $r['owner_id'] === (int) $whereParams[1]));
            return;
        }
        throw new \LogicException("InMemoryAddressKeyDb: unexpected delete where {$where}");
    }
}
