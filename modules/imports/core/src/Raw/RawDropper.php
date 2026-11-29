<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DatabaseManager;
use Shipard\Core\Database\RawDatabaseNames;

/**
 * Smazání surové vrstvy jednoho zdroje převodu (#185 D11, task U10):
 * všechny jeho surové databáze (i s granty), dočasné účty a adresář
 * `raw/<kód>/` včetně příloh. Snímky přejdou do stavu `dropped`; záznamy
 * evidence zůstávají jako historie.
 *
 * Přílohy převzaté hardlinkem do `att/` zdroje dat smazání přežijí samy —
 * mají vlastní odkaz na data.
 */
final class RawDropper
{
    public function __construct(
        private readonly DataSourceConfig $dsConfig,
        private readonly RawRegistry $registry,
        private readonly RawPaths $paths,
        private readonly DatabaseManager $admin,
    ) {
    }

    /**
     * Co by se smazalo — nic nemění.
     *
     * @param array<string, mixed> $source řádek evidence zdroje
     * @return array{databases: list<string>, directory: string, directoryExists: bool}
     */
    public function plan(array $source, SourceCode $code): array
    {
        $dir = $this->paths->sourceDir($code);
        return [
            'databases' => $this->databasesOf((int) $source['id']),
            'directory' => $dir,
            'directoryExists' => is_dir($dir) || is_link($dir),
        ];
    }

    /**
     * @param array<string, mixed> $source
     * @return array{databases: list<string>}
     * @throws \RuntimeException když databázi nebo adresář nejde smazat
     */
    public function drop(array $source, SourceCode $code): array
    {
        $sourceId = (int) $source['id'];
        $databases = $this->databasesOf($sourceId);
        foreach ($databases as $database) {
            $this->admin->dropDatabaseWithGrants($database);
        }

        foreach ($this->registry->snapshotsOf($sourceId) as $snapshot) {
            $state = SnapshotState::from((string) $snapshot['state']);
            $snapshotId = (int) $snapshot['id'];
            if ($state === SnapshotState::Active) {
                $this->registry->markDropped($snapshotId);
            } elseif ($state === SnapshotState::Loading) {
                // Pozůstatek zabitého načtení — účet mohl zůstat.
                $this->admin->dropUser(RawDatabaseNames::loaderUser($this->dsConfig->getDatabaseUser(), $snapshotId));
                $this->registry->fail($snapshotId, 'Interrupted — removed by raw-drop.');
            }
        }

        $this->paths->removeSource($code);
        return ['databases' => $databases];
    }

    /**
     * Existující surové databáze snímků zdroje — podle evidence i podle
     * čísla snímku, bez ohledu na stav (databázi nahrazeného snímku se
     * nemuselo podařit smazat).
     *
     * @return list<string>
     */
    private function databasesOf(int $sourceId): array
    {
        $dsDatabase = $this->dsConfig->getDatabaseName();
        $candidates = [];
        foreach ($this->registry->snapshotsOf($sourceId) as $snapshot) {
            $candidates[RawDatabaseNames::nameFor($dsDatabase, (int) $snapshot['id'])] = true;
        }
        $existing = RawDatabaseNames::filter(
            $this->admin->listDatabasesLike(RawDatabaseNames::prefixOf($dsDatabase)),
            $dsDatabase,
        );
        return array_values(array_filter($existing, static fn (string $name): bool => isset($candidates[$name])));
    }
}
