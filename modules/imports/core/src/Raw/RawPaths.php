<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

use Shipard\Core\Server\FileOwnership;
use Shipard\Core\Server\PermissionSpec;

/**
 * Adresáře surové vrstvy ve zdroji dat (#185 D19, D28):
 *
 *   raw/<kód>/att/            přílohy zdroje ve struktuře zdroje — plní je
 *                             jen synchronizace příloh (rsync), maže `raw-drop`
 *   raw/<kód>/lists/<n>.tsv   seznam příloh snímku `n`
 *   raw/<kód>/config/<n>/     konfigurační soubory zdroje ze snímku `n` (D74)
 *   raw/<kód>/.lock           zámek zdroje převodu
 *
 * `raw/` leží vedle `att/` na stejném filesystému, aby převzetí přílohy
 * mohl být hardlink (D11). Nově založené adresáře dostávají vlastníka
 * zdroje dat — příkazy běží i pod rootem.
 */
final class RawPaths
{
    public const ROOT = 'raw';

    private readonly string $dsDir;

    public function __construct(string $dataSourceDir, private readonly ?FileOwnership $ownership = null)
    {
        $this->dsDir = rtrim($dataSourceDir, '/');
    }

    public function root(): string
    {
        return $this->dsDir . '/' . self::ROOT;
    }

    public function sourceDir(SourceCode $code): string
    {
        return $this->root() . '/' . $code->code();
    }

    public function attDir(SourceCode $code): string
    {
        return $this->sourceDir($code) . '/att';
    }

    public function listsDir(SourceCode $code): string
    {
        return $this->sourceDir($code) . '/lists';
    }

    public function listFile(SourceCode $code, int $snapshotId): string
    {
        return $this->listsDir($code) . '/' . $snapshotId . '.tsv';
    }

    public function configDir(SourceCode $code): string
    {
        return $this->sourceDir($code) . '/config';
    }

    /** Konfigurační soubory zdroje ze snímku — `raw/<kód>/config/<id snímku>/`. */
    public function snapshotConfigDir(SourceCode $code, int $snapshotId): string
    {
        return $this->configDir($code) . '/' . $snapshotId;
    }

    public function lockFile(SourceCode $code): string
    {
        return $this->sourceDir($code) . '/.lock';
    }

    /** Cesta `raw/<kód>/att/` relativně ke zdroji dat — pro výpisy. */
    public function relativeAttDir(SourceCode $code): string
    {
        return self::ROOT . '/' . $code->code() . '/att/';
    }

    /**
     * Založí chybějící adresáře zdroje převodu (práva a vlastník jako u `att/`).
     * Existující adresáře nechává být — do `att/` loader nikdy nezapisuje.
     *
     * @throws \RuntimeException když adresář nejde založit nebo mu nastavit vlastníka
     */
    public function ensure(SourceCode $code): void
    {
        foreach ([$this->root(), $this->sourceDir($code), $this->attDir($code), $this->listsDir($code), $this->configDir($code)] as $dir) {
            if (is_dir($dir)) {
                continue;
            }
            if (!PermissionSpec::ensureDsDir($dir)) {
                throw new \RuntimeException("Cannot create directory {$dir}");
            }
            $this->own($dir);
        }
    }

    /**
     * Uloží seznam příloh snímku (dočasný soubor → vlastník → `rename`).
     *
     * @throws \RuntimeException
     */
    public function storeList(SourceCode $code, int $snapshotId, string $sourceFile): string
    {
        $target = $this->listFile($code, $snapshotId);
        $temp = $target . '.tmp';
        if (!@copy($sourceFile, $temp)) {
            throw new \RuntimeException("Cannot store the attachment list {$target}");
        }
        try {
            @chmod($temp, 0640);
            $this->own($temp);
            if (!@rename($temp, $target)) {
                throw new \RuntimeException("Cannot store the attachment list {$target}");
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
        return $target;
    }

    public function removeList(SourceCode $code, int $snapshotId): void
    {
        $file = $this->listFile($code, $snapshotId);
        if (is_file($file) || is_link($file)) {
            @unlink($file);
        }
    }

    /**
     * Uloží konfigurační soubory snímku (#185 D74): kopie do dočasného
     * adresáře → práva a vlastník zdroje dat → `rename` na místo. Soubory
     * jsou jen ke čtení — surová vrstva se neupravuje.
     *
     * @param list<string> $relativePaths soubory pod `$packageConfigDir`, které prošly validací balíku
     * @throws \RuntimeException
     */
    public function storeConfig(SourceCode $code, int $snapshotId, string $packageConfigDir, array $relativePaths): string
    {
        $target = $this->snapshotConfigDir($code, $snapshotId);
        $temp = $target . '.tmp';
        $failed = new \RuntimeException("Cannot store the config files of the snapshot in {$target}");

        if (!is_dir($this->configDir($code))) {
            if (!PermissionSpec::ensureDsDir($this->configDir($code))) {
                throw $failed;
            }
            $this->own($this->configDir($code));
        }
        self::removeTree($temp);
        self::removeTree($target);

        try {
            if (!PermissionSpec::ensureDsDir($temp)) {
                throw $failed;
            }
            $this->own($temp);
            foreach ($relativePaths as $relative) {
                if (!Package\ConfigFile::isSafePath($relative)) {
                    throw $failed;
                }
                $directory = $temp;
                $segments = explode('/', $relative);
                $name = (string) array_pop($segments);
                foreach ($segments as $segment) {
                    $directory .= '/' . $segment;
                    if (!is_dir($directory)) {
                        if (!PermissionSpec::ensureDsDir($directory)) {
                            throw $failed;
                        }
                        $this->own($directory);
                    }
                }
                $file = $directory . '/' . $name;
                if (!@copy(rtrim($packageConfigDir, '/') . '/' . $relative, $file)) {
                    throw $failed;
                }
                @chmod($file, 0640);
                $this->own($file);
            }
            if (!@rename($temp, $target)) {
                throw $failed;
            }
        } finally {
            if (is_dir($temp)) {
                self::removeTree($temp);
            }
        }
        return $target;
    }

    public function removeConfig(SourceCode $code, int $snapshotId): void
    {
        foreach ([$this->snapshotConfigDir($code, $snapshotId), $this->snapshotConfigDir($code, $snapshotId) . '.tmp'] as $dir) {
            if (is_link($dir)) {
                @unlink($dir);
            } elseif (is_dir($dir)) {
                self::removeTree($dir);
            }
        }
    }

    /**
     * Absolutní cesta konfiguračního souboru snímku. Odmítne cestu, která
     * z adresáře snímku vyleze; soubor existovat nemusí.
     *
     * @throws \InvalidArgumentException
     */
    public function configFile(SourceCode $code, int $snapshotId, string $relativePath): string
    {
        if (!Package\ConfigFile::isSafePath($relativePath)) {
            throw new \InvalidArgumentException("Config file path '{$relativePath}' is not a plain relative path");
        }
        return $this->snapshotConfigDir($code, $snapshotId) . '/' . $relativePath;
    }

    /**
     * Smaže celý adresář `raw/<kód>/` včetně příloh. Symlinky nenásleduje.
     * Přílohy převzaté hardlinkem do `att/` zdroje dat tím nezmizí — mají
     * vlastní odkaz na data.
     *
     * @throws \RuntimeException když po mazání něco zůstalo
     */
    public function removeSource(SourceCode $code): void
    {
        $dir = $this->sourceDir($code);
        if (is_link($dir)) {
            @unlink($dir);
        } elseif (is_dir($dir)) {
            self::removeTree($dir);
        }
        clearstatcache();
        if (file_exists($dir) || is_link($dir)) {
            throw new \RuntimeException("Cannot remove directory {$dir}");
        }
    }

    /**
     * Absolutní cesta přílohy uvnitř `raw/<kód>/att/` (#185 task U12).
     * Odmítne cestu, která z adresáře vyleze: `..`, absolutní cestu
     * i symlink mířící ven. Soubor existovat nemusí.
     *
     * @throws \InvalidArgumentException
     */
    public function attachment(SourceCode $code, string $relativePath): string
    {
        if (!Package\AttachmentList::isSafeRelativePath($relativePath)) {
            throw new \InvalidArgumentException("Attachment path '{$relativePath}' is not a plain relative path");
        }
        $root = $this->attDir($code);
        $path = $root . '/' . $relativePath;

        // Symlink ven: skutečná cesta nejhlubší existující části musí zůstat
        // pod skutečnou cestou adresáře příloh.
        $realRoot = realpath($root);
        if ($realRoot !== false) {
            $existing = $path;
            while (!file_exists($existing) && !is_link($existing) && $existing !== $root) {
                $existing = dirname($existing);
            }
            $real = realpath($existing);
            if ($real === false || ($real !== $realRoot && !str_starts_with($real, $realRoot . '/'))) {
                throw new \InvalidArgumentException("Attachment path '{$relativePath}' leads outside the attachments directory");
            }
        }
        return $path;
    }

    private function own(string $path): void
    {
        ($this->ownership ?? new FileOwnership())->matchTo($path, FileOwnership::dataSourceReference($this->dsDir));
    }

    private static function removeTree(string $dir): void
    {
        $handle = @opendir($dir);
        if ($handle === false) {
            return;
        }
        while (($entry = readdir($handle)) !== false) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }
        closedir($handle);
        @rmdir($dir);
    }
}
