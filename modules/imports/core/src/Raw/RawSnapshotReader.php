<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

use Dibi\Connection;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Raw\Package\ConfigFile;

/**
 * Čtení surové vrstvy pro převody (#185 D2, D20, task U12): **aktivní**
 * snímek jednoho zdroje převodu — spojení na jeho databázi, cesty k jeho
 * přílohám a jejich stav. Zápis služba nenabízí; spojení jde pod uživatelem
 * zdroje dat, který má na surovou databázi jen `SELECT`.
 *
 * Převody, které přílohy potřebují (doklady), mají vyžadovat stav
 * `complete`; převody číselníků a osob přílohy nepotřebují.
 *
 * Konfigurační soubory zdroje, které snímek nese (D74), čte
 * {@see configFile()} a {@see configJson()} — beze změny, jak je balič
 * zkopíroval.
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

    /**
     * Konfigurační soubory snímku podle manifestu — i ty, které na zdroji
     * chyběly (`missing`).
     *
     * @return list<ConfigFile>
     */
    public function configFiles(): array
    {
        return ConfigFile::listFromStored($this->snapshot['manifest'] ?? null);
    }

    /**
     * Obsah konfiguračního souboru zdroje, jak byl ve zdroji (D74). `null`,
     * když ho snímek nenese: profil ho nejmenoval, nebo na zdroji chyběl.
     *
     * @param string $path cesta, jak ji jmenuje profil baliče (`config/app.json`)
     * @throws RawSnapshotUnavailable soubor podle manifestu ve snímku je, ale nejde přečíst
     */
    public function configFile(string $path): ?string
    {
        foreach ($this->configFiles() as $file) {
            if ($file->path !== $path) {
                continue;
            }
            if ($file->missing) {
                return null;
            }
            $stored = $this->paths->configFile($this->code, $this->snapshotId(), $path);
            $content = is_file($stored) && !is_link($stored) ? @file_get_contents($stored) : false;
            if ($content === false) {
                throw new RawSnapshotUnavailable(
                    "Config file '{$path}' of snapshot {$this->snapshotId()} of source {$this->code} cannot be read — load the snapshot again.",
                );
            }
            return $content;
        }
        return null;
    }

    /**
     * Konfigurační soubor jako JSON objekt nebo pole. `null` jako u
     * {@see configFile()}.
     *
     * @return array<mixed>|null
     * @throws RawSnapshotUnavailable soubor není platný JSON s objektem nebo polem
     */
    public function configJson(string $path): ?array
    {
        $content = $this->configFile($path);
        if ($content === null) {
            return null;
        }
        try {
            $data = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RawSnapshotUnavailable(
                "Config file '{$path}' of source {$this->code} is not valid JSON ({$e->getMessage()}).",
            );
        }
        if (!is_array($data)) {
            throw new RawSnapshotUnavailable("Config file '{$path}' of source {$this->code} is not a JSON object or array.");
        }
        return $data;
    }

    public function disconnect(): void
    {
        $this->connection?->disconnect();
        $this->connection = null;
    }
}
