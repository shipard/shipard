<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Package;

/**
 * Jediná validace balíku surové vrstvy (#185 task U3, U5 krok 2) — používá
 * ji `raw-load` i `raw-load --dry-run`:
 *
 *  - manifest podle {@see PackageManifest},
 *  - dump: soubor existuje, velikost a sha256 sedí s manifestem a dump končí
 *    řádkem `-- Dump completed` (přerušený dump jinak vypadá jako platný),
 *  - seznam příloh: tvar řádků, bezpečné cesty, žádná duplicita, počet
 *    a součet velikostí sedí s manifestem,
 *  - konfigurační soubory (D74): každý soubor manifestu je v `config/`
 *    a sedí velikost i sha256; cokoli v `config/`, co manifest nezná
 *    (i soubor označený jako chybějící), je chyba.
 *
 * Soubory příloh se tu nekontrolují — synchronizují se až po načtení
 * snímku a úplnost hlídá `raw-att-check`. Validace nic nezapisuje.
 */
final class PackageValidator
{
    public const MANIFEST_FILE = 'manifest.json';
    public const DUMP_END_MARKER = '-- Dump completed';

    private const READ_CHUNK = 1 << 20;
    private const TAIL_BYTES = 4096;

    /** @throws PackageException se všemi nálezy, na které se přišlo */
    public function validate(string $packageDir): ValidatedPackage
    {
        $dir = rtrim($packageDir, '/');
        if (!is_dir($dir)) {
            throw PackageException::single("package: '{$packageDir}' is not a directory");
        }

        $manifest = $this->manifest($dir);

        $problems = [];
        $dumpPath = $dir . '/' . $manifest->databaseFile;
        $this->checkDump($dumpPath, $manifest, $problems);

        $listPath = null;
        if ($manifest->hasAttachments()) {
            $listPath = $dir . '/' . $manifest->attachmentsList;
            $this->checkAttachmentList($listPath, $manifest, $problems);
        }

        $configDir = $dir . '/' . ConfigFile::DIR;
        $this->checkConfigFiles($configDir, $manifest, $problems);

        if ($problems !== []) {
            throw new PackageException($problems);
        }
        return new ValidatedPackage(
            $dir,
            $manifest,
            $dumpPath,
            $listPath,
            $manifest->storedConfigFiles() === [] ? null : $configDir,
        );
    }

    /**
     * Jen manifest, bez čtení dumpu a seznamu příloh — rozhodnutí, která
     * mají padnout dřív než kontrola gigabajtového dumpu (třída dat, D22).
     *
     * @throws PackageException
     */
    public function manifest(string $packageDir): PackageManifest
    {
        $dir = rtrim($packageDir, '/');
        if (!is_dir($dir)) {
            throw PackageException::single("package: '{$packageDir}' is not a directory");
        }
        return PackageManifest::fromArray($this->readManifest($dir . '/' . self::MANIFEST_FILE));
    }

    /** @return array<mixed> */
    private function readManifest(string $path): array
    {
        if (!is_file($path) || is_link($path)) {
            throw PackageException::single('manifest.json: missing');
        }
        try {
            $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw PackageException::single('manifest.json: not valid JSON (' . $e->getMessage() . ')');
        }
        if (!is_array($data) || array_is_list($data)) {
            throw PackageException::single('manifest.json: expected a JSON object');
        }
        return $data;
    }

    /** @param list<string> $problems */
    private function checkDump(string $path, PackageManifest $manifest, array &$problems): void
    {
        if (!is_file($path) || is_link($path)) {
            $problems[] = "database: file '{$manifest->databaseFile}' is missing";
            return;
        }
        $size = filesize($path);
        if ($size !== $manifest->databaseBytes) {
            $problems[] = "database: file has {$size} bytes, manifest says {$manifest->databaseBytes}";
            return;
        }
        if (hash_file('sha256', $path) !== $manifest->databaseSha256) {
            $problems[] = 'database: sha256 of the dump does not match the manifest';
            return;
        }
        if (!$this->dumpIsComplete($path)) {
            $problems[] = "database: the dump does not end with '" . self::DUMP_END_MARKER . "' — it was interrupted";
        }
    }

    /** Poslední neprázdný řádek rozbaleného dumpu začíná značkou konce. */
    private function dumpIsComplete(string $path): bool
    {
        $gz = @gzopen($path, 'rb');
        if ($gz === false) {
            return false;
        }
        $tail = '';
        try {
            while (!gzeof($gz)) {
                $chunk = gzread($gz, self::READ_CHUNK);
                if ($chunk === false) {
                    return false;
                }
                if ($chunk === '') {
                    break;
                }
                $tail = substr($tail . $chunk, -self::TAIL_BYTES);
            }
        } finally {
            gzclose($gz);
        }
        $lines = explode("\n", rtrim($tail));
        return str_starts_with((string) end($lines), self::DUMP_END_MARKER);
    }

    /**
     * Konfigurační soubory zdroje: manifest a obsah `config/` si musí
     * odpovídat oběma směry. Symlinky se nenásledují — jsou nález.
     *
     * @param list<string> $problems
     */
    private function checkConfigFiles(string $configDir, PackageManifest $manifest, array &$problems): void
    {
        $found = [];
        if (is_link($configDir)) {
            $problems[] = "config: '" . ConfigFile::DIR . "/' is a symlink";
        } elseif (file_exists($configDir) && !is_dir($configDir)) {
            $problems[] = "config: '" . ConfigFile::DIR . "' is not a directory";
        } elseif (is_dir($configDir)) {
            $this->walkConfig($configDir, '', $found, $problems);
        }

        $expected = [];
        foreach ($manifest->storedConfigFiles() as $file) {
            $expected[$file->path] = true;
            if (!isset($found[$file->path])) {
                $problems[] = "config: file '{$file->path}' is missing in the package";
                continue;
            }
            $path = $configDir . '/' . $file->path;
            $size = filesize($path);
            if ($size !== $file->size) {
                $problems[] = "config: file '{$file->path}' has {$size} bytes, manifest says {$file->size}";
                continue;
            }
            if (hash_file('sha256', $path) !== $file->sha256) {
                $problems[] = "config: sha256 of '{$file->path}' does not match the manifest";
            }
        }
        foreach (array_keys($found) as $path) {
            if (!isset($expected[$path])) {
                $problems[] = "config: file '{$path}' is not in the manifest";
            }
        }
    }

    /**
     * @param array<string, true> $found relativní cesty běžných souborů
     * @param list<string> $problems
     */
    private function walkConfig(string $dir, string $prefix, array &$found, array &$problems): void
    {
        $names = @scandir($dir);
        if ($names === false) {
            $problems[] = "config: cannot read '" . ConfigFile::DIR . '/' . rtrim($prefix, '/') . "'";
            return;
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            $relative = $prefix . $name;
            if (is_link($path)) {
                $problems[] = "config: '{$relative}' is a symlink";
            } elseif (is_dir($path)) {
                $this->walkConfig($path, $relative . '/', $found, $problems);
            } elseif (is_file($path)) {
                $found[$relative] = true;
            } else {
                $problems[] = "config: '{$relative}' is not a regular file";
            }
        }
    }

    /** @param list<string> $problems */
    private function checkAttachmentList(string $path, PackageManifest $manifest, array &$problems): void
    {
        if (!is_file($path) || is_link($path)) {
            $problems[] = "attachments: list '{$manifest->attachmentsList}' is missing";
            return;
        }
        try {
            $totals = AttachmentList::totals($path);
        } catch (PackageException $e) {
            array_push($problems, ...$e->problems);
            return;
        }
        if ($totals['files'] !== $manifest->attachmentsFiles) {
            $problems[] = "attachments: the list has {$totals['files']} files, manifest says {$manifest->attachmentsFiles}";
        }
        if ($totals['bytes'] !== $manifest->attachmentsBytes) {
            $problems[] = "attachments: the list sums to {$totals['bytes']} bytes, manifest says {$manifest->attachmentsBytes}";
        }
    }
}
