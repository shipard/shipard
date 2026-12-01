<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Process;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Process\DetachedProcess;
use Shipard\Core\Process\SystemPath;

class DetachedProcessTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (trim((string) shell_exec('command -v setsid 2>/dev/null')) === '') {
            $this->markTestSkipped('setsid (util-linux) is not available');
        }
        $this->dir = sys_get_temp_dir() . '/shpd_detached_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    public function testSpawnReturnsImmediatelyAndChildRunsToCompletion(): void
    {
        $marker = $this->dir . '/marker';
        $log = $this->dir . '/out.log';

        $started = microtime(true);
        $ok = DetachedProcess::spawn(
            ['sh', '-c', 'sleep 0.3; echo child-done; echo "$PWD" > ' . escapeshellarg($marker)],
            $this->dir,
            $log,
        );
        $elapsed = microtime(true) - $started;

        $this->assertTrue($ok);
        $this->assertLessThan(0.25, $elapsed, 'spawn must not wait for the child');

        $deadline = microtime(true) + 3;
        while (!is_file($marker) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $this->assertFileExists($marker);
        $this->assertSame(realpath($this->dir), realpath(trim((string) file_get_contents($marker))));
        $this->assertStringContainsString('child-done', (string) file_get_contents($log));
    }

    public function testEmptyArgvIsRejected(): void
    {
        $this->assertFalse(DetachedProcess::spawn([]));
    }

    /**
     * Prostředí, které potomek skutečně dostal. Potomek je PHP, ne shell —
     * shell si `PATH` i další proměnné doplňuje sám.
     *
     * @return array<string, string>
     */
    private function childEnvironment(): array
    {
        $file = $this->dir . '/env';
        $code = 'file_put_contents($argv[1] . ".tmp", serialize(getenv())); rename($argv[1] . ".tmp", $argv[1]);';
        $this->assertTrue(DetachedProcess::spawn([PHP_BINARY, '-n', '-r', $code, $file], $this->dir));

        $deadline = microtime(true) + 5;
        while (!is_file($file) && microtime(true) < $deadline) {
            usleep(20_000);
        }
        $this->assertFileExists($file);
        $env = unserialize((string) file_get_contents($file), ['allowed_classes' => false]);
        unlink($file);
        $this->assertIsArray($env);
        ksort($env);
        return $env;
    }

    /** @return array<string, string> */
    private function ownEnvironment(): array
    {
        $env = getenv();
        ksort($env);
        return $env;
    }

    public function testParentWithoutPathGivesTheChildTheSystemPath(): void
    {
        $path = getenv('PATH', true);
        putenv('PATH');
        try {
            $expected = $this->ownEnvironment();
            $this->assertArrayNotHasKey('PATH', $expected);

            $child = $this->childEnvironment();

            // Jako request PHP-FPM (`clear_env`): potomek má systémový PATH
            // a jinak přesně prostředí rodiče.
            $this->assertSame(SystemPath::DEFAULT, $child['PATH'] ?? null);
            $expected['PATH'] = SystemPath::DEFAULT;
            ksort($expected);
            $this->assertSame($expected, $child);
            $this->assertFalse(getenv('PATH', true), 'rodič po spawnu PATH dál nemá');

            putenv('PATH=');
            $this->assertSame(SystemPath::DEFAULT, $this->childEnvironment()['PATH'] ?? null, 'prázdný PATH je jako chybějící');
            $this->assertSame('', getenv('PATH', true));
        } finally {
            if ($path !== false) {
                putenv('PATH=' . $path);
            }
        }
    }

    public function testParentWithPathIsInheritedUnchanged(): void
    {
        $path = getenv('PATH', true);
        putenv('PATH=/usr/bin:/bin:' . $this->dir);
        try {
            $expected = $this->ownEnvironment();

            $this->assertSame($expected, $this->childEnvironment(), 'z konzole se prostředí dědí beze změny');
            $this->assertSame('/usr/bin:/bin:' . $this->dir, getenv('PATH', true));
        } finally {
            putenv($path === false ? 'PATH' : 'PATH=' . $path);
        }
    }
}
