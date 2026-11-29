<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Raw;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Raw\AttachmentCheck;
use Shipard\Module\Imports\Core\Raw\AttState;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;

class AttachmentCheckTest extends TestCase
{
    private string $dir;
    private string $att;
    private string $list;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/shpd_attcheck_' . bin2hex(random_bytes(6));
        $this->att = $this->dir . '/att';
        $this->list = $this->dir . '/list.tsv';
        mkdir($this->att . '/2026/01', 0755, true);
    }

    protected function tearDown(): void
    {
        RawPackageBuilder::removeDir($this->dir);
    }

    /** @param array<string, int> $entries */
    private function listOf(array $entries): void
    {
        $text = '';
        foreach ($entries as $path => $bytes) {
            $text .= $path . "\t" . $bytes . "\n";
        }
        file_put_contents($this->list, $text);
    }

    private function put(string $path, int $bytes): void
    {
        @mkdir(dirname($this->att . '/' . $path), 0755, true);
        file_put_contents($this->att . '/' . $path, str_repeat('x', $bytes));
    }

    public function testCompleteWhenEveryListedFileHasItsSize(): void
    {
        $this->listOf(['2026/01/a.pdf' => 10, '2026/01/b.pdf' => 0]);
        $this->put('2026/01/a.pdf', 10);
        $this->put('2026/01/b.pdf', 0);

        $result = AttachmentCheck::run($this->list, $this->att . '/');

        $this->assertTrue($result->isComplete());
        $this->assertSame(AttState::Complete, $result->state());
        $this->assertSame([2, 0, 0, 0], [$result->listed, $result->missing, $result->sizeMismatch, $result->extra]);
    }

    public function testMissingAndSizeMismatchAreFindings(): void
    {
        $this->listOf(['2026/01/a.pdf' => 10, '2026/01/b.pdf' => 20, 'c.pdf' => 5]);
        $this->put('2026/01/a.pdf', 10);
        $this->put('2026/01/b.pdf', 19);

        $result = AttachmentCheck::run($this->list, $this->att);

        $this->assertFalse($result->isComplete());
        $this->assertSame(AttState::Incomplete, $result->state());
        $this->assertSame(1, $result->missing);
        $this->assertSame(['c.pdf'], $result->missingPaths);
        $this->assertSame(1, $result->sizeMismatch);
        $this->assertSame([['path' => '2026/01/b.pdf', 'expected' => 20, 'actual' => 19]], $result->sizeMismatchPaths);
    }

    public function testExtraFilesAreOnlyCounted(): void
    {
        $this->listOf(['a.pdf' => 1]);
        $this->put('a.pdf', 1);
        $this->put('newer/than/snapshot.pdf', 3);
        $this->put('.a.pdf.Xy12Zq', 1);

        $result = AttachmentCheck::run($this->list, $this->att);

        $this->assertTrue($result->isComplete(), 'soubor navíc není chyba');
        $this->assertSame(2, $result->extra);
    }

    public function testSymlinkOrDirectoryInPlaceOfAFileIsMissing(): void
    {
        $this->listOf(['link.pdf' => 5, 'dir.pdf' => 5]);
        file_put_contents($this->dir . '/outside.pdf', '12345');
        symlink($this->dir . '/outside.pdf', $this->att . '/link.pdf');
        mkdir($this->att . '/dir.pdf');
        symlink($this->dir . '/outside.pdf', $this->att . '/unlisted-link.pdf');

        $result = AttachmentCheck::run($this->list, $this->att);

        $this->assertSame(2, $result->missing);
        $this->assertSame(['link.pdf', 'dir.pdf'], $result->missingPaths);
        $this->assertSame(1, $result->extra, 'symlink mimo seznam se počítá jako soubor navíc');
    }

    public function testOnlyTheFirstPathsAreKept(): void
    {
        $entries = [];
        for ($i = 0; $i < 30; $i++) {
            $entries[sprintf('f%02d.pdf', $i)] = 1;
        }
        $this->listOf($entries);

        $result = AttachmentCheck::run($this->list, $this->att, 3);

        $this->assertSame(30, $result->missing);
        $this->assertSame(['f00.pdf', 'f01.pdf', 'f02.pdf'], $result->missingPaths);
    }

    public function testMissingDirectoryMeansEverythingIsMissing(): void
    {
        $this->listOf(['a' => 1, 'b' => 2]);

        $result = AttachmentCheck::run($this->list, $this->dir . '/no-such-dir');

        $this->assertSame([2, 2, 0, 0], [$result->listed, $result->missing, $result->sizeMismatch, $result->extra]);
    }

    public function testEmptyListIsComplete(): void
    {
        $this->listOf([]);
        $this->put('anything.pdf', 1);

        $result = AttachmentCheck::run($this->list, $this->att);

        $this->assertTrue($result->isComplete());
        $this->assertSame(1, $result->extra);
    }
}
