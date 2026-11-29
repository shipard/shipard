<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Process\CapturedProcess;
use Shipard\Module\Imports\Core\Raw\Package\PackageValidator;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawTestSourceDatabase;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Balič `scripts/raw-pack/raw-pack-mysql.py` proti skutečné databázi
 * (#185 task U4): balík ze syntetické zdrojové databáze projde validací
 * Nového Shipardu, profil vynechá tabulky, pohled do dumpu nejde, tabulka
 * mimo InnoDB je označená a seznam příloh vzniká bez kopírování souborů.
 *
 * Testovací databázi zakládá přes admin spojení ze `server.json` a po sobě
 * ji maže; zdroje dat se nedotýká.
 */
class RawPackScriptTest extends IntegrationTestCase
{
    private const SCRIPT = __DIR__ . '/../../../scripts/raw-pack/raw-pack-mysql.py';

    private ?RawTestSourceDatabase $source = null;

    protected function setUp(): void
    {
        parent::setUp();

        $serverConfig = new ServerConfig();
        try {
            $serverConfig->load();
        } catch (\RuntimeException) {
            $this->markTestSkipped('Balič potřebuje admin přístup k databázi ze server.json.');
        }
        foreach (['python3', 'gzip'] as $tool) {
            if (!self::hasTool([$tool])) {
                $this->markTestSkipped("Chybí nástroj {$tool}.");
            }
        }
        if (!self::hasTool(['mariadb-dump', 'mysqldump']) || !self::hasTool(['mariadb', 'mysql'])) {
            $this->markTestSkipped('Chybí klient databáze (mariadb / mysql) nebo nástroj na dump.');
        }

        $this->source = RawTestSourceDatabase::create($serverConfig, $this->dsPath);
    }

    protected function onTearDown(): void
    {
        $this->source?->drop();
        $this->source = null;
    }

    /** @param list<string> $names */
    private static function hasTool(array $names): bool
    {
        foreach ($names as $name) {
            foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
                if ($dir !== '' && is_executable($dir . '/' . $name)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param list<string> $extra
     * @return array{exitCode: ?int, stdout: string, stderr: string}
     */
    private function pack(string $out, array $extra = [], ?string $database = null, ?string $optionFile = null): array
    {
        assert($this->source !== null);
        return CapturedProcess::run(array_merge([
            'python3', self::SCRIPT,
            '--defaults-file', $optionFile ?? $this->source->optionFile(),
            '--database', $database ?? $this->source->name,
            '--source-kind', 'testSystem',
            '--source-id', '11111111111111',
            '--profile', RawTestSourceDatabase::PROFILE_FILE,
            '--out', $out,
            '--synthetic',
        ], $extra), null, 60.0);
    }

    public function testPackageFromRealDatabasePassesValidation(): void
    {
        $out = $this->dsPath . '/pkg';
        $result = $this->pack($out, ['--source-name', 'Test source', '--source-version', '9.9']);
        $this->assertSame(0, $result['exitCode'], $result['stderr']);

        $package = (new PackageValidator())->validate($out);
        $manifest = $package->manifest;

        $this->assertSame('testSystem-11111111111111', $manifest->source->code());
        $this->assertSame('Test source', $manifest->sourceName);
        $this->assertSame('9.9', $manifest->sourceVersion);
        $this->assertTrue($manifest->synthetic);
        $this->assertSame('test', $manifest->profile);
        // Jen BASE TABLE minus profil — pohled v_items do dumpu nepatří.
        $this->assertSame(['items', 'legacy_notes'], $manifest->tables);
        $this->assertSame(['cache_data', 'events_log'], $manifest->excludedTables);
        $this->assertSame(['legacy_notes'], $manifest->nonTransactionalTables);
        $this->assertFalse($manifest->hasAttachments());
        $this->assertLessThan(120, abs(time() - $manifest->snapshotAt->getTimestamp()));

        $this->assertStringContainsString('legacy_notes', $result['stderr'], 'tabulka mimo InnoDB je varování');

        $sql = (string) gzdecode((string) file_get_contents($package->dumpPath));
        $this->assertDoesNotMatchRegularExpression('/^\s*(USE |CREATE DATABASE)/mi', $sql);
        $this->assertStringNotContainsString('events_log', $sql);
        $this->assertStringNotContainsString('cache_data', $sql);
        $this->assertStringNotContainsString('v_items', $sql);
        $this->assertStringContainsString("'0000-00-00'", $sql);
        $this->assertStringContainsString('0x00FF10277F', $sql, 'binární data jdou hexadecimálně');
        $this->assertStringContainsString('Žluťoučký kůň', $sql);

        // Balík nese reálná data — není čitelný pro ostatní.
        $this->assertSame(0, fileperms($out) & 0077);
        $this->assertSame(0, fileperms($package->dumpPath) & 0077);
    }

    public function testAttachmentsAreListedNotCopied(): void
    {
        $att = $this->dsPath . '/source-att';
        mkdir($att . '/2026/01', 0755, true);
        file_put_contents($att . '/2026/01/invoice.pdf', str_repeat('x', 1500));
        file_put_contents($att . '/2026/01/scan s mezerou.jpg', str_repeat('y', 300));
        file_put_contents($att . '/empty.txt', '');
        file_put_contents($this->dsPath . '/outside.txt', 'outside');
        symlink($this->dsPath . '/outside.txt', $att . '/2026/link.txt');

        $out = $this->dsPath . '/pkg';
        $result = $this->pack($out, ['--attachments-dir', $att]);
        $this->assertSame(0, $result['exitCode'], $result['stderr']);

        $package = (new PackageValidator())->validate($out);
        $this->assertSame(3, $package->manifest->attachmentsFiles);
        $this->assertSame(1800, $package->manifest->attachmentsBytes);
        $this->assertSame(
            "2026/01/invoice.pdf\t1500\n2026/01/scan s mezerou.jpg\t300\nempty.txt\t0\n",
            file_get_contents((string) $package->attachmentListPath),
        );

        // Soubory příloh v balíku nejsou a symlink není ani v seznamu.
        $files = array_values(array_diff(scandir($out) ?: [], ['.', '..']));
        sort($files);
        $this->assertSame(['attachments.tsv', 'database.sql.gz', 'manifest.json'], $files);
        $this->assertStringContainsString('1 symlinks', $result['stderr']);
    }

    public function testFailedDumpLeavesNoPackage(): void
    {
        $out = $this->dsPath . '/pkg';
        $result = $this->pack($out, [], 'shpd_it_rawsrc_does_not_exist');

        $this->assertSame(1, $result['exitCode']);
        $this->assertStringContainsString('ERROR:', $result['stderr']);
        $this->assertDirectoryDoesNotExist($out);
    }

    public function testExistingOutputAndOpenOptionFileAreRefused(): void
    {
        $out = $this->dsPath . '/pkg';
        mkdir($out);
        $result = $this->pack($out);
        $this->assertSame(1, $result['exitCode']);
        $this->assertStringContainsString('already exists', $result['stderr']);
        rmdir($out);

        assert($this->source !== null);
        $open = $this->dsPath . '/open.cnf';
        copy($this->source->optionFile(), $open);
        chmod($open, 0644);
        $result = $this->pack($out, [], null, $open);
        $this->assertSame(1, $result['exitCode']);
        $this->assertStringContainsString('0600', $result['stderr']);
        $this->assertDirectoryDoesNotExist($out);
    }
}
