<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Transport\Ssh;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\Ssh\GatewayClient;
use Shipard\Module\Imports\Core\Transport\Ssh\GatewayHello;
use Shipard\Module\Imports\Core\Transport\Ssh\RelayedProcess;
use Shipard\Module\Imports\Core\Transport\TransportFailed;

/**
 * Klient brány proti náhradě `ssh` (#185 D52, task U6): odpovědi operací,
 * profil na stdin, stderr jako průběh a chyby podle exit kódu brány.
 */
class GatewayClientTest extends TestCase
{
    private FakeGateway $gateway;

    protected function setUp(): void
    {
        $this->gateway = new FakeGateway();
    }

    protected function tearDown(): void
    {
        $this->gateway->remove();
    }

    private static function code(): SourceCode
    {
        return SourceCode::parse('oldShipard-11111111111111');
    }

    private const HELLO = '{"protocol": "shpd.raw.gateway.v1", "gateway": "1.0.0", "packers": {"mysql": "1.0.0", "pgsql": null},'
        . ' "client": "shpd-dev-1", "sources": [{"code": "oldShipard-11111111111111", "name": "Shop", "synthetic": false, "hasAttachments": true,'
        . ' "configFiles": ["config/appOptions.core.json", "../config.json", 5, "config/modules.json", "config/modules.json", "/etc/passwd", ""]},'
        . ' {"code": "testSystem-1", "name": null, "synthetic": true, "hasAttachments": false},'
        . ' {"code": "testSystem-3", "name": null, "synthetic": true, "hasAttachments": false, "configFiles": "config/app.json"}]}';

    public function testHelloIsParsed(): void
    {
        $client = $this->gateway->client("[ \"\$*\" = hello ] || exit 2\necho '" . self::HELLO . "'");
        $hello = $client->hello('old-1');

        $this->assertTrue($hello->speaksProtocol());
        $this->assertSame('1.0.0', $hello->gateway);
        $this->assertSame(['mysql' => '1.0.0', 'pgsql' => null], $hello->packers);
        $this->assertSame('shpd-dev-1', $hello->client);
        $this->assertSame(
            // Položka, která není platná cesta, se ignoruje; každá cesta jednou.
            ['code' => 'oldShipard-11111111111111', 'name' => 'Shop', 'synthetic' => false, 'hasAttachments' => true,
                'configFiles' => ['config/appOptions.core.json', 'config/modules.json']],
            $hello->source(self::code()),
        );
        // Brána 1.0.0 `configFiles` nehlásí — zdroj žádné soubory neposkytuje.
        $this->assertSame(
            ['code' => 'testSystem-1', 'name' => null, 'synthetic' => true, 'hasAttachments' => false, 'configFiles' => []],
            $hello->source(SourceCode::parse('testSystem-1')),
        );
        $this->assertSame([], $hello->source(SourceCode::parse('testSystem-3'))['configFiles'], 'seznam, ne řetězec');
        $this->assertNull($hello->source(SourceCode::parse('testSystem-2')));

        // Volání neslo volby identity a alias až za `--`.
        $call = $this->gateway->calls()[0];
        $this->assertStringContainsString('-o BatchMode=yes', $call);
        $this->assertStringContainsString('-o StrictHostKeyChecking=yes', $call);
        $this->assertStringContainsString('-F ' . $this->gateway->identity->configFile(), $call);
        $this->assertStringEndsWith('-- old-1 hello', $call);
    }

    public function testHelloOfAnotherShapeIsNotTrusted(): void
    {
        foreach (['not json', '[]', '{"gateway": "1.0.0"}', ''] as $answer) {
            $client = $this->gateway->client('printf %s ' . escapeshellarg($answer));
            try {
                $client->hello('old-1');
                $this->fail($answer);
            } catch (TransportFailed $e) {
                $this->assertStringContainsString('not its JSON answer', $e->getMessage());
            }
        }
    }

    public function testTextOfTheSourceServerLosesControlCharacters(): void
    {
        $hello = GatewayHello::fromJson(json_encode([
            'protocol' => "shpd.raw.gateway.v1",
            'gateway' => "1.0\e[31m.0",
            'client' => "dev\n-1",
            'packers' => ['mysql' => "1.0\x07"],
            'sources' => [['code' => 'testSystem-1', 'name' => "Sh\e[0mop\r\n"], 'broken', ['name' => 'no code']],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame('1.0[31m.0', $hello->gateway);
        $this->assertSame('dev-1', $hello->client);
        $this->assertSame(['mysql' => '1.0'], $hello->packers);
        $this->assertSame(['testSystem-1'], array_keys($hello->sources));
        $this->assertSame('Sh[0mop', $hello->sources['testSystem-1']['name']);
        $this->assertFalse($hello->sources['testSystem-1']['hasAttachments']);
    }

    public function testAnotherProtocolIsRecognised(): void
    {
        $this->assertFalse(GatewayHello::fromJson('{"protocol": "shpd.raw.gateway.v2"}')->speaksProtocol());
        $this->assertSame(GatewayClient::PROTOCOL, 'shpd.raw.gateway.v1');
    }

    public function testPackSendsTheProfileAndRelaysProgress(): void
    {
        $profile = $this->gateway->dir . '/profile.json';
        file_put_contents($profile, '{"name": "test"}');
        $client = $this->gateway->client(
            'cat > ' . escapeshellarg($this->gateway->dir . '/stdin') . "\n"
            . "echo 'Packing source…' >&2\n"
            . "printf 'WARNING: \\033[31mred\\033[0m\\n\\n' >&2\n"
            . "printf 'no newline at the end' >&2\n"
            . 'echo \'{"package": "20261201T101500Z-3fa9c1", "path": "pkg/x/y/", "files": 3, "bytes": 1234}\'',
        );

        $lines = [];
        $result = $client->pack('old-1', self::code(), $profile, static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        $this->assertSame(['package' => '20261201T101500Z-3fa9c1', 'files' => 3, 'bytes' => 1234], $result);
        $this->assertSame('{"name": "test"}', file_get_contents($this->gateway->dir . '/stdin'));
        // Řídicí znaky cizího výstupu na terminál nejdou, prázdné řádky se vynechají.
        $this->assertSame(['Packing source…', 'WARNING: [31mred[0m', 'no newline at the end'], $lines);
        $this->assertStringEndsWith('-- old-1 pack oldShipard-11111111111111', $this->gateway->calls()[0]);
    }

    public function testPackAnswerWithoutAValidPackageIdIsRefused(): void
    {
        foreach (['{"package": "../../etc"}', '{"files": 3}', 'garbage', '{"package": "20261201T101500Z-3fa9c1\n"}'] as $answer) {
            $client = $this->gateway->client('printf %s ' . escapeshellarg($answer));
            try {
                $client->pack('old-1', self::code(), '/dev/null', static function (): void {
                });
                $this->fail($answer);
            } catch (TransportFailed $e) {
                $this->assertStringContainsString('without a valid package id', $e->getMessage());
            }
        }
    }

    public function testCleanCallsTheGatewayWithTheCodeAndTheId(): void
    {
        $client = $this->gateway->client('echo \'{"package": "20261201T101500Z-3fa9c1", "removed": true}\'');
        $client->clean('old-1', self::code(), '20261201T101500Z-3fa9c1');
        $this->assertStringEndsWith('-- old-1 clean oldShipard-11111111111111 20261201T101500Z-3fa9c1', $this->gateway->calls()[0]);

        $this->expectException(\InvalidArgumentException::class);
        $client->clean('old-1', self::code(), 'not-an-id');
    }

    public function testFailuresSayWhatHappenedAndWhere(): void
    {
        foreach ([
            // Brána: operace selhala.
            ["echo 'Dumping…' >&2; echo 'ERROR: the packer failed (exit 1)' >&2; exit 1", "hello failed on the source server 'old-1': the packer failed (exit 1)"],
            // Brána: neplatný nebo nepovolený požadavek.
            ["echo 'ERROR: source x is not allowed' >&2; exit 2", "the gateway on 'old-1' refused hello: source x is not allowed"],
            // ssh: spojení se nepovedlo — s radou.
            ["echo 'Host key verification failed.' >&2; exit 255", "cannot connect to 'old-1': Host key verification failed. — the host key of the source server is not in known_hosts"],
            ["echo 'shpd@old: Permission denied (publickey).' >&2; exit 255", 'the source server does not know the key of this server'],
            ["echo 'ssh: Could not resolve hostname old-1: Name or service not known' >&2; exit 255", 'the alias is not in the ssh config'],
            ['exit 7', "hello on 'old-1' ended unexpectedly (exit 7)"],
        ] as [$body, $message]) {
            try {
                $this->gateway->client($body)->hello('old-1');
                $this->fail($message);
            } catch (TransportFailed $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testFailedDownloadIsReported(): void
    {
        // `rsync` s náhradou `ssh`, která spojení odmítne.
        $client = $this->gateway->client("echo 'ERROR: package does not exist' >&2; exit 2");
        $target = $this->gateway->dir . '/target';
        mkdir($target);
        if (RelayedProcess::run(['rsync', '--version'])['exitCode'] !== 0) {
            $this->markTestSkipped('Chybí rsync.');
        }
        try {
            $client->downloadPackage('old-1', self::code(), '20261201T101500Z-3fa9c1', $target, static function (): void {
            });
            $this->fail('stažení mělo selhat');
        } catch (TransportFailed $e) {
            $this->assertStringContainsString("the download of the package from 'old-1' failed (exit ", $e->getMessage());
        }
        $this->assertSame([], array_values(array_diff(scandir($target) ?: [], ['.', '..'])));
    }

    // ── RelayedProcess ─────────────────────────────────────────────────────

    public function testProcessRelaysStdoutSplitByCarriageReturns(): void
    {
        // `rsync --info=progress2` přepisuje řádek na místě: stavy odděluje `\r`.
        $parts = [];
        $result = RelayedProcess::run(
            ['sh', '-c', 'printf "  100  10%%  1.00kB/s  0:00:01\\r  200  20%%  1.00kB/s  0:00:01\\r\\n"; printf "tail without end"'],
            null,
            null,
            10.0,
            static function (string $part) use (&$parts): void {
                $parts[] = $part;
            },
        );

        $this->assertSame(0, $result['exitCode']);
        $this->assertSame(['  100  10%  1.00kB/s  0:00:01', '  200  20%  1.00kB/s  0:00:01', 'tail without end'], $parts);
        // Stdout se dál sbírá celý — odpověď brány se z něj čte.
        $this->assertStringContainsString('tail without end', $result['stdout']);
    }

    public function testProcessKeepsStdoutApartFromStderr(): void
    {
        $lines = [];
        $result = RelayedProcess::run(
            ['sh', '-c', 'cat; echo one >&2; echo two >&2; exit 3'],
            __FILE__,
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );

        $this->assertSame(3, $result['exitCode']);
        $this->assertNull($result['termSignal']);
        $this->assertFalse($result['timedOut']);
        $this->assertSame(file_get_contents(__FILE__), $result['stdout']);
        $this->assertSame(['one', 'two'], $lines);
        $this->assertSame("one\ntwo", $result['stderrTail']);
    }

    public function testProcessIsStoppedAfterItsTimeLimit(): void
    {
        $started = microtime(true);
        $result = RelayedProcess::run(['sleep', '30'], null, null, 0.3);

        $this->assertTrue($result['timedOut']);
        $this->assertNull($result['exitCode']);
        $this->assertSame(15, $result['termSignal']);
        $this->assertLessThan(5.0, microtime(true) - $started);
    }

    public function testProcessThatCannotStartIsNotAnException(): void
    {
        $result = RelayedProcess::run(['/nonexistent/shpd-no-such-program']);
        $this->assertNotSame(0, $result['exitCode']);
        $this->assertSame([], array_filter([RelayedProcess::run([])['exitCode']]));
    }
}
