<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Command;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Process\SystemPath;
use Shipard\Module\Imports\Core\Command\RawRemoteCheckCommand;
use Shipard\Module\Imports\Core\Command\RawSshKeyCommand;
use Shipard\Module\Imports\Core\Transport\Ssh\GatewayClient;
use Shipard\Module\Imports\Core\Transport\Ssh\SshIdentity;
use Shipard\Tests\Unit\Module\Imports\Core\Transport\Ssh\FakeGateway;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `shpd-ds raw-ssh-key` a `raw-remote-check` (#185 D55, task U5): klíč
 * serveru vzniká jednou a nikdy se nepřepíše; kontrola spojení vypíše, co
 * brána o tomto serveru ví.
 */
class RawSshCommandsTest extends TestCase
{
    private string $dir;
    private DataSourceConfig $config;
    private FakeGateway $gateway;
    private string|false $previousErrorLog = false;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/shpd_rawssh_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/ds/config', 0750, true);
        file_put_contents($this->dir . '/ds/config/main.json', json_encode([
            'id' => 'abcd-efgh-ijkl-mnop', 'name' => 'Test', 'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh', 'created' => '2026-12-01T10:00:00+01:00',
        ]));
        $this->config = new DataSourceConfig($this->dir . '/ds');
        $this->gateway = new FakeGateway();
        // Záznam o vyrobeném klíči do dočasného souboru, ne na výstup testů.
        $this->previousErrorLog = ini_set('error_log', $this->dir . '/php-error.log');
        ErrorLogger::setLogPath($this->dir . '/shipard.log');
    }

    protected function tearDown(): void
    {
        ErrorLogger::setLogPath(null);
        if ($this->previousErrorLog !== false) {
            ini_set('error_log', $this->previousErrorLog);
        }
        $this->gateway->remove();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private static function hasTool(string $name): bool
    {
        return SystemPath::findTool($name) !== null;
    }

    /** @return array{int, string} */
    private function runKey(SshIdentity $identity, string $host = 'Shpd-Dev-1'): array
    {
        $command = new class ($this->config, $identity, $host) extends RawSshKeyCommand {
            public function __construct(DataSourceConfig $config, private readonly SshIdentity $testIdentity, private readonly string $testHost)
            {
                parent::__construct($config);
            }

            protected function identity(): SshIdentity
            {
                return $this->testIdentity;
            }

            protected function hostName(): string
            {
                return $this->testHost;
            }

            protected function configureLogging(DataSourceConfig $config, string $context): void
            {
            }
        };
        $tester = new CommandTester($command);
        return [$tester->execute([]), $tester->getDisplay()];
    }

    /** @return array{int, string} */
    private function runCheck(GatewayClient $client, string $alias): array
    {
        $command = new class ($this->config, $client) extends RawRemoteCheckCommand {
            public function __construct(DataSourceConfig $config, private readonly GatewayClient $testGateway)
            {
                parent::__construct($config);
            }

            protected function gateway(): GatewayClient
            {
                return $this->testGateway;
            }
        };
        $tester = new CommandTester($command);
        return [$tester->execute(['alias' => $alias]), $tester->getDisplay()];
    }

    // ── raw-ssh-key ────────────────────────────────────────────────────────

    public function testKeyIsCreatedOnceAndNeverOverwritten(): void
    {
        if (!self::hasTool('ssh-keygen')) {
            $this->markTestSkipped('Chybí ssh-keygen.');
        }
        $identity = new SshIdentity($this->dir . '/etc/ssh');
        mkdir($this->dir . '/etc');

        [$exit, $display] = $this->runKey($identity);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Created the SSH key of this server', $display);

        // Adresář a soukromý klíč jen pro vlastníka, klíč bez hesla, typ ed25519.
        $this->assertSame(0700, fileperms($identity->dir()) & 0777);
        $this->assertSame(0600, fileperms($identity->keyFile()) & 0777);
        $this->assertSame(0644, fileperms($identity->publicKeyFile()) & 0777);
        $public = trim((string) file_get_contents($identity->publicKeyFile()));
        $this->assertMatchesRegularExpression('#^ssh-ed25519 [A-Za-z0-9+/=]+ shipard@Shpd-Dev-1$#', $public);
        $this->assertStringContainsString($public, $display);

        // Návod pro zdrojový server jmenuje klienta = jméno tohoto serveru.
        $this->assertStringContainsString('shpd-raw-export.py key add shpd-dev-1', $display);
        $this->assertStringContainsString('shpd-raw-export.py allow <source code> shpd-dev-1', $display);
        // config a known_hosts píše člověk — příkaz řekne, že chybí.
        $this->assertStringContainsString($identity->configFile() . ' is missing', $display);
        $this->assertStringContainsString($identity->knownHostsFile() . ' is missing', $display);
        $this->assertStringContainsString('shpd-ds raw-remote-check <alias>', $display);

        $private = file_get_contents($identity->keyFile());
        [$exit, $display] = $this->runKey($identity, 'other-host');
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('exists in ' . $identity->dir() . '/ — left as it is', $display);
        $this->assertStringContainsString($public, $display);
        $this->assertSame($private, file_get_contents($identity->keyFile()));
        $this->assertSame($public, trim((string) file_get_contents($identity->publicKeyFile())));
    }

    public function testLonelyPublicKeyIsNotOverwritten(): void
    {
        $identity = new SshIdentity($this->dir . '/etc/ssh');
        mkdir($identity->dir(), 0700, true);
        file_put_contents($identity->publicKeyFile(), "ssh-ed25519 AAAA old\n");

        [$exit, $display] = $this->runKey($identity);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('exists without its private key', $display);
        $this->assertSame("ssh-ed25519 AAAA old\n", file_get_contents($identity->publicKeyFile()));
        $this->assertFileDoesNotExist($identity->keyFile());
    }

    public function testDirectoryThatCannotBeCreatedAsksForRoot(): void
    {
        // Rodič adresáře identity neexistuje — jako /etc/shipard bez práv.
        $identity = new SshIdentity($this->dir . '/missing/etc/ssh');

        [$exit, $display] = $this->runKey($identity);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('run the command as root: sudo shpd-ds raw-ssh-key', $display);
        $this->assertDirectoryDoesNotExist($identity->dir());
    }

    public function testHostNameThatIsNotAClientNameLeavesAPlaceholder(): void
    {
        $identity = new SshIdentity($this->dir . '/etc/ssh');
        mkdir($identity->dir(), 0700, true);
        file_put_contents($identity->keyFile(), 'private');
        file_put_contents($identity->publicKeyFile(), "ssh-ed25519 AAAA shipard@x\n");

        [$exit, $display] = $this->runKey($identity, '-odd_host name-');
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('shpd-raw-export.py key add <client>', $display);
    }

    // ── raw-remote-check ───────────────────────────────────────────────────

    public function testCheckPrintsWhatTheGatewayKnows(): void
    {
        $client = $this->gateway->client('echo \'{"protocol": "shpd.raw.gateway.v1", "gateway": "1.0.0", "packers": {"mysql": "1.0.0"},'
            . ' "client": "shpd-dev-1", "sources": [{"code": "oldShipard-11111111111111", "name": "Shop <b>", "synthetic": false, "hasAttachments": true,'
            . ' "configFiles": ["config/appOptions.core.json", "config/<i>.json"]},'
            . ' {"code": "testSystem-1", "name": null, "synthetic": true, "hasAttachments": false}]}\'');

        [$exit, $display] = $this->runCheck($client, 'old-1');
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Gateway on old-1:', $display);
        $this->assertStringContainsString('Protocol: shpd.raw.gateway.v1', $display);
        $this->assertStringContainsString('Gateway:  1.0.0', $display);
        $this->assertStringContainsString('Packer:   mysql 1.0.0', $display);
        $this->assertStringContainsString('Client:   shpd-dev-1', $display);
        // Text ze zdrojového serveru se nevykládá jako formátování výstupu.
        // U zdroje konfigurační soubory, které smí poskytnout.
        $this->assertStringContainsString(
            'oldShipard-11111111111111 — Shop <b> (with attachments, config files: config/appOptions.core.json, config/<i>.json)',
            $display,
        );
        $this->assertStringContainsString('testSystem-1 (synthetic, no attachments)', $display);
    }

    public function testCheckWithoutAllowedSourcesSaysWhatToDo(): void
    {
        $client = $this->gateway->client('echo \'{"protocol": "shpd.raw.gateway.v1", "gateway": "1.0.0", "packers": {"mysql": null}, "client": "shpd-dev-1", "sources": []}\'');

        [$exit, $display] = $this->runCheck($client, 'old-1');
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Packer:   mysql missing or not answering', $display);
        $this->assertStringContainsString('shpd-raw-export allow <source code> shpd-dev-1', $display);
    }

    public function testCheckFailsOnAnotherProtocolConnectionErrorAndBadAlias(): void
    {
        $other = $this->gateway->client('echo \'{"protocol": "shpd.raw.gateway.v2", "gateway": "2.0.0", "client": "x", "sources": []}\'');
        [$exit, $display] = $this->runCheck($other, 'old-1');
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("speaks protocol 'shpd.raw.gateway.v2'", $display);

        $down = $this->gateway->client("echo 'ssh: connect to host old port 22: Connection refused' >&2; exit 255");
        [$exit, $display] = $this->runCheck($down, 'old-1');
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("Cannot connect to 'old-1': ssh: connect to host old port 22: Connection refused", $display);

        $calls = count($this->gateway->calls());
        [$exit, $display] = $this->runCheck($down, '-oProxyCommand=id');
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('The alias must be a name from the ssh config', $display);
        $this->assertCount($calls, $this->gateway->calls(), 'neplatný alias se nikam neposílá');
    }

    public function testCheckNeedsTheIdentityOfTheServer(): void
    {
        $client = $this->gateway->client('echo should-not-run; exit 9');
        unlink($this->gateway->identity->keyFile());
        unlink($this->gateway->identity->knownHostsFile());

        [$exit, $display] = $this->runCheck($client, 'old-1');
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('The SSH identity of this server is not complete', $display);
        $this->assertStringContainsString('create it with shpd-ds raw-ssh-key', $display);
        $this->assertStringContainsString('known_hosts is missing', $display);
        $this->assertSame([], $this->gateway->calls());
    }
}
