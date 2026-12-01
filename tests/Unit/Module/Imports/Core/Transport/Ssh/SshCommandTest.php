<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Transport\Ssh;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Process\CapturedProcess;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\Ssh\GatewayClient;
use Shipard\Module\Imports\Core\Transport\Ssh\SshCommand;
use Shipard\Module\Imports\Core\Transport\Ssh\SshIdentity;

/**
 * Sestavení argv `ssh` a `rsync` (#185 D55, task U5, U6): bez shellu, volby
 * z příkazové řádky přebíjejí ruční `config`, alias a slova požadavku mají
 * pevný tvar.
 */
class SshCommandTest extends TestCase
{
    private const PACKAGE = '20261201T101500Z-3fa9c1';

    private static function code(): SourceCode
    {
        return SourceCode::parse('oldShipard-11111111111111');
    }

    public function testArgvIsTheDocumentedCall(): void
    {
        $ssh = new SshCommand(new SshIdentity());

        $this->assertSame(
            [
                'ssh',
                '-F', '/etc/shipard/ssh/config',
                '-o', 'BatchMode=yes',
                '-o', 'StrictHostKeyChecking=yes',
                '-o', 'IdentitiesOnly=yes',
                '-o', 'IdentityFile=/etc/shipard/ssh/id_ed25519',
                '-o', 'UserKnownHostsFile=/etc/shipard/ssh/known_hosts',
                '-o', 'UpdateHostKeys=no',
                '-o', 'ServerAliveInterval=30',
                '-o', 'ServerAliveCountMax=4',
                '-o', 'ConnectTimeout=20',
                '--',
                'old-1', 'pack', 'oldShipard-11111111111111',
            ],
            $ssh->argv('old-1', ['pack', 'oldShipard-11111111111111']),
        );
    }

    public function testOptionsThatConfigMustNotLoosenComeFromTheCommandLine(): void
    {
        // `ssh` bere první výskyt volby a příkazová řádka se čte před
        // `config` — co je tady, ruční konfigurace nepovolí.
        $argv = (new SshCommand(new SshIdentity('/srv/ssh')))->argv('old-1', ['hello']);
        $options = [];
        foreach ($argv as $index => $word) {
            if ($word === '-o') {
                [$name, $value] = explode('=', $argv[$index + 1], 2);
                $options[$name] = $value;
            }
        }

        $this->assertSame('yes', $options['BatchMode']);
        $this->assertSame('yes', $options['StrictHostKeyChecking']);
        $this->assertSame('yes', $options['IdentitiesOnly']);
        $this->assertSame('/srv/ssh/id_ed25519', $options['IdentityFile']);
        $this->assertSame('/srv/ssh/known_hosts', $options['UserKnownHostsFile']);
        $this->assertSame('no', $options['UpdateHostKeys']);
        $this->assertSame('/srv/ssh/config', $argv[array_search('-F', $argv, true) + 1]);

        // Alias je až za `--`: ani jméno začínající pomlčkou by nebylo volbou.
        $separator = array_search('--', $argv, true);
        $this->assertSame(['old-1', 'hello'], array_slice($argv, $separator + 1));
    }

    public function testRealSshLetsTheCommandLineBeatAWeakerConfig(): void
    {
        $which = CapturedProcess::run(['ssh', '-V'], null, 10.0);
        if ($which['exitCode'] !== 0) {
            $this->markTestSkipped('Chybí ssh.');
        }
        $dir = sys_get_temp_dir() . '/shpd_sshcfg_' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            // Ruční konfigurace, která by pojistky povolila.
            file_put_contents($dir . '/config', implode("\n", [
                'Host old-1',
                '    HostName source.example.test',
                '    User shpd',
                '    Port 2222',
                '    BatchMode no',
                '    StrictHostKeyChecking no',
                '    IdentitiesOnly no',
                '    IdentityFile /home/someone/.ssh/id_rsa',
                '    UserKnownHostsFile /dev/null',
                '    UpdateHostKeys yes',
                '',
            ]));
            chmod($dir . '/config', 0600);

            // `ssh -G` jen vypíše výslednou konfiguraci, nikam se nepřipojuje.
            $argv = (new SshCommand(new SshIdentity($dir)))->argv('old-1', ['hello']);
            array_splice($argv, 1, 0, ['-G']);
            $result = CapturedProcess::run(array_slice($argv, 0, -1), null, 20.0);
            $this->assertSame(0, $result['exitCode'], $result['stderr']);

            $effective = [];
            foreach (explode("\n", strtolower($result['stdout'])) as $line) {
                [$name, $value] = array_pad(explode(' ', $line, 2), 2, '');
                $effective[$name][] = $value;
            }
            // Co je na příkazové řádce, `config` nepřebije…
            $this->assertSame(['yes'], $effective['batchmode']);
            $this->assertSame(['true'], $effective['stricthostkeychecking']);
            $this->assertSame(['yes'], $effective['identitiesonly']);
            $this->assertSame([strtolower($dir) . '/known_hosts'], $effective['userknownhostsfile']);
            $this->assertSame(['false'], $effective['updatehostkeys']);
            $this->assertSame(strtolower($dir) . '/id_ed25519', $effective['identityfile'][0], 'klíč serveru je první');
            // …a zbytek (kde zdroj bydlí) z něj přichází.
            $this->assertSame(['source.example.test'], $effective['hostname']);
            $this->assertSame(['shpd'], $effective['user']);
            $this->assertSame(['2222'], $effective['port']);
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testAliasHasAFixedShape(): void
    {
        $ssh = new SshCommand(new SshIdentity());
        foreach (['old-1', 'a', 'Old_Server.example-2', str_repeat('a', 63)] as $alias) {
            $this->assertTrue(SshCommand::isAlias($alias), $alias);
            $this->assertContains($alias, $ssh->argv($alias, ['hello']));
        }
        foreach (['', '-oProxyCommand=id', '.hidden', 'user@host', 'a b', 'host:22', 'a/b', "a\nb", "old-1\n", 'ö', str_repeat('a', 64)] as $alias) {
            $this->assertFalse(SshCommand::isAlias($alias), $alias);
            try {
                $ssh->argv($alias, ['hello']);
                $this->fail($alias);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('is not valid', $e->getMessage());
            }
        }
    }

    public function testRequestWordsCannotCarryShellSyntax(): void
    {
        $ssh = new SshCommand(new SshIdentity());
        foreach ([[], ['pack', 'a b'], ['pack', 'x;id'], ['pack', '$(id)'], ['pack', 'a/b'], ['pack', ''], ['pack', "x\ny"], ['pack', "x\n"]] as $operation) {
            try {
                $ssh->argv('old-1', $operation);
                $this->fail(json_encode($operation));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('gateway request', $e->getMessage());
            }
        }
    }

    public function testIdentityDirectoryAndPrefixMustBeSafeForRsync(): void
    {
        foreach (['relative/dir', '/etc/shipard/my ssh', '/etc/"x"', "/etc/ssh\n", ''] as $dir) {
            try {
                new SshIdentity($dir);
                $this->fail($dir);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('must be an absolute path', $e->getMessage());
            }
        }
        $this->assertSame('/srv/ssh', (new SshIdentity('/srv/ssh/'))->dir());

        foreach ([[], ['ssh wrapper'], ['ssh', '-o x'], ["ssh'"]] as $prefix) {
            try {
                new SshCommand(new SshIdentity(), $prefix);
                $this->fail(json_encode($prefix));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('ssh command', $e->getMessage());
            }
        }
    }

    public function testRemoteShellForRsyncIsTheSameCallWithoutTheAlias(): void
    {
        $ssh = new SshCommand(new SshIdentity('/srv/ssh'), ['/usr/bin/ssh']);
        $shell = $ssh->remoteShell();

        // `rsync` dělí řetězec na mezerách — rozdělením vznikne přesně argv bez aliasu.
        $this->assertSame($ssh->base(), explode(' ', $shell));
        $this->assertStringStartsWith('/usr/bin/ssh -F /srv/ssh/config -o BatchMode=yes ', $shell);
        $this->assertStringEndsWith(' --', $shell);
        $this->assertStringNotContainsString('"', $shell);
        $this->assertStringNotContainsString("'", $shell);
    }

    public function testPackageDownloadArgv(): void
    {
        $client = new GatewayClient(new SshCommand(new SshIdentity()));
        $argv = $client->packageArgv('old-1', self::code(), self::PACKAGE, '/opt/ds/tmp/raw-fetch/x/' . self::PACKAGE);

        $this->assertSame(
            [
                'rsync', '-a', '--info=progress2', '--partial-dir=.rsync-partial', '--timeout=600',
                '-e', $client->ssh()->remoteShell(),
                'old-1:pkg/oldShipard-11111111111111/' . self::PACKAGE . '/',
                '/opt/ds/tmp/raw-fetch/x/' . self::PACKAGE . '/',
            ],
            $argv,
        );
    }

    public function testAttachmentsDownloadArgvNeverDeletesOrWritesInPlace(): void
    {
        $client = new GatewayClient(new SshCommand(new SshIdentity()));
        $argv = $client->attachmentsArgv('old-1', self::code(), '/opt/ds/raw/oldShipard-11111111111111/att');

        $this->assertSame(
            [
                'rsync', '-a', '--safe-links', '--info=progress2', '--no-inc-recursive', '--partial-dir=.rsync-partial', '--timeout=600',
                '-e', $client->ssh()->remoteShell(),
                'old-1:att/oldShipard-11111111111111/',
                '/opt/ds/raw/oldShipard-11111111111111/att/',
            ],
            $argv,
        );
        foreach ($argv as $word) {
            $this->assertStringNotContainsString('--inplace', $word);
            $this->assertStringNotContainsString('--delete', $word);
        }

        // Pod rootem dostanou soubory vlastníka zdroje dat.
        $chowned = $client->attachmentsArgv('old-1', self::code(), '/opt/ds/raw/x/att/', 'shipard:shipard');
        $this->assertContains('--chown=shipard:shipard', $chowned);
        $this->assertSame('/opt/ds/raw/x/att/', end($chowned));
    }

    public function testDownloadArgvRefusesUnsafeValues(): void
    {
        $client = new GatewayClient(new SshCommand(new SshIdentity()));
        foreach ([
            static fn () => $client->packageArgv('-bad', self::code(), self::PACKAGE, '/tmp/x'),
            static fn () => $client->packageArgv('old-1', self::code(), '../../etc', '/tmp/x'),
            static fn () => $client->packageArgv('old-1', self::code(), '20261201T101500Z-3FA9C1', '/tmp/x'),
            static fn () => $client->packageArgv('old-1', self::code(), self::PACKAGE . "\n", '/tmp/x'),
            static fn () => $client->packageArgv('old-1', self::code(), self::PACKAGE, 'relative/dir'),
            static fn () => $client->attachmentsArgv('old-1', self::code(), '/tmp/x', 'root:root --delete'),
            static fn () => $client->attachmentsArgv('old 1', self::code(), '/tmp/x'),
        ] as $index => $call) {
            try {
                $call();
                $this->fail('case ' . $index);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
