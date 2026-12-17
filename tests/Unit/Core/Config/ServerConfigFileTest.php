<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Config;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ServerConfigFile;
use Shipard\Core\Server\FileOwnership;

/** Zápis jednoho klíče `server.json` (#201 D3). */
class ServerConfigFileTest extends TestCase
{
    private string $dir;
    private string $path;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/shpd-server-config-' . uniqid();
        mkdir($this->dir, 0755);
        $this->path = $this->dir . '/server.json';
    }

    protected function tearDown(): void
    {
        chmod($this->dir, 0755);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private const string ORIGINAL = '{"host":"localhost","port":3306,"empty":{},"list":[],"ratio":1.0,'
        . '"url":"https://example.test/a","name":"Účtárna","modulePolicy":{"allow":{"a.b":["*"]}},"last":null}';

    private function write(string $json = self::ORIGINAL, int $mode = 0640): void
    {
        file_put_contents($this->path, $json);
        chmod($this->path, $mode);
    }

    /** @return list<string> */
    private function files(): array
    {
        return array_values(array_diff(scandir($this->dir) ?: [], ['.', '..']));
    }

    public function testReplacesOneKeyAndKeepsTheRest(): void
    {
        $this->write();

        (new ServerConfigFile($this->path))->patch('modulePolicy', ['allow' => (object) []]);

        $raw = (string) file_get_contents($this->path);
        $expected = json_decode(self::ORIGINAL);
        $expected->modulePolicy = (object) ['allow' => (object) []];
        $this->assertEquals($expected, json_decode($raw));
        $this->assertSame(
            ['host', 'port', 'empty', 'list', 'ratio', 'url', 'name', 'modulePolicy', 'last'],
            array_keys(json_decode($raw, true)),
            'pořadí klíčů zůstává',
        );
        $this->assertStringContainsString('"empty": {}', $raw, 'prázdný objekt se nezmění na seznam');
        $this->assertStringContainsString('"list": []', $raw);
        $this->assertStringContainsString('"ratio": 1.0', $raw);
        $this->assertStringContainsString('"https://example.test/a"', $raw);
        $this->assertStringContainsString('"Účtárna"', $raw);
        $this->assertStringEndsWith("}\n", $raw);
        $this->assertSame(['server.json'], $this->files());
    }

    public function testAddsAMissingKey(): void
    {
        $this->write('{"host":"h"}');
        (new ServerConfigFile($this->path))->patch('modulePolicy', ['allow' => ['a.b' => ['*']]]);

        $this->assertSame(
            ['host' => 'h', 'modulePolicy' => ['allow' => ['a.b' => ['*']]]],
            json_decode((string) file_get_contents($this->path), true),
        );
    }

    public function testKeepsThePermissionsOfTheOriginal(): void
    {
        foreach ([0640, 0600] as $mode) {
            $this->write(mode: $mode);
            (new ServerConfigFile($this->path))->patch('x', 1);
            clearstatcache();
            $this->assertSame($mode, fileperms($this->path) & 0777);
        }
    }

    public function testOwnershipIsMatchedOnAPrivateTemporaryFileBeforeTheReplacement(): void
    {
        $this->write();
        $ownership = new class extends FileOwnership {
            /** @var list<array{string, string, int, string}> */
            public array $calls = [];

            public function matchTo(string $path, string $reference): void
            {
                clearstatcache();
                $this->calls[] = [dirname($path), $reference, fileperms($path) & 0777, (string) file_get_contents($reference)];
            }
        };

        (new ServerConfigFile($this->path, $ownership))->patch('x', 1);

        $this->assertSame([[realpath($this->dir), realpath($this->path), 0600, self::ORIGINAL]], $ownership->calls);
    }

    public function testFailureToSetTheOwnerKeepsTheOriginal(): void
    {
        $this->write();
        $ownership = new class extends FileOwnership {
            public function matchTo(string $path, string $reference): void
            {
                throw new \RuntimeException('Failed to set owner');
            }
        };

        try {
            (new ServerConfigFile($this->path, $ownership))->patch('x', 1);
            $this->fail('zápis měl skončit výjimkou');
        } catch (\RuntimeException $e) {
            $this->assertSame('Failed to set owner', $e->getMessage());
        }
        $this->assertSame(self::ORIGINAL, file_get_contents($this->path));
        $this->assertSame(['server.json'], $this->files(), 'dočasný soubor s heslem nezůstane');
    }

    public function testUnwritableDirectoryKeepsTheOriginal(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root zapíše kamkoli');
        }
        $this->write();
        chmod($this->dir, 0555);

        try {
            (new ServerConfigFile($this->path))->patch('x', 1);
            $this->fail('zápis měl skončit výjimkou');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('run it with sudo', $e->getMessage());
        }
        $this->assertSame(self::ORIGINAL, file_get_contents($this->path));
    }

    public function testInvalidOrMissingFileIsNotOverwritten(): void
    {
        foreach (['{broken', '[]', '"text"'] as $raw) {
            $this->write($raw);
            try {
                (new ServerConfigFile($this->path))->patch('x', 1);
                $this->fail("{$raw}: zápis měl skončit výjimkou");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('is not a JSON object', $e->getMessage());
            }
            $this->assertSame($raw, file_get_contents($this->path));
        }

        unlink($this->path);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot read');
        (new ServerConfigFile($this->path))->patch('x', 1);
    }

    public function testSymlinkStaysAndItsTargetIsReplaced(): void
    {
        $this->write();
        $link = $this->dir . '/link.json';
        symlink($this->path, $link);

        (new ServerConfigFile($link))->patch('x', 1);

        $this->assertTrue(is_link($link));
        $this->assertSame(1, json_decode((string) file_get_contents($this->path), true)['x']);
    }
}
