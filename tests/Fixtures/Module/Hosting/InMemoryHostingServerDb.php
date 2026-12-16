<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Hosting;

use Shipard\Core\Database\DataSourceConnection;

/**
 * In-memory náhrada DataSourceConnection pro testy provisioning API
 * (HostingServerController + SettingsStore). Interpretuje jen SQL, které
 * kontroler skutečně posílá (match podle podřetězců). Instancuje se přes
 * ReflectionClass::newInstanceWithoutConstructor(). Záměrně nesdílí
 * InMemoryHostingOidcDb — jiná sada dotazů (updateWhere, fetchAll).
 */
class InMemoryHostingServerDb extends DataSourceConnection
{
    /** @var array<int, array> */
    public array $servers = [];
    /** @var array<int, array> */
    public array $dataSources = [];
    /** @var array<int, array> */
    public array $dsUsers = [];
    /** @var array<int, array> */
    public array $users = [];
    /** @var array<int, array> */
    public array $aiTokens = [];
    /** @var array<int, array> */
    public array $dsStats = [];
    /** @var array<string, string> Hodnoty JSON-encoded jako v core_system_settings. */
    public array $settings = [];
    private int $nextId = 1;

    private const array DS_USER_DEFAULTS = [
        'role' => 'member',
        'last_entered' => null,
        'leave_requested_at' => null,
        'leave_error' => null,
        'docState' => 40,
        'docStateMain' => 3,
    ];

    public static function create(): self
    {
        $ref = new \ReflectionClass(self::class);
        /** @var self $db */
        $db = $ref->newInstanceWithoutConstructor();
        return $db;
    }

    public function setSetting(string $key, mixed $value): void
    {
        $this->settings[$key] = json_encode($value);
    }

    public function addServer(array $row): int
    {
        return $this->insert($this->servers, $row + [
            'api_key_prefix' => null,
            'api_key_hash' => null,
            'can_provision' => 0,
            'last_seen' => null,
            'last_version' => null,
            'docState' => 40,
        ]);
    }

    public function addDataSource(array $row): int
    {
        return $this->insert($this->dataSources, $row + [
            'lifecycle' => 'active',
            'docState' => 40,
            'server' => null,
            'owner' => null,
            'web_id' => null,
            'install_module' => null,
            'users_synced_at' => null,
            // Zrcadlí sloupcové defaulty po ALTER (ds-setup Task 02).
            'language' => 'cs',
            'country' => 'cz',
            'url_app' => '',
            'oidc_client_secret' => null,
            'oidc_redirect_uri' => null,
            'provision_error' => null,
            'claimed_at' => null,
        ]);
    }

    public function addUser(array $row): int
    {
        return $this->insert($this->users, $row + ['is_active' => 1, 'is_system' => 0, 'email' => null]);
    }

    /** Vazba uživatel ↔ zdroj dat se sloupcovými defaulty tabulky. */
    public function addDsUser(array $row): int
    {
        return $this->insert($this->dsUsers, $row + self::DS_USER_DEFAULTS);
    }

    public function addAiToken(array $row): int
    {
        return $this->insert($this->aiTokens, $row + [
            'data_source' => 0,
            'token_prefix' => '',
            'token_hash' => '',
            'token_encrypted' => null,
            'active' => 1,
            'docState' => 40,
        ]);
    }

    public function addDsStat(array $row): int
    {
        return $this->insert($this->dsStats, $row + [
            'data_source' => 0,
            'alerts_count' => null,
            'mail_count' => null,
            'collected_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function insertRow(string $table, array $data): int
    {
        return match ($table) {
            'hosting_core_ds_users' => $this->insert($this->dsUsers, $data + self::DS_USER_DEFAULTS),
            'hosting_core_ai_tokens' => $this->insert($this->aiTokens, $data),
            'hosting_core_ds_stats' => $this->insert($this->dsStats, $data),
            default => throw new \LogicException("InMemoryHostingServerDb: unexpected insert into {$table}"),
        };
    }

    public function fetchRow(mixed ...$args): ?array
    {
        $sql = (string) $args[0];

        if (str_contains($sql, 'hosting_core_servers')) {
            if (str_contains($sql, 'api_key_prefix =')) {
                foreach ($this->servers as $row) {
                    if ($row['api_key_prefix'] === $args[1]) {
                        return $row;
                    }
                }
                return null;
            }
            if (str_contains($sql, 'id =')) {
                return $this->servers[(int) $args[1]] ?? null;
            }
        }
        if (str_contains($sql, 'hosting_core_ds_users')) {
            // requestLeave: vlastní živá vazba na aktivní zdroj dat (JOIN).
            $joined = str_contains($sql, 'JOIN');
            foreach ($this->dsUsers as $row) {
                if ((int) $row['user'] !== (int) $args[1] || (int) $row['data_source'] !== (int) $args[2]) {
                    continue;
                }
                if ($joined) {
                    $ds = $this->dataSources[(int) $row['data_source']] ?? null;
                    if ($ds === null
                        || $ds['lifecycle'] !== $args[3]
                        || !in_array((int) $row['docState'], (array) $args[4], true)
                        || !in_array((int) $ds['docState'], (array) $args[5], true)
                    ) {
                        continue;
                    }
                }
                return $row;
            }
            return null;
        }
        // stats: WHERE ds_id = %s AND server = %i — dřív než generická
        // větev `id =` ('ds_id =' ji obsahuje jako podřetězec).
        if (str_contains($sql, 'hosting_core_data_sources') && str_contains($sql, 'ds_id =')) {
            foreach ($this->dataSources as $row) {
                if ((string) $row['ds_id'] === (string) $args[1] && (int) ($row['server'] ?? 0) === (int) $args[2]) {
                    return $row;
                }
            }
            return null;
        }
        if (str_contains($sql, 'hosting_core_data_sources') && str_contains($sql, 'id =')) {
            return $this->dataSources[(int) $args[1]] ?? null;
        }
        if (str_contains($sql, 'hosting_core_ds_stats') && str_contains($sql, 'data_source =')) {
            foreach ($this->dsStats as $row) {
                if ((int) $row['data_source'] === (int) $args[1]) {
                    return $row;
                }
            }
            return null;
        }
        // queue ai sekce: WHERE data_source = %i AND active = 1
        //                 AND docState IN %in ORDER BY id DESC
        if (str_contains($sql, 'hosting_core_ai_tokens') && str_contains($sql, 'data_source =')) {
            foreach (array_reverse($this->aiTokens, true) as $row) {
                if ((int) $row['data_source'] === (int) $args[1]
                    && (int) $row['active'] === 1
                    && in_array((int) $row['docState'], (array) $args[2], true)
                ) {
                    return $row;
                }
            }
            return null;
        }
        if (str_contains($sql, 'core_system_users')) {
            $row = $this->users[(int) $args[1]] ?? null;
            if ($row !== null && str_contains($sql, 'is_active') && !(int) $row['is_active']) {
                return null;
            }
            return $row;
        }

        throw new \LogicException("InMemoryHostingServerDb: unexpected fetchRow: {$sql}");
    }

    public function fetchSingle(mixed ...$args): mixed
    {
        $sql = (string) $args[0];

        if (str_contains($sql, 'core_system_settings')) {
            return $this->settings[(string) $args[1]] ?? null;
        }

        // reconcile stats_wanted: MIN(st.collected_at) přes join na aktivní DS serveru
        if (str_contains($sql, 'MIN(st.collected_at)')) {
            $min = null;
            foreach ($this->dsStats as $stat) {
                $ds = $this->dataSources[(int) $stat['data_source']] ?? null;
                if ($ds === null
                    || (int) ($ds['server'] ?? 0) !== (int) $args[1]
                    || $ds['lifecycle'] !== $args[2]
                ) {
                    continue;
                }
                $collected = (string) $stat['collected_at'];
                if ($min === null || $collected < $min) {
                    $min = $collected;
                }
            }
            return $min;
        }

        // users_wanted: COUNT(*) aktivních DS serveru z nahlášené inventury
        // bez čerstvého snímku identit (#44 D12).
        if (str_contains($sql, 'users_synced_at')) {
            $count = 0;
            foreach ($this->dataSources as $row) {
                if ((int) ($row['server'] ?? 0) === (int) $args[1]
                    && $row['lifecycle'] === $args[2]
                    && in_array((string) $row['ds_id'], (array) $args[3], true)
                    && ($row['users_synced_at'] === null || (string) $row['users_synced_at'] < (string) $args[4])
                ) {
                    $count++;
                }
            }
            return $count;
        }

        throw new \LogicException("InMemoryHostingServerDb: unexpected fetchSingle: {$sql}");
    }

    public function fetchAll(mixed ...$args): array
    {
        $sql = (string) $args[0];

        // DsUserMirror::leaveRequests: vazby serveru s požadavkem na odpojení.
        if (str_contains($sql, 'leave_requested_at IS NOT NULL')) {
            $out = [];
            foreach ($this->dsUsers as $row) {
                $ds = $this->dataSources[(int) $row['data_source']] ?? null;
                if ($ds !== null
                    && (int) ($ds['server'] ?? 0) === (int) $args[1]
                    && $ds['lifecycle'] === $args[2]
                    && $row['leave_requested_at'] !== null
                ) {
                    $out[] = ['ds_id' => $ds['ds_id'], 'user' => $row['user'], '_at' => $row['leave_requested_at'], '_id' => $row['id']];
                }
            }
            usort($out, static fn (array $a, array $b): int => [$a['_at'], $a['_id']] <=> [$b['_at'], $b['_id']]);
            return array_map(static fn (array $r): array => ['ds_id' => $r['ds_id'], 'user' => $r['user']], $out);
        }

        if (str_contains($sql, 'hosting_core_data_sources')) {
            // queue: WHERE server = %i AND lifecycle IN %in AND docState IN %in
            if (str_contains($sql, 'lifecycle IN')) {
                $out = [];
                foreach ($this->dataSources as $row) {
                    if ((int) ($row['server'] ?? 0) === (int) $args[1]
                        && in_array($row['lifecycle'], (array) $args[2], true)
                        && in_array((int) $row['docState'], (array) $args[3], true)
                    ) {
                        $out[] = $row;
                    }
                }
                return $out;
            }
            // reconcile: WHERE server = %i AND lifecycle = %s
            if (str_contains($sql, 'lifecycle =')) {
                $out = [];
                foreach ($this->dataSources as $row) {
                    if ((int) ($row['server'] ?? 0) === (int) $args[1] && $row['lifecycle'] === $args[2]) {
                        $out[] = $row;
                    }
                }
                return $out;
            }
        }

        // DsUserMirror: vazby zdroje dat podle id.
        if (str_contains($sql, 'hosting_core_ds_users') && str_contains($sql, 'data_source =')) {
            $out = [];
            foreach ($this->dsUsers as $row) {
                if ((int) $row['data_source'] === (int) $args[1]) {
                    $out[] = $row;
                }
            }
            return $out;
        }
        // DsUserMirror: uživatelé hostingu ze snímku (ne systémoví).
        if (str_contains($sql, 'core_system_users') && str_contains($sql, 'id IN')) {
            $out = [];
            foreach ((array) $args[1] as $id) {
                $row = $this->users[(int) $id] ?? null;
                if ($row !== null && (int) ($row['is_system'] ?? 0) === 0) {
                    $out[] = ['id' => (int) $id];
                }
            }
            return $out;
        }

        throw new \LogicException("InMemoryHostingServerDb: unexpected fetchAll: {$sql}");
    }

    public function updateWhere(string $table, array $data, string $where, mixed ...$whereParams): void
    {
        $id = (int) ($whereParams[0] ?? 0);
        if ($table === 'hosting_core_servers') {
            if (isset($this->servers[$id])) {
                $this->servers[$id] = array_merge($this->servers[$id], $data);
            }
            return;
        }
        if ($table === 'hosting_core_data_sources') {
            if (isset($this->dataSources[$id])) {
                $this->dataSources[$id] = array_merge($this->dataSources[$id], $data);
            }
            return;
        }
        if ($table === 'hosting_core_ds_stats') {
            if (isset($this->dsStats[$id])) {
                $this->dsStats[$id] = array_merge($this->dsStats[$id], $data);
            }
            return;
        }
        if ($table === 'hosting_core_ds_users') {
            if (isset($this->dsUsers[$id])) {
                $this->dsUsers[$id] = array_merge($this->dsUsers[$id], $data);
            }
            return;
        }
        throw new \LogicException("InMemoryHostingServerDb: unexpected update of {$table}");
    }

    public function deleteWhere(string $table, string $where, mixed ...$whereParams): void
    {
        if ($table !== 'hosting_core_ds_users' || $where !== 'id = %i') {
            throw new \LogicException("InMemoryHostingServerDb: unexpected delete from {$table}");
        }
        unset($this->dsUsers[(int) $whereParams[0]]);
    }

    /** Bez skutečného spojení — práce proběhne rovnou. */
    public function transactional(callable $work): mixed
    {
        return $work();
    }

    private function insert(array &$storage, array $data): int
    {
        $id = $this->nextId++;
        $data['id'] = $id;
        $storage[$id] = $data;
        return $id;
    }
}
