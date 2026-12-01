<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport\Ssh;

/**
 * Synchronní podproces s argv (žádný shell) pro volání brány a `rsync`
 * (#185 task U6): stdin ze souboru (profil baliče), stdout se zachytí
 * (odpověď brány) a **stderr jde po řádcích do callbacku** jako průběh —
 * balení i stahování běží dlouho a člověk má vidět, co se děje.
 *
 * Doplněk k `Core\Process\CapturedProcess` (stderr až na konci, stdin
 * vždy `/dev/null`) a `StreamedProcess` (stdout se zahazuje).
 *
 * Stdout jde navíc — je-li o to požádáno — po řádcích do druhého callbacku:
 * `rsync --info=progress2` na něj píše průběh a stavy odděluje `\r`, ne
 * koncem řádku (#185 task U3).
 *
 * Časový limit je nepovinný: `pack` ho nemá, spojení hlídá `ssh` samo
 * (`ServerAliveInterval`), `rsync` má vlastní `--timeout` nečinnosti.
 */
final class RelayedProcess
{
    public const int MAX_STDOUT_BYTES = 1_048_576;
    public const int STDERR_TAIL_BYTES = 4096;
    private const float KILL_GRACE_SECONDS = 5.0;

    private function __construct()
    {
    }

    /**
     * @param list<string> $argv
     * @param string|null $stdinFile soubor na stdin potomka; `null` = `/dev/null`
     * @param (callable(string $line): void)|null $onErrorLine každý úplný řádek stderr, bez konce řádku
     * @param float|null $timeoutSeconds `null` = bez limitu
     * @param (callable(string $line): void)|null $onOutputLine každý úsek stdout ukončený `\r` nebo `\n`, bez prázdných
     * @return array{exitCode: ?int, termSignal: ?int, timedOut: bool, stdout: string, stderrTail: string}
     *   `exitCode` null = proces nešel spustit, nebo ho ukončil signál
     */
    public static function run(
        array $argv,
        ?string $stdinFile = null,
        ?callable $onErrorLine = null,
        ?float $timeoutSeconds = null,
        ?callable $onOutputLine = null,
    ): array {
        $failed = static fn (string $reason): array => [
            'exitCode' => null, 'termSignal' => null, 'timedOut' => false, 'stdout' => '', 'stderrTail' => $reason,
        ];
        if ($argv === []) {
            return $failed('nothing to run');
        }
        $descriptors = [
            0 => ['file', $stdinFile ?? '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($argv, $descriptors, $pipes);
        if (!is_resource($process)) {
            return $failed("cannot start {$argv[0]}");
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $tail = '';
        $pending = '';
        $pendingOutput = '';
        $emit = static function (string $line) use ($onErrorLine): void {
            if ($onErrorLine !== null) {
                $onErrorLine(rtrim($line, "\r"));
            }
        };
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        $deadline = $timeoutSeconds === null ? null : microtime(true) + $timeoutSeconds;
        $timedOut = false;
        $killAt = null;

        while ($open !== []) {
            $read = array_values($open);
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, 200_000) === false) {
                usleep(50_000);
            }
            foreach ($open as $index => $pipe) {
                $chunk = @fread($pipe, 65536);
                if ($chunk !== false && $chunk !== '') {
                    if ($index === 1) {
                        $stdout = substr($stdout . $chunk, -self::MAX_STDOUT_BYTES);
                        if ($onOutputLine !== null) {
                            $parts = preg_split('/[\r\n]/', $pendingOutput . $chunk) ?: [''];
                            $pendingOutput = (string) array_pop($parts);
                            foreach ($parts as $part) {
                                if ($part !== '') {
                                    $onOutputLine($part);
                                }
                            }
                        }
                    } else {
                        $tail = substr($tail . $chunk, -self::STDERR_TAIL_BYTES);
                        $pending .= $chunk;
                        while (($end = strpos($pending, "\n")) !== false) {
                            $emit(substr($pending, 0, $end));
                            $pending = substr($pending, $end + 1);
                        }
                    }
                }
                if (feof($pipe)) {
                    fclose($pipe);
                    unset($open[$index]);
                }
            }

            $now = microtime(true);
            if ($deadline !== null && !$timedOut && $now > $deadline) {
                $timedOut = true;
                proc_terminate($process, 15);
                $killAt = $now + self::KILL_GRACE_SECONDS;
            } elseif ($killAt !== null && $now > $killAt) {
                proc_terminate($process, 9);
                $killAt = null;
            }
        }
        if ($pending !== '') {
            $emit($pending);
        }
        if ($onOutputLine !== null && $pendingOutput !== '') {
            $onOutputLine($pendingOutput);
        }

        // Roury jsou zavřené; na konec procesu se čeká (s limitem jen krátce).
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if ($timedOut && $killAt !== null && microtime(true) > $killAt) {
                proc_terminate($process, 9);
                $killAt = null;
            }
            usleep(20_000);
        } while (true);
        proc_close($process);

        return [
            'exitCode' => $status['signaled'] ? null : (int) $status['exitcode'],
            'termSignal' => $status['signaled'] ? (int) $status['termsig'] : null,
            'timedOut' => $timedOut,
            'stdout' => $stdout,
            'stderrTail' => trim($tail),
        ];
    }
}
