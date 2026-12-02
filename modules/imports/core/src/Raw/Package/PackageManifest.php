<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Package;

use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * `manifest.json` balíku surové vrstvy (#185 D17, D28, task U3), formát
 * `shpd.raw.package.v1`. Manifest nenese počty řádků — ty změří až načtení.
 *
 * Sloupce s tajemstvím (D39): `database.redactColumns` vynuluje načtení
 * dřív, než komukoli přidělí čtení; `database.secretLikeColumns` je jen
 * předběžná informace baliče. Balík ze staršího baliče pole nemá — znamená
 * to prázdné mapy.
 *
 * Konfigurační soubory zdroje (D74): `configFiles` nese každý soubor, který
 * profil baliče jmenoval — uložený v balíku pod `config/<path>`, nebo
 * označený jako chybějící. Balík ze staršího baliče pole nemá.
 */
final readonly class PackageManifest
{
    public const FORMAT = 'shpd.raw.package.v1';

    /**
     * @param list<string> $tables BASE TABLE v dumpu
     * @param list<string> $excludedTables vynechané profilem
     * @param list<string> $nonTransactionalTables mimo InnoDB
     * @param array<string, list<string>> $redactColumns tabulka → sloupce s tajemstvím
     * @param array<string, list<string>> $secretLikeColumns tabulka → podezřelé sloupce mimo `redactColumns`
     * @param list<ConfigFile> $configFiles konfigurační soubory zdroje podle profilu
     * @param array<string, mixed> $raw manifest, jak přišel (ukládá se do evidence)
     */
    private function __construct(
        public SourceCode $source,
        public ?string $sourceName,
        public ?string $sourceVersion,
        public \DateTimeImmutable $snapshotAt,
        public bool $synthetic,
        public string $profile,
        public string $databaseFile,
        public int $databaseBytes,
        public string $databaseSha256,
        public array $tables,
        public array $excludedTables,
        public array $nonTransactionalTables,
        public array $redactColumns,
        public array $secretLikeColumns,
        public ?string $attachmentsList,
        public int $attachmentsFiles,
        public int $attachmentsBytes,
        public array $configFiles,
        public array $raw,
    ) {
    }

    /** @return list<ConfigFile> soubory, které balík opravdu nese */
    public function storedConfigFiles(): array
    {
        return array_values(array_filter($this->configFiles, static fn (ConfigFile $file): bool => !$file->missing));
    }

    /** @return list<string> cesty souborů, které profil chtěl a na zdroji nebyly */
    public function missingConfigFiles(): array
    {
        return array_values(array_map(
            static fn (ConfigFile $file): string => $file->path,
            array_filter($this->configFiles, static fn (ConfigFile $file): bool => $file->missing),
        ));
    }

    public function hasAttachments(): bool
    {
        return $this->attachmentsList !== null;
    }

    /**
     * @param array<mixed> $data
     * @throws PackageException se všemi nálezy
     */
    public static function fromArray(array $data): self
    {
        $problems = [];

        if (($data['format'] ?? null) !== self::FORMAT) {
            $problems[] = "format: expected '" . self::FORMAT . "'";
        }

        $source = null;
        $sourceData = $data['source'] ?? null;
        if (!is_array($sourceData)) {
            $problems[] = 'source: missing';
        } elseif (!is_string($sourceData['kind'] ?? null) || !is_string($sourceData['id'] ?? null)) {
            $problems[] = 'source.kind, source.id: must be strings';
        } else {
            try {
                $source = SourceCode::fromParts($sourceData['kind'], $sourceData['id']);
            } catch (\InvalidArgumentException $e) {
                $problems[] = 'source: ' . $e->getMessage();
            }
        }
        $sourceName = self::optionalString($sourceData['name'] ?? null, 'source.name', $problems);
        $sourceVersion = self::optionalString($sourceData['version'] ?? null, 'source.version', $problems);

        $snapshotAt = self::parseTime($data['snapshotAt'] ?? null);
        if ($snapshotAt === null) {
            $problems[] = 'snapshotAt: expected ISO 8601 time with offset (2026-11-29T10:15:00+01:00)';
        }

        $synthetic = $data['synthetic'] ?? false;
        if (!is_bool($synthetic)) {
            $problems[] = 'synthetic: must be true or false';
            $synthetic = false;
        }

        $profile = $data['profile'] ?? null;
        if (!is_string($profile) || $profile === '') {
            $problems[] = 'profile: missing';
        }

        $database = $data['database'] ?? null;
        $file = $sha256 = '';
        $bytes = 0;
        $tables = $excluded = $nonTransactional = $redact = $secretLike = [];
        if (!is_array($database)) {
            $problems[] = 'database: missing';
        } else {
            $file = self::fileName($database['file'] ?? null, 'database.file', $problems);
            $bytes = self::count($database['bytes'] ?? null, 'database.bytes', $problems);
            $sha256 = $database['sha256'] ?? null;
            if (!is_string($sha256) || preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
                $problems[] = 'database.sha256: expected 64 lowercase hex characters';
                $sha256 = '';
            }
            $tables = self::names($database['tables'] ?? null, 'database.tables', true, $problems);
            if ($tables === [] && is_array($database['tables'] ?? null)) {
                $problems[] = 'database.tables: must not be empty';
            }
            $excluded = self::names($database['excludedTables'] ?? [], 'database.excludedTables', false, $problems);
            $nonTransactional = self::names($database['nonTransactionalTables'] ?? [], 'database.nonTransactionalTables', false, $problems);
            foreach (array_diff($nonTransactional, $tables) as $name) {
                $problems[] = "database.nonTransactionalTables: '{$name}' is not in database.tables";
            }
            $redact = self::columnMap($database['redactColumns'] ?? [], 'database.redactColumns', $problems);
            foreach (array_keys($redact) as $name) {
                if (!in_array((string) $name, $tables, true)) {
                    $problems[] = "database.redactColumns: '{$name}' is not in database.tables";
                }
            }
            $secretLike = self::columnMap($database['secretLikeColumns'] ?? [], 'database.secretLikeColumns', $problems);
        }

        $list = null;
        $attFiles = $attBytes = 0;
        if (array_key_exists('attachments', $data)) {
            $attachments = $data['attachments'];
            if (!is_array($attachments)) {
                $problems[] = 'attachments: must be an object';
            } else {
                $list = self::fileName($attachments['list'] ?? null, 'attachments.list', $problems);
                $attFiles = self::count($attachments['files'] ?? null, 'attachments.files', $problems);
                $attBytes = self::count($attachments['bytes'] ?? null, 'attachments.bytes', $problems);
            }
        }

        $configFiles = array_key_exists('configFiles', $data)
            ? ConfigFile::listFromManifest($data['configFiles'], $problems)
            : [];

        if ($problems !== [] || $source === null || $snapshotAt === null) {
            throw new PackageException($problems);
        }

        return new self(
            $source, $sourceName, $sourceVersion, $snapshotAt, $synthetic, (string) $profile,
            $file, $bytes, $sha256, $tables, $excluded, $nonTransactional, $redact, $secretLike,
            $list, $attFiles, $attBytes, $configFiles, $data,
        );
    }

    /** @param list<string> $problems */
    private static function optionalString(mixed $value, string $path, array &$problems): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            $problems[] = "{$path}: must be a string";
            return null;
        }
        return $value === '' ? null : $value;
    }

    private static function parseTime(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }
        // Čas musí nést posun — snímek vzniká na jiném serveru než načtení.
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Název souboru uvnitř balíku — žádná cesta, balík je plochý adresář.
     *
     * @param list<string> $problems
     */
    private static function fileName(mixed $value, string $path, array &$problems): string
    {
        if (!is_string($value) || $value === '' || $value === '.' || $value === '..'
            || str_contains($value, '/') || str_contains($value, '\\') || str_contains($value, "\0")) {
            $problems[] = "{$path}: expected a plain file name inside the package";
            return '';
        }
        return $value;
    }

    /** @param list<string> $problems */
    private static function count(mixed $value, string $path, array &$problems): int
    {
        if (!is_int($value) || $value < 0) {
            $problems[] = "{$path}: expected a non-negative integer";
            return 0;
        }
        return $value;
    }

    /**
     * @param list<string> $problems
     * @return list<string>
     */
    private static function names(mixed $value, string $path, bool $required, array &$problems): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $problems[] = "{$path}: " . ($required ? 'missing' : 'must be a list of table names');
            return [];
        }
        foreach ($value as $name) {
            if (!is_string($name) || $name === '' || str_contains($name, "\0")) {
                $problems[] = "{$path}: must contain only non-empty table names";
                return [];
            }
        }
        if (count(array_unique($value)) !== count($value)) {
            $problems[] = "{$path}: contains a table twice";
            return [];
        }
        return $value;
    }

    /**
     * Mapa „tabulka → neprázdný seznam sloupců“. Prázdný objekt přijde
     * z JSON jako prázdné pole.
     *
     * @param list<string> $problems
     * @return array<string, list<string>>
     */
    private static function columnMap(mixed $value, string $path, array &$problems): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $problems[] = "{$path}: must be an object (table name → list of column names)";
            return [];
        }
        $map = [];
        foreach ($value as $table => $columns) {
            $table = (string) $table;
            if ($table === '' || str_contains($table, "\0")) {
                $problems[] = "{$path}: contains an empty table name";
                continue;
            }
            if (!is_array($columns) || $columns === [] || !array_is_list($columns)) {
                $problems[] = "{$path}.{$table}: must be a non-empty list of column names";
                continue;
            }
            foreach ($columns as $column) {
                if (!is_string($column) || $column === '' || str_contains($column, "\0")) {
                    $problems[] = "{$path}.{$table}: must contain only non-empty column names";
                    continue 2;
                }
            }
            if (count(array_unique($columns)) !== count($columns)) {
                $problems[] = "{$path}.{$table}: contains a column twice";
                continue;
            }
            $map[$table] = $columns;
        }
        return $map;
    }
}
