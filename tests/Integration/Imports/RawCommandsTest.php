<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Module\Imports\Core\Addon\ActiveSnapshotDisableCheck;
use Shipard\Module\Imports\Core\Command\RawAttCheckCommand;
use Shipard\Module\Imports\Core\Command\RawDropCommand;
use Shipard\Module\Imports\Core\Command\RawListCommand;
use Shipard\Module\Imports\Core\Command\RawLockCommand;
use Shipard\Module\Imports\Core\Raw\AttState;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;
use Shipard\Module\Imports\Core\Raw\SnapshotState;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Příkazy `raw-att-check`, `raw-list`, `raw-lock`, `raw-drop`, čtení pro
 * převody (`RawSnapshotReader`) a kontrola před vypnutím doplňku nad
 * skutečnou databází (#185 task U7–U12).
 */
class RawCommandsTest extends RawLayerTestCase
{
    /**
     * @param class-string<Command> $class
     * @param array<string, mixed> $input
     * @return array{int, string}
     */
    private function run_(string $class, array $input, bool $interactive = false): array
    {
        $command = match ($class) {
            RawAttCheckCommand::class => new class ($this->dsConfig, $this->db, $this->admin) extends RawAttCheckCommand {
                protected function configureLogging(\Shipard\Core\Config\DataSourceConfig $config, string $context): void
                {
                }
            },
            RawLockCommand::class => new class ($this->dsConfig, $this->db, $this->admin) extends RawLockCommand {
                protected function configureLogging(\Shipard\Core\Config\DataSourceConfig $config, string $context): void
                {
                }
            },
            RawDropCommand::class => new class ($this->dsConfig, $this->db, $this->admin) extends RawDropCommand {
                protected function configureLogging(\Shipard\Core\Config\DataSourceConfig $config, string $context): void
                {
                }
            },
            default => new $class($this->dsConfig, $this->db, $this->admin),
        };
        $tester = new CommandTester($command);
        $exit = $tester->execute($input, ['interactive' => $interactive]);
        return [$exit, $tester->getDisplay()];
    }

    /** @param list<array{string, int}> $attachments */
    private function loadSnapshot(SourceCode $code, ?array $attachments = null): int
    {
        $builder = $this->simplePackage($code);
        if ($attachments !== null) {
            $builder->attachments($attachments);
        }
        [$exit, $display] = $this->runLoad($this->writePackage($builder));
        $this->assertSame(0, $exit, $display);
        return (int) $this->activeSnapshot($code)['id'];
    }

    private function sync(SourceCode $code, string $path, int $bytes): void
    {
        $file = $this->paths->attDir($code) . '/' . $path;
        @mkdir(dirname($file), 0750, true);
        file_put_contents($file, str_repeat('x', $bytes));
    }

    public function testAttachmentCheckFollowsTheSynchronisation(): void
    {
        $code = $this->newSource();
        $snapshotId = $this->loadSnapshot($code, [['2026/01/a.pdf', 10], ['2026/01/b.pdf', 20], ['c.pdf', 0]]);

        // Před synchronizací chybí všechno.
        [$exit, $display] = $this->run_(RawAttCheckCommand::class, ['code' => $code->code()]);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('Missing:       3', $display);
        $this->assertStringContainsString('2026/01/a.pdf', $display);
        $row = $this->registry->snapshot($snapshotId);
        $this->assertSame(AttState::Incomplete->value, $row['att_state']);
        $this->assertSame(3, (int) $row['att_missing']);
        $this->assertNotNull($row['att_checked_at']);

        // Částečná synchronizace: jeden chybí, jeden má jinou velikost, jeden je navíc.
        $this->sync($code, '2026/01/a.pdf', 10);
        $this->sync($code, '2026/01/b.pdf', 7);
        $this->sync($code, 'newer-than-snapshot.pdf', 3);
        [$exit, $display] = $this->run_(RawAttCheckCommand::class, ['code' => $code->code(), '--json' => true]);
        $this->assertSame(1, $exit, $display);
        $json = json_decode($display, true);
        $this->assertSame('incomplete', $json['state']);
        $this->assertSame([3, 1, 1, 1], [$json['listed'], $json['missing'], $json['sizeMismatch'], $json['extra']]);
        $this->assertSame(['c.pdf'], $json['missingPaths']);
        $this->assertSame([['path' => '2026/01/b.pdf', 'expected' => 20, 'actual' => 7]], $json['sizeMismatchPaths']);
        $row = $this->registry->snapshot($snapshotId);
        $this->assertSame([1, 1], [(int) $row['att_missing'], (int) $row['att_size_mismatch']]);

        // Dokončená synchronizace — soubor navíc není chyba.
        $this->sync($code, '2026/01/b.pdf', 20);
        $this->sync($code, 'c.pdf', 0);
        [$exit, $display] = $this->run_(RawAttCheckCommand::class, ['code' => $code->code()]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Attachments are complete', $display);
        $this->assertStringContainsString('Extra files:   1', $display);
        $row = $this->registry->snapshot($snapshotId);
        $this->assertSame(AttState::Complete->value, $row['att_state']);
        $this->assertSame([0, 0], [(int) $row['att_missing'], (int) $row['att_size_mismatch']]);

        // Nový snímek začíná zase nezkontrolovaný; --show omezuje výpis cest.
        $this->loadSnapshot($code, [['x1', 1], ['x2', 1], ['x3', 1]]);
        $this->assertSame(AttState::Unchecked->value, $this->activeSnapshot($code)['att_state']);
        [$exit, $display] = $this->run_(RawAttCheckCommand::class, ['code' => $code->code(), '--show' => '1']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('first 1 of 3', $display);
        $this->assertStringNotContainsString('x2', $display);
    }

    public function testAttachmentCheckWithNothingToCheckExitsWithTwo(): void
    {
        $unknown = $this->newSource();
        [$exit, $display] = $this->run_(RawAttCheckCommand::class, ['code' => $unknown->code()]);
        $this->assertSame(2, $exit, $display);
        $this->assertStringContainsString('no active snapshot', $display);

        $withoutList = $this->newSource();
        $this->loadSnapshot($withoutList);
        [$exit, $display] = $this->run_(RawAttCheckCommand::class, ['code' => $withoutList->code()]);
        $this->assertSame(2, $exit, $display);
        $this->assertStringContainsString('no attachment list', $display);
        $this->assertSame(AttState::None->value, $this->activeSnapshot($withoutList)['att_state']);

        [$exit] = $this->run_(RawAttCheckCommand::class, ['code' => 'not a code']);
        $this->assertSame(2, $exit);
    }

    public function testListShowsSourcesSnapshotsAndFailedLoads(): void
    {
        $code = $this->newSource();
        $snapshotId = $this->loadSnapshot($code, [['a.pdf', 10]]);
        // Neúspěšný pokus: tabulky neodpovídají manifestu.
        [$exit] = $this->runLoad($this->writePackage(
            new \Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder(
                \Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder::simpleSql(), ['items', 'ghost'], $code->kind, $code->id,
            ),
        ));
        $this->assertSame(1, $exit);

        [$exit, $display] = $this->run_(RawListCommand::class, ['--json' => true]);
        $this->assertSame(0, $exit, $display);
        $sources = array_column(json_decode($display, true)['sources'], null, 'code');
        $this->assertArrayHasKey($code->code(), $sources);
        $source = $sources[$code->code()];

        $this->assertSame('open', $source['state']);
        $this->assertSame('Test source', $source['name']);
        $this->assertSame("raw/{$code}/att/", $source['attDir']);
        $this->assertSame(2, $source['snapshots']);
        $this->assertSame($snapshotId, $source['active']['snapshot']);
        $this->assertSame($this->rawDatabase($snapshotId), $source['active']['database']);
        $this->assertSame([1, 2], [$source['active']['tables'], $source['active']['rows']]);
        $this->assertGreaterThan(0, $source['active']['databaseBytes']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $source['active']['snapshotAt']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $source['active']['loadedAt']);
        $this->assertSame(['state' => 'unchecked', 'files' => 1, 'bytes' => 10, 'checkedAt' => null, 'missing' => null, 'sizeMismatch' => null], $source['active']['attachments']);
        $this->assertCount(1, $source['failed']);
        $this->assertStringContainsString('missing: ghost', $source['failed'][0]['reason']);

        [$exit, $display] = $this->run_(RawListCommand::class, []);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString("{$code}", $display);
        $this->assertStringContainsString("Active snapshot: {$snapshotId}", $display);
        $this->assertStringContainsString('1 files', $display);
        $this->assertStringContainsString('Failed load', $display);
    }

    public function testListShowsTheStateOfSecrets(): void
    {
        // Snímek s vymazaným sloupcem a s podezřelým sloupcem mimo manifest.
        $withSecrets = $this->newSource();
        $sql = "CREATE TABLE `accounts` (`id` int NOT NULL, `api_token` varchar(40) NULL, `web_secret` varchar(40) NULL, PRIMARY KEY (`id`));\n"
            . "INSERT INTO `accounts` VALUES (1,'tok-FAKE-1','web-FAKE-1'),(2,'tok-FAKE-2',NULL),(3,NULL,NULL);\n"
            . RawPackageBuilder::DUMP_END;
        [$exit, $display] = $this->runLoad($this->writePackage(
            (new RawPackageBuilder($sql, ['accounts'], $withSecrets->kind, $withSecrets->id))
                ->manifest(['database' => ['redactColumns' => ['accounts' => ['api_token']]]]),
        ));
        $this->assertSame(0, $exit, $display);
        // Další zdroj vznikne, až je ten předchozí zamčený (D75).
        $this->lockSource($withSecrets);

        // Snímek, kde nebylo co mazat, a snímek z doby před vymazáním.
        $plain = $this->newSource();
        $this->loadSnapshot($plain);
        $this->lockSource($plain);
        $older = $this->newSource();
        $olderId = $this->loadSnapshot($older);
        $this->db->updateWhere(RawRegistry::SNAPSHOTS, ['redacted' => null, 'secret_like_columns' => null], '[id] = %i', $olderId);

        [$exit, $display] = $this->run_(RawListCommand::class, ['--json' => true]);
        $this->assertSame(0, $exit, $display);
        $sources = array_column(json_decode($display, true)['sources'], null, 'code');

        $this->assertSame([
            'redacted' => ['accounts' => ['api_token' => 2]],
            'redactedColumns' => 1,
            'redactedTables' => 1,
            'secretLikeColumns' => ['accounts' => ['web_secret']],
        ], $sources[$withSecrets->code()]['active']['secrets']);
        $this->assertSame(
            ['redacted' => [], 'redactedColumns' => 0, 'redactedTables' => 0, 'secretLikeColumns' => []],
            $sources[$plain->code()]['active']['secrets'],
        );
        $this->assertSame(
            ['redacted' => null, 'redactedColumns' => null, 'redactedTables' => null, 'secretLikeColumns' => []],
            $sources[$older->code()]['active']['secrets'],
        );
        // Prázdné mapy jsou v JSON objekty, ne seznamy.
        $this->assertMatchesRegularExpression('/"redacted": \{\s*\}/', $display);
        $this->assertDoesNotMatchRegularExpression('/"secretLikeColumns": \[/', $display);

        [$exit, $display] = $this->run_(RawListCommand::class, []);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Secrets:       redacted 1 columns in 1 tables', $display);
        $this->assertStringContainsString('1 columns look like secrets and are not redacted: accounts.web_secret', $display);
        $this->assertStringContainsString('Secrets:       no columns to redact', $display);
        $this->assertStringContainsString('Secrets:       not redacted — the snapshot was loaded before the redaction existed', $display);
    }

    public function testLockStopsFurtherSnapshots(): void
    {
        $code = $this->newSource();
        $snapshotId = $this->loadSnapshot($code);

        [$exit, $display] = $this->run_(RawLockCommand::class, ['code' => $code->code()]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('locked', $display);
        $source = $this->sourceRow($code);
        $this->assertSame('locked', $source['state']);
        $this->assertNotNull($source['locked_at']);
        $this->assertNotSame('', (string) $source['locked_by']);

        [$exit, $display] = $this->run_(RawLockCommand::class, ['code' => $code->code()]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('already locked', $display);

        [$exit, $display] = $this->runLoad($this->writePackage($this->simplePackage($code)));
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('is locked', $display);
        $this->assertSame($snapshotId, (int) $this->activeSnapshot($code)['id']);

        [$exit, $display] = $this->run_(RawLockCommand::class, ['code' => $this->newSource()->code()]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('not found', $display);
    }

    public function testDropRemovesDatabasesAndDirectoryButKeepsTheRegister(): void
    {
        $code = $this->newSource();
        $this->loadSnapshot($code, [['a.pdf', 4]]);
        $secondId = $this->loadSnapshot($code, [['a.pdf', 4]]);
        $this->sync($code, 'a.pdf', 4);
        // Převzatá příloha = hardlink mimo raw/ (D11).
        $takenOver = $this->dsPath . '/taken-over.pdf';
        $sameFilesystem = @link($this->paths->attDir($code) . '/a.pdf', $takenOver);

        // Neinteraktivně bez --yes nic nemaže.
        [$exit, $display] = $this->run_(RawDropCommand::class, ['code' => $code->code()]);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('pass --yes', $display);
        $this->assertStringContainsString($this->rawDatabase($secondId), $display);
        $this->assertTrue($this->admin->databaseExists($this->rawDatabase($secondId)));
        $this->assertDirectoryExists($this->paths->attDir($code));

        [$exit, $display] = $this->run_(RawDropCommand::class, ['code' => $code->code(), '--yes' => true]);
        $this->assertSame(0, $exit, $display);

        $this->assertFalse($this->admin->databaseExists($this->rawDatabase($secondId)));
        $this->assertSame([], $this->admin->listDatabaseGrants($this->rawDatabase($secondId)));
        $this->assertDirectoryDoesNotExist($this->paths->sourceDir($code));
        if ($sameFilesystem) {
            $this->assertSame('xxxx', file_get_contents($takenOver), 'převzatá příloha smazání přežije');
        }

        // Evidence zůstává jako historie.
        $source = $this->sourceRow($code);
        $snapshots = $this->registry->snapshotsOf((int) $source['id']);
        $this->assertCount(2, $snapshots);
        $this->assertSame(
            [SnapshotState::Dropped->value, SnapshotState::Dropped->value],
            array_column($snapshots, 'state'),
        );
        $this->assertNull($this->registry->activeSnapshot((int) $source['id']));

        // Opakovaný běh je neškodný a zdroj jde načíst znovu.
        [$exit, $display] = $this->run_(RawDropCommand::class, ['code' => $code->code(), '--yes' => true]);
        $this->assertSame(0, $exit, $display);
        $this->loadSnapshot($code);
    }

    public function testDropOfALockedSourceNeedsForce(): void
    {
        $code = $this->newSource();
        $snapshotId = $this->loadSnapshot($code);
        $this->assertTrue($this->registry->lockSource((int) $this->sourceRow($code)['id'], 'tester'));

        [$exit, $display] = $this->run_(RawDropCommand::class, ['code' => $code->code(), '--yes' => true]);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('--force', $display);
        $this->assertTrue($this->admin->databaseExists($this->rawDatabase($snapshotId)));

        [$exit, $display] = $this->run_(RawDropCommand::class, ['code' => $code->code(), '--yes' => true, '--force' => true]);
        $this->assertSame(0, $exit, $display);
        $this->assertFalse($this->admin->databaseExists($this->rawDatabase($snapshotId)));
        $this->assertSame('locked', $this->sourceRow($code)['state'], 'zdroj zůstává zamčený');
    }

    public function testInteractiveDropAsksAndCanBeAborted(): void
    {
        $code = $this->newSource();
        $snapshotId = $this->loadSnapshot($code);

        $command = new class ($this->dsConfig, $this->db, $this->admin) extends RawDropCommand {
            protected function configureLogging(\Shipard\Core\Config\DataSourceConfig $config, string $context): void
            {
            }
        };
        $command->setHelperSet(new \Symfony\Component\Console\Helper\HelperSet([new \Symfony\Component\Console\Helper\QuestionHelper()]));
        $tester = new CommandTester($command);
        $tester->setInputs(['n']);
        $this->assertSame(0, $tester->execute(['code' => $code->code()]));
        $this->assertStringContainsString('Aborted', $tester->getDisplay());
        $this->assertTrue($this->admin->databaseExists($this->rawDatabase($snapshotId)));

        $tester->setInputs(['y']);
        $this->assertSame(0, $tester->execute(['code' => $code->code()]));
        $this->assertFalse($this->admin->databaseExists($this->rawDatabase($snapshotId)));
    }

    public function testReaderGivesReadOnlyAccessToTheActiveSnapshot(): void
    {
        $code = $this->newSource();
        $snapshotId = $this->loadSnapshot($code, [['2026/a.pdf', 3]]);

        $reader = RawSnapshotReader::forSource($this->db, $this->dsConfig, $code->code());
        try {
            $this->assertSame($snapshotId, $reader->snapshotId());
            $this->assertSame($this->rawDatabase($snapshotId), $reader->databaseName());
            $this->assertSame($code->code(), $reader->source()->code());

            $connection = $reader->connection();
            $this->assertSame(2, (int) $connection->query('SELECT COUNT(*) FROM `items`')->fetchSingle());
            $this->assertSame($this->rawDatabase($snapshotId), $connection->query('SELECT DATABASE()')->fetchSingle());
            try {
                $connection->query('INSERT INTO `items` VALUES (9, %s)', 'x');
                $this->fail('čtenář nesmí zapisovat');
            } catch (\Dibi\Exception $e) {
                $this->assertStringContainsStringIgnoringCase('denied', $e->getMessage());
            }

            $this->assertSame($this->paths->attDir($code) . '/2026/a.pdf', $reader->attachmentPath('2026/a.pdf'));
            try {
                $reader->attachmentPath('../lists/' . $snapshotId . '.tsv');
                $this->fail('cesta ven z adresáře příloh');
            } catch (\InvalidArgumentException) {
            }

            // Stav příloh se čte z evidence při každém volání.
            $this->assertSame(AttState::Unchecked, $reader->attachmentState());
            $this->sync($code, '2026/a.pdf', 3);
            $this->run_(RawAttCheckCommand::class, ['code' => $code->code()]);
            $this->assertSame(AttState::Complete, $reader->attachmentState());
        } finally {
            $reader->disconnect();
        }
    }

    public function testReaderGivesTheConfigFilesOfTheSnapshot(): void
    {
        $code = $this->newSource();
        [$exit, $display] = $this->runLoad($this->writePackage($this->simplePackage($code)->configFiles([
            'config/options.json' => '{"firstFiscalYearMonth": 4, "currency": "eur"}',
            'config/list.json' => '[1, 2]',
            'config/broken.json' => '{"a": ',
            'config/scalar.json' => '42',
            'notes.txt' => "řádek\r\n",
            'config/gone.json' => null,
            'config/absent.json' => null,
            'config/config.json' => null,
        ])->configReasons(['config/absent.json' => 'absent', 'config/config.json' => 'notProvided'])));
        $this->assertSame(0, $exit, $display);
        $snapshotId = (int) $this->activeSnapshot($code)['id'];

        $reader = RawSnapshotReader::forSource($this->db, $this->dsConfig, $code->code());
        try {
            $this->assertSame(
                [
                    'config/options.json', 'config/list.json', 'config/broken.json', 'config/scalar.json', 'notes.txt',
                    'config/gone.json', 'config/absent.json', 'config/config.json',
                ],
                array_column($reader->configFiles(), 'path'),
            );
            $this->assertSame(['firstFiscalYearMonth' => 4, 'currency' => 'eur'], $reader->configJson('config/options.json'));
            $this->assertSame([1, 2], $reader->configJson('config/list.json'));
            $this->assertSame("řádek\r\n", $reader->configFile('notes.txt'));

            // Na zdroji chyběl, zdroj ho neposkytl, nebo ho profil nejmenoval — bez výjimky.
            $this->assertNull($reader->configFile('config/absent.json'));
            $this->assertNull($reader->configJson('config/config.json'));
            $this->assertNull($reader->configFile('config/gone.json'));
            $this->assertNull($reader->configJson('config/gone.json'));
            $this->assertNull($reader->configJson('config/never.json'));
            $this->assertNull($reader->configFile('../../config/main.json'));

            foreach (['config/broken.json' => 'is not valid JSON', 'config/scalar.json' => 'is not a JSON object or array'] as $path => $expected) {
                try {
                    $reader->configJson($path);
                    $this->fail("'{$path}' není použitelný JSON");
                } catch (RawSnapshotUnavailable $e) {
                    $this->assertStringContainsString($expected, $e->getMessage());
                    $this->assertStringContainsString($path, $e->getMessage());
                    $this->assertStringContainsString($code->code(), $e->getMessage());
                }
            }
            $this->assertSame('{"a": ', $reader->configFile('config/broken.json'), 'text jde přečíst i tak');

            // Soubor, který snímek podle manifestu má, ale z disku zmizel.
            unlink($this->paths->configFile($code, $snapshotId, 'config/list.json'));
            try {
                $reader->configJson('config/list.json');
                $this->fail('soubor na disku není');
            } catch (RawSnapshotUnavailable $e) {
                $this->assertStringContainsString('cannot be read', $e->getMessage());
            }
        } finally {
            $reader->disconnect();
        }

        // Přehled zdrojů konfiguraci snímku uvádí.
        [$exit, $display] = $this->run_(RawListCommand::class, []);
        $this->assertSame(0, $exit, $display);
        // U chybějícího souboru důvod; starší balík důvod nenese.
        $this->assertStringContainsString(
            'Config:        5 files of the source, 1 not on the source: config/absent.json,'
            . ' 1 not provided by the source: config/config.json, 1 missing: config/gone.json',
            $display,
        );
        [$exit, $display] = $this->run_(RawListCommand::class, ['--json' => true]);
        $listed = array_values(array_filter(
            json_decode($display, true, flags: JSON_THROW_ON_ERROR)['sources'],
            static fn (array $source): bool => $source['code'] === $code->code(),
        ));
        $this->assertSame(['files' => 5, 'missing' => [
            ['path' => 'config/gone.json', 'reason' => null],
            ['path' => 'config/absent.json', 'reason' => 'absent'],
            ['path' => 'config/config.json', 'reason' => 'notProvided'],
        ]], $listed[0]['active']['config']);

        // `raw-drop` maže konfiguraci s celým stromem zdroje.
        [$exit, $display] = $this->run_(RawDropCommand::class, ['code' => $code->code(), '--yes' => true]);
        $this->assertSame(0, $exit, $display);
        $this->assertDirectoryDoesNotExist($this->paths->configDir($code));
    }

    public function testReaderWithoutAnActiveSnapshotExplainsWhy(): void
    {
        $unknown = $this->newSource();
        try {
            RawSnapshotReader::forSource($this->db, $this->dsConfig, $unknown);
            $this->fail('zdroj bez evidence');
        } catch (RawSnapshotUnavailable $e) {
            $this->assertStringContainsString('raw-load', $e->getMessage());
        }

        $dropped = $this->newSource();
        $this->loadSnapshot($dropped);
        $this->run_(RawDropCommand::class, ['code' => $dropped->code(), '--yes' => true]);
        try {
            RawSnapshotReader::forSource($this->db, $this->dsConfig, $dropped);
            $this->fail('zdroj bez aktivního snímku');
        } catch (RawSnapshotUnavailable $e) {
            $this->assertStringContainsString('no active snapshot', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        RawSnapshotReader::forSource($this->db, $this->dsConfig, 'not-a-code!');
    }

    public function testDisablingTheAddonIsBlockedWhileASnapshotIsActive(): void
    {
        $context = new ModuleDisableCheckContext(
            $this->db,
            $this->dsConfig,
            ConfigRuntime::load($this->dsConfig->getDataSourceDir(), 'cs'),
            'cs',
        );
        $check = new ActiveSnapshotDisableCheck();
        $before = count($check->check($context));

        $code = $this->newSource();
        $this->loadSnapshot($code);
        $findings = $check->check($context);
        $this->assertCount(1, $findings);
        $this->assertTrue($findings[0]->isBlock());
        $this->assertStringContainsString('raw-drop', $findings[0]->toArray()['message'] ?? json_encode($findings[0]->toArray()));

        $this->run_(RawDropCommand::class, ['code' => $code->code(), '--yes' => true]);
        $this->assertCount($before, $check->check($context));
    }
}
