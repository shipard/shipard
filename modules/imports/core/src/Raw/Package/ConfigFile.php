<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Package;

/**
 * Konfigurační soubor zdroje v balíku surové vrstvy (#185 D74, task U2) —
 * položka `configFiles` manifestu. Profil baliče soubory jmenuje, balič je
 * kopíruje beze změny do `config/<path>`; soubor, který balík nenese, je
 * v manifestu jako chybějící (`missing`) s důvodem (`reason`): na zdroji
 * není (`absent`), nebo ho zdroj neposkytuje (`notProvided` — registr brány
 * ho nepovoluje, nebo balič neměl kořen konfigurace). Balík z doby před
 * důvody ho nemá (`null`).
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
    /** Důvody chybějícího souboru — stejné hodnoty píše balič. */
    public const REASON_ABSENT = 'absent';
    public const REASON_NOT_PROVIDED = 'notProvided';
    public const REASONS = [self::REASON_ABSENT, self::REASON_NOT_PROVIDED];

    private function __construct(
        public string $path,
        public bool $missing,
        public int $size,
        public string $sha256,
        public ?string $reason = null,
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
            // Důvod patří jen chybějícímu souboru a jen ze známých hodnot.
            $reason = null;
            if (array_key_exists('reason', $entry)) {
                $reason = $entry['reason'];
                if (!$missing) {
                    $problems[] = "{$where}.reason: only a missing file may have a reason";
                    continue;
                }
                if (!is_string($reason) || !in_array($reason, self::REASONS, true)) {
                    $problems[] = "{$where}.reason: expected '" . implode("' or '", self::REASONS) . "'";
                    continue;
                }
            }
            if ($missing) {
                $files[] = new self($path, true, 0, '', $reason);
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

    /**
     * Chybějící soubory seznamu s důvodem — tvar pro výpisy a JSON.
     *
     * @param list<self> $files
     * @return list<array{path: string, reason: ?string}>
     */
    public static function missingEntries(array $files): array
    {
        $entries = [];
        foreach ($files as $file) {
            if ($file->missing) {
                $entries[] = ['path' => $file->path, 'reason' => $file->reason];
            }
        }
        return $entries;
    }

    /**
     * Chybějící soubory po důvodech — jediné místo, které důvody třídí.
     * `unknown` = balík z doby před důvody.
     *
     * @param list<array{path: string, reason: ?string}> $entries z {@see missingEntries()}
     * @return array{absent: list<string>, notProvided: list<string>, unknown: list<string>}
     */
    public static function missingByReason(array $entries): array
    {
        $groups = [self::REASON_ABSENT => [], self::REASON_NOT_PROVIDED => [], 'unknown' => []];
        foreach ($entries as $entry) {
            $groups[in_array($entry['reason'], self::REASONS, true) ? $entry['reason'] : 'unknown'][] = $entry['path'];
        }
        return $groups;
    }
}
