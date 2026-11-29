<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use Shipard\Cli\TailOutput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Obal výstupu příkazu, který si drží konec výpisu (`output_tail` evidence
 * změn modulů, #178 D6): vše předává dál beze změny a úroveň výpisu přebírá.
 */
class TailOutputTest extends TestCase
{
    public function testPassesEverythingThroughAndKeepsThePlainTail(): void
    {
        $inner = new BufferedOutput();
        $output = new TailOutput($inner);

        $output->writeln('<info>first</info> line');
        $output->write('no newline');
        $output->writeln(' — <error>příliš žluťoučký</error>');

        $expected = "first line\nno newline — příliš žluťoučký\n";
        $this->assertSame($expected, $inner->fetch());
        $this->assertSame($expected, $output->tail());
    }

    public function testInheritsVerbosityOfTheWrappedOutput(): void
    {
        $inner = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
        $output = new TailOutput($inner);

        $this->assertSame(OutputInterface::VERBOSITY_VERBOSE, $output->getVerbosity());
        $output->writeln('verbose', OutputInterface::VERBOSITY_VERBOSE);
        $output->writeln('debug', OutputInterface::VERBOSITY_DEBUG);

        $this->assertSame("verbose\n", $inner->fetch());
        $this->assertSame("verbose\n", $output->tail());
    }

    public function testDecoratedOutputKeepsColorsOutsideButNotInTheTail(): void
    {
        $inner = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $output = new TailOutput($inner);

        $output->writeln('<error>boom</error>');

        $this->assertStringContainsString("\033[", $inner->fetch());
        $this->assertSame("boom\n", $output->tail());
    }

    public function testKeepsOnlyTheEndOfALongOutput(): void
    {
        $output = new TailOutput(new BufferedOutput(), 100);
        for ($i = 0; $i < 200; $i++) {
            $output->writeln("řádek {$i}");
        }

        $tail = $output->tail();
        $this->assertLessThanOrEqual(200, strlen($tail));
        $this->assertStringEndsWith("řádek 199\n", $tail);
        $this->assertTrue(mb_check_encoding($tail, 'UTF-8'));
        $this->assertStringNotContainsString('řádek 0', $tail);
    }
}
