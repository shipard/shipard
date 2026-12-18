<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy\Conversion;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Server\DomainsFile;
use Shipard\Module\Hosting\Legacy\Conversion\ConnectionCommands;
use Shipard\Module\Hosting\Legacy\Conversion\SystemGateway;
use Shipard\Module\Imports\Core\Transport\Ssh\SshIdentity;

/**
 * Příkazy propojení se starým serverem (#191 D41): přesný text, tvary
 * hodnot, syntaxe pro bash a **běh v dočasném adresáři** — bloky
 * s přesměrovanými cestami a s náhradou `sudo` (průchozí), `shpd-ds`
 * a skriptů brány. Skutečného `/etc/shipard` ani serverů se test nedotkne.
 */
class ConnectionCommandsTest extends TestCase
{
    private const string FQDN = 'New-1.Example.test';
    private const string CLIENT = 'new-1.example.test';
    private const string DS_ID = 'abcd-efgh-ijkl-mnop';
    private const string ALIAS = 'old-1.example.test';
    private const string SOURCE_ID = '12345678901234';
    private const string CODE = 'oldShipard-12345678901234';

    /** První dvě pole jdou do příkazů, komentář ne. */
    private const string SERVER_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIKeyOfTheNewServer0000000000000000000000/+';
    private const string HOST_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIHostKeyOfTheOldServer00000000000000000/+=';

    private ?string $root = null;

    protected function tearDown(): void
    {
        if ($this->root !== null && is_dir($this->root)) {
            self::removeTree($this->root);
        }
        $this->root = null;
    }

    private static function gateway(array $change = []): SystemGateway
    {
        return SystemGateway::fromArray('oldShipard', $change + [
            'user' => 'shpd',
            'port' => 22,
            'script' => '/usr/lib/shipard/tools/raw-export/shpd-raw-export.py',
            'register' => '/usr/lib/shipard/tools/raw-export/oldshipard-register.py register {sourceId}',
        ]);
    }

    private static function compose(array $change = []): ConnectionCommands
    {
        $values = $change + ['fqdn' => self::FQDN, 'dsId' => self::DS_ID, 'alias' => self::ALIAS, 'sourceId' => self::SOURCE_ID, 'code' => self::CODE];
        return ConnectionCommands::compose(self::gateway(), $values['fqdn'], $values['dsId'], $values['alias'], $values['sourceId'], $values['code']);
    }

    // --- přesný text ------------------------------------------------------

    public function testCommandsForSampleValues(): void
    {
        $commands = self::compose();

        $this->assertTrue($commands->isComplete());
        $this->assertSame([], $commands->invalid);

        $this->assertSame(<<<'BASH'
            cd /opt/shipard/data-sources/abcd-efgh-ijkl-mnop &&
            sudo shpd-ds raw-ssh-key >/dev/null &&
            { sudo grep -qiE '^[[:space:]]*Host[[:space:]]+([^#]*[[:space:]])?old-1\.example\.test([[:space:]]|$)' /etc/shipard/ssh/config 2>/dev/null || printf '\nHost old-1.example.test\n    HostName old-1.example.test\n    User shpd\n    Port 22\n    HostKeyAlias old-1.example.test\n' | sudo tee -a /etc/shipard/ssh/config >/dev/null; } &&
            sudo chown --reference=/etc/shipard/ssh /etc/shipard/ssh/config && sudo chmod 600 /etc/shipard/ssh/config &&
            shpd_key=$(sudo cut -d' ' -f1,2 /etc/shipard/ssh/id_ed25519.pub) &&
            printf '%s\n' 'sudo /usr/lib/shipard/tools/raw-export/shpd-raw-export.py key add new-1.example.test <<'\''SHPD_KEY'\'' && shpd_host_key=$(cut -d'\'' '\'' -f1,2 /etc/ssh/ssh_host_ed25519_key.pub) && printf '\''%s\n'\'' "{ sudo grep -qxF '\''old-1.example.test $shpd_host_key'\'' /etc/shipard/ssh/known_hosts 2>/dev/null || echo '\''old-1.example.test $shpd_host_key'\'' | sudo tee -a /etc/shipard/ssh/known_hosts >/dev/null; } && sudo chown --reference=/etc/shipard/ssh /etc/shipard/ssh/known_hosts && sudo chmod 600 /etc/shipard/ssh/known_hosts"' "$shpd_key" SHPD_KEY
            BASH, $commands->servers);

        $this->assertSame(<<<'BASH'
            sudo /usr/lib/shipard/tools/raw-export/oldshipard-register.py register 12345678901234 &&
            sudo /usr/lib/shipard/tools/raw-export/shpd-raw-export.py allow oldShipard-12345678901234 new-1.example.test &&
            sudo /usr/lib/shipard/tools/raw-export/shpd-raw-export.py check
            BASH, $commands->source);

        $this->assertSame(<<<'BASH'
            cd /opt/shipard/data-sources/abcd-efgh-ijkl-mnop &&
            shpd-ds raw-remote-check old-1.example.test &&
            shpd-ds raw-fetch oldShipard-12345678901234 --dry-run
            BASH, $commands->target);
    }

    public function testGatewayValuesGoIntoTheCommands(): void
    {
        $gateway = self::gateway([
            'user' => 'export',
            'port' => 2222,
            'script' => '/opt/sys/gateway.py',
            'register' => '/opt/sys/register.py register {sourceId} --config-dir=/etc/sys',
        ]);
        $commands = ConnectionCommands::compose($gateway, self::FQDN, self::DS_ID, self::ALIAS, self::SOURCE_ID, self::CODE);

        $this->assertStringContainsString('\n    User export\n    Port 2222\n    HostKeyAlias old-1.example.test\n', (string) $commands->servers);
        $this->assertStringContainsString('sudo /opt/sys/gateway.py key add new-1.example.test <<', (string) $commands->servers);
        $this->assertStringStartsWith("sudo /opt/sys/register.py register 12345678901234 --config-dir=/etc/sys &&\n", (string) $commands->source);
        $this->assertStringContainsString('sudo /opt/sys/gateway.py allow ' . self::CODE . ' ' . self::CLIENT, (string) $commands->source);
    }

    public function testDataSourcesRootIsTheDefaultOfTheCore(): void
    {
        $this->assertStringStartsWith(
            'cd ' . DomainsFile::DEFAULT_DATA_SOURCES_DIR . '/' . self::DS_ID . ' &&',
            (string) self::compose()->target,
        );
    }

    // --- tvary hodnot -----------------------------------------------------

    /** @return iterable<string, array{array<string, string>, list<string>}> */
    public static function invalidValues(): iterable
    {
        yield 'fqdn empty' => [['fqdn' => ''], ['serverFqdn']];
        yield 'fqdn with an underscore' => [['fqdn' => 'new_1.example.test'], ['serverFqdn']];
        yield 'fqdn with a space' => [['fqdn' => 'new-1 example.test'], ['serverFqdn']];
        yield 'fqdn starting with a dot' => [['fqdn' => '.example.test'], ['serverFqdn']];
        yield 'fqdn with a shell character' => [['fqdn' => 'new-1.example.test;id'], ['serverFqdn']];
        yield 'fqdn with a trailing newline' => [['fqdn' => "new-1.example.test\n"], ['serverFqdn']];
        yield 'fqdn too long' => [['fqdn' => str_repeat('a', 64)], ['serverFqdn']];

        yield 'ds id empty' => [['dsId' => ''], ['dsId']];
        yield 'ds id uppercase' => [['dsId' => 'ABCD-efgh-ijkl-mnop'], ['dsId']];
        yield 'ds id with three groups' => [['dsId' => 'abcd-efgh-ijkl'], ['dsId']];
        yield 'ds id with a path' => [['dsId' => '../../etc/passwd-x'], ['dsId']];
        yield 'ds id with a trailing newline' => [['dsId' => "abcd-efgh-ijkl-mnop\n"], ['dsId']];

        yield 'source server empty' => [['alias' => ''], ['sourceServer']];
        yield 'source server with a space' => [['alias' => 'old 1'], ['sourceServer']];
        yield 'source server starting with a dash' => [['alias' => '-oProxyCommand=id'], ['sourceServer']];
        yield 'source server with a quote' => [['alias' => "old-1'"], ['sourceServer']];
        yield 'source server with a substitution' => [['alias' => 'old-$(id)'], ['sourceServer']];
        yield 'source server with a trailing newline' => [['alias' => "old-1\n"], ['sourceServer']];

        // Neplatné ID zdroje dat: kód se s ním neporovnává, hlásí se jen ID.
        yield 'source id empty' => [['sourceId' => ''], ['sourceId']];
        yield 'source id with a space' => [['sourceId' => '123 456'], ['sourceId']];
        yield 'source id with a shell character' => [['sourceId' => '123;id'], ['sourceId']];

        yield 'source code empty' => [['code' => ''], ['sourceCode']];
        yield 'source code without a kind' => [['code' => self::SOURCE_ID], ['sourceCode']];
        yield 'source code with a space' => [['code' => 'oldShipard-123 456'], ['sourceCode']];
        yield 'source code of another data source' => [['code' => 'oldShipard-99999999999999'], ['sourceCode']];
        yield 'source code with a suffix of the id' => [['code' => 'oldShipard-x-' . self::SOURCE_ID], ['sourceCode']];

        yield 'everything at once' => [
            ['fqdn' => '', 'dsId' => 'x', 'alias' => '', 'sourceId' => '', 'code' => ''],
            ['serverFqdn', 'dsId', 'sourceServer', 'sourceId', 'sourceCode'],
        ];
    }

    /**
     * @param array<string, string> $change
     * @param list<string> $invalid
     */
    #[DataProvider('invalidValues')]
    public function testValueOutsideItsShapeGivesNoCommand(array $change, array $invalid): void
    {
        $commands = self::compose($change);

        $this->assertSame($invalid, $commands->invalid);
        $this->assertFalse($commands->isComplete());
        $this->assertNull($commands->servers);
        $this->assertNull($commands->source);
        $this->assertNull($commands->target);
    }

    public function testFqdnIsLoweredIntoTheClientName(): void
    {
        $commands = self::compose(['fqdn' => 'NEW-1.EXAMPLE.TEST']);

        $this->assertStringContainsString(' allow ' . self::CODE . ' ' . self::CLIENT . ' &&', (string) $commands->source);
        $this->assertStringNotContainsString('NEW-1', (string) $commands->servers);
    }

    public function testPathOutsideItsShapeIsAnErrorOfTheCaller(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ConnectionCommands::compose(self::gateway(), self::FQDN, self::DS_ID, self::ALIAS, self::SOURCE_ID, self::CODE, '/opt/data sources');
    }

    /** `hosting.legacy` na `imports.core` nezávisí — tvary a cesty drží shodné tento test. */
    public function testShapesAndPathsMatchTheirOwners(): void
    {
        $gatewaySource = (string) file_get_contents(dirname(__DIR__, 6) . '/scripts/raw-pack/shpd-raw-export.py');
        $this->assertSame(1, preg_match('/^CLIENT_RE = re\.compile\(r"(\^.+)\$"\)$/m', $gatewaySource, $match));
        $this->assertSame('/' . $match[1] . '\z/', ConnectionCommands::CLIENT_PATTERN);

        $this->assertSame(SshIdentity::DEFAULT_DIR, ConnectionCommands::SSH_DIR);
        $this->assertSame(SshIdentity::CONFIG_FILE, ConnectionCommands::SSH_CONFIG_FILE);
        $this->assertSame(SshIdentity::KNOWN_HOSTS_FILE, ConnectionCommands::SSH_KNOWN_HOSTS_FILE);
        $this->assertSame(SshIdentity::PUBLIC_KEY_FILE, ConnectionCommands::SSH_PUBLIC_KEY_FILE);
        // Cesty příkazů projdou i tvarem, který pro adresář identity žádá přenos.
        $this->assertSame(1, preg_match(SshIdentity::SAFE_PATH_PATTERN, ConnectionCommands::SSH_DIR));
    }

    // --- syntaxe ----------------------------------------------------------

    public function testEveryBlockIsValidBash(): void
    {
        $this->requireBash();
        $commands = self::compose();

        foreach (['servers' => $commands->servers, 'source' => $commands->source, 'target' => $commands->target] as $name => $block) {
            $this->assertBashSyntax((string) $block, $name);
        }
    }

    // --- běh v dočasném adresáři ------------------------------------------

    public function testServersBlockRunsTwiceAndItsPrintedCommandsWriteEachLineOnce(): void
    {
        $env = $this->sandbox();
        $commands = $this->sandboxCommands();
        $config = $this->root . '/ssh/config';
        $knownHosts = $this->root . '/ssh/known_hosts';
        $hostBlock = "\nHost old-1.example.test\n    HostName old-1.example.test\n    User shpd\n    Port 22\n    HostKeyAlias old-1.example.test\n";

        // První běh doplní alias do `config` a vypíše příkaz pro starý server.
        $first = $this->bash((string) $commands->servers, $env);
        $this->assertSame(0, $first['exit'], $first['stderr']);
        $this->assertSame($hostBlock, file_get_contents($config));
        $this->assertSame(0600, fileperms($config) & 0777);

        $onSource = $first['stdout'];
        $lines = explode("\n", rtrim($onSource, "\n"));
        $this->assertCount(3, $lines, 'příkaz pro starý server: řádek s here-dokumentem, klíč, oddělovač');
        $this->assertStringStartsWith("sudo {$this->root}/old/gateway.py key add new-1.example.test <<'SHPD_KEY' && ", $lines[0]);
        $this->assertSame(self::SERVER_KEY, $lines[1], 'veřejný klíč bez komentáře');
        $this->assertSame('SHPD_KEY', $lines[2]);
        $this->assertBashSyntax($onSource, 'příkaz pro starý server');

        // Druhý běh nic nezmění a vypíše totéž.
        $second = $this->bash((string) $commands->servers, $env);
        $this->assertSame(0, $second['exit'], $second['stderr']);
        $this->assertSame($hostBlock, file_get_contents($config));
        $this->assertSame($onSource, $second['stdout']);
        // Výstup `raw-ssh-key` je potlačený, příkaz běžel v adresáři zdroje dat.
        $this->assertSame(
            array_fill(0, 2, "shpd-ds {$this->root}/ds/" . self::DS_ID . ' raw-ssh-key'),
            $this->log(),
        );

        // Vypsaný příkaz na starém serveru: klíč do brány na stdin, výstup
        // je příkaz pro nový server.
        $source = $this->bash($onSource, $env);
        $this->assertSame(0, $source['exit'], $source['stderr']);
        $this->assertSame(self::SERVER_KEY . "\n", file_get_contents($this->root . '/gateway.stdin'));
        $this->assertContains('gateway key add new-1.example.test', $this->log());

        $onTarget = $source['stdout'];
        $hostLine = 'old-1.example.test ' . self::HOST_KEY;
        $this->assertSame(
            "{ sudo grep -qxF '{$hostLine}' {$knownHosts} 2>/dev/null || echo '{$hostLine}' | sudo tee -a {$knownHosts} >/dev/null; }"
            . " && sudo chown --reference={$this->root}/ssh {$knownHosts} && sudo chmod 600 {$knownHosts}\n",
            $onTarget,
        );
        $this->assertBashSyntax($onTarget, 'příkaz pro nový server');

        // Vypsaný příkaz na novém serveru zapíše řádek právě jednou.
        foreach ([1, 2] as $run) {
            $target = $this->bash($onTarget, $env);
            $this->assertSame(0, $target['exit'], $target['stderr']);
            $this->assertSame($hostLine . "\n", file_get_contents($knownHosts), "běh {$run}");
        }
        $this->assertSame(0600, fileperms($knownHosts) & 0777);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function existingConfigs(): iterable
    {
        yield 'alias on its own line' => ["Host old-1.example.test\n    HostName 192.0.2.7\n", false];
        yield 'alias among other names' => ["Host other old-1.example.test third\n    User x\n", false];
        yield 'indented keyword in another case' => ["  host\told-1.example.test\n", false];
        yield 'file without a trailing newline' => ['Host old-1.example.test', false];
        yield 'another host' => ["Host old-2.example.test\n    User x\n", true];
        yield 'longer name with the alias as a prefix' => ["Host old-1.example.test.internal\n", true];
        yield 'dot of the alias is literal' => ["Host old-1xexample.test\n", true];
        yield 'alias only in a comment' => ["# Host old-1.example.test\n", true];
        yield 'alias only as a host name' => ["Host legacy\n    HostName old-1.example.test\n", true];
    }

    #[DataProvider('existingConfigs')]
    public function testHostBlockIsAddedOnlyWhenTheAliasIsNotNamed(string $existing, bool $added): void
    {
        $env = $this->sandbox();
        $config = $this->root . '/ssh/config';
        file_put_contents($config, $existing);

        $result = $this->bash((string) $this->sandboxCommands()->servers, $env);

        $this->assertSame(0, $result['exit'], $result['stderr']);
        $content = (string) file_get_contents($config);
        $this->assertStringStartsWith($existing, $content, 'co v souboru bylo, zůstává');
        $this->assertSame($added ? 1 : 0, substr_count($content, "\n    HostKeyAlias old-1.example.test\n"));
        if ($added) {
            $this->assertStringContainsString("\nHost old-1.example.test\n", $content, 'blok začíná na novém řádku');
        } else {
            $this->assertSame($existing, $content);
        }
    }

    public function testMissingKeyGivesNoCommandForTheOtherServer(): void
    {
        $env = $this->sandbox();
        $commands = $this->sandboxCommands();

        // Bez veřejného klíče nového serveru blok skončí chybou a nic nevypíše.
        rename($this->root . '/ssh/id_ed25519.pub', $this->root . '/ssh/id_ed25519.pub.away');
        $servers = $this->bash((string) $commands->servers, $env);
        $this->assertNotSame(0, $servers['exit']);
        $this->assertSame('', $servers['stdout']);
        rename($this->root . '/ssh/id_ed25519.pub.away', $this->root . '/ssh/id_ed25519.pub');

        // Bez klíče hostitele starý server příkaz pro nový server nevypíše.
        $onSource = $this->bash((string) $commands->servers, $env)['stdout'];
        unlink($this->root . '/old/host_key.pub');
        $source = $this->bash($onSource, $env);
        $this->assertNotSame(0, $source['exit']);
        $this->assertSame('', $source['stdout']);
        $this->assertFileDoesNotExist($this->root . '/ssh/known_hosts');
    }

    public function testSourceAndTargetBlocksCallTheirCommandsInOrder(): void
    {
        $env = $this->sandbox();
        $commands = $this->sandboxCommands();

        $source = $this->bash((string) $commands->source, $env);
        $this->assertSame(0, $source['exit'], $source['stderr']);
        $this->assertSame([
            'register register ' . self::SOURCE_ID,
            'gateway allow ' . self::CODE . ' ' . self::CLIENT,
            'gateway check',
        ], $this->log());

        file_put_contents($this->root . '/log', '');
        $target = $this->bash((string) $commands->target, $env);
        $this->assertSame(0, $target['exit'], $target['stderr']);
        $dsDir = $this->root . '/ds/' . self::DS_ID;
        $this->assertSame([
            "shpd-ds {$dsDir} raw-remote-check " . self::ALIAS,
            "shpd-ds {$dsDir} raw-fetch " . self::CODE . ' --dry-run',
        ], $this->log());
    }

    // --- pomocníci --------------------------------------------------------

    private function requireBash(): void
    {
        $probe = @proc_open(['bash', '-c', 'exit 0'], [], $pipes);
        if (!is_resource($probe) || proc_close($probe) !== 0) {
            $this->markTestSkipped('bash is not available');
        }
    }

    /**
     * Dočasný adresář s adresářem zdroje dat, SSH identitou, klíčem hostitele
     * a náhradami příkazů; vrací prostředí pro běh bloků.
     *
     * @return array<string, string>
     */
    private function sandbox(): array
    {
        $this->requireBash();
        $root = rtrim(sys_get_temp_dir(), '/') . '/shpd-connect-' . bin2hex(random_bytes(6));
        if (preg_match(SystemGateway::PATH_PATTERN, $root) !== 1) {
            $this->markTestSkipped("temporary directory '{$root}' cannot go into the commands");
        }
        foreach (['bin', 'ssh', 'old', 'ds/' . self::DS_ID] as $dir) {
            mkdir($root . '/' . $dir, 0700, true);
        }
        $this->root = $root;

        file_put_contents($root . '/log', '');
        file_put_contents($root . '/ssh/id_ed25519.pub', self::SERVER_KEY . " shipard@new-1\n");
        file_put_contents($root . '/old/host_key.pub', self::HOST_KEY . " root@old-1\n");

        // `sudo` je průchozí — prázdná náhrada by `sudo grep … ||` vždy splnila.
        self::script($root . '/bin/sudo', 'exec "$@"');
        // `shpd-ds` píše i na stdout, aby bylo vidět, že ho blok potlačí.
        self::script($root . '/bin/shpd-ds', "echo \"shpd-ds \$(pwd) \$*\" >> {$root}/log\necho 'output of shpd-ds'");
        self::script($root . '/old/gateway.py', "echo \"gateway \$*\" >> {$root}/log\nif [ \"\$1\" = key ]; then cat > {$root}/gateway.stdin; fi");
        self::script($root . '/old/register.py', "echo \"register \$*\" >> {$root}/log");

        // Příkazy míří na linuxové servery (`chown --reference` je z GNU coreutils).
        $probe = $this->bash("chown --reference={$root}/ssh {$root}/log", ['PATH' => (string) getenv('PATH')]);
        if ($probe['exit'] !== 0) {
            $this->markTestSkipped('chown --reference is not available');
        }

        return ['PATH' => $root . '/bin:' . (string) getenv('PATH')];
    }

    private function sandboxCommands(): ConnectionCommands
    {
        $gateway = self::gateway([
            'script' => $this->root . '/old/gateway.py',
            'register' => $this->root . '/old/register.py register {sourceId}',
        ]);
        return ConnectionCommands::compose(
            $gateway,
            self::FQDN,
            self::DS_ID,
            self::ALIAS,
            self::SOURCE_ID,
            self::CODE,
            $this->root . '/ds',
            $this->root . '/ssh',
            $this->root . '/old/host_key.pub',
        );
    }

    /** @return list<string> */
    private function log(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents($this->root . '/log')), static fn (string $line): bool => $line !== ''));
    }

    private static function script(string $path, string $body): void
    {
        file_put_contents($path, "#!/bin/sh\n{$body}\n");
        chmod($path, 0755);
    }

    /**
     * @param array<string, string> $env
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function bash(string $script, array $env, array $argv = ['bash', '-s']): array
    {
        $process = proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, $env);
        $this->assertIsResource($process);
        // Text jde na stdin jako vložení do terminálu.
        fwrite($pipes[0], $script . "\n");
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function assertBashSyntax(string $script, string $what): void
    {
        $result = $this->bash($script, ['PATH' => (string) getenv('PATH')], ['bash', '-n']);
        $this->assertSame(0, $result['exit'], "bash -n ({$what}): {$result['stderr']}");
        $this->assertSame('', $result['stderr'], "bash -n ({$what})");
    }

    private static function removeTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) && !is_link($path) ? self::removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
