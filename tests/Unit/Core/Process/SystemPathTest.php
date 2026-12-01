<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Process;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Process\SystemPath;

/** Systémový `PATH` a hledání nástrojů v něm (#185 D64). */
class SystemPathTest extends TestCase
{
    private string $dir;
    private string|false $previousPath;

    protected function setUp(): void
    {
        $this->previousPath = getenv('PATH', true);
        $this->dir = sys_get_temp_dir() . '/shpd_syspath_' . uniqid();
        mkdir($this->dir . '/a', 0700, true);
        mkdir($this->dir . '/b', 0700, true);
    }

    protected function tearDown(): void
    {
        if ($this->previousPath === false) {
            putenv('PATH');
        } else {
            putenv('PATH=' . $this->previousPath);
        }
        foreach (glob($this->dir . '/*/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir . '/a');
        @rmdir($this->dir . '/b');
        @rmdir($this->dir);
    }

    private function tool(string $dir, string $name, int $mode = 0700): string
    {
        $path = $this->dir . '/' . $dir . '/' . $name;
        file_put_contents($path, "#!/bin/sh\n");
        chmod($path, $mode);
        return $path;
    }

    public function testDefaultMatchesCronAndIsAbsolute(): void
    {
        $this->assertSame('/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', SystemPath::DEFAULT);
    }

    public function testFindsTheToolInTheGivenPathInOrder(): void
    {
        $inB = $this->tool('b', 'tool');
        $path = $this->dir . '/a::' . $this->dir . '/b/';

        $this->assertSame($inB, SystemPath::findTool('tool', $path));

        $inA = $this->tool('a', 'tool');
        $this->assertSame($inA, SystemPath::findTool('tool', $path), 'první adresář cesty vyhrává');
        $this->assertNull(SystemPath::findTool('other', $path));
        $this->assertNull(SystemPath::findTool('', $path));
    }

    public function testNonExecutableFileAndDirectoryAreIgnored(): void
    {
        $this->tool('a', 'tool', 0600);
        mkdir($this->dir . '/a/dir');
        $executable = $this->tool('b', 'tool');
        $path = $this->dir . '/a:' . $this->dir . '/b';

        try {
            $this->assertSame($executable, SystemPath::findTool('tool', $path));
            $this->assertNull(SystemPath::findTool('dir', $path));
        } finally {
            rmdir($this->dir . '/a/dir');
        }
    }

    public function testMissingPathArgumentMeansThePathOfTheProcess(): void
    {
        $tool = $this->tool('a', 'shpd-syspath-tool');
        putenv('PATH=' . $this->dir . '/a');

        $this->assertSame($this->dir . '/a', SystemPath::ofProcess());
        $this->assertSame($tool, SystemPath::findTool('shpd-syspath-tool'));
        $this->assertSame($tool, SystemPath::findTool('shpd-syspath-tool', ''));
        $this->assertNull(SystemPath::findTool('sh'), 'PATH procesu se nedoplňuje výchozí cestou');
    }

    public function testProcessWithoutPathFallsBackToTheDefault(): void
    {
        $sh = SystemPath::findTool('sh', SystemPath::DEFAULT);
        if ($sh === null) {
            $this->markTestSkipped('sh is not in the default system path');
        }

        putenv('PATH');
        $this->assertNull(SystemPath::ofProcess());
        $this->assertSame($sh, SystemPath::findTool('sh'), 'proces bez PATH (PHP-FPM) hledá ve výchozí cestě');

        putenv('PATH=');
        $this->assertNull(SystemPath::ofProcess());
        $this->assertSame($sh, SystemPath::findTool('sh'), 'prázdný PATH je jako chybějící');
    }
}
