<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Kontrola a obnova registru adresních klíčů (#191 D29, `shpd-ds
 * hosting-address-keys check | rebuild`). Registr je odvozený z tabulek
 * vlastníků: očekávané klíče = sjednocení `expectedKeys()` vlastníků
 * z konfigurace (jen aktivní moduly — klíče vypnutého doplňku jsou
 * osiřelé), skutečné = řádky registru.
 *
 * Rozdíly: `missing` (očekávaný bez řádku), `orphaned` (řádek bez
 * očekávání — i celý vlastník mimo konfiguraci), `wrongOwner` (řádek
 * s klíčem drží jiný vlastník nebo jiný řádek než očekávaný), `wrongKind`
 * (jiný druh), `conflicts` (týž klíč chtějí dva řádky vlastníků — registr
 * ho nemůže dát oběma, `rebuild` pak nic nezapíše).
 */
final class AddressKeyAudit
{
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly AddressKeyOwners $owners,
        private readonly AddressKeyRegistry $registry,
    ) {
    }

    public function check(): AddressKeyAuditResult
    {
        $expected = [];
        $conflicts = [];
        foreach ($this->owners->all() as $owner) {
            foreach ($owner->expectedKeys($this->db) as $item) {
                $key = (string) $item['key'];
                $entry = ['key' => $key, 'kind' => (string) $item['kind'], 'owner' => $owner->id(), 'owner_id' => (int) $item['ownerId']];
                if (isset($expected[$key])) {
                    $first = $expected[$key];
                    if ($first['owner'] !== $entry['owner'] || $first['owner_id'] !== $entry['owner_id']) {
                        $conflicts[] = ['key' => $key, 'holders' => [$first, $entry]];
                    }
                    continue;
                }
                $expected[$key] = $entry;
            }
        }

        $missing = [];
        $orphaned = [];
        $wrongOwner = [];
        $wrongKind = [];
        $seen = [];
        foreach ($this->registry->rows() as $row) {
            $key = $row['key'];
            $seen[$key] = true;
            if (!isset($expected[$key])) {
                $orphaned[] = $row;
                continue;
            }
            $want = $expected[$key];
            if ($want['owner'] !== $row['owner'] || $want['owner_id'] !== $row['owner_id']) {
                $wrongOwner[] = ['row' => $row, 'expected' => $want];
            } elseif ($want['kind'] !== $row['kind']) {
                $wrongKind[] = ['row' => $row, 'expected' => $want];
            }
        }
        foreach ($expected as $key => $entry) {
            if (!isset($seen[$key])) {
                $missing[] = $entry;
            }
        }

        return new AddressKeyAuditResult(
            count($expected),
            $missing,
            $orphaned,
            $wrongOwner,
            $wrongKind,
            $conflicts,
        );
    }

    /**
     * Srovná registr s očekáváním: smaže osiřelé a cizí řádky, doplní
     * chybějící, srovná druh. S konflikty nic nezapíše.
     *
     * @return array{applied: bool, deleted: int, created: int, updated: int}
     */
    public function rebuild(AddressKeyAuditResult $result, bool $dryRun = false): array
    {
        if ($result->conflicts !== []) {
            return ['applied' => false, 'deleted' => 0, 'created' => 0, 'updated' => 0];
        }
        $deleted = 0;
        $created = 0;
        $updated = 0;

        foreach ([...$result->orphaned, ...array_column($result->wrongOwner, 'row')] as $row) {
            if (!$dryRun) {
                $this->registry->deleteRow((int) $row['id']);
            }
            $deleted++;
        }
        foreach ([...$result->missing, ...array_column($result->wrongOwner, 'expected')] as $entry) {
            if (!$dryRun) {
                $outcome = $this->registry->claim($entry['owner'], $entry['owner_id'], $entry['kind'], $entry['key']);
                if ($outcome === AddressKeyRegistry::CLAIM_TAKEN) {
                    throw new \RuntimeException("address key '{$entry['key']}' is still taken after cleanup");
                }
            }
            $created++;
        }
        foreach ($result->wrongKind as $item) {
            if (!$dryRun) {
                $this->registry->claim($item['expected']['owner'], $item['expected']['owner_id'], $item['expected']['kind'], $item['expected']['key']);
            }
            $updated++;
        }

        return ['applied' => !$dryRun, 'deleted' => $deleted, 'created' => $created, 'updated' => $updated];
    }
}
