<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Hosting;

/**
 * In-memory databáze pro testy doplňku hosting.legacy (#191 D22–D31):
 * registr adresních klíčů zdědí z InMemoryAddressKeyDb a přidá tabulku
 * `hosting_legacy_data_sources`. Interpretuje jen SQL, které třídy doplňku
 * posílají (match podle podřetězců). Instancuje se přes `create()`.
 */
class InMemoryLegacyDb extends InMemoryAddressKeyDb
{
    public const string TABLE = 'hosting_legacy_data_sources';

    /** @var array<int, array<string, mixed>> řádky hosting_legacy_data_sources podle id */
    public array $legacy = [];
    private int $nextLegacyId = 1;
    /** @var list<array<string, mixed>> hosting_core_servers */
    public array $servers = [];

    public static function create(): static
    {
        $ref = new \ReflectionClass(static::class);
        /** @var static $db */
        $db = $ref->newInstanceWithoutConstructor();
        return $db;
    }

    /** @param array<string, mixed> $row */
    public function addLegacy(array $row): int
    {
        $id = $this->nextLegacyId++;
        $this->legacy[$id] = $row + [
            'id' => $id,
            'system' => 'oldShipard',
            'source_id' => 'src-' . $id,
            'name' => 'Example ' . $id,
            'web_id' => null,
            'aliases' => null,
            'url_app' => 'https://example-' . $id . '.example.com',
            'source_server' => null,
            'admin_email' => null,
            'admin_name' => null,
            'mail_token' => null,
            'mail_key_deployed_at' => null,
            'conversion_ds' => null,
            'conversion_started_at' => null,
            'created' => '2026-12-13 10:00:00',
            'modified' => '2026-12-13 10:00:00',
            'docState' => 40,
            'docStateMain' => 0,
        ];
        return $id;
    }

    public function fetchRow(mixed ...$args): ?array
    {
        // Adresa serveru nového zdroje dat (tab Propojení, #191 D41).
        if (str_contains((string) $args[0], 'SELECT `fqdn` FROM `hosting_core_servers` WHERE `id` = %i')) {
            foreach ($this->servers as $server) {
                if ((int) $server['id'] === (int) $args[1]) {
                    return ['fqdn' => $server['fqdn'] ?? ''];
                }
            }
            return null;
        }
        if (!str_contains((string) $args[0], self::TABLE)) {
            return parent::fetchRow(...$args);
        }
        return $this->fetchAll(...$args)[0] ?? null;
    }

    public function fetchAll(mixed ...$args): array
    {
        $sql = (string) $args[0];
        // Nové zdroje dat otevřených převodů (OpenConversion, #191 D38).
        if (str_contains($sql, 'FROM `hosting_core_data_sources` WHERE `id` IN %in AND `docState` <> %i')) {
            $ids = array_map('intval', (array) $args[1]);
            return array_values(array_filter(
                $this->dataSources,
                static fn (array $r): bool => in_array((int) $r['id'], $ids, true) && (int) $r['docState'] !== (int) $args[2],
            ));
        }
        if (!str_contains($sql, self::TABLE)) {
            return parent::fetchAll(...$args);
        }
        $rows = array_values($this->legacy);
        // Podmínky jen z části WHERE — výraz `(mail_token IS NOT NULL) AS has_key` v SELECT nefiltruje.
        $where = str_contains($sql, ' WHERE ') ? substr($sql, strpos($sql, ' WHERE ')) : '';

        if (str_contains($where, '`system` IN %in')) {
            $systems = (array) $args[1];
            $rows = array_values(array_filter($rows, static fn (array $r): bool => in_array($r['system'], $systems, true)));
            if (str_contains($where, '`docState` NOT IN %in')) {
                $states = array_map('intval', (array) $args[2]);
                $rows = array_values(array_filter($rows, static fn (array $r): bool => !in_array((int) $r['docState'], $states, true)));
            }
        } elseif (str_contains($where, '`system` = %s')) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['system'] === $args[1]));
            if (str_contains($where, '`source_id` IN %in')) {
                $ids = array_map(static fn (mixed $v): string => mb_strtolower((string) $v), (array) $args[2]);
                $rows = array_values(array_filter($rows, static fn (array $r): bool => in_array(mb_strtolower((string) $r['source_id']), $ids, true)));
            }
        }
        if (str_contains($where, '`docState` <> 90')) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['docState'] !== 90));
        }
        if (str_contains($where, '`docState` = 40')) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['docState'] === 40));
        }
        if (str_contains($where, '`mail_token` IS NOT NULL')) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['mail_token'] !== null));
        } elseif (str_contains($where, '`mail_token` IS NULL')) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['mail_token'] === null));
        }
        if (str_contains($where, '`mail_key_deployed_at` IS NOT NULL')) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['mail_key_deployed_at'] !== null));
        } elseif (str_contains($where, '`mail_key_deployed_at` IS NULL')) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['mail_key_deployed_at'] === null));
        }
        if (str_contains($where, '`id` = %i')) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['id'] === (int) $args[1]));
        }
        return array_map(static fn (array $r): array => $r + ['has_key' => $r['mail_token'] !== null ? 1 : 0], $rows);
    }
}
