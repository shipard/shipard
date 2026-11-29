<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Process;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Process\StreamedProcess;

class StreamedProcessTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'shpd_stream_');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    /**
     * @param list<string> $chunks
     * @return callable(): ?string
     */
    private static function chunks(array $chunks): callable
    {
        return static function () use (&$chunks): ?string {
            return array_shift($chunks);
        };
    }

    public function testInputIsStreamedToStdin(): void
    {
        $result = StreamedProcess::run(
            [PHP_BINARY, '-r', 'file_put_contents($argv[1], stream_get_contents(STDIN));', $this->file],
            self::chunks(['first ', 'second ', 'third']),
        );

        $this->assertSame(['exitCode' => 0, 'stderr' => '', 'inputComplete' => true], $result);
        $this->assertSame('first second third', file_get_contents($this->file));
    }

    public function testLargeInputDoesNotBlock(): void
    {
        $block = str_repeat('x', 1 << 20);
        $left = 12;
        $result = StreamedProcess::run(
            [PHP_BINARY, '-r', '$n = 0; while (($c = fread(STDIN, 65536)) !== false && $c !== "") { $n += strlen($c); } file_put_contents($argv[1], (string) $n);', $this->file],
            static function () use (&$left, $block): ?string {
                return $left-- > 0 ? $block : null;
            },
        );

        $this->assertSame(0, $result['exitCode']);
        $this->assertSame((string) (12 << 20), file_get_contents($this->file));
    }

    public function testExitCodeAndStderrTail(): void
    {
        $result = StreamedProcess::run(
            [PHP_BINARY, '-r', 'stream_get_contents(STDIN); fwrite(STDERR, str_repeat("noise\n", 5000) . "ERROR 1044: denied\n"); exit(3);'],
            self::chunks(['x']),
        );

        $this->assertSame(3, $result['exitCode']);
        $this->assertTrue($result['inputComplete']);
        $this->assertStringEndsWith('ERROR 1044: denied', $result['stderr']);
        $this->assertLessThanOrEqual(StreamedProcess::STDERR_TAIL_BYTES, strlen($result['stderr']));
    }

    public function testChildThatExitsEarlyStopsTheInput(): void
    {
        $block = str_repeat('x', 1 << 20);
        $sent = 0;
        $result = StreamedProcess::run(
            [PHP_BINARY, '-r', 'fread(STDIN, 10); fwrite(STDERR, "stopped"); exit(5);'],
            static function () use (&$sent, $block): ?string {
                return $sent++ < 200 ? $block : null;
            },
        );

        $this->assertSame(5, $result['exitCode']);
        $this->assertFalse($result['inputComplete']);
        $this->assertSame('stopped', $result['stderr']);
        $this->assertLessThan(200, $sent, 'zápis se přeruší, jakmile potomek skončí');
    }

    public function testStdoutOfTheChildIsDiscarded(): void
    {
        ob_start();
        $result = StreamedProcess::run([PHP_BINARY, '-r', 'echo str_repeat("out", 100000);'], self::chunks([]));
        $printed = ob_get_clean();

        $this->assertSame(0, $result['exitCode']);
        $this->assertSame('', $printed);
    }

    public function testMissingBinaryAndEmptyArgv(): void
    {
        $this->assertNull(StreamedProcess::run([], self::chunks([]))['exitCode']);

        $result = StreamedProcess::run(['/nonexistent/binary-' . bin2hex(random_bytes(4))], self::chunks(['x']));
        $this->assertNotSame(0, $result['exitCode']);
    }
}
