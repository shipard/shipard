<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DatabaseManager;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Process\CapturedProcess;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Module\Imports\Core\Command\RawFetchCommand;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\TargetTables;
use Shipard\Module\Imports\Core\Raw\Load\DumpImporter;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\SnapshotState;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\CallbackFetchProgress;
use Shipard\Module\Imports\Core\Transport\FetchContext;
use Shipard\Module\Imports\Core\Transport\FetchedPackage;
use Shipard\Module\Imports\Core\Transport\FetchProgress;
use Shipard\Module\Imports\Core\Transport\ImportSourceSettings;
use Shipard\Module\Imports\Core\Transport\ImportTransport;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Imports\Core\Transport\Ssh\SshGatewayTransport;
use Shipard\Module\Imports\Core\Transport\Ssh\SshIdentity;
use Shipard\Module\Imports\Core\Transport\TransportCheck;
use Shipard\Module\Imports\Core\Transport\TransportFailed;
use Shipard\Module\Test\ImportConnector\GatewaySourceConnector;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Společný základ testů automatického přenosu bez sshd (#185 D49, task U7,
 * U11): přenos `sshGateway` pouští místo `ssh` obal, který zahodí volby
 * a alias a spustí **skutečnou bránu** `scripts/raw-pack/shpd-raw-export.py`
 * se `SSH_ORIGINAL_COMMAND` — tak, jak ji pouští sshd. Brána má dočasný
 * registr se syntetickou zdrojovou databází a skutečný balič; stažení jde
 * přes `rsync` a `rrsync`.
 *
 * Zdroj dat je kopie konfigurace v dočasném adresáři testu (stejná
 * databáze) — `main.json`, `raw/` i `tmp/` skutečného zdroje dat zůstávají
 * nedotčené.
 */
abstract class RawGatewayTestCase extends RawLayerTestCase
{
    protected const GATEWAY = __DIR__ . '/../../../scripts/raw-pack/shpd-raw-export.py';
    protected const CLIENT = 'shpd-test';
    protected const ALIAS = 'test-remote';

    protected DataSourceConfig $sandbox;
    protected SourceCode $code;
    protected string $work;
    protected string $gatewayConfig;
    protected string $spool;
    protected string $sourceAtt;
    protected string $wrapper;
    protected SshIdentity $identity;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['rsync', 'rrsync', 'python3', 'gzip'] as $tool) {
            if (!self::hasTool([$tool])) {
                $this->markTestSkipped("Automatický přenos potřebuje nástroj {$tool}.");
            }
        }
        if (!self::hasTool(['mariadb-dump', 'mysqldump'])) {
            $this->markTestSkipped('Chybí nástroj na dump (mariadb-dump / mysqldump).');
        }
        $root = dirname(__DIR__, 3);
        ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));

        // Zdroj dat testu: kopie konfigurace, vlastní `raw/` a `tmp/`.
        $this->sandbox = $this->sandboxConfig();
        $this->paths = new RawPaths($this->dsPath);
        $this->code = $this->newSource();

        // Cesty jdou do `rsync -e` a do registru brány — skutečná cesta bez symlinků.
        $this->work = (string) realpath($this->dsPath) . '/gw';
        mkdir($this->work, 0700);
        $this->gatewayConfig = $this->work . '/etc';
        $this->spool = $this->work . '/spool';
        $this->sourceAtt = $this->work . '/source-att';
        mkdir($this->sourceAtt . '/2026/01', 0755, true);
        file_put_contents($this->sourceAtt . '/2026/01/invoice.pdf', str_repeat('x', 1500));
        file_put_contents($this->sourceAtt . '/2026/01/scan s mezerou.jpg', str_repeat('y', 300));
        file_put_contents($this->sourceAtt . '/note.txt', 'note');

        $this->gateway('init', '--user=' . self::currentUser(), '--spool-dir=' . $this->spool);
        $this->registerSource(true);
        $this->gateway('allow', $this->code->code(), self::CLIENT);

        // Obal místo `ssh`: přeskočí volby až po `--`, zahodí alias a pustí
        // bránu jako sshd — požadavek v SSH_ORIGINAL_COMMAND, klient
        // z „řádku authorized_keys“.
        $this->wrapper = $this->work . '/ssh-wrapper';
        file_put_contents(
            $this->wrapper,
            "#!/bin/sh\n"
            . 'while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do shift; done' . "\n"
            . "shift\nshift\n"
            . 'SSH_ORIGINAL_COMMAND="$*" exec python3 -I ' . escapeshellarg((string) realpath(self::GATEWAY))
            . ' serve --client=' . self::CLIENT . ' --config-dir=' . escapeshellarg($this->gatewayConfig) . "\n",
        );
        chmod($this->wrapper, 0755);

        $this->identity = new SshIdentity($this->work . '/ssh');
        mkdir($this->identity->dir(), 0700);
        foreach ([$this->identity->keyFile(), $this->identity->configFile(), $this->identity->knownHostsFile()] as $file) {
            file_put_contents($file, '');
        }

        $this->pair();
    }

    protected function onTearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
        parent::onTearDown();
    }

    // ── Příprava ───────────────────────────────────────────────────────────

    protected static function currentUser(): string
    {
        return (string) (posix_getpwuid(posix_geteuid())['name'] ?? '');
    }

    /** Správní příkaz brány nad dočasným registrem. */
    protected function gateway(string ...$argv): string
    {
        $stdin = null;
        if ($argv[0] === 'source' && $argv[1] === 'set') {
            // Heslo k databázi čte brána ze stdin.
            $stdin = $this->work . '/password';
            file_put_contents($stdin, $this->sourceDatabase()->password() . "\n");
            chmod($stdin, 0600);
        }
        $command = array_merge(['python3', '-I', (string) realpath(self::GATEWAY)], $argv, ['--config-dir=' . $this->gatewayConfig]);
        $process = proc_open($command, [0 => ['file', $stdin ?? '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($process);
        if ($stdin !== null) {
            unlink($stdin);
        }
        $this->assertSame(0, $exit, implode(' ', $argv) . ': ' . $stderr);
        return $stdout;
    }

    /**
     * @param string|null $configRoot kořen konfigurace zdroje (D74)
     * @param list<string> $configFiles soubory, které zdroj smí poskytnout
     */
    protected function registerSource(bool $synthetic, ?string $configRoot = null, array $configFiles = []): void
    {
        $source = $this->sourceDatabase();
        $this->gateway(...array_merge(
            ['source', 'set', $this->code->code(), '--engine=mysql', '--database=' . $source->name, '--db-user=' . $source->user,
                '--attachments-dir=' . $this->sourceAtt, '--name=Synthetic shop'],
            $synthetic ? ['--synthetic'] : [],
            $configRoot === null ? [] : ['--config-root=' . $configRoot],
            array_map(static fn (string $path): string => '--config-file=' . $path, $configFiles),
        ));
    }

    protected function pair(): void
    {
        $code = $this->code;
        MainConfigFile::patch(
            $this->dsPath,
            static fn (array $main): array => ImportSourceSettings::withPairing($main, $code, SshGatewayTransport::TYPE, ['remote' => self::ALIAS]),
        );
        $this->sandbox = new DataSourceConfig($this->dsPath);
    }

    protected function transport(): SshGatewayTransport
    {
        return new SshGatewayTransport($this->identity, [$this->wrapper]);
    }


    // ── Co zůstalo ─────────────────────────────────────────────────────────

    /** @return list<string> balíky zdroje ve spoolu brány */
    protected function remotePackages(): array
    {
        $dir = $this->spool . '/' . $this->code->code();
        if (!is_dir($dir)) {
            return [];
        }
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..', '.lock']));
    }

    protected function assertNoLocalPackage(): void
    {
        $this->assertDirectoryDoesNotExist($this->dsPath . '/tmp/raw-fetch', 'stažený balík na serveru nezůstává');
    }

    /** @return list<string> soubory příloh surové vrstvy, relativně */
    protected function localAttachments(): array
    {
        $dir = $this->paths->attDir($this->code);
        $files = [];
        if (is_dir($dir)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $files[] = substr($file->getPathname(), strlen($dir) + 1);
            }
        }
        sort($files);
        return $files;
    }

    // ── Evidence úloh a obnova map (D58, D59, D62) ─────────────────────────

    protected function jobs(): JobLog
    {
        return JobLog::forDataSource($this->db, $this->sandbox);
    }

    /** Zdroj převodu v evidenci — jako po `raw-source set`. */
    protected function registerInTheRegistry(): int
    {
        return (int) $this->registry->createSource($this->code, null)['id'];
    }
}
