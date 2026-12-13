<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy\Command;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Module\Hosting\Legacy\Command\HostingLegacyMailKeysCommand;
use Shipard\Module\Hosting\Legacy\LegacySystems;
use Shipard\Module\Hosting\Legacy\MailKeys\MailKeyHash;
use Shipard\Module\Hosting\Legacy\MailKeys\MailKeyService;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryLegacyDb;
use Shipard\Tests\Fixtures\Module\Hosting\LegacyFakeGateway;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class TestableLegacyMailKeysCommand extends HostingLegacyMailKeysCommand
{
    public MailKeyService|string $service;
    public string $dsDir;

    protected function services(): MailKeyService|string
    {
        return $this->service;
    }

    protected function getDataSourceDir(): string
    {
        return $this->dsDir;
    }

    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-13 14:30:00', new \DateTimeZone('UTC'));
    }
}

/** `shpd-ds hosting-legacy-mail-keys` (#191 D23, D25). Klíče jsou smyšlené. */
final class HostingLegacyMailKeysCommandTest extends TestCase
{
    private const string KEY_A = 'shpd_mr_' . 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $dir;
    private InMemoryLegacyDb $db;
    private DsSecretCipher $cipher;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/shpd-legacy-keys-' . uniqid();
        mkdir($this->dir);
        $this->db = InMemoryLegacyDb::create();
        $this->cipher = DsSecretCipher::fromKey(str_repeat('k', 32));
    }

    protected function tearDown(): void
    {
        foreach (new \FilesystemIterator($this->dir, \FilesystemIterator::SKIP_DOTS) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private function tester(?string $failure = null): CommandTester
    {
        $command = new TestableLegacyMailKeysCommand();
        $command->dsDir = $this->dir;
        $command->service = $failure ?? new MailKeyService(
            $this->db,
            LegacyFakeGateway::create($this->db, $this->cipher),
            $this->cipher,
            LegacySystems::of(['oldShipard' => ['name' => 'Old', 'mail' => 'legacy']]),
            static fn (): string => self::KEY_A,
        );
        (new Application())->add($command);
        return new CommandTester($command);
    }

    public function testGenerateNeverPrintsTheKey(): void
    {
        $id = $this->db->addLegacy(['source_id' => '111']);
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'generate']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Generated mail keys: 1', $display);
        $this->assertStringContainsString('Data sources: 111', $display);
        $this->assertStringNotContainsString('shpd_mr_', $display);
        $this->assertSame(self::KEY_A, $this->cipher->decrypt($this->db->legacy[$id]['mail_token']));
    }

    public function testExportWritesHashesFileWithMode0600(): void
    {
        $this->db->addLegacy(['source_id' => '111', 'mail_token' => $this->cipher->encrypt(self::KEY_A)]);
        $output = $this->dir . '/hashes.json';
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'export', '--output' => $output]));
        $this->assertStringContainsString('Exported 1 key hash(es) of system oldShipard', $tester->getDisplay());
        $this->assertFileExists($output);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($output)), -4));
        $data = json_decode((string) file_get_contents($output), true);
        $this->assertSame('shpd.hosting.mailKeyHashes.v1', $data['format']);
        $this->assertSame([['sourceId' => '111', 'keyHash' => MailKeyHash::of(self::KEY_A)]], $data['keys']);
        $this->assertStringNotContainsString(self::KEY_A, (string) file_get_contents($output));
        $this->assertSame([], glob($this->dir . '/.*.tmp') ?: [], 'dočasný soubor zmizel');

        $this->assertSame(Command::FAILURE, $this->tester()->execute(['action' => 'export']));
        $this->assertSame(Command::FAILURE, $this->tester()->execute(['action' => 'export', '--output' => $this->dir . '/missing/x.json']));
    }

    public function testConfirmReadsReceiptsAndReportsMismatches(): void
    {
        $a = $this->db->addLegacy(['source_id' => '111', 'mail_token' => $this->cipher->encrypt(self::KEY_A)]);
        $this->db->addLegacy(['source_id' => '222', 'mail_token' => $this->cipher->encrypt('shpd_mr_' . str_repeat('b', 64))]);
        $receipt = $this->dir . '/receipt.json';
        file_put_contents($receipt, (string) json_encode([
            'format' => 'shpd.hosting.mailKeyReceipt.v1',
            'system' => 'oldShipard',
            'server' => 'srv3.example.com',
            'deployed' => [
                ['sourceId' => '111', 'keyHash' => MailKeyHash::of(self::KEY_A), 'result' => 'written'],
                ['sourceId' => '222', 'keyHash' => MailKeyHash::of(self::KEY_A), 'result' => 'written'],
                ['sourceId' => '999', 'keyHash' => MailKeyHash::of(self::KEY_A), 'result' => 'written'],
            ],
            'notHere' => 1,
        ]));
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'confirm', 'files' => [$receipt]]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('confirmed 1, already confirmed 0, mismatched 1, unknown 1, not on server 1', $display);
        $this->assertStringContainsString('Hash does not match the current key: 222', $display);
        $this->assertStringContainsString('Unknown sourceId: 999', $display);
        $this->assertStringNotContainsString('shpd_mr_', $display);
        $this->assertSame('2026-12-13 14:30:00', $this->db->legacy[$a]['mail_key_deployed_at']);

        file_put_contents($this->dir . '/bad.json', '{nope');
        $this->assertSame(Command::FAILURE, $this->tester()->execute(['action' => 'confirm', 'files' => [$this->dir . '/bad.json']]));
        $this->assertSame(Command::FAILURE, $this->tester()->execute(['action' => 'confirm']));
    }

    public function testStatusFailsWhileSomethingBlocksTheRouter(): void
    {
        $this->db->addLegacy(['source_id' => '111', 'mail_token' => $this->cipher->encrypt(self::KEY_A), 'mail_key_deployed_at' => '2026-12-01 10:00:00']);
        $this->db->addLegacy(['source_id' => '222']);
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'status']));
        $this->assertStringContainsString('Ready for the router: 1', $tester->getDisplay());
        $this->assertStringContainsString('noKey', $tester->getDisplay());
        $this->assertStringContainsString('oldShipard/222', $tester->getDisplay());

        $tester = $this->tester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'status', '--json' => true]));
        $this->assertSame(['ready' => 1, 'concept' => 0, 'noKey' => 1, 'notDeployed' => 0], json_decode($tester->getDisplay(), true)['counts']);

        $this->db->legacy[2]['docState'] = 90;
        $tester = $this->tester();
        $this->assertSame(Command::SUCCESS, $tester->execute(['action' => 'status']));
        $this->assertStringContainsString('Every live legacy data source would be routed.', $tester->getDisplay());
    }

    public function testUnknownActionAndMissingAddonFail(): void
    {
        $tester = $this->tester();
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'nope']));
        $this->assertStringContainsString("unknown action 'nope'", $tester->getDisplay());

        $tester = $this->tester('hosting.legacy is not active');
        $this->assertSame(Command::FAILURE, $tester->execute(['action' => 'status']));
        $this->assertStringContainsString('hosting.legacy is not active', $tester->getDisplay());
    }
}
