<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Process\CapturedProcess;
use Shipard\Core\Process\SystemPath;
use Shipard\Module\Imports\Core\Raw\Package\PackageValidator;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawTestSourceDatabase;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Balič `scripts/raw-pack/raw-pack-mysql.py` proti skutečné databázi
 * (#185 task U4): balík ze syntetické zdrojové databáze projde validací
 * Nového Shipardu, profil vynechá tabulky, pohled do dumpu nejde, tabulka
 * mimo InnoDB je označená a seznam příloh vzniká bez kopírování souborů.
 * Sloupce s tajemstvím z profilu jdou do manifestu, jen ty existující
 * (D39).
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
            if (SystemPath::findTool($name) !== null) {
                return true;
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
        $this->assertSame(['bank_accounts', 'items', 'legacy_notes'], $manifest->tables);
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

    public function testProfileWithoutRedactColumnsReportsSecretLikeColumns(): void
    {
        $out = $this->dsPath . '/pkg';
        $result = $this->pack($out);
        $this->assertSame(0, $result['exitCode'], $result['stderr']);

        $database = (new PackageValidator())->validate($out)->manifest->raw['database'];
        $this->assertSame([], $database['redactColumns']);
        $this->assertSame(['bank_accounts' => ['api_token', 'cert_password', 'web_secret']], $database['secretLikeColumns']);
        // Prázdný objekt, ne seznam — tvar je stejný jako v profilu.
        $this->assertStringContainsString('"redactColumns": {}', (string) file_get_contents($out . '/manifest.json'));

        $this->assertStringContainsString(
            '3 columns look like secrets',
            $result['stderr'],
        );
        $this->assertStringContainsString('bank_accounts.api_token, bank_accounts.cert_password, bank_accounts.web_secret', $result['stderr']);
    }

    public function testRedactColumnsGoToTheManifestOnlyWhenTheyExist(): void
    {
        $out = $this->dsPath . '/pkg';
        $result = $this->pack($out, ['--profile', RawTestSourceDatabase::REDACT_PROFILE_FILE]);
        $this->assertSame(0, $result['exitCode'], $result['stderr']);

        $package = (new PackageValidator())->validate($out);
        $database = $package->manifest->raw['database'];
        $this->assertSame('test-redact', $package->manifest->profile);
        // Chybějící sloupec, tabulka vynechaná z dumpu a tabulka, která ve
        // zdroji není, v manifestu nejsou.
        $this->assertSame(
            ['bank_accounts' => ['api_token', 'cert_password', 'key_blob', 'pin_code']],
            $database['redactColumns'],
        );
        // Podezřelý sloupec, který profil nejmenuje.
        $this->assertSame(['bank_accounts' => ['web_secret']], $database['secretLikeColumns']);

        $this->assertStringContainsString("column 'bank_accounts.no_such_column' does not exist", $result['stderr']);
        $this->assertStringContainsString("table 'cache_data' is left out of the dump by the profile", $result['stderr']);
        $this->assertStringContainsString("table 'no_such_table' is not a table of the database", $result['stderr']);
        $this->assertStringContainsString('1 columns look like secrets', $result['stderr']);
        $this->assertStringContainsString('bank_accounts.web_secret', $result['stderr']);
        $this->assertStringContainsString('4 columns in 1 tables to be redacted by raw-load', $result['stdout']);

        // Balič sloupce nemaže — dump je nese, vynuluje je až načtení.
        $sql = (string) gzdecode((string) file_get_contents($package->dumpPath));
        $this->assertStringContainsString('tok-FAKE-1111', $sql);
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

    public function testConfigFilesOfTheProfileAreCopiedUnchanged(): void
    {
        $root = $this->dsPath . '/source-root';
        mkdir($root . '/config', 0755, true);
        $content = "{\"firstFiscalYearMonth\": 1,\r\n \"note\": \"Žluťoučký kůň\"}\n";
        file_put_contents($root . '/config/app.json', $content);
        $profile = $this->dsPath . '/profile-config.json';
        file_put_contents($profile, json_encode([
            'name' => 'test-config',
            'excludeTables' => ['cache_data'],
            'excludeTablePatterns' => ['%\\_log'],
            'configFiles' => ['config/app.json', 'config/gone.json'],
        ], JSON_THROW_ON_ERROR));

        $out = $this->dsPath . '/pkg';
        $result = $this->pack($out, ['--profile', $profile, '--config-root', $root]);
        $this->assertSame(0, $result['exitCode'], $result['stderr']);

        $manifest = json_decode((string) file_get_contents($out . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([
            ['path' => 'config/app.json', 'size' => strlen($content), 'sha256' => hash('sha256', $content)],
            ['path' => 'config/gone.json', 'missing' => true, 'reason' => 'absent'],
        ], $manifest['configFiles']);
        $this->assertSame($content, file_get_contents($out . '/config/config/app.json'));
        $this->assertFileDoesNotExist($out . '/config/config/gone.json');
        $this->assertSame(0, fileperms($out . '/config/config/app.json') & 0077);
        $this->assertStringContainsString("config file 'config/gone.json' does not exist", $result['stderr']);
        $this->assertStringContainsString('1 files copied, 1 not on the source, 0 not provided by the source', $result['stdout']);

        // Balič a validátor v PHP si rozumí.
        $package = (new PackageValidator())->validate($out);
        $this->assertSame($out . '/config', $package->configDir);
        $this->assertSame(['config/app.json'], array_column($package->manifest->storedConfigFiles(), 'path'));
        $this->assertSame([['path' => 'config/gone.json', 'reason' => 'absent']], $package->manifest->missingConfigFiles());

        // Bez kořene konfigurace snímek vznikne a soubory jsou chybějící.
        $bare = $this->dsPath . '/pkg-bare';
        $result = $this->pack($bare, ['--profile', $profile]);
        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        $manifest = json_decode((string) file_get_contents($bare . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([true, true], array_column($manifest['configFiles'], 'missing'));
        $this->assertSame(['notProvided', 'notProvided'], array_column($manifest['configFiles'], 'reason'));
        $this->assertDirectoryDoesNotExist($bare . '/config');
        $this->assertNull((new PackageValidator())->validate($bare)->configDir);

        // Profil bez `configFiles` pole do manifestu nedává.
        $plain = $this->dsPath . '/pkg-plain';
        $this->assertSame(0, $this->pack($plain, ['--config-root', $root])['exitCode']);
        $this->assertArrayNotHasKey('configFiles', json_decode((string) file_get_contents($plain . '/manifest.json'), true));
    }

    public function testConfigAllowLetsThroughOnlyTheListedFiles(): void
    {
        $root = $this->dsPath . '/source-root';
        mkdir($root . '/config', 0755, true);
        file_put_contents($root . '/config/appOptions.core.json', '{"firstFiscalYearMonth": 1}');
        file_put_contents($root . '/config/config.json', '{"dbPassword": "TOP-SECRET-MARK"}');
        $profile = $this->dsPath . '/profile-config.json';
        file_put_contents($profile, json_encode([
            'name' => 'test-config',
            'excludeTables' => ['cache_data'],
            'excludeTablePatterns' => ['%\\_log'],
            'configFiles' => ['config/appOptions.core.json', 'config/config.json', 'config/gone.json'],
        ], JSON_THROW_ON_ERROR));

        $out = $this->dsPath . '/pkg';
        $result = $this->pack($out, [
            '--profile', $profile, '--config-root', $root,
            '--config-allow=config/appOptions.core.json', '--config-allow=config/gone.json',
        ]);
        $this->assertSame(0, $result['exitCode'], $result['stderr']);

        $manifestJson = (string) file_get_contents($out . '/manifest.json');
        $manifest = json_decode($manifestJson, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(
            ['config/appOptions.core.json' => null, 'config/config.json' => 'notProvided', 'config/gone.json' => 'absent'],
            array_combine(
                array_column($manifest['configFiles'], 'path'),
                array_map(static fn (array $entry): ?string => $entry['reason'] ?? null, $manifest['configFiles']),
            ),
        );
        $this->assertFileExists($out . '/config/config/appOptions.core.json');
        $this->assertFileDoesNotExist($out . '/config/config/config.json');
        $this->assertStringContainsString("config file 'config/config.json' is not provided by the source", $result['stderr']);
        $this->assertStringContainsString('1 files copied, 1 not on the source, 1 not provided by the source', $result['stdout']);
        // Obsah nepovoleného souboru není v manifestu ani ve výstupu baliče.
        $this->assertStringNotContainsString('TOP-SECRET-MARK', $manifestJson . $result['stdout'] . $result['stderr']);

        // Neplatná cesta v `--config-allow` balení zastaví.
        $bad = $this->pack($this->dsPath . '/pkg-bad', ['--profile', $profile, '--config-root', $root, '--config-allow=../config.json']);
        $this->assertSame(1, $bad['exitCode']);
        $this->assertStringContainsString('--config-allow', $bad['stderr']);
        $this->assertDirectoryDoesNotExist($this->dsPath . '/pkg-bad');
    }

    public function testSymlinkAmongConfigFilesStopsThePacking(): void
    {
        $root = $this->dsPath . '/source-root';
        mkdir($root, 0755);
        file_put_contents($this->dsPath . '/outside.json', '{"secret": true}');
        symlink($this->dsPath . '/outside.json', $root . '/link.json');
        $profile = $this->dsPath . '/profile-config.json';
        file_put_contents($profile, json_encode(['name' => 'test-config', 'configFiles' => ['link.json']], JSON_THROW_ON_ERROR));

        $out = $this->dsPath . '/pkg';
        $result = $this->pack($out, ['--profile', $profile, '--config-root', $root]);
        $this->assertSame(1, $result['exitCode']);
        $this->assertStringContainsString("'link.json' is a symlink", $result['stderr']);
        $this->assertDirectoryDoesNotExist($out);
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
