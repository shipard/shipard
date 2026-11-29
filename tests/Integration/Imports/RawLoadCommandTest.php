<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Process\CapturedProcess;
use Shipard\Module\Imports\Core\Raw\Package\PackageManifest;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SnapshotState;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawTestSourceDatabase;

/**
 * `shpd-ds raw-load` proti skutečné databázi (#185 task U5): načtení
 * balíku z baliče, práva jen `SELECT`, přepnutí snímku a všechna odmítnutí
 * a chybové cesty.
 */
class RawLoadCommandTest extends RawLayerTestCase
{
    private ?RawTestSourceDatabase $sourceDatabase = null;

    protected function onTearDown(): void
    {
        $this->sourceDatabase?->drop();
        $this->sourceDatabase = null;
        parent::onTearDown();
    }

    private function sourceDatabase(): RawTestSourceDatabase
    {
        return $this->sourceDatabase ??= RawTestSourceDatabase::create($this->serverConfig, $this->dsPath);
    }

    /** Balík vyrobený skutečným baličem ze syntetické zdrojové databáze. */
    private function packReal(SourceCode $code): string
    {
        if (!self::hasTool(['python3']) || !self::hasTool(['mariadb-dump', 'mysqldump'])) {
            $this->markTestSkipped('Chybí python3 nebo nástroj na dump.');
        }
        $out = $this->dsPath . '/real-pkg';
        $result = CapturedProcess::run([
            'python3', __DIR__ . '/../../../scripts/raw-pack/raw-pack-mysql.py',
            '--defaults-file', $this->sourceDatabase()->optionFile(),
            '--database', $this->sourceDatabase()->name,
            '--source-kind', $code->kind, '--source-id', $code->id,
            '--profile', RawTestSourceDatabase::PROFILE_FILE,
            '--out', $out, '--synthetic',
        ], null, 60.0);
        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        return $out;
    }

    private function assertNoSnapshotOf(SourceCode $code): void
    {
        $source = $this->registry->findSource($code);
        if ($source !== null) {
            $this->assertSame([], $this->registry->snapshotsOf((int) $source['id']));
        }
    }

    public function testPackageFromThePackerIsLoadedReadOnly(): void
    {
        $code = $this->newSource();
        [$exit, $display] = $this->runLoad($this->packReal($code));
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString("of {$code} is active", $display);
        $this->assertStringContainsString('[1/3] bank_accounts', $display);
        $this->assertStringContainsString('[2/3] items', $display);
        $this->assertStringContainsString('[3/3] legacy_notes', $display);
        $this->assertStringContainsString('The package carries no attachment list', $display);

        $source = $this->sourceRow($code);
        $this->assertSame('open', $source['state']);
        $this->assertSame('testSystem', $source['source_kind']);
        $this->assertSame($code->id, $source['source_ext_id']);

        $snapshot = $this->activeSnapshot($code);
        $rawDb = $this->rawDatabase((int) $snapshot['id']);
        $this->assertSame($rawDb, $snapshot['db_name']);
        $this->assertSame(3, (int) $snapshot['tables_count']);
        $this->assertSame(8, (int) $snapshot['rows_total']);
        $this->assertSame(
            ['bank_accounts' => 3, 'items' => 3, 'legacy_notes' => 2],
            json_decode((string) $snapshot['table_rows'], true),
        );
        $this->assertGreaterThan(0, (int) $snapshot['db_bytes']);
        $this->assertSame('none', $snapshot['att_state']);
        $this->assertNotNull($snapshot['loaded_at']);
        $this->assertSame(
            PackageManifest::FORMAT,
            json_decode((string) $snapshot['manifest'], true)['format'],
        );

        // Uživatel zdroje dat čte — včetně nulových dat a binárních hodnot.
        $this->assertSame(3, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n.%n', $rawDb, 'items'));
        $this->assertSame('Žluťoučký kůň', $this->db->fetchSingle('SELECT [name] FROM %n.%n WHERE [id] = 1', $rawDb, 'items'));
        $this->assertSame('00FF10277F', $this->db->fetchSingle('SELECT HEX([data]) FROM %n.%n WHERE [id] = 1', $rawDb, 'items'));
        $this->assertSame(
            '0000-00-00|0000-00-00 00:00:00',
            $this->db->fetchSingle("SELECT CONCAT(CAST([created] AS CHAR), '|', CAST([changed] AS CHAR)) FROM %n.%n WHERE [id] = 1", $rawDb, 'legacy_notes'),
        );
        // Jen BASE TABLE minus profil — pohled ani vynechané tabulky v surové databázi nejsou.
        $this->assertSame(['bank_accounts', 'items', 'legacy_notes'], $this->admin->listTables($rawDb));

        // …ale nezapisuje: needitovatelnost vynucují práva (D18).
        foreach ([
            ['INSERT INTO %n.%n ([id], [name]) VALUES (99, %s)', 'x'],
            ['UPDATE %n.%n SET [name] = %s WHERE [id] = 1', 'x'],
            ['DELETE FROM %n.%n WHERE [name] <> %s', 'x'],
        ] as [$sql, $value]) {
            try {
                $this->db->execute($sql, $rawDb, 'items', $value);
                $this->fail('uživatel zdroje dat nesmí do surové databáze zapisovat');
            } catch (\Dibi\Exception $e) {
                $this->assertStringContainsStringIgnoringCase('denied', $e->getMessage());
            }
        }
        $this->assertSame(3, $this->admin->countRows($rawDb, 'items'));

        // Dočasný účet je pryč; práva má uživatel zdroje dat a každý účet
        // s právy na databázi zdroje dat — všichni jen SELECT.
        $this->assertFalse($this->admin->userExists($this->loaderUser((int) $snapshot['id'])));
        $rawGrantees = array_map(static fn (array $g): string => $g['user'] . '@' . $g['host'], $this->admin->listDatabaseGrants($rawDb));
        $expected = array_map(
            static fn (array $g): string => $g['user'] . '@' . $g['host'],
            $this->admin->listDatabaseGrants($this->dsConfig->getDatabaseName()),
        );
        $expected[] = $this->dsConfig->getDatabaseUser() . '@localhost';
        sort($rawGrantees);
        $expected = array_values(array_unique($expected));
        sort($expected);
        $this->assertSame($expected, $rawGrantees);

        // Synchronizace příloh má kam psát.
        $this->assertDirectoryExists($this->paths->attDir($code));
    }

    public function testSecondSnapshotReplacesTheFirstAtomically(): void
    {
        $code = $this->newSource();

        [$exit, $display] = $this->runLoad($this->writePackage($this->simplePackage($code)->attachments([['a.pdf', 10], ['b.pdf', 20]])));
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('2 files', $display);
        $this->assertStringContainsString($this->paths->attDir($code), $display);
        $this->assertStringContainsString("shpd-ds raw-att-check {$code}", $display);

        $first = $this->activeSnapshot($code);
        $firstId = (int) $first['id'];
        $this->assertSame('unchecked', $first['att_state']);
        $this->assertSame(2, (int) $first['att_files']);
        $this->assertSame(30, (int) $first['att_bytes']);
        $this->assertSame("a.pdf\t10\nb.pdf\t20\n", file_get_contents($this->paths->listFile($code, $firstId)));

        // Synchronizované přílohy — další snímek se jich nesmí dotknout.
        file_put_contents($this->paths->attDir($code) . '/a.pdf', str_repeat('x', 10));
        $inode = fileinode($this->paths->attDir($code) . '/a.pdf');

        [$exit, $display] = $this->runLoad($this->writePackage($this->simplePackage($code)->attachments([['a.pdf', 10], ['c.pdf', 5]])));
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString("Replaced:    snapshot {$firstId}", $display);

        $second = $this->activeSnapshot($code);
        $secondId = (int) $second['id'];
        $this->assertNotSame($firstId, $secondId);
        $this->assertSame(SnapshotState::Dropped->value, $this->registry->snapshot($firstId)['state']);
        $this->assertCount(1, $this->registry->snapshotsOf((int) $this->sourceRow($code)['id'], SnapshotState::Active));

        // První databáze i seznam zmizely, granty na ni taky.
        $this->assertFalse($this->admin->databaseExists($this->rawDatabase($firstId)));
        $this->assertSame([], $this->admin->listDatabaseGrants($this->rawDatabase($firstId)));
        $this->assertFileDoesNotExist($this->paths->listFile($code, $firstId));
        $this->assertTrue($this->admin->databaseExists($this->rawDatabase($secondId)));
        $this->assertSame("a.pdf\t10\nc.pdf\t5\n", file_get_contents($this->paths->listFile($code, $secondId)));

        clearstatcache();
        $this->assertSame($inode, fileinode($this->paths->attDir($code) . '/a.pdf'));
        $this->assertSame(['a.pdf'], array_values(array_diff(scandir($this->paths->attDir($code)) ?: [], ['.', '..'])));
    }

    public function testFailedLoadKeepsThePreviousActiveSnapshot(): void
    {
        $code = $this->newSource();
        [$exit] = $this->runLoad($this->writePackage($this->simplePackage($code)));
        $this->assertSame(0, $exit);
        $first = $this->activeSnapshot($code);

        $broken = "CREATE TABLE `items` (`id` int NOT NULL);\nINSERT INTO `no_such_table` VALUES (1);\n" . RawPackageBuilder::DUMP_END;
        [$exit, $display] = $this->runLoad($this->writePackage(
            (new RawPackageBuilder($broken, ['items'], $code->kind, $code->id))->attachments([['x', 1]]),
        ));
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('the previous active snapshot is unchanged', $display);

        $snapshots = $this->registry->snapshotsOf((int) $this->sourceRow($code)['id']);
        $this->assertCount(2, $snapshots);
        $failed = $snapshots[0];
        $this->assertSame(SnapshotState::Failed->value, $failed['state']);
        $this->assertStringContainsString('no_such_table', (string) $failed['error_text']);
        $this->assertFalse($this->admin->databaseExists($this->rawDatabase((int) $failed['id'])));
        $this->assertFalse($this->admin->userExists($this->loaderUser((int) $failed['id'])));
        $this->assertFileDoesNotExist($this->paths->listFile($code, (int) $failed['id']));

        $this->assertSame((int) $first['id'], (int) $this->activeSnapshot($code)['id']);
        $this->assertSame(2, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n.%n', $this->rawDatabase((int) $first['id']), 'items'));
    }

    public function testTablesThatDoNotMatchTheManifestFailTheLoad(): void
    {
        $code = $this->newSource();
        [$exit, $display] = $this->runLoad($this->writePackage(
            new RawPackageBuilder(RawPackageBuilder::simpleSql(), ['items', 'ghost'], $code->kind, $code->id),
        ));

        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('missing: ghost', $display);
        $snapshots = $this->registry->snapshotsOf((int) $this->sourceRow($code)['id']);
        $this->assertSame(SnapshotState::Failed->value, $snapshots[0]['state']);
        $this->assertFalse($this->admin->databaseExists($this->rawDatabase((int) $snapshots[0]['id'])));
    }

    public function testRealDataIsRefusedInAFreeDataSource(): void
    {
        $code = $this->newSource();
        foreach ([['synthetic' => false], ['synthetic' => null]] as $override) {
            [$exit, $display] = $this->runLoad($this->writePackage($this->simplePackage($code)->manifest($override)));

            $this->assertSame(1, $exit, $display);
            $this->assertStringContainsString('data class "free"', $display);
            $this->assertStringContainsString('realCopy', $display);
        }
        $this->assertNull($this->registry->findSource($code));
        $this->assertDirectoryDoesNotExist($this->paths->sourceDir($code));
    }

    public function testInvalidPackagesAreRefusedBeforeAnythingIsCreated(): void
    {
        $code = $this->newSource();

        $wrongHash = $this->writePackage($this->simplePackage($code)->manifest(['database' => ['sha256' => str_repeat('0', 64)]]));
        [$exit, $display] = $this->runLoad($wrongHash);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('sha256 of the dump does not match', $display);

        $unfinished = substr(RawPackageBuilder::simpleSql(), 0, -strlen(RawPackageBuilder::DUMP_END));
        [$exit, $display] = $this->runLoad($this->writePackage(new RawPackageBuilder($unfinished, ['items'], $code->kind, $code->id)));
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('it was interrupted', $display);

        [$exit, $display] = $this->runLoad($this->writePackage(
            $this->simplePackage($code)->attachments([['a', 1]])->attachmentListText("../../etc/passwd\t1\n"),
        ));
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('not a plain relative path', $display);

        [$exit, $display] = $this->runLoad($this->dsPath . '/no-such-package');
        $this->assertSame(1, $exit, $display);

        $this->assertNull($this->registry->findSource($code));
        $this->assertDirectoryDoesNotExist($this->paths->sourceDir($code));
    }

    public function testDumpCannotTouchAnotherDatabase(): void
    {
        $victim = $this->sourceDatabase();
        $victimRows = (int) $victim->connection()->query('SELECT COUNT(*) FROM `items`')->fetchSingle();
        $evil = 'shpd_it_rawsrc_evil_' . bin2hex(random_bytes(4));

        foreach ([
            'USE jiné databáze' => "USE `{$victim->name}`;\nDROP TABLE `items`;\n",
            'zápis do jiné databáze' => "DELETE FROM `{$victim->name}`.`items`;\n",
            'CREATE DATABASE' => "CREATE DATABASE `{$evil}`;\n",
        ] as $label => $attack) {
            $code = $this->newSource();
            [$exit, $display] = $this->runLoad($this->writePackage(
                new RawPackageBuilder(RawPackageBuilder::simpleSql() . $attack . RawPackageBuilder::DUMP_END, ['items'], $code->kind, $code->id),
            ));

            $this->assertSame(1, $exit, "{$label}: {$display}");
            $this->assertStringContainsStringIgnoringCase('denied', $display, $label);
            $failed = $this->registry->snapshotsOf((int) $this->sourceRow($code)['id'])[0];
            $this->assertSame(SnapshotState::Failed->value, $failed['state'], $label);
            $this->assertFalse($this->admin->databaseExists($this->rawDatabase((int) $failed['id'])), $label);
            $this->assertFalse($this->admin->userExists($this->loaderUser((int) $failed['id'])), "{$label}: dočasný účet je pryč");
        }

        $this->assertSame($victimRows, (int) $victim->connection()->query('SELECT COUNT(*) FROM `items`')->fetchSingle());
        $this->assertFalse($this->admin->databaseExists($evil));
    }

    public function testClientCommandsInTheDumpAreNotExecuted(): void
    {
        $marker = $this->dsPath . '/executed-by-dump';
        foreach (["system touch {$marker}\n", "\\! touch {$marker}\n"] as $attack) {
            $code = $this->newSource();
            $this->runLoad($this->writePackage(
                new RawPackageBuilder($attack . RawPackageBuilder::simpleSql(), ['items'], $code->kind, $code->id),
            ));
            $this->assertFileDoesNotExist($marker, 'příkaz klienta ve vstupu se nesmí spustit');
        }
    }

    public function testDryRunChecksThePackageAndWritesNothing(): void
    {
        $code = $this->newSource();
        [$exit, $display] = $this->runLoad(
            $this->writePackage($this->simplePackage($code)->attachments([['a', 1]])),
            ['--dry-run' => true],
        );

        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Dry run', $display);
        $this->assertStringContainsString('Source:      new', $display);
        $this->assertNull($this->registry->findSource($code));
        $this->assertDirectoryDoesNotExist($this->paths->sourceDir($code));

        // Vadný balík odmítne i nanečisto — stejná validace.
        [$exit] = $this->runLoad(
            $this->writePackage($this->simplePackage($code)->manifest(['database' => ['bytes' => 1]])),
            ['--dry-run' => true],
        );
        $this->assertSame(1, $exit);
    }

    public function testLockedSourceTakesNoMoreSnapshots(): void
    {
        $code = $this->newSource();
        [$exit] = $this->runLoad($this->writePackage($this->simplePackage($code)));
        $this->assertSame(0, $exit);
        $first = $this->activeSnapshot($code);
        $this->assertTrue($this->registry->lockSource((int) $this->sourceRow($code)['id'], 'tester'));

        foreach ([[], ['--dry-run' => true]] as $options) {
            [$exit, $display] = $this->runLoad($this->writePackage($this->simplePackage($code)), $options);
            $this->assertSame(1, $exit, $display);
            $this->assertStringContainsString('is locked', $display);
        }
        $this->assertCount(1, $this->registry->snapshotsOf((int) $this->sourceRow($code)['id']));
        $this->assertSame((int) $first['id'], (int) $this->activeSnapshot($code)['id']);
    }

    public function testConcurrentLoadOfTheSameSourceIsRefused(): void
    {
        $code = $this->newSource();
        $this->paths->ensure($code);
        $held = fopen($this->paths->lockFile($code), 'c');
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        try {
            [$exit, $display] = $this->runLoad($this->writePackage($this->simplePackage($code)));
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }

        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('another process', $display);
        $this->assertNoSnapshotOf($code);

        // Po uvolnění zámku načtení projde.
        [$exit, $display] = $this->runLoad($this->writePackage($this->simplePackage($code)));
        $this->assertSame(0, $exit, $display);
    }

    public function testInterruptedLoadIsCleanedUpByTheNextOne(): void
    {
        $code = $this->newSource();
        $package = (new \Shipard\Module\Imports\Core\Raw\Package\PackageValidator())->validate($this->writePackage($this->simplePackage($code)));

        // Stav po zabitém běhu: snímek `loading`, databáze i dočasný účet zůstaly.
        $source = $this->registry->createSource($code, null);
        $staleId = $this->registry->createSnapshot((int) $source['id'], $package->manifest);
        $staleDb = $this->rawDatabase($staleId);
        $this->registry->setDatabaseName($staleId, $staleDb);
        $this->admin->createDatabase($staleDb);
        $this->admin->createLoginUser($this->loaderUser($staleId), bin2hex(random_bytes(8)));
        $this->admin->grantDatabasePrivileges($staleDb, $this->loaderUser($staleId), 'localhost', ['ALL PRIVILEGES']);

        [$exit, $display] = $this->runLoad($package->dir);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString("interrupted load of snapshot {$staleId}", $display);

        $stale = $this->registry->snapshot($staleId);
        $this->assertSame(SnapshotState::Failed->value, $stale['state']);
        $this->assertFalse($this->admin->databaseExists($staleDb));
        $this->assertFalse($this->admin->userExists($this->loaderUser($staleId)));
        $this->assertNotSame($staleId, (int) $this->activeSnapshot($code)['id']);
        $this->assertSame(RawRegistry::SNAPSHOTS, 'imports_core_snapshots');
    }
}
