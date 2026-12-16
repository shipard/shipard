<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

use Dibi\UniqueConstraintViolationException;
use Shipard\Core\Database\DataSourceConnection;

/**
 * Registr adresních klíčů (#191 D29, docs/hosting.md §5.3c) — **jediný
 * zápis** do `hosting_core_address_keys`. Volá ho dokument vlastníka
 * v transakci uložení (`afterPersist`), provisioner a `rebuild`.
 *
 *  - {@see collisions()} — klíče obsazené jiným řádkem (validace, portál,
 *    import, generátor `ds_id`);
 *  - {@see replace()} — klíče jednoho řádku vlastníka srovná se seznamem:
 *    chybějící smaže, nové vloží, u stejného klíče srovná druh;
 *  - {@see release()} — koš: všechny klíče řádku pryč;
 *  - {@see claim()} — jeden klíč, pokud je volný (provisioner, `rebuild`).
 *
 * Porušení unikátního indexu při zápisu = {@see KeyTakenException}
 * (souběh dvou uložení; validace ho předem nezachytí). Transakci drží
 * volající. Pracuje nad `DataSourceConnection` — dokument si ji obalí
 * kolem svého Dibi spojení ({@see forDibi()}), takže zápis zůstává v jeho
 * transakci.
 */
final class AddressKeyRegistry
{
    public const string TABLE = 'hosting_core_address_keys';

    public const string CLAIM_CREATED = 'created';
    public const string CLAIM_EXISTING = 'existing';
    public const string CLAIM_TAKEN = 'taken';

    public function __construct(private readonly DataSourceConnection $db)
    {
    }

    /** Nad existujícím Dibi spojením (Document hooky) — stejná transakce. */
    public static function forDibi(\Dibi\Connection $db): self
    {
        return new self(new DataSourceConnection($db));
    }

    /**
     * Klíče ze seznamu obsazené jiným řádkem než (`owner`, `ownerId`).
     * Jeden dotaz; prázdný seznam = nic. `ownerId` 0 u nového řádku.
     *
     * @param list<string> $keys normalizované klíče
     * @return list<KeyCollision> v pořadí klíčů ze seznamu
     */
    public function collisions(string $owner, int $ownerId, array $keys): array
    {
        $keys = array_values(array_unique(array_filter($keys, static fn (string $k): bool => $k !== '')));
        if ($keys === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT `key`, `kind`, `owner`, `owner_id` FROM `' . self::TABLE . '`'
            . ' WHERE `key` IN %in AND NOT (`owner` = %s AND `owner_id` = %i)',
            $keys,
            $owner,
            $ownerId,
        );
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[(string) $row['key']] = new KeyCollision(
                (string) $row['key'],
                (string) $row['kind'],
                (string) $row['owner'],
                (int) $row['owner_id'],
            );
        }
        $out = [];
        foreach ($keys as $key) {
            if (isset($byKey[$key])) {
                $out[] = $byKey[$key];
            }
        }
        return $out;
    }

    /**
     * Klíče řádku vlastníka = přesně seznam. Opakované volání se stejným
     * seznamem nic nezapíše.
     *
     * @param list<array{kind: string, key: string}> $keys normalizované
     * @throws KeyTakenException klíč drží jiný řádek (unikátní index)
     */
    public function replace(string $owner, int $ownerId, array $keys): void
    {
        $wanted = [];
        foreach ($keys as $item) {
            $key = (string) $item['key'];
            if ($key === '') {
                continue;
            }
            $wanted[$key] = (string) $item['kind'];
        }

        $current = [];
        foreach ($this->ownerRows($owner, $ownerId) as $row) {
            $current[(string) $row['key']] = $row;
        }

        foreach ($current as $key => $row) {
            if (!isset($wanted[$key])) {
                $this->db->deleteWhere(self::TABLE, '`id` = %i', (int) $row['id']);
            } elseif ((string) $row['kind'] !== $wanted[$key]) {
                $this->db->updateWhere(self::TABLE, ['kind' => $wanted[$key]], '`id` = %i', (int) $row['id']);
            }
        }
        foreach ($wanted as $key => $kind) {
            if (!isset($current[$key])) {
                // Klíč z číslic (gid starého systému) je jako klíč pole int.
                $this->insert($owner, $ownerId, $kind, (string) $key);
            }
        }
    }

    /** Koš: všechny klíče řádku pryč. */
    public function release(string $owner, int $ownerId): void
    {
        $this->db->deleteWhere(self::TABLE, '`owner` = %s AND `owner_id` = %i', $owner, $ownerId);
    }

    /**
     * Jeden klíč, pokud je volný: `created` zapsán, `existing` už ho tenhle
     * řádek drží, `taken` drží ho jiný řádek (nic se nezapíše).
     *
     * @return self::CLAIM_*
     */
    public function claim(string $owner, int $ownerId, string $kind, string $key): string
    {
        $row = $this->db->fetchRow(
            'SELECT `id`, `kind`, `owner`, `owner_id` FROM `' . self::TABLE . '` WHERE `key` = %s',
            $key,
        );
        if ($row !== null) {
            if ((string) $row['owner'] !== $owner || (int) $row['owner_id'] !== $ownerId) {
                return self::CLAIM_TAKEN;
            }
            if ((string) $row['kind'] !== $kind) {
                $this->db->updateWhere(self::TABLE, ['kind' => $kind], '`id` = %i', (int) $row['id']);
            }
            return self::CLAIM_EXISTING;
        }
        try {
            $this->insert($owner, $ownerId, $kind, $key);
        } catch (KeyTakenException) {
            return self::CLAIM_TAKEN;
        }
        return self::CLAIM_CREATED;
    }

    /**
     * Celý registr — pro `check` / `rebuild`.
     *
     * @return list<array{id: int, key: string, kind: string, owner: string, owner_id: int}>
     */
    public function rows(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT `id`, `key`, `kind`, `owner`, `owner_id` FROM `' . self::TABLE . '` ORDER BY `owner`, `owner_id`, `key`',
        );
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'key' => (string) $r['key'],
            'kind' => (string) $r['kind'],
            'owner' => (string) $r['owner'],
            'owner_id' => (int) $r['owner_id'],
        ], $rows);
    }

    /** Smazání jednoho řádku registru podle id (`rebuild` — osiřelé klíče). */
    public function deleteRow(int $id): void
    {
        $this->db->deleteWhere(self::TABLE, '`id` = %i', $id);
    }

    /** @return list<array<string, mixed>> */
    private function ownerRows(string $owner, int $ownerId): array
    {
        return $this->db->fetchAll(
            'SELECT `id`, `key`, `kind` FROM `' . self::TABLE . '` WHERE `owner` = %s AND `owner_id` = %i',
            $owner,
            $ownerId,
        );
    }

    /** @throws KeyTakenException */
    private function insert(string $owner, int $ownerId, string $kind, string $key): void
    {
        try {
            $this->db->insertRow(self::TABLE, [
                'key' => $key,
                'kind' => $kind,
                'owner' => $owner,
                'owner_id' => $ownerId,
                'created' => date('Y-m-d H:i:s'),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new KeyTakenException($key);
        }
    }
}
