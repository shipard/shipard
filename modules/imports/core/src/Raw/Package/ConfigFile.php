<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Package;

/**
 * Konfigurační soubor zdroje v balíku surové vrstvy (#185 D74, task U2) —
 * položka `configFiles` manifestu. Profil baliče soubory jmenuje, balič je
 * kopíruje beze změny do `config/<path>`; soubor, který na zdroji nebyl,
 * je v manifestu jako chybějící (`missing`) a v balíku není.
 *
 * Jediné čtení seznamu z manifestu: {@see listFromManifest()} při validaci
 * balíku, {@see listFromStored()} nad manifestem uloženým v evidenci snímku.
 */
final readonly class ConfigFile
{
    /** Podadresář balíku s konfiguračními soubory. */
    public const DIR = 'config';
    /** Stejné meze jako v baliči (`CONFIG_MAX_FILES`, `CONFIG_MAX_BYTES`). */
    public const MAX_FILES = 20;
    public const MAX_BYTES = 1 << 20;

    private function __construct(
        public string $path,
        public bool $missing,
        public int $size,
        public string $sha256,
    ) {
    }

    /**
     * Relativní cesta se segmenty oddělenými `/`: bez `..`, `.`, prázdných
     * částí, úvodního `/`, zpětného lomítka a řídicích znaků.
     */
    public static function isSafePath(string $path): bool
    {
        return AttachmentList::isSafeRelativePath($path)
            && !str_contains($path, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $path) !== 1;
    }

    /**
     * @param list<string> $problems
     * @return list<self>
     */
    public static function listFromManifest(mixed $value, array &$problems): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $problems[] = 'configFiles: must be a list';
            return [];
        }
        if (count($value) > self::MAX_FILES) {
            $problems[] = 'configFiles: at most ' . self::MAX_FILES . ' files are allowed';
            return [];
        }

        $files = [];
        $seen = [];
        foreach ($value as $index => $entry) {
            $where = "configFiles[{$index}]";
            $path = is_array($entry) ? ($entry['path'] ?? null) : null;
            if (!is_string($path) || !self::isSafePath($path)) {
                $problems[] = "{$where}.path: expected a plain relative path";
                continue;
            }
            if (isset($seen[$path])) {
                $problems[] = "configFiles: '{$path}' is listed twice";
                continue;
            }
            $seen[$path] = true;

            $missing = $entry['missing'] ?? false;
            if (!is_bool($missing)) {
                $problems[] = "{$where}.missing: must be true or false";
                continue;
            }
            if ($missing) {
                $files[] = new self($path, true, 0, '');
                continue;
            }

            $size = $entry['size'] ?? null;
            $sha256 = $entry['sha256'] ?? null;
            if (!is_int($size) || $size < 0 || $size > self::MAX_BYTES) {
                $problems[] = "{$where}.size: expected a whole number from 0 to " . self::MAX_BYTES;
                continue;
            }
            if (!is_string($sha256) || preg_match('/^[0-9a-f]{64}\z/', $sha256) !== 1) {
                $problems[] = "{$where}.sha256: expected 64 lowercase hex characters";
                continue;
            }
            $files[] = new self($path, false, $size, $sha256);
        }
        return $files;
    }

    /**
     * Seznam z manifestu uloženého v evidenci snímku (JSON text, nebo už
     * rozložené pole). Manifest prošel validací při načtení, takže cokoli
     * nečitelného znamená „žádné konfigurační soubory“ — snímek z doby před
     * D74 pole nemá.
     *
     * @return list<self>
     */
    public static function listFromStored(mixed $manifest): array
    {
        if (is_string($manifest)) {
            $manifest = json_decode($manifest, true);
        }
        if (!is_array($manifest) || !array_key_exists('configFiles', $manifest)) {
            return [];
        }
        $problems = [];
        $files = self::listFromManifest($manifest['configFiles'], $problems);
        return $problems === [] ? $files : [];
    }
}
