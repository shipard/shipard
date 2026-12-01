<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Transport;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\FetchWorkspace;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;

/**
 * Pracovní adresář stahovaného balíku (#185 task U6): privátní `tmp/`
 * zdroje dat, zbytky po zabitém běhu pryč, po běhu nic nezůstane.
 */
class FetchWorkspaceTest extends TestCase
{
    private string $dsDir;
    private SourceCode $code;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd_fetchws_' . bin2hex(random_bytes(6));
        mkdir($this->dsDir . '/config', 0750, true);
        file_put_contents($this->dsDir . '/config/main.json', '{}');
        $this->code = SourceCode::fromParts('testSystem', '11111111111111');
    }

    protected function tearDown(): void
    {
        RawPackageBuilder::removeDir($this->dsDir);
    }

    public function testPreparedDirectoryIsPrivateAndEmpty(): void
    {
        $workspace = new FetchWorkspace($this->dsDir . '/');
        $dir = $workspace->prepare($this->code);

        $this->assertSame($this->dsDir . '/tmp/raw-fetch/testSystem-11111111111111', $dir);
        foreach ([$this->dsDir . '/tmp', $this->dsDir . '/tmp/raw-fetch', $dir] as $path) {
            $this->assertSame(0700, fileperms($path) & 0777, $path);
        }
        $this->assertSame([], array_values(array_diff(scandir($dir) ?: [], ['.', '..'])));
    }

    public function testLeftoversOfAKilledRunAreRemoved(): void
    {
        $workspace = new FetchWorkspace($this->dsDir);
        $dir = $workspace->prepare($this->code);
        mkdir($dir . '/20260101T000000Z-aaaaaa/.rsync-partial', 0700, true);
        file_put_contents($dir . '/20260101T000000Z-aaaaaa/database.sql.gz', 'secrets');
        file_put_contents($dir . '/20260101T000000Z-aaaaaa/.rsync-partial/part', 'x');
        // Adresář bez práv zápisu (rsync přenáší práva zdroje) mazání nezastaví.
        chmod($dir . '/20260101T000000Z-aaaaaa/.rsync-partial', 0500);
        // Symlink ven se smaže, jeho cíl ne.
        file_put_contents($this->dsDir . '/outside.txt', 'kept');
        symlink($this->dsDir . '/outside.txt', $dir . '/link');

        $this->assertSame($dir, $workspace->prepare($this->code));
        $this->assertSame([], array_values(array_diff(scandir($dir) ?: [], ['.', '..'])));
        $this->assertSame('kept', file_get_contents($this->dsDir . '/outside.txt'));
    }

    public function testRemoveLeavesNothingOfTheSourceBehind(): void
    {
        $workspace = new FetchWorkspace($this->dsDir);
        $other = SourceCode::fromParts('testSystem', '22222222222222');
        file_put_contents($workspace->prepare($this->code) . '/manifest.json', '{}');
        $workspace->prepare($other);

        $workspace->remove($this->code);
        $this->assertDirectoryDoesNotExist($workspace->dir($this->code));
        // Adresář jiného zdroje (jeho běh) zůstává.
        $this->assertDirectoryExists($workspace->dir($other));

        $workspace->remove($other);
        $this->assertDirectoryDoesNotExist($workspace->root(), 'prázdný kořen zmizí');
        $this->assertDirectoryExists($this->dsDir . '/tmp');
        // Mazání toho, co není, není chyba.
        $workspace->remove($this->code);
    }

    public function testTemporaryDirectoryOpenToOthersIsRefused(): void
    {
        mkdir($this->dsDir . '/tmp', 0755);
        chmod($this->dsDir . '/tmp', 0755);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is accessible to group or others');
        (new FetchWorkspace($this->dsDir))->prepare($this->code);
    }
}
