<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

use Dibi\Connection;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;

/**
 * Čtení surové vrstvy pro převody (#185 D2, D20, task U12): **aktivní**
 * snímek jednoho zdroje převodu — spojení na jeho databázi, cesty k jeho
 * přílohám a jejich stav. Zápis služba nenabízí; spojení jde pod uživatelem
 * zdroje dat, který má na surovou databázi jen `SELECT`.
 *
 * Převody, které přílohy potřebují (doklady), mají vyžadovat stav
 * `complete`; převody číselníků a osob přílohy nepotřebují.
 *
 * Čtenář drží snímek, který byl aktivní při {@see forSource()} — po načtení
 * dalšího snímku je potřeba nový čtenář (stará databáze už neexistuje).
 */
final class RawSnapshotReader
{
    private ?Connection $connection = null;

    /** @param array<string, mixed> $snapshot */
    private function __construct(
        private readonly SourceCode $code,
        private readonly array $snapshot,
        private readonly DataSourceConfig $dsConfig,
        private readonly RawRegistry $registry,
        private readonly RawPaths $paths,
    ) {
    }

    /**
     * @throws RawSnapshotUnavailable když zdroj neexistuje nebo nemá aktivní snímek
     * @throws \InvalidArgumentException když text není kód zdroje
     */
    public static function forSource(DataSourceConnection $db, DataSourceConfig $dsConfig, SourceCode|string $code): self
    {
        $code = is_string($code) ? SourceCode::parse($code) : $code;
        $registry = new RawRegistry($db);

        $source = $registry->findSource($code);
        if ($source === null) {
            throw new RawSnapshotUnavailable("Raw layer has no source {$code} — load its snapshot with shpd-ds raw-load.");
        }
        $snapshot = $registry->activeSnapshot((int) $source['id']);
        if ($snapshot === null || (string) ($snapshot['db_name'] ?? '') === '') {
            throw new RawSnapshotUnavailable("Source {$code} has no active snapshot — load one with shpd-ds raw-load.");
        }
        return new self($code, $snapshot, $dsConfig, $registry, new RawPaths($dsConfig->getDataSourceDir()));
    }

    public function source(): SourceCode
    {
        return $this->code;
    }

    public function snapshotId(): int
    {
        return (int) $this->snapshot['id'];
    }

    public function databaseName(): string
    {
        return (string) $this->snapshot['db_name'];
    }

    /** Čas snímku ve zdroji (`snapshotAt` manifestu), v čase serveru. */
    public function snapshotAt(): string
    {
        return (string) $this->snapshot['snapshot_at'];
    }

    /** Spojení na surovou databázi aktivního snímku — jen `SELECT`. */
    public function connection(): Connection
    {
        return $this->connection ??= new Connection([
            'driver' => 'mysqli',
            'host' => 'localhost',
            'database' => $this->databaseName(),
            'username' => $this->dsConfig->getDatabaseUser(),
            'password' => $this->dsConfig->getDatabasePassword(),
            'charset' => 'utf8mb4',
        ]);
    }

    /**
     * Absolutní cesta přílohy v `raw/<kód>/att/`. Soubor nemusí existovat
     * (synchronizace příloh ještě neproběhla) — to si ověří volající.
     *
     * @throws \InvalidArgumentException když cesta z adresáře příloh vede ven
     */
    public function attachmentPath(string $relativePath): string
    {
        return $this->paths->attachment($this->code, $relativePath);
    }

    /** Stav příloh aktivního snímku — čte se z evidence při každém volání. */
    public function attachmentState(): AttState
    {
        $current = $this->registry->snapshot($this->snapshotId());
        return AttState::from((string) ($current['att_state'] ?? AttState::None->value));
    }

    public function disconnect(): void
    {
        $this->connection?->disconnect();
        $this->connection = null;
    }
}
