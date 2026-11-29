<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Package;

/**
 * Seznam příloh snímku (#185 D28, task U3): textový soubor, řádek
 * `<relativní cesta>\t<bajty>`. Balík soubory nenese — seznam říká, co má
 * po synchronizaci ležet v `raw/<kód>/att/`.
 *
 * Čte se proudem, přílohy větších zdrojů jdou do desítek tisíc souborů.
 * Cesta se dělí od velikosti na **poslední** tabulátor, takže tabulátor
 * v názvu souboru nevadí; konec řádku v názvu balič do seznamu nepouští.
 */
final class AttachmentList
{
    /**
     * Řádky seznamu. Kontroluje tvar řádku a bezpečnost cesty, duplicity ne.
     *
     * @return \Generator<int, array{path: string, bytes: int}> klíč = číslo řádku
     * @throws PackageException u prvního vadného řádku
     */
    public static function entries(string $file): \Generator
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            throw PackageException::single("attachment list: cannot read '{$file}'");
        }
        try {
            $lineNo = 0;
            while (($line = fgets($handle)) !== false) {
                $lineNo++;
                $line = rtrim($line, "\n");
                if ($line === '') {
                    throw PackageException::single("attachment list line {$lineNo}: empty line");
                }
                $tab = strrpos($line, "\t");
                if ($tab === false) {
                    throw PackageException::single("attachment list line {$lineNo}: expected <path><TAB><bytes>");
                }
                $path = substr($line, 0, $tab);
                $size = substr($line, $tab + 1);
                if (preg_match('/^(0|[1-9][0-9]{0,17})$/', $size) !== 1) {
                    throw PackageException::single("attachment list line {$lineNo}: size is not a whole number");
                }
                if (!self::isSafeRelativePath($path)) {
                    throw PackageException::single("attachment list line {$lineNo}: not a plain relative path");
                }
                yield $lineNo => ['path' => $path, 'bytes' => (int) $size];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Celý seznam: tvar řádků, bezpečné cesty, žádná duplicita. Vrací počet
     * souborů a součet velikostí — volající je porovná s manifestem.
     *
     * @return array{files: int, bytes: int}
     * @throws PackageException
     */
    public static function totals(string $file): array
    {
        $seen = [];
        $files = 0;
        $bytes = 0;
        foreach (self::entries($file) as $lineNo => $entry) {
            if (isset($seen[$entry['path']])) {
                throw PackageException::single("attachment list line {$lineNo}: path listed twice (first on line {$seen[$entry['path']]})");
            }
            $seen[$entry['path']] = $lineNo;
            $files++;
            $bytes += $entry['bytes'];
        }
        return ['files' => $files, 'bytes' => $bytes];
    }

    /**
     * Relativní cesta uvnitř kořene příloh: bez úvodního `/`, bez `..`, `.`
     * a prázdných částí, bez nulového bajtu a konce řádku.
     */
    public static function isSafeRelativePath(string $path): bool
    {
        if ($path === '' || $path[0] === '/' || strpbrk($path, "\0\r\n") !== false) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }
        return true;
    }
}
