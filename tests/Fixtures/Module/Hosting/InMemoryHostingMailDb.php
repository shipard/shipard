<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Hosting;

use Shipard\Core\Database\DataSourceConnection;

/**
 * In-memory náhrada DataSourceConnection pro testy lookup a report API
 * mail-routerů (HostingMailController, RouterReportStore). Interpretuje jen
 * SQL, které kontroler a store skutečně posílají (match podle podřetězců).
 * Transakci simuluje snímkem stavu: rollback ho vrátí. Instancuje se přes
 * ReflectionClass::newInstanceWithoutConstructor(). Záměrně nesdílí
 * InMemoryHostingServerDb — jiná sada dotazů (konvence per-controller).
 */
class InMemoryHostingMailDb extends DataSourceConnection
{
    /** @var array<int, array> */
    public array $routers = [];
    /** @var array<int, array> */
    public array $dataSources = [];
    /** @var array<int, array> hosting_core_mail_router_days */
    public array $days = [];
    /** @var array<int, array> hosting_core_mail_router_refusals */
    public array $refusals = [];
    /** Klíče jiných vlastníků v registru adresních klíčů: klíč → vlastník. */
    public array $foreignKeys = [];
    /** Insert do této tabulky hodí výjimku (test rollbacku). */
    public ?string $failInsertInto = null;
    public int $commits = 0;
    public int $rollbacks = 0;
    private int $nextId = 1;
    /** @var array<string, mixed>|null */
    private ?array $txSnapshot = null;

    public static function create(): self
    {
        $ref = new \ReflectionClass(self::class);
        /** @var self $db */
        $db = $ref->newInstanceWithoutConstructor();
        return $db;
    }

    public function addRouter(array $row): int
    {
        return $this->insert($this->routers, $row + [
            'name' => 'Router',
            'domains' => 'shipard.email',
            'api_key_prefix' => null,
            'api_key_hash' => null,
            'last_seen' => null,
            'docState' => 40,
        ]);
    }

    public function addDataSource(array $row): int
    {
        return $this->insert($this->dataSources, $row + [
            'lifecycle' => 'active',
            'docState' => 40,
            'web_id' => null,
            'url_app' => '',
            'mail_token' => null,
        ]);
    }

    public function fetchRow(mixed ...$args): ?array
    {
        $sql = (string) $args[0];

        if (str_contains($sql, 'hosting_core_mail_routers') && str_contains($sql, 'api_key_prefix =')) {
            foreach ($this->routers as $row) {
                if ($row['api_key_prefix'] === $args[1]) {
                    return $row;
                }
            }
            return null;
        }

        throw new \LogicException("InMemoryHostingMailDb: unexpected fetchRow: {$sql}");
    }

    public function fetchAll(mixed ...$args): array
    {
        $sql = (string) $args[0];

        // lookup: WHERE lifecycle = %s AND docState IN %in AND mail_token IS NOT NULL
        if (str_contains($sql, 'hosting_core_data_sources') && str_contains($sql, 'mail_token IS NOT NULL')) {
            $out = [];
            foreach ($this->dataSources as $row) {
                if ($row['lifecycle'] === $args[1]
                    && in_array((int) $row['docState'], (array) $args[2], true)
                    && $row['mail_token'] !== null
                ) {
                    $out[] = $row;
                }
            }
            return $out;
        }

        // upozornění: živé routery (RouterCheck::routers)
        if (str_contains($sql, 'FROM hosting_core_mail_routers WHERE docState IN %in')) {
            $out = [];
            foreach ($this->routers as $row) {
                if (in_array((int) $row['docState'], (array) $args[1], true)) {
                    $out[] = $row + ['created' => null, 'last_report_at' => null, 'last_report' => null];
                }
            }
            return $out;
        }

        // viewery: příjem routeru po dnech a DS (RouterIntakeReader::routerDays)
        if (str_contains($sql, 'FROM hosting_core_mail_router_days d')) {
            [$router, $from, $to] = [(int) $args[1], $args[2], $args[3]];
            $out = [];
            foreach ($this->days as $row) {
                if ((int) $row['router'] === $router && $row['day'] >= $from && $row['day'] <= $to) {
                    $ds = $this->dataSources[(int) $row['data_source']] ?? [];
                    $out[] = $row + ['ds_name' => $ds['name'] ?? null, 'ds_id' => $ds['ds_id'] ?? null];
                }
            }
            usort($out, static fn (array $a, array $b): int => [$b['day'], (string) $a['ds_name']] <=> [$a['day'], (string) $b['ds_name']]);
            return $out;
        }

        // viewery: odmítnutí routeru (RouterIntakeReader::routerRefusals)
        if (str_contains($sql, 'FROM hosting_core_mail_router_refusals WHERE router = %i')) {
            [$router, $from, $to] = [(int) $args[1], $args[2], $args[3]];
            $out = array_values(array_filter(
                $this->refusals,
                static fn (array $r): bool => (int) $r['router'] === $router && $r['day'] >= $from && $r['day'] <= $to,
            ));
            usort($out, static fn (array $a, array $b): int => [$b['day'], $a['verdict'], $a['reason']] <=> [$a['day'], $b['verdict'], $b['reason']]);
            return $out;
        }

        // viewery: pošta DS ze všech routerů (RouterIntakeReader::dataSourceDays)
        if (str_contains($sql, 'SUM(accepted)')) {
            [$ds, $from, $to] = [(int) $args[1], $args[2], $args[3]];
            $byDay = [];
            foreach ($this->days as $row) {
                if ((int) $row['data_source'] === $ds && $row['day'] >= $from && $row['day'] <= $to) {
                    $byDay[$row['day']] ??= ['day' => $row['day'], 'accepted' => 0, 'delivered' => 0, 'dead_letter' => 0];
                    foreach (['accepted', 'delivered', 'dead_letter'] as $col) {
                        $byDay[$row['day']][$col] += (int) $row[$col];
                    }
                }
            }
            krsort($byDay);
            return array_values($byDay);
        }

        // report: překlad klíčů přes registr adresních klíčů (#191 D29) —
        // klíče zdrojů dat mimo koš odvozené z řádků, cizí klíče z $foreignKeys.
        if (str_contains($sql, 'hosting_core_address_keys') && str_contains($sql, '`key` IN %in')) {
            $keys = (array) $args[1];
            $out = [];
            foreach ($this->dataSources as $id => $row) {
                if ((int) ($row['docState'] ?? 40) === 90) {
                    continue;
                }
                foreach (['ds_id' => 'dsId', 'web_id' => 'webId'] as $column => $kind) {
                    $value = (string) ($row[$column] ?? '');
                    if ($value !== '' && in_array($value, $keys, true)) {
                        $out[] = ['key' => $value, 'kind' => $kind, 'owner' => 'dataSources', 'owner_id' => $id];
                    }
                }
            }
            foreach ($this->foreignKeys as $key => $owner) {
                if (in_array($key, $keys, true)) {
                    $out[] = ['key' => $key, 'kind' => 'alias', 'owner' => $owner, 'owner_id' => 1];
                }
            }
            return $out;
        }

        throw new \LogicException("InMemoryHostingMailDb: unexpected fetchAll: {$sql}");
    }

    public function updateWhere(string $table, array $data, string $where, mixed ...$whereParams): void
    {
        if ($table !== 'hosting_core_mail_routers') {
            throw new \LogicException("InMemoryHostingMailDb: unexpected update of {$table}");
        }
        $id = (int) ($whereParams[0] ?? 0);
        if (isset($this->routers[$id])) {
            $this->routers[$id] = array_merge($this->routers[$id], $data);
        }
    }

    public function insertRow(string $table, array $data): int
    {
        if ($this->failInsertInto === $table) {
            throw new \RuntimeException("InMemoryHostingMailDb: insert into {$table} failed");
        }
        return match ($table) {
            'hosting_core_mail_router_days' => $this->insert($this->days, $data),
            'hosting_core_mail_router_refusals' => $this->insert($this->refusals, $data),
            default => throw new \LogicException("InMemoryHostingMailDb: unexpected insert into {$table}"),
        };
    }

    public function deleteWhere(string $table, string $where, mixed ...$whereParams): void
    {
        $storage = match ($table) {
            'hosting_core_mail_router_days' => 'days',
            'hosting_core_mail_router_refusals' => 'refusals',
            default => throw new \LogicException("InMemoryHostingMailDb: unexpected delete from {$table}"),
        };
        $router = (int) $whereParams[0];
        if ($where === 'router = %i AND day >= %s AND day <= %s') {
            $match = static fn (array $r): bool => (int) $r['router'] === $router
                && $r['day'] >= $whereParams[1] && $r['day'] <= $whereParams[2];
        } elseif ($where === 'router = %i AND day < %s') {
            $match = static fn (array $r): bool => (int) $r['router'] === $router && $r['day'] < $whereParams[1];
        } else {
            throw new \LogicException("InMemoryHostingMailDb: unexpected delete where {$where}");
        }
        $this->{$storage} = array_filter($this->{$storage}, static fn (array $r): bool => !$match($r));
    }

    public function begin(): void
    {
        $this->txSnapshot = [$this->routers, $this->days, $this->refusals, $this->nextId];
    }

    public function commit(): void
    {
        $this->txSnapshot = null;
        $this->commits++;
    }

    public function rollback(): void
    {
        if ($this->txSnapshot !== null) {
            [$this->routers, $this->days, $this->refusals, $this->nextId] = $this->txSnapshot;
        }
        $this->txSnapshot = null;
        $this->rollbacks++;
    }

    /**
     * Řádky dní bez id, seřazené — pro porovnání stavu v testech.
     *
     * @return list<array<string, mixed>>
     */
    public function dayRows(): array
    {
        return $this->sorted($this->days);
    }

    /** @return list<array<string, mixed>> */
    public function refusalRows(): array
    {
        return $this->sorted($this->refusals);
    }

    /** @param array<int, array> $rows @return list<array<string, mixed>> */
    private function sorted(array $rows): array
    {
        $out = array_map(static function (array $r): array {
            unset($r['id']);
            return $r;
        }, array_values($rows));
        usort($out, static fn (array $a, array $b): int => strcmp(json_encode($a), json_encode($b)));
        return $out;
    }

    private function insert(array &$storage, array $data): int
    {
        $id = $this->nextId++;
        $data['id'] = $id;
        $storage[$id] = $data;
        return $id;
    }
}
