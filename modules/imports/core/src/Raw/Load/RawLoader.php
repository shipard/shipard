<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Load;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DatabaseManager;
use Shipard\Core\Database\RawDatabaseNames;
use Shipard\Core\Server\FileOwnership;
use Shipard\Module\Imports\Core\Raw\AttState;
use Shipard\Module\Imports\Core\Raw\Package\ConfigFile;
use Shipard\Module\Imports\Core\Raw\Package\PackageManifest;
use Shipard\Module\Imports\Core\Raw\Package\ValidatedPackage;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSourceLock;
use Shipard\Module\Imports\Core\Raw\SnapshotState;
use Shipard\Module\Imports\Core\Raw\SourceLimitReached;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\TableColumns;

/**
 * Načtení snímku do surové vrstvy (#185 D18, D20, D22, task U5).
 *
 * Pořadí: třída dat → zdroj převodu a jeho zámek → databáze
 * `<db zdroje dat>__raw_<id snímku>` + dočasný účet → nahrání dumpu →
 * vymazání sloupců s tajemstvím (D39) → kontrola proti manifestu a změření
 * řádků → práva jen `SELECT` → seznam příloh a konfigurační soubory zdroje
 * (D74) → přepnutí. Tajemství se mažou
 * dřív, než kdokoli dostane čtení: dočasný účet v tu chvíli už neexistuje
 * a práva se udělují až potom. Chyba po založení databáze všechno nové
 * smaže, snímek skončí `failed` a předchozí aktivní snímek zůstane beze
 * změny.
 *
 * Do `raw/<kód>/att/` loader nikdy nezapisuje ani z něj nemaže — přílohy
 * plní jen jejich synchronizace (D28).
 */
final class RawLoader
{
    private readonly LoadPreflight $preflight;
    private readonly ColumnRedactor $redactor;

    public function __construct(
        private readonly DataSourceConfig $dsConfig,
        private readonly RawRegistry $registry,
        private readonly RawPaths $paths,
        private readonly DatabaseManager $admin,
        private readonly DumpImporter $importer,
        private readonly ?FileOwnership $ownership = null,
    ) {
        $this->preflight = new LoadPreflight($dsConfig, $registry);
        $this->redactor = new ColumnRedactor($admin);
    }

    /**
     * @param callable(string $message): void|null $progress
     * @throws RawLoadRefused nic se nezměnilo
     * @throws RawLoadFailed snímek je `failed`, předchozí aktivní zůstal
     */
    public function load(ValidatedPackage $package, ?callable $progress = null): LoadResult
    {
        $progress ??= static function (string $message): void {
        };
        $manifest = $package->manifest;
        $code = $manifest->source;

        $this->preflight->checkDataClass($manifest);
        $this->preflight->inspectSource($code);

        $this->paths->ensure($code);
        $lock = new RawSourceLock(
            $this->paths->lockFile($code),
            FileOwnership::dataSourceReference($this->dsConfig->getDataSourceDir()),
            $this->ownership,
        );
        if (!$lock->tryAcquire()) {
            throw new RawLoadRefused("Source {$code} is being loaded or dropped by another process — try again when it finishes.");
        }

        try {
            // Pod zámkem znovu: zdroj mohl mezitím někdo zamknout nebo založit.
            try {
                $source = $this->registry->findSource($code) ?? $this->registry->createSource($code, $manifest->sourceName);
            } catch (SourceLimitReached $e) {
                throw new RawLoadRefused($e->getMessage());
            }
            $this->preflight->refuseLocked($source, $code);
            $sourceId = (int) $source['id'];
            $this->registry->renameSource($sourceId, $manifest->sourceName);

            $this->cleanInterrupted($sourceId, $code, $progress);
            return $this->loadLocked($package, $sourceId, $progress);
        } finally {
            $lock->release();
        }
    }

    private function loadLocked(ValidatedPackage $package, int $sourceId, callable $progress): LoadResult
    {
        $manifest = $package->manifest;
        $code = $manifest->source;

        $snapshotId = $this->registry->createSnapshot($sourceId, $manifest);
        $dbName = RawDatabaseNames::nameFor($this->dsConfig->getDatabaseName(), $snapshotId);
        $this->registry->setDatabaseName($snapshotId, $dbName);
        $loader = RawDatabaseNames::loaderUser($this->dsConfig->getDatabaseUser(), $snapshotId);

        try {
            $progress("Creating database {$dbName}");
            $this->admin->createDatabase($dbName);

            $this->importDump($package, $dbName, $loader, $progress);

            // Před kontrolou, měřením a právy — do této chvíle databázi
            // čte jen admin spojení (D39).
            $secretColumns = TableColumns::count($manifest->redactColumns);
            $progress($secretColumns > 0
                ? "Redacting {$secretColumns} secret columns"
                : 'No secret columns to redact');
            $redaction = $this->redactor->redact($dbName, $manifest->redactColumns);
            $this->registry->setRedaction($snapshotId, $redaction->redacted, $redaction->secretLike);

            $progress('Checking the loaded tables against the manifest');
            $tableRows = $this->measure($dbName, $manifest);
            $dbBytes = $this->admin->databaseBytes($dbName);
            $this->registry->setMeasured($snapshotId, $tableRows, $dbBytes);

            $progress('Granting read-only access');
            $this->grantReadOnly($dbName);

            if ($package->attachmentListPath !== null) {
                $this->paths->storeList($code, $snapshotId, $package->attachmentListPath);
            }
            if ($package->configDir !== null) {
                $progress('Storing ' . count($manifest->storedConfigFiles()) . ' config files of the source');
                $this->paths->storeConfig(
                    $code,
                    $snapshotId,
                    $package->configDir,
                    array_map(static fn (ConfigFile $file): string => $file->path, $manifest->storedConfigFiles()),
                );
            }
        } catch (\Throwable $e) {
            $this->discard($dbName, $loader, $code, $snapshotId);
            $this->registry->fail($snapshotId, $e->getMessage());
            throw new RawLoadFailed($snapshotId, $e->getMessage(), $e);
        }

        // Přepnutí (D20) — od teď čtou převody nový snímek.
        $previous = $this->registry->activate($snapshotId);
        $warnings = $previous === null ? [] : $this->dropReplaced($previous, $code);

        return new LoadResult(
            $code,
            $snapshotId,
            $dbName,
            $tableRows,
            $dbBytes,
            $manifest->hasAttachments() ? AttState::Unchecked : AttState::None,
            $manifest->attachmentsFiles,
            $manifest->attachmentsBytes,
            $previous === null ? null : (int) $previous['id'],
            $warnings,
            $redaction,
            count($manifest->storedConfigFiles()),
            $manifest->missingConfigFiles(),
        );
    }

    /**
     * Dump se nahrává pod dočasným účtem s `ALL` jen na novou databázi —
     * účet zmizí vždy, i při chybě.
     */
    private function importDump(ValidatedPackage $package, string $dbName, string $loader, callable $progress): void
    {
        $password = bin2hex(random_bytes(24));
        $total = count($package->manifest->tables);
        $done = 0;

        $this->admin->dropUser($loader);
        $this->admin->createLoginUser($loader, $password);
        try {
            $this->admin->grantDatabasePrivileges($dbName, $loader, 'localhost', ['ALL PRIVILEGES']);
            $progress("Loading the dump ({$total} tables)");
            $this->importer->import(
                $package->dumpPath,
                $dbName,
                $loader,
                $password,
                static function (string $table) use ($progress, $total, &$done): void {
                    $done++;
                    $progress("  [{$done}/{$total}] {$table}");
                },
            );
        } finally {
            $this->admin->dropUser($loader);
        }
    }

    /**
     * Tabulky v databázi musí být přesně ty z manifestu; počty řádků se
     * měří až tady (`COUNT(*)`) — čísla baliče by nebyla z okamžiku dumpu.
     *
     * @return array<string, int>
     */
    private function measure(string $dbName, PackageManifest $manifest): array
    {
        $loaded = $this->admin->listTables($dbName);
        $missing = array_values(array_diff($manifest->tables, $loaded));
        $extra = array_values(array_diff($loaded, $manifest->tables));
        if ($missing !== [] || $extra !== []) {
            $parts = [];
            if ($missing !== []) {
                $parts[] = 'missing: ' . self::sample($missing);
            }
            if ($extra !== []) {
                $parts[] = 'not in the manifest: ' . self::sample($extra);
            }
            throw new \RuntimeException('The loaded tables do not match the manifest — ' . implode('; ', $parts));
        }

        $rows = [];
        foreach ($loaded as $table) {
            $rows[$table] = $this->admin->countRows($dbName, $table);
        }
        return $rows;
    }

    /**
     * Jen `SELECT`: uživatel zdroje dat a účty, které mají práva na
     * databázi zdroje dat (typicky čtecí účet vývojáře). Needitovatelnost
     * surové vrstvy tak vynucují práva (D18).
     */
    private function grantReadOnly(string $dbName): void
    {
        $dsUser = $this->dsConfig->getDatabaseUser();
        $grantees = [$dsUser . '@localhost' => [$dsUser, 'localhost']];
        foreach ($this->admin->listDatabaseGrants($this->dsConfig->getDatabaseName()) as $grant) {
            $grantees[$grant['user'] . '@' . $grant['host']] ??= [$grant['user'], $grant['host']];
        }
        foreach ($grantees as [$user, $host]) {
            $this->admin->grantDatabasePrivileges($dbName, $user, $host, ['SELECT']);
        }
    }

    /** Úklid nového snímku po chybě — nic z toho nesmí přebít původní chybu. */
    private function discard(string $dbName, string $loader, SourceCode $code, int $snapshotId): void
    {
        try {
            $this->admin->dropUser($loader);
        } catch (\Throwable) {
        }
        try {
            $this->admin->dropDatabaseWithGrants($dbName);
        } catch (\Throwable) {
        }
        $this->paths->removeList($code, $snapshotId);
        $this->paths->removeConfig($code, $snapshotId);
    }

    /**
     * Nahrazený snímek: databáze, granty na ni, seznam příloh a konfigurační
     * soubory zdroje. Nepovedený
     * úklid přepnutí nevrací — je to varování a poznámka v evidenci.
     *
     * @param array<string, mixed> $previous
     * @return list<string>
     */
    private function dropReplaced(array $previous, SourceCode $code): array
    {
        $previousId = (int) $previous['id'];
        $this->paths->removeList($code, $previousId);
        $this->paths->removeConfig($code, $previousId);

        $dbName = (string) ($previous['db_name'] ?? '');
        if ($dbName === '') {
            return [];
        }
        try {
            $this->admin->dropDatabaseWithGrants($dbName);
        } catch (\Throwable $e) {
            $message = "Database {$dbName} of the replaced snapshot {$previousId} could not be dropped: " . $e->getMessage();
            $this->registry->setError($previousId, $message);
            return [$message];
        }
        return [];
    }

    /**
     * Snímky ve stavu `loading` pod zámkem zdroje = pozůstatek zabitého
     * běhu: databáze, dočasný účet, seznam a konfigurační soubory pryč,
     * stav `failed`.
     */
    private function cleanInterrupted(int $sourceId, SourceCode $code, callable $progress): void
    {
        foreach ($this->registry->snapshotsOf($sourceId, SnapshotState::Loading) as $stale) {
            $staleId = (int) $stale['id'];
            $progress("Cleaning up the interrupted load of snapshot {$staleId}");
            $dbName = (string) ($stale['db_name'] ?? '');
            $this->discard(
                $dbName !== '' ? $dbName : RawDatabaseNames::nameFor($this->dsConfig->getDatabaseName(), $staleId),
                RawDatabaseNames::loaderUser($this->dsConfig->getDatabaseUser(), $staleId),
                $code,
                $staleId,
            );
            $this->registry->fail($staleId, 'Interrupted — cleaned up by the next load.');
        }
    }

    /** @param list<string> $names */
    private static function sample(array $names): string
    {
        $shown = array_slice($names, 0, 10);
        return implode(', ', $shown) . (count($names) > count($shown) ? ' and ' . (count($names) - count($shown)) . ' more' : '');
    }
}
