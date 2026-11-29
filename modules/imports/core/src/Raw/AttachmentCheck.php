<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

use Shipard\Module\Imports\Core\Raw\Package\AttachmentList;

/**
 * Úplnost příloh snímku (#185 D28, task U8): porovná seznam snímku se
 * soubory v `raw/<kód>/att/`.
 *
 *  - soubor ze seznamu chybí → `missing` (symlink nebo adresář místo
 *    souboru se počítá jako chybějící),
 *  - soubor má jinou velikost → `sizeMismatch`,
 *  - soubor navíc → jen počet, není chyba (přílohy novější než snímek,
 *    dočasné soubory synchronizace).
 *
 * Jen čte. Kontrolní součty neověřuje — integritu přenosu hlídá nástroj
 * přenosu. Seznam se čte proudem; v paměti je jen množina jeho cest.
 */
final class AttachmentCheck
{
    /**
     * @param int $show kolik cest z každé kategorie si výsledek ponechá
     * @throws Package\PackageException když seznam nejde přečíst
     */
    public static function run(string $listFile, string $attDir, int $show = 20): AttachmentCheckResult
    {
        $attDir = rtrim($attDir, '/');
        $listedPaths = [];
        $missing = $sizeMismatch = 0;
        $missingPaths = $mismatchPaths = [];

        foreach (AttachmentList::entries($listFile) as $entry) {
            $listedPaths[$entry['path']] = true;
            $stat = @lstat($attDir . '/' . $entry['path']);
            // 0100000 = běžný soubor; symlink do seznamu nepatří a nenásleduje se.
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                $missing++;
                if (count($missingPaths) < $show) {
                    $missingPaths[] = $entry['path'];
                }
                continue;
            }
            if ($stat['size'] !== $entry['bytes']) {
                $sizeMismatch++;
                if (count($mismatchPaths) < $show) {
                    $mismatchPaths[] = ['path' => $entry['path'], 'expected' => $entry['bytes'], 'actual' => $stat['size']];
                }
            }
        }

        return new AttachmentCheckResult(
            count($listedPaths),
            $missing,
            $sizeMismatch,
            self::countExtra($attDir, $listedPaths),
            $missingPaths,
            $mismatchPaths,
        );
    }

    /**
     * Soubory a symlinky v `att/`, které seznam nezná.
     *
     * @param array<string, true> $listedPaths
     */
    private static function countExtra(string $attDir, array $listedPaths): int
    {
        if (!is_dir($attDir)) {
            return 0;
        }
        $extra = 0;
        $prefix = strlen($attDir) + 1;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($attDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            \RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($iterator as $file) {
            if ($file->isDir() && !$file->isLink()) {
                continue;
            }
            if (!isset($listedPaths[substr($file->getPathname(), $prefix)])) {
                $extra++;
            }
        }
        return $extra;
    }
}
