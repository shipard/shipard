<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy\Command;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Module\Hosting\Legacy\Command\HostingLegacyImportCommand;
use Shipard\Module\Hosting\Legacy\Import\LegacyImport;
use Shipard\Module\Hosting\Legacy\LegacySystems;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryLegacyDb;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class TestableLegacyImportCommand extends HostingLegacyImportCommand
{
    public LegacyImport $import;
    public TableGateway $gateway;
    public \Dibi\Connection $db;

    protected function services(): array|string
    {
        return [$this->import, $this->gateway, $this->db];
    }
}

/** Gateway, která uložení jen zaznamená. */
class RecordingGateway extends TableGateway
{
    /** @var list<array<string, mixed>> */
    public array $saved = [];

    public static function create(): self
    {
        return (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
    }

    public function saveDocument(array $inputData): DocumentResult
    {
        $this->saved[] = $inputData;
        return DocumentResult::ok(['id' => count($this->saved)]);
    }
}

/** `shpd-ds hosting-legacy-import` (#191 D22). Data jsou smyšlená. */
final class HostingLegacyImportCommandTest extends TestCase
{
    private string $dir;
    private InMemoryLegacyDb $db;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/shpd-legacy-import-' . uniqid();
        mkdir($this->dir);
        $this->db = InMemoryLegacyDb::create();
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private function writeFile(array $payload): string
    {
        $path = $this->dir . '/import.json';
        file_put_contents($path, (string) json_encode($payload));
        return $path;
    }

    private static function payload(array $dataSources): array
    {
        return ['format' => LegacyImport::FORMAT, 'system' => 'oldShipard', 'dataSources' => $dataSources];
    }

    private static function item(string $sourceId, string $webId): array
    {
        return [
            'sourceId' => $sourceId,
            'name' => 'Example ' . $sourceId,
            'webId' => $webId,
            'url' => "https://{$webId}.example.com",
            'admin' => ['email' => "admin@{$webId}.example.com", 'name' => 'Jana Example'],
        ];
    }

    private function tester(TestableLegacyImportCommand $command): CommandTester
    {
        $command->import = LegacyImport::fromDb($this->db, LegacySystems::of(['oldShipard' => ['name' => 'Old', 'mail' => 'legacy']]));
        $command->gateway = RecordingGateway::create();
        $db = $this->createMock(\Dibi\Connection::class);
        $db->method('fetchSingle')->willReturn(0);
        $command->db = $db;
        (new Application())->add($command);
        return new CommandTester($command);
    }

    public function testImportWritesAndPrintsSummaryWithoutPersonalData(): void
    {
        $this->db->addLegacy(['source_id' => 'missing', 'name' => 'Missing', 'url_app' => 'https://m.example.com']);
        $command = new TestableLegacyImportCommand();
        $tester = $this->tester($command);

        $exit = $tester->execute(['file' => $this->writeFile(self::payload([
            self::item('111', 'prvni'),
            self::item('222', '12345'),
        ]))]);

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertCount(2, $command->gateway->saved);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Created: 2, updated: 0, unchanged: 0, in trash skipped: 0, missing in file: 1', $display);
        $this->assertStringContainsString('Missing in file: missing', $display);
        $this->assertStringContainsString('Warning dataSources.1.webId', $display);
        $this->assertStringNotContainsString('admin@', $display);
        $this->assertStringNotContainsString('Jana', $display);
        $this->assertStringNotContainsString('Example 111', $display);
    }

    public function testDryRunWritesNothing(): void
    {
        $command = new TestableLegacyImportCommand();
        $tester = $this->tester($command);

        $exit = $tester->execute(['file' => $this->writeFile(self::payload([self::item('111', 'prvni')])), '--dry-run' => true, '--json' => true]);

        $this->assertSame(Command::SUCCESS, $exit);
        $this->assertSame([], $command->gateway->saved);
        $data = json_decode($tester->getDisplay(), true);
        $this->assertTrue($data['ok']);
        $this->assertTrue($data['dryRun']);
        $this->assertFalse($data['written']);
        $this->assertSame(['111'], $data['created']);
    }

    public function testErrorsFailWithoutWriting(): void
    {
        $command = new TestableLegacyImportCommand();
        $tester = $this->tester($command);

        $exit = $tester->execute(['file' => $this->writeFile(self::payload([
            self::item('111', 'prvni'),
            self::item('222', 'prvni'),
        ]))]);

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertSame([], $command->gateway->saved);
        $this->assertStringContainsString('dataSources.1.webId', $tester->getDisplay());
        $this->assertStringContainsString('Nothing was written.', $tester->getDisplay());
    }

    public function testUnreadableAndInvalidJsonFail(): void
    {
        $tester = $this->tester(new TestableLegacyImportCommand());
        $this->assertSame(Command::FAILURE, $tester->execute(['file' => $this->dir . '/none.json']));
        $this->assertStringContainsString('Cannot read file', $tester->getDisplay());

        file_put_contents($this->dir . '/bad.json', '{nope');
        $this->assertSame(Command::FAILURE, $tester->execute(['file' => $this->dir . '/bad.json', '--json' => true]));
        $this->assertFalse(json_decode($tester->getDisplay(), true)['ok']);
    }
}
