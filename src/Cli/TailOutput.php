<?php

declare(strict_types=1);

namespace Shipard\Cli;

use Symfony\Component\Console\Output\Output;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Výstup příkazu, který vše předává dál a k tomu si drží konec výpisu jako
 * prostý text — pro záznam, proč změna selhala (`output_tail` evidence změn
 * modulů, #178 D6). Úroveň výpisu i formátování přebírá od obaleného výstupu,
 * takže příkaz spuštěný uvnitř vypisuje stejně jako bez obalu.
 */
final class TailOutput extends Output
{
    private string $buffer = '';

    public function __construct(
        private readonly OutputInterface $inner,
        private readonly int $maxBytes = 16384,
    ) {
        parent::__construct($inner->getVerbosity(), $inner->isDecorated(), $inner->getFormatter());
    }

    /** Konec výpisu bez ovládacích sekvencí terminálu. */
    public function tail(): string
    {
        return (string) preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', $this->buffer);
    }

    protected function doWrite(string $message, bool $newline): void
    {
        $this->inner->write($message, $newline, OutputInterface::OUTPUT_RAW);

        $this->buffer .= $message . ($newline ? "\n" : '');
        if (strlen($this->buffer) > 2 * $this->maxBytes) {
            $this->buffer = mb_strcut($this->buffer, strlen($this->buffer) - $this->maxBytes, null, 'UTF-8');
        }
    }
}
