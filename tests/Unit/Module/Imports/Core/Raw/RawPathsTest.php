<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Raw;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawSourceLock;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;

class RawPathsTest extends TestCase
{
    private string $dsDir;
    private RawPaths $paths;
    private SourceCode $code;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd_rawpaths_' . bin2hex(random_bytes(6));
        mkdir($this->dsDir . '/config', 0750, true);
        file_put_contents($this->dsDir . '/config/main.json', '{}');
        $this->paths = new RawPaths($this->dsDir . '/');
        $this->code = SourceCode::fromParts('testSystem', '11111111111111');
    }

    protected function tearDown(): void
    {
        RawPackageBuilder::removeDir($this->dsDir);
    }

    public function testLayoutUnderTheDataSource(): void
    {
        $base = $this->dsDir . '/raw/testSystem-11111111111111';

        $this->assertSame($this->dsDir . '/raw', $this->paths->root());
        $this->assertSame($base, $this->paths->sourceDir($this->code));
        $this->assertSame($base . '/att', $this->paths->attDir($this->code));
        $this->assertSame($base . '/lists/7.tsv', $this->paths->listFile($this->code, 7));
        $this->assertSame($base . '/.lock', $this->paths->lockFile($this->code));
        $this->assertSame('raw/testSystem-11111111111111/att/', $this->paths->relativeAttDir($this->code));
    }

    public function testEnsureCreatesDirectoriesWithDataSourceMode(): void
    {
        $this->paths->ensure($this->code);
        $this->paths->ensure($this->code);

        foreach ([$this->paths->root(), $this->paths->sourceDir($this->code), $this->paths->attDir($this->code), $this->paths->listsDir($this->code)] as $dir) {
            $this->assertDirectoryExists($dir);
            $this->assertSame(0750, fileperms($dir) & 0777, $dir);
        }
    }

    public function testEnsureLeavesSynchronisedAttachmentsAlone(): void
    {
        $this->paths->ensure($this->code);
        file_put_contents($this->paths->attDir($this->code) . '/a.pdf', 'data');

        $this->paths->ensure($this->code);

        $this->assertSame('data', file_get_contents($this->paths->attDir($this->code) . '/a.pdf'));
    }

    public function testListIsStoredAndRemoved(): void
    {
        $this->paths->ensure($this->code);
        $source = $this->dsDir . '/attachments.tsv';
        file_put_contents($source, "a\t1\n");

        $target = $this->paths->storeList($this->code, 3, $source);

        $this->assertSame($this->paths->listFile($this->code, 3), $target);
        $this->assertSame("a\t1\n", file_get_contents($target));
        $this->assertFileDoesNotExist($target . '.tmp');

        $this->paths->removeList($this->code, 3);
        $this->paths->removeList($this->code, 3);
        $this->assertFileDoesNotExist($target);
    }

    public function testAttachmentPathInsideTheDirectory(): void
    {
        $this->paths->ensure($this->code);
        mkdir($this->paths->attDir($this->code) . '/2026');
        file_put_contents($this->paths->attDir($this->code) . '/2026/a.pdf', 'x');

        $this->assertSame($this->paths->attDir($this->code) . '/2026/a.pdf', $this->paths->attachment($this->code, '2026/a.pdf'));
        // Soubor existovat nemusí — synchronizace ještě neproběhla.
        $this->assertSame($this->paths->attDir($this->code) . '/2027/01/b.pdf', $this->paths->attachment($this->code, '2027/01/b.pdf'));
    }

    /** @return array<string, array{string}> */
    public static function escapingPaths(): array
    {
        return [
            'nahoru' => ['../lists/1.tsv'],
            'nahoru uprostřed' => ['2026/../../../config/main.json'],
            'absolutní' => ['/etc/passwd'],
            'prázdná' => [''],
            'tečka' => ['./a.pdf'],
            'nulový bajt' => ["a\0.pdf"],
        ];
    }

    #[DataProvider('escapingPaths')]
    public function testAttachmentPathRejectsEscapes(string $path): void
    {
        $this->paths->ensure($this->code);

        $this->expectException(\InvalidArgumentException::class);
        $this->paths->attachment($this->code, $path);
    }

    public function testAttachmentPathRejectsSymlinksLeadingOut(): void
    {
        $this->paths->ensure($this->code);
        $att = $this->paths->attDir($this->code);
        mkdir($this->dsDir . '/secrets');
        file_put_contents($this->dsDir . '/secrets/db.password', 'secret');
        symlink($this->dsDir . '/secrets', $att . '/linkdir');
        symlink($this->dsDir . '/secrets/db.password', $att . '/link.pdf');
        mkdir($att . '/inner');
        file_put_contents($att . '/inner/real.pdf', 'x');
        symlink($att . '/inner/real.pdf', $att . '/alias.pdf');

        foreach (['link.pdf', 'linkdir/db.password', 'linkdir/not-yet-there.pdf'] as $path) {
            try {
                $this->paths->attachment($this->code, $path);
                $this->fail("cesta {$path} měla být odmítnuta");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('outside', $e->getMessage());
            }
        }
        // Symlink, který zůstává uvnitř, nevadí.
        $this->assertSame($att . '/alias.pdf', $this->paths->attachment($this->code, 'alias.pdf'));
    }

    public function testRemoveSourceDoesNotFollowSymlinks(): void
    {
        $this->paths->ensure($this->code);
        $att = $this->paths->attDir($this->code);
        mkdir($att . '/2026');
        file_put_contents($att . '/2026/a.pdf', 'x');
        mkdir($this->dsDir . '/att');
        file_put_contents($this->dsDir . '/att/kept.pdf', 'kept');
        symlink($this->dsDir . '/att', $att . '/link-to-att');
        // Převzatá příloha = hardlink do att/ zdroje dat (D11).
        link($att . '/2026/a.pdf', $this->dsDir . '/att/taken-over.pdf');

        $this->paths->removeSource($this->code);
        $this->paths->removeSource($this->code);

        $this->assertDirectoryDoesNotExist($this->paths->sourceDir($this->code));
        $this->assertSame('kept', file_get_contents($this->dsDir . '/att/kept.pdf'));
        $this->assertSame('x', file_get_contents($this->dsDir . '/att/taken-over.pdf'), 'hardlink převzaté přílohy přežije');
        $this->assertDirectoryExists($this->paths->root());
    }

    public function testSourceLockIsExclusiveAndNonBlocking(): void
    {
        $this->paths->ensure($this->code);
        $reference = $this->dsDir . '/config/main.json';
        $first = new RawSourceLock($this->paths->lockFile($this->code), $reference);
        $second = new RawSourceLock($this->paths->lockFile($this->code), $reference);

        $this->assertTrue($first->tryAcquire());
        $this->assertTrue($first->tryAcquire(), 'držitel ho má dál');
        $this->assertFalse($second->tryAcquire());

        $first->release();
        $this->assertTrue($second->tryAcquire());
        $second->release();
    }
}
