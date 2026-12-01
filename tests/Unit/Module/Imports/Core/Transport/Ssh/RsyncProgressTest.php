<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Transport\Ssh;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Transport\Ssh\RsyncProgress;

/**
 * Parser průběhu `rsync --info=progress2` (#185 task U3): bajty s různými
 * oddělovači tisíců, řádky s koncem přenosu souboru a řádky, které průběh
 * nejsou.
 */
class RsyncProgressTest extends TestCase
{
    /** @return iterable<string, array{string, ?int, ?int}> */
    public static function lines(): iterable
    {
        yield 'start' => ['              0   0%    0.00kB/s    0:00:00', 0, 0];
        yield 'commas' => ['      1,238,099  43%   11.81MB/s    0:00:02', 1238099, 43];
        yield 'end of a file' => ['    131,072,000 100%  125.00MB/s    0:00:01 (xfr#5, to-chk=169/396)', 131072000, 100];
        yield 'dots' => ['      1.238.099  43%   11.81MB/s    0:00:02', 1238099, 43];
        yield 'spaces' => ['      1 238 099  43%   11,81MB/s    0:00:02', 1238099, 43];
        yield 'apostrophes' => ["      1'238'099  43%   11.81MB/s    0:00:02", 1238099, 43];
        yield 'no separators' => ['1238099  43%  11.81MB/s  0:00:02', 1238099, 43];
        yield 'long transfer' => ['  98,765,432,100  99%    2.10GB/s   12:34:56 (xfr#1200, ir-chk=1000/5000)', 98765432100, 99];

        yield 'empty' => ['', null, null];
        yield 'file name' => ['2026/01/invoice 43%.pdf', null, null];
        yield 'summary' => ['sent 1,234 bytes  received 5,678 bytes  460.80 bytes/sec', null, null];
        yield 'error' => ['rsync: connection unexpectedly closed (0 bytes received so far) [Receiver]', null, null];
        yield 'percent without speed' => ['  100  50%', null, null];
    }

    #[DataProvider('lines')]
    public function testParsesOneStateOfTheProgressLine(string $line, ?int $bytes, ?int $percent): void
    {
        $progress = RsyncProgress::parse($line);

        if ($bytes === null) {
            $this->assertNull($progress);
            return;
        }
        $this->assertNotNull($progress);
        $this->assertSame($bytes, $progress->bytes);
        $this->assertSame($percent, $progress->percent);
    }

    public function testStatesOfOneLineAreSeparatedByCarriageReturns(): void
    {
        $output = "         32,768   0%    0.00kB/s    0:00:00\r     65,536,000  52%   62.47MB/s    0:00:00\r    125,829,120 100%   60.00MB/s    0:00:02 (xfr#1, to-chk=0/3)\n";

        $bytes = [];
        foreach (preg_split('/[\r\n]/', $output) ?: [] as $part) {
            $progress = RsyncProgress::parse($part);
            if ($progress !== null) {
                $bytes[] = $progress->bytes;
            }
        }
        $this->assertSame([32768, 65536000, 125829120], $bytes);
    }
}
