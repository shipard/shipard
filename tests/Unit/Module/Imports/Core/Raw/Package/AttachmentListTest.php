<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Raw\Package;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Raw\Package\AttachmentList;
use Shipard\Module\Imports\Core\Raw\Package\PackageException;

class AttachmentListTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'shpd_att_');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    private function totalsOf(string $text): array
    {
        file_put_contents($this->file, $text);
        return AttachmentList::totals($this->file);
    }

    public function testTotalsCountFilesAndBytes(): void
    {
        $totals = $this->totalsOf("2026/01/a.pdf\t100\n2026/01/b.pdf\t0\nněkde/příloha s mezerou.jpg\t250\n");

        $this->assertSame(['files' => 3, 'bytes' => 350], $totals);
    }

    public function testEmptyListIsValid(): void
    {
        $this->assertSame(['files' => 0, 'bytes' => 0], $this->totalsOf(''));
    }

    public function testTabInsideTheNameSplitsOnTheLastTab(): void
    {
        file_put_contents($this->file, "dir/na\tme.pdf\t7\n");

        $this->assertSame([1 => ['path' => "dir/na\tme.pdf", 'bytes' => 7]], iterator_to_array(AttachmentList::entries($this->file)));
    }

    public function testLastLineWithoutNewlineIsRead(): void
    {
        $this->assertSame(['files' => 2, 'bytes' => 3], $this->totalsOf("a\t1\nb\t2"));
    }

    /** @return array<string, array{string, string}> */
    public static function invalidLists(): array
    {
        return [
            'cesta nahoru' => ["../secret\t1\n", 'line 1'],
            'cesta nahoru uprostřed' => ["a/../../b\t1\n", 'line 1'],
            'absolutní cesta' => ["ok\t1\n/etc/passwd\t1\n", 'line 2'],
            'tečka jako část' => ["a/./b\t1\n", 'line 1'],
            'dvojité lomítko' => ["a//b\t1\n", 'line 1'],
            'lomítko na konci' => ["a/\t1\n", 'line 1'],
            'duplicita' => ["a/b\t1\nc\t2\na/b\t1\n", 'line 3'],
            'nečíselná velikost' => ["a\tbig\n", 'line 1'],
            'záporná velikost' => ["a\t-1\n", 'line 1'],
            'desetinná velikost' => ["a\t1.5\n", 'line 1'],
            'velikost s nulou na začátku' => ["a\t007\n", 'line 1'],
            'prázdná velikost' => ["a\t\n", 'line 1'],
            'bez tabulátoru' => ["a 1\n", 'line 1'],
            'prázdná cesta' => ["\t1\n", 'line 1'],
            'prázdný řádek' => ["a\t1\n\nb\t2\n", 'line 2'],
            'konec řádku CR v cestě' => ["a\r\t1\n", 'line 1'],
        ];
    }

    #[DataProvider('invalidLists')]
    public function testInvalidListIsRejectedWithItsLine(string $text, string $expected): void
    {
        try {
            $this->totalsOf($text);
            $this->fail('seznam měl být odmítnut');
        } catch (PackageException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
        }
    }

    public function testSafeRelativePath(): void
    {
        $this->assertTrue(AttachmentList::isSafeRelativePath('2026/01/02/file.pdf'));
        $this->assertTrue(AttachmentList::isSafeRelativePath('..hidden/name..pdf'));
        $this->assertFalse(AttachmentList::isSafeRelativePath(''));
        $this->assertFalse(AttachmentList::isSafeRelativePath('/abs'));
        $this->assertFalse(AttachmentList::isSafeRelativePath('a/../b'));
        $this->assertFalse(AttachmentList::isSafeRelativePath("a\0b"));
        $this->assertFalse(AttachmentList::isSafeRelativePath("a\nb"));
    }

    public function testMissingFileIsAProblem(): void
    {
        $this->expectException(PackageException::class);
        iterator_to_array(AttachmentList::entries($this->file . '.missing'));
    }
}
