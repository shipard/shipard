<?php

declare(strict_types=1);

namespace Shipard\Core\Process;

/**
 * Synchronní podproces s argv (žádný shell), jehož **stdin se plní proudem**
 * z callbacku — pro vstupy, které se nevejdou do paměti (nahrání dumpu
 * databáze klientem). Doplněk k {@see CapturedProcess}, který má stdin
 * `/dev/null`.
 *
 * Stdout se zahazuje a stderr jde do dočasného souboru, ne do roury: rodič
 * tak může blokovaně psát do stdin a potomek se nezasekne na plné rouře.
 * Když potomek skončí dřív, než vstup přečte, zápis se přeruší a vrátí se
 * jeho exit kód.
 */
final class StreamedProcess
{
    public const int STDERR_TAIL_BYTES = 8192;

    private function __construct()
    {
    }

    /**
     * @param list<string> $argv
     * @param callable(): ?string $nextChunk další blok vstupu; `null` = konec
     * @param array<string, string>|null $env prostředí potomka; null = zděděné
     * @return array{exitCode: ?int, stderr: string, inputComplete: bool}
     *   `exitCode` null = proces nešel spustit; `inputComplete` false = potomek
     *   skončil dřív, než dostal celý vstup
     */
    public static function run(array $argv, callable $nextChunk, ?string $cwd = null, ?array $env = null): array
    {
        $errors = tmpfile();
        if ($argv === [] || $errors === false) {
            return ['exitCode' => null, 'stderr' => 'cannot start the process', 'inputComplete' => false];
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => $errors,
        ];
        $process = @proc_open($argv, $descriptors, $pipes, $cwd, $env);
        if (!is_resource($process)) {
            fclose($errors);
            return ['exitCode' => null, 'stderr' => 'proc_open failed', 'inputComplete' => false];
        }

        $complete = true;
        try {
            while (($chunk = $nextChunk()) !== null) {
                if (!self::writeAll($pipes[0], $chunk)) {
                    $complete = false;
                    break;
                }
            }
        } finally {
            fclose($pipes[0]);
            $exitCode = proc_close($process);
        }

        $size = (int) (fstat($errors)['size'] ?? 0);
        fseek($errors, max(0, $size - self::STDERR_TAIL_BYTES));
        $stderr = (string) stream_get_contents($errors);
        fclose($errors);

        return ['exitCode' => $exitCode, 'stderr' => trim($stderr), 'inputComplete' => $complete];
    }

    /**
     * Zapíše celý blok; false, když roura nikoho nemá (potomek skončil).
     *
     * @param resource $pipe
     */
    private static function writeAll($pipe, string $data): bool
    {
        $length = strlen($data);
        $offset = 0;
        while ($offset < $length) {
            $written = @fwrite($pipe, $offset === 0 ? $data : substr($data, $offset));
            if ($written === false || $written === 0) {
                return false;
            }
            $offset += $written;
        }
        return true;
    }
}
