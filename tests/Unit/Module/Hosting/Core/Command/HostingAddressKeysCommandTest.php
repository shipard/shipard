<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\Command;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyOwners;
use Shipard\Module\Hosting\Core\AddressKeys\DataSourcesKeyOwner;
use Shipard\Module\Hosting\Core\AddressKeys\ReservedKeyOwner;
use Shipard\Module\Hosting\Core\AddressKeys\ReservedNames;
use Shipard\Module\Hosting\Core\Command\HostingAddressKeysCommand;
use Shipard\Module\Test\HostingKeys\FixtureKeyOwner;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryAddressKeyDb;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class TestableHostingAddressKeysCommand extends HostingAddressKeysCommand
{
    public function __construct(
        DataSourceConfig $dsConfig,
        DataSourceConnection $dsConnection,
        private readonly string $dsDir,
        private readonly AddressKeyOwners $owners,
    ) {
        parent::__construct($dsConfig, $dsConnection);
    }

    protected function getDataSourceDir(): string
    {
        return $this->dsDir;
    }

    protected function createOwners(DataSourceConfig $dsConfig): AddressKeyOwners
    {
        return $this->owners;
    }
}

/** `shpd-ds hosting-address-keys check | rebuild` (#191 D29) nad in-memory registrem. */
class HostingAddressKeysCommandTest extends TestCase
{
    private string $tempDir;
    private InMemoryAddressKeyDb $db;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 6) . '/tests/Fixtures/modules/test/hostingKeys/src/FixtureKeyOwner.php';
        FixtureKeyOwner::$keys = [];
        $this->tempDir = sys_get_temp_dir() . '/shpd_addresskeys_test_' . uniqid();
        mkdir($this->tempDir . '/config', 0755, true);
        file_put_contents($this->tempDir . '/config/main.json', '{}');

        $this->db = InMemoryAddressKeyDb::create();
        $ds = $this->db->addDataSource(['ds_id' => 'abcd-efgh-ijkl-mnop', 'web_id' => 'firma']);
        foreach (ReservedNames::WEB_IDS as $name) {
            $this->db->addKey('reserved', 0, 'reserved', $name);
        }
        $this->db->addKey('dataSources', $ds, 'dsId', 'abcd-efgh-ijkl-mnop');
        $this->db->addKey('dataSources', $ds, 'webId', 'firma');
    }

    protected function tearDown(): void
    {
        @unlink($this->tempDir . '/config/main.json');
        @rmdir($this->tempDir . '/config');
        @rmdir($this->tempDir);
    }

    private function tester(): CommandTester
    {
        $command = new TestableHostingAddressKeysCommand(
            $this->createMock(DataSourceConfig::class),
            $this->db,
            $this->tempDir,
            AddressKeyOwners::of([new DataSourcesKeyOwner(), new ReservedKeyOwner(), new FixtureKeyOwner()]),
        );
        (new Application())->add($command);
        return new CommandTester($command);
    }

    public function testCheckOnCleanRegistryIsSuccess(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'check']));
        $this->assertStringContainsString('Registry matches its owners.', $tester->getDisplay());
        $this->assertStringContainsString('Expected keys: ' . (count(ReservedNames::WEB_IDS) + 2), $tester->getDisplay());
    }

    public function testCheckWithDifferencesFailsAndPrintsThemAlsoAsJson(): void
    {
        FixtureKeyOwner::$keys = [['ownerId' => 3, 'kind' => 'sourceId', 'key' => '12345678901234']];
        $this->db->addKey('legacyDataSources', 9, 'alias', 'osirely');

        $tester = $this->tester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'check']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('missing     12345678901234 (sourceId) — fixture row 3', $display);
        $this->assertStringContainsString('orphaned    osirely (alias) — legacyDataSources row 9', $display);

        $tester = $this->tester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'check', '--json' => true]));
        $json = json_decode($tester->getDisplay(), true);
        $this->assertFalse($json['clean']);
        $this->assertSame('12345678901234', $json['missing'][0]['key']);
        $this->assertSame('osirely', $json['orphaned'][0]['key']);
    }

    public function testRebuildFixesDifferencesAndDryRunDoesNot(): void
    {
        FixtureKeyOwner::$keys = [['ownerId' => 3, 'kind' => 'sourceId', 'key' => '12345678901234']];
        $this->db->addKey('legacyDataSources', 9, 'alias', 'osirely');
        $before = $this->db->keys;

        $tester = $this->tester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'rebuild', '--dry-run' => true]));
        $this->assertStringContainsString('Dry run: would have deleted 1, created 1, kind updated 0', $tester->getDisplay());
        $this->assertSame($before, $this->db->keys);

        $tester = $this->tester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'rebuild']));
        $this->assertStringContainsString('Rebuilt: deleted 1, created 1, kind updated 0', $tester->getDisplay());
        $keys = array_column($this->db->keyRows(), 'owner', 'key');
        $this->assertSame('fixture', $keys['12345678901234']);
        $this->assertArrayNotHasKey('osirely', $keys);

        $tester = $this->tester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'check']));
    }

    public function testRebuildWithConflictWritesNothing(): void
    {
        FixtureKeyOwner::$keys = [['ownerId' => 3, 'kind' => 'alias', 'key' => 'firma']];
        $before = $this->db->keys;

        $tester = $this->tester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'rebuild']));
        $this->assertStringContainsString('conflict    firma — wanted by dataSources row 1 and fixture row 3', $tester->getDisplay());
        $this->assertStringContainsString('nothing written', $tester->getDisplay());
        $this->assertSame($before, $this->db->keys);
    }

    public function testRebuildOnCleanRegistryHasNothingToDo(): void
    {
        $tester = $this->tester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'rebuild']));
        $this->assertStringContainsString('Nothing to rebuild.', $tester->getDisplay());
    }

    public function testUnknownActionFails(): void
    {
        $tester = $this->tester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'drop']));
        $this->assertStringContainsString("unknown action 'drop'", $tester->getDisplay());
    }
}
