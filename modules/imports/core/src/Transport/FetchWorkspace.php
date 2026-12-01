<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

use Shipard\Core\Server\FileOwnership;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Pracovní adresář stahovaného balíku: `tmp/raw-fetch/<kód>/` zdroje dat
 * (#185 task U6). Balík nese tajemství (D39), proto leží v privátním
 * `tmp/` (0700, obsah nejvýš 0600) a ne v `raw/`, který čte `doctor`
 * rekurzivně a aplikace.
 *
 * Adresář žije jen po dobu jednoho `raw-fetch`: {@see prepare()} smaže, co
 * zůstalo po zabitém běhu, {@see remove()} ho maže vždy — i po chybě.
 * Volající drží zámek zdroje, takže souběh téhož zdroje nehrozí.
 */
final readonly class FetchWorkspace
{
    public const ROOT = 'tmp/raw-fetch';

    private string $dsDir;

    public function __construct(string $dataSourceDir, private ?FileOwnership $ownership = null)
    {
        $this->dsDir = rtrim($dataSourceDir, '/');
    }

    public function root(): string
    {
        return $this->dsDir . '/' . self::ROOT;
    }

    public function dir(SourceCode $code): string
    {
        return $this->root() . '/' . $code->code();
    }

    /**
     * Prázdný adresář zdroje, jen pro vlastníka zdroje dat.
     *
     * @throws \RuntimeException
     */
    public function prepare(SourceCode $code): string
    {
        $this->remove($code);
        foreach ([$this->dsDir . '/tmp', $this->root(), $this->dir($code)] as $dir) {
            if (is_dir($dir)) {
                continue;
            }
            if (!@mkdir($dir, 0700) && !is_dir($dir)) {
                throw new \RuntimeException("Cannot create private temporary directory {$dir}");
            }
            @chmod($dir, 0700);
            ($this->ownership ?? new FileOwnership())->matchTo($dir, FileOwnership::dataSourceReference($this->dsDir));
        }
        if ((fileperms($this->dsDir . '/tmp') & 0077) !== 0) {
            throw new \RuntimeException("Private temporary directory {$this->dsDir}/tmp is accessible to group or others — run fix-permissions");
        }
        return $this->dir($code);
    }

    /**
     * Smaže adresář zdroje se vším, co v něm je; prázdný kořen
     * `tmp/raw-fetch` také. Symlinky nenásleduje.
     *
     * @throws \RuntimeException když po mazání něco zůstalo — balík s tajemstvím nesmí zůstat potichu
     */
    public function remove(SourceCode $code): void
    {
        $dir = $this->dir($code);
        if (is_link($dir)) {
            @unlink($dir);
        } elseif (is_dir($dir)) {
            self::removeTree($dir);
        }
        clearstatcache();
        if (file_exists($dir) || is_link($dir)) {
            throw new \RuntimeException("Cannot remove the downloaded package in {$dir} — it holds secrets, remove it by hand");
        }
        @rmdir($this->root());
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
                @chmod($path, 0700);
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }
        closedir($handle);
        @rmdir($dir);
    }
}
