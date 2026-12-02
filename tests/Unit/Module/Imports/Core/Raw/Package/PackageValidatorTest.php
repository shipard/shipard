<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Raw\Package;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Raw\Package\PackageException;
use Shipard\Module\Imports\Core\Raw\Package\PackageValidator;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;

class PackageValidatorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/shpd_rawpkg_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        RawPackageBuilder::removeDir($this->dir);
    }

    private function problemsOf(string $dir): string
    {
        try {
            (new PackageValidator())->validate($dir);
        } catch (PackageException $e) {
            return $e->getMessage();
        }
        $this->fail('balík měl být odmítnut');
    }

    public function testValidPackagePasses(): void
    {
        RawPackageBuilder::simple()->attachments([['2026/a.pdf', 10], ['2026/b.pdf', 20]])->write($this->dir);

        $package = (new PackageValidator())->validate($this->dir . '/');

        $this->assertSame($this->dir, $package->dir);
        $this->assertSame('testSystem-11111111111111', $package->manifest->source->code());
        $this->assertSame($this->dir . '/database.sql.gz', $package->dumpPath);
        $this->assertSame($this->dir . '/attachments.tsv', $package->attachmentListPath);
        $this->assertSame(2, $package->manifest->attachmentsFiles);
    }

    public function testPackageWithoutAttachmentsPasses(): void
    {
        RawPackageBuilder::simple()->write($this->dir);

        $this->assertNull((new PackageValidator())->validate($this->dir)->attachmentListPath);
    }

    public function testMissingDirectoryAndManifest(): void
    {
        $this->assertStringContainsString('not a directory', $this->problemsOf($this->dir));

        mkdir($this->dir);
        $this->assertStringContainsString('manifest.json: missing', $this->problemsOf($this->dir));

        file_put_contents($this->dir . '/manifest.json', '{broken');
        $this->assertStringContainsString('not valid JSON', $this->problemsOf($this->dir));

        file_put_contents($this->dir . '/manifest.json', '[1,2]');
        $this->assertStringContainsString('expected a JSON object', $this->problemsOf($this->dir));
    }

    public function testMissingDumpFile(): void
    {
        RawPackageBuilder::simple()->write($this->dir);
        unlink($this->dir . '/database.sql.gz');

        $this->assertStringContainsString("'database.sql.gz' is missing", $this->problemsOf($this->dir));
    }

    public function testWrongSizeAndSha256(): void
    {
        RawPackageBuilder::simple()->manifest(['database' => ['bytes' => 5]])->write($this->dir);
        $this->assertStringContainsString('manifest says 5', $this->problemsOf($this->dir));

        RawPackageBuilder::simple()->manifest(['database' => ['bytes' => null, 'sha256' => str_repeat('0', 64)]])->write($this->dir);
        $manifest = json_decode((string) file_get_contents($this->dir . '/manifest.json'), true);
        $manifest['database']['bytes'] = filesize($this->dir . '/database.sql.gz');
        file_put_contents($this->dir . '/manifest.json', json_encode($manifest));
        $this->assertStringContainsString('sha256 of the dump does not match', $this->problemsOf($this->dir));
    }

    public function testUnfinishedDumpIsRejected(): void
    {
        $sql = substr(RawPackageBuilder::simpleSql(), 0, -strlen(RawPackageBuilder::DUMP_END));
        (new RawPackageBuilder($sql, ['items']))->write($this->dir);

        $this->assertStringContainsString('it was interrupted', $this->problemsOf($this->dir));
    }

    public function testMarkerInTheMiddleDoesNotCount(): void
    {
        $sql = "-- Dump completed on 2026-11-29\nCREATE TABLE `items` (`id` int);\n";
        (new RawPackageBuilder($sql, ['items']))->write($this->dir);

        $this->assertStringContainsString('it was interrupted', $this->problemsOf($this->dir));
    }

    public function testCompleteLargeDumpIsReadToTheEnd(): void
    {
        $sql = str_repeat("INSERT INTO `items` VALUES (1,'" . str_repeat('x', 1000) . "');\n", 3000) . RawPackageBuilder::DUMP_END . "\n\n";
        (new RawPackageBuilder($sql, ['items']))->write($this->dir);

        $this->assertSame(['items'], (new PackageValidator())->validate($this->dir)->manifest->tables);
    }

    public function testAttachmentListMustMatchTheManifest(): void
    {
        RawPackageBuilder::simple()->attachments([['a', 10], ['b', 20]])->manifest(['attachments' => ['files' => 3]])->write($this->dir);
        $this->assertStringContainsString('the list has 2 files, manifest says 3', $this->problemsOf($this->dir));

        RawPackageBuilder::simple()->attachments([['a', 10], ['b', 20]])->manifest(['attachments' => ['files' => 2, 'bytes' => 31]])->write($this->dir);
        $this->assertStringContainsString('sums to 30 bytes, manifest says 31', $this->problemsOf($this->dir));
    }

    public function testUnsafeAttachmentListIsRejected(): void
    {
        RawPackageBuilder::simple()->attachments([['a', 1]])->attachmentListText("../outside\t1\n")->write($this->dir);
        $this->assertStringContainsString('line 1: not a plain relative path', $this->problemsOf($this->dir));

        RawPackageBuilder::simple()->attachments([['a', 1], ['a', 1]])->write($this->dir);
        $this->assertStringContainsString('path listed twice', $this->problemsOf($this->dir));
    }

    public function testMissingAttachmentList(): void
    {
        RawPackageBuilder::simple()->attachments([['a', 1]])->write($this->dir);
        unlink($this->dir . '/attachments.tsv');

        $this->assertStringContainsString("list 'attachments.tsv' is missing", $this->problemsOf($this->dir));
    }

    public function testConfigFilesMatchingTheManifestPass(): void
    {
        RawPackageBuilder::simple()
            ->configFiles(['config/app.json' => '{"month": 1}', 'plain.txt' => '', 'config/gone.json' => null])
            ->write($this->dir);

        $package = (new PackageValidator())->validate($this->dir);

        $this->assertSame($this->dir . '/config', $package->configDir);
        $this->assertSame(['config/app.json', 'plain.txt'], array_column($package->manifest->storedConfigFiles(), 'path'));
        $this->assertSame([['path' => 'config/gone.json', 'reason' => null]], $package->manifest->missingConfigFiles());
    }

    public function testPackageWithoutStoredConfigFilesHasNoConfigDir(): void
    {
        RawPackageBuilder::simple()->write($this->dir);
        $this->assertNull((new PackageValidator())->validate($this->dir)->configDir);

        // Profil soubory chtěl, na zdroji nebyl ani jeden.
        RawPackageBuilder::removeDir($this->dir);
        RawPackageBuilder::simple()->configFiles(['config/gone.json' => null])->write($this->dir);
        $package = (new PackageValidator())->validate($this->dir);
        $this->assertNull($package->configDir);
        $this->assertSame([['path' => 'config/gone.json', 'reason' => null]], $package->manifest->missingConfigFiles());

        // Totéž s důvody: na zdroji není, zdroj neposkytuje.
        RawPackageBuilder::removeDir($this->dir);
        RawPackageBuilder::simple()
            ->configFiles(['config/gone.json' => null, 'config/config.json' => null])
            ->configReasons(['config/gone.json' => 'absent', 'config/config.json' => 'notProvided'])
            ->write($this->dir);
        $this->assertSame(
            [['path' => 'config/gone.json', 'reason' => 'absent'], ['path' => 'config/config.json', 'reason' => 'notProvided']],
            (new PackageValidator())->validate($this->dir)->manifest->missingConfigFiles(),
        );
    }

    public function testConfigFileMustMatchSizeAndSha256(): void
    {
        RawPackageBuilder::simple()->configFiles(['config/app.json' => '{"month": 1}'])->write($this->dir);
        file_put_contents($this->dir . '/config/config/app.json', '{"month": 2}');
        $this->assertStringContainsString("config: sha256 of 'config/app.json' does not match the manifest", $this->problemsOf($this->dir));

        file_put_contents($this->dir . '/config/config/app.json', '{"month": 12}');
        $this->assertStringContainsString("config: file 'config/app.json' has 13 bytes, manifest says 12", $this->problemsOf($this->dir));

        unlink($this->dir . '/config/config/app.json');
        $this->assertStringContainsString("config: file 'config/app.json' is missing in the package", $this->problemsOf($this->dir));

        RawPackageBuilder::removeDir($this->dir . '/config');
        $this->assertStringContainsString("config: file 'config/app.json' is missing in the package", $this->problemsOf($this->dir));
    }

    public function testFileInConfigUnknownToTheManifestIsRejected(): void
    {
        RawPackageBuilder::simple()->configFiles(['config/app.json' => '{}', 'config/gone.json' => null])->write($this->dir);
        file_put_contents($this->dir . '/config/stray.json', '{}');
        // Soubor označený jako chybějící v balíku být nesmí.
        file_put_contents($this->dir . '/config/config/gone.json', '{}');

        $problems = $this->problemsOf($this->dir);
        $this->assertStringContainsString("config: file 'stray.json' is not in the manifest", $problems);
        $this->assertStringContainsString("config: file 'config/gone.json' is not in the manifest", $problems);

        // I v balíku, jehož manifest žádné konfigurační soubory nemá.
        RawPackageBuilder::removeDir($this->dir);
        RawPackageBuilder::simple()->write($this->dir);
        mkdir($this->dir . '/config/empty', 0700, true);
        $this->assertNull((new PackageValidator())->validate($this->dir)->configDir, 'prázdné adresáře nevadí');
        file_put_contents($this->dir . '/config/empty/x.json', '{}');
        $this->assertStringContainsString("config: file 'empty/x.json' is not in the manifest", $this->problemsOf($this->dir));
    }

    public function testSymlinksInConfigAreRejectedNotFollowed(): void
    {
        $outside = $this->dir . '-outside.json';
        file_put_contents($outside, '{"month": 1}');
        try {
            RawPackageBuilder::simple()->configFiles(['config/app.json' => '{"month": 1}'])->write($this->dir);
            unlink($this->dir . '/config/config/app.json');
            symlink($outside, $this->dir . '/config/config/app.json');
            $problems = $this->problemsOf($this->dir);
            $this->assertStringContainsString("config: 'config/app.json' is a symlink", $problems);
            $this->assertStringContainsString("config: file 'config/app.json' is missing in the package", $problems);

            // Symlink místo celého `config/`.
            RawPackageBuilder::removeDir($this->dir . '/config');
            mkdir($this->dir . '-elsewhere/config', 0700, true);
            file_put_contents($this->dir . '-elsewhere/config/app.json', '{"month": 1}');
            symlink($this->dir . '-elsewhere', $this->dir . '/config');
            $this->assertStringContainsString("config: 'config/' is a symlink", $this->problemsOf($this->dir));
        } finally {
            @unlink($outside);
            RawPackageBuilder::removeDir($this->dir . '-elsewhere');
        }
    }

    public function testInvalidManifestIsRejectedBeforeFilesAreRead(): void
    {
        RawPackageBuilder::simple()->manifest(['synthetic' => 'yes', 'database' => ['file' => '../x']])->write($this->dir);

        $problems = $this->problemsOf($this->dir);
        $this->assertStringContainsString('synthetic:', $problems);
        $this->assertStringContainsString('database.file:', $problems);
    }
}
