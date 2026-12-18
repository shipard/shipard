<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DatabaseManager;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Imports\Core\Command\RawSourceCommand;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Transport\ImportTransports;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\TestTransport;

/**
 * `shpd-ds raw-source` (#185 D54, task U4): párování se zapisuje jen po
 * kontrole proti nabídce konektoru a registru přenosů, zdroj převodu se
 * založí v evidenci a odebrání párování na evidenci nesahá. `main.json` je
 * kopie v dočasném adresáři testu.
 */
class RawSourceCommandTest extends RawLayerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        ModuleClassLoader::register(new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']));
    }

    protected function onTearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
        parent::onTearDown();
    }

    /**
     * @param array<string, mixed> $input
     * @return array{int, string}
     */
    private function runSource(array $input): array
    {
        $command = new class ($this->sandboxConfig(), $this->db, $this->admin) extends RawSourceCommand {
            public function __construct(DataSourceConfig $config, DataSourceConnection $db, DatabaseManager $admin)
            {
                parent::__construct($config, $db, $admin);
            }

            protected function connectors(DataSourceConfig $config): ImportConnectors
            {
                return new ImportConnectors([TestSystemConnector::KIND => new TestSystemConnector()]);
            }

            protected function transports(DataSourceConfig $config): ImportTransports
            {
                return new ImportTransports([TestTransport::TYPE => new TestTransport()]);
            }

            protected function configureLogging(DataSourceConfig $config, string $context): void
            {
            }
        };
        return $this->runCommand($command, $input);
    }

    public function testSetWritesThePairingAndRegistersTheSource(): void
    {
        $code = $this->newSource();
        $before = $this->sandboxConfig();
        $this->assertNull($before->section('importSources'));

        [$exit, $display] = $this->runSource([
            'action' => 'set', 'code' => $code->code(),
            '--transport' => TestTransport::TYPE, '--setting' => ['remote=old'],
        ]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString("Source {$code} is paired over testTransport", $display);
        $this->assertStringContainsString('remote = old', $display);
        $this->assertStringContainsString('The import source was registered', $display);

        // main.json: jen nová sekce, ostatní klíče beze změny, práva 0600.
        $main = $this->sandboxMain();
        $this->assertSame([$code->code() => ['transport' => TestTransport::TYPE, 'remote' => 'old']], $main['importSources']);
        unset($main['importSources']);
        $this->assertSame(json_decode((string) file_get_contents($this->realDsPath . '/config/main.json'), true), $main);
        $this->assertSame(0600, fileperms($this->dsPath . '/config/main.json') & 0777);

        // Zdroj převodu je v evidenci už před prvním snímkem.
        $source = $this->sourceRow($code);
        $this->assertSame('open', $source['state']);
        $this->assertNull($source['name']);
        $this->assertSame('testSystem', $source['source_kind']);
        $this->assertNull($this->registry->activeSnapshot((int) $source['id']));

        // Totéž párování znovu projde a nic nezmění — agent hostingu krok
        // po pádu opakuje (#191 D37).
        [$exit, $display] = $this->runSource([
            'action' => 'set', 'code' => $code->code(),
            '--transport' => TestTransport::TYPE, '--setting' => ['remote=old'],
        ]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringNotContainsString('was registered', $display);
        $this->assertSame(
            [$code->code() => ['transport' => TestTransport::TYPE, 'remote' => 'old']],
            $this->sandboxMain()['importSources'],
        );

        // Druhé nastavení párování přepíše a zdroj znovu nezakládá.
        [$exit, $display] = $this->runSource([
            'action' => 'set', 'code' => $code->code(),
            '--transport' => TestTransport::TYPE, '--setting' => ['remote=other'],
        ]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringNotContainsString('was registered', $display);
        $this->assertSame(
            [$code->code() => ['transport' => TestTransport::TYPE, 'remote' => 'other']],
            $this->sandboxMain()['importSources'],
        );
    }

    public function testPairingIsRefusedUnlessTheConnectorOffersIt(): void
    {
        $code = $this->newSource();
        $foreign = $this->newSource('otherSystem');

        foreach ([
            [$code->code(), ['--transport' => 'upload'], "does not offer the transport 'upload'"],
            // V nabídce konektoru je, ve zdroji dat registrovaný není.
            [$code->code(), ['--transport' => 'sshGateway', '--setting' => ['remote=old-1']], "transport 'sshGateway' is not registered"],
            [$code->code(), ['--transport' => TestTransport::TYPE, '--setting' => ['remote=OLD']], "setting 'remote' must be lower-case letters"],
            [$code->code(), ['--transport' => TestTransport::TYPE], "setting 'remote' must be lower-case letters"],
            [$foreign->code(), ['--transport' => TestTransport::TYPE, '--setting' => ['remote=old']], "source kind 'otherSystem' has no connector"],
            [$code->code(), ['--transport' => TestTransport::TYPE, '--setting' => ['remote']], '--setting expects <key>=<value>'],
            [$code->code(), ['--transport' => TestTransport::TYPE, '--setting' => ['remote=a', 'remote=b']], "'remote' is given twice"],
            [$code->code(), ['--transport' => TestTransport::TYPE, '--setting' => ['transport=x']], 'is not a valid setting name'],
            [$code->code(), [], 'expects --transport=<type>'],
            ['no dash', ['--transport' => TestTransport::TYPE], 'expected <kind>-<id>'],
        ] as [$argument, $options, $message]) {
            [$exit, $display] = $this->runSource(['action' => 'set', 'code' => $argument] + $options);
            $this->assertSame(1, $exit, $display);
            $this->assertStringContainsString($message, $display);
        }

        // Nic se nezapsalo a žádný zdroj nevznikl.
        $this->assertArrayNotHasKey('importSources', $this->sandboxMain());
        $this->assertNull($this->registry->findSource($code));
        $this->assertNull($this->registry->findSource($foreign));
    }

    public function testSecondOpenSourceIsNotPaired(): void
    {
        $code = $this->newSource();
        $other = $this->newSource();
        $set = fn (string $source): array => $this->runSource([
            'action' => 'set', 'code' => $source,
            '--transport' => TestTransport::TYPE, '--setting' => ['remote=old'],
        ]);
        [$exit, $display] = $set($code->code());
        $this->assertSame(0, $exit, $display);
        $mainBefore = $this->sandboxMain();

        // Párování by založilo druhý otevřený zdroj převodu (#185 D75) — `main.json` se nezapíše.
        [$exit, $display] = $set($other->code());
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("already has an open import source {$code}", $display);
        $this->assertStringContainsString("shpd-ds raw-lock {$code}", $display);
        $this->assertSame($mainBefore, $this->sandboxMain());
        $this->assertNull($this->registry->findSource($other));

        // Otevřený zdroj samotný jde přepárovat; po jeho zamčení vznikne další.
        [$exit, $display] = $set($code->code());
        $this->assertSame(0, $exit, $display);
        $this->lockSource($code);
        [$exit, $display] = $set($other->code());
        $this->assertSame(0, $exit, $display);
        $this->assertSame('open', $this->sourceRow($other)['state']);
    }

    public function testLockedSourceIsNotPaired(): void
    {
        $code = $this->newSource();
        $source = $this->registry->createSource($code, 'Locked');
        $this->registry->lockSource((int) $source['id'], 'test');

        [$exit, $display] = $this->runSource([
            'action' => 'set', 'code' => $code->code(),
            '--transport' => TestTransport::TYPE, '--setting' => ['remote=old'],
        ]);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("Source {$code} is locked", $display);
        $this->assertArrayNotHasKey('importSources', $this->sandboxMain());
    }

    public function testUnsetRemovesOnlyThePairing(): void
    {
        $code = $this->newSource();
        $other = $this->newSource();
        foreach ([$code, $other] as $source) {
            [$exit, $display] = $this->runSource([
                'action' => 'set', 'code' => $source->code(),
                '--transport' => TestTransport::TYPE, '--setting' => ['remote=old'],
            ]);
            $this->assertSame(0, $exit, $display);
            // Druhý zdroj vznikne, až je první zamčený (D75).
            if ($source === $code) {
                $this->lockSource($code);
            }
        }
        $this->reopenSource($code);

        [$exit, $display] = $this->runSource(['action' => 'unset', 'code' => $code->code()]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString("Source {$code} is no longer paired", $display);
        $this->assertSame([$other->code()], array_keys($this->sandboxMain()['importSources']));
        // Evidence zůstává.
        $this->assertSame('open', $this->sourceRow($code)['state']);

        [$exit, $display] = $this->runSource(['action' => 'unset', 'code' => $code->code()]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('is not paired. No changes made.', $display);

        // Poslední párování pryč = sekce zmizí.
        [$exit] = $this->runSource(['action' => 'unset', 'code' => $other->code()]);
        $this->assertSame(0, $exit);
        $this->assertArrayNotHasKey('importSources', $this->sandboxMain());
    }

    public function testListShowsPairingsOffersAndProblems(): void
    {
        $paired = $this->newSource();
        $manual = $this->newSource();
        $broken = $this->newSource();
        $this->registry->createSource($manual, 'Loaded by hand');
        // Druhý zdroj vznikne, až je první zamčený (D75).
        $this->lockSource($manual);
        [$exit, $display] = $this->runSource([
            'action' => 'set', 'code' => $paired->code(),
            '--transport' => TestTransport::TYPE, '--setting' => ['remote=old'],
        ]);
        $this->assertSame(0, $exit, $display);
        $this->reopenSource($manual);

        // Ruční zásah do main.json: přenos, který ve zdroji dat není, a položka bez tvaru.
        $main = $this->sandboxMain();
        $main['importSources'][$broken->code()] = ['transport' => 'upload'];
        $main['importSources']['not a code'] = 'x';
        file_put_contents($this->dsPath . '/config/main.json', json_encode($main));

        [$exit, $display] = $this->runSource(['action' => 'list', '--json' => true]);
        $this->assertSame(0, $exit, $display);
        $data = json_decode($display, true, 512, JSON_THROW_ON_ERROR);
        $byCode = array_column($data['sources'], null, 'code');

        $this->assertSame(TestTransport::TYPE, $byCode[$paired->code()]['transport']);
        $this->assertSame(['remote' => 'old'], $byCode[$paired->code()]['settings']);
        $this->assertSame(['sshGateway', TestTransport::TYPE], $byCode[$paired->code()]['offers']);
        $this->assertSame(['state' => 'open', 'activeSnapshot' => null], $byCode[$paired->code()]['source']);
        $this->assertSame([], $byCode[$paired->code()]['problems']);

        // Zdroj evidence bez párování.
        $this->assertNull($byCode[$manual->code()]['transport']);
        $this->assertSame([], $byCode[$manual->code()]['problems']);

        // Párování, které přenos nezná, a zdroj bez řádku evidence.
        $this->assertNull($byCode[$broken->code()]['source']);
        $this->assertCount(2, $byCode[$broken->code()]['problems']);
        $this->assertSame(['the pairing must be an object {transport, …settings}', "Invalid source code 'not a code': expected <kind>-<id>"], array_reverse($data['invalid']['not a code']));

        [$exit, $display] = $this->runSource(['action' => 'list']);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString("Transport: testTransport", $display);
        $this->assertStringContainsString('remote = old', $display);
        $this->assertStringContainsString('Connector: offers sshGateway, testTransport', $display);
        $this->assertStringContainsString('Source:    open, no active snapshot', $display);
        $this->assertStringContainsString('not paired — snapshots are loaded by hand', $display);
        $this->assertStringContainsString("Problem: transport 'upload' is not registered", $display);
        $this->assertStringContainsString("Invalid item of importSources in config/main.json 'not a code'", $display);
    }

    public function testUnknownActionAndMissingCodeAreErrors(): void
    {
        [$exit, $display] = $this->runSource(['action' => 'show']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString("Unknown action 'show'", $display);

        [$exit, $display] = $this->runSource(['action' => 'unset']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('expects the source code', $display);
    }
}
