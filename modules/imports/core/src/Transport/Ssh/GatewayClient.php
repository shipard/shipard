<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport\Ssh;

use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\TransportFailed;

/**
 * Klient brány `shpd-raw-export` na zdrojovém serveru (#185 D52, task U6).
 * Zdroj pravdy pro protokol je `docs/raw-layer.md` kap. 12 — tady je jen
 * jeho volání: `hello`, `pack <kód>`, stažení balíku a příloh přes `rsync`
 * a `clean <kód> <id>`.
 *
 * Všechno běží jako podproces s argv, bez shellu. Stderr brány jde do
 * callbacku jako průběh, stdout nese JSON odpověď. Exit brány: 1 = operace
 * selhala, 2 = neplatný nebo nepovolený požadavek; 255 vrací `ssh`, když
 * se nespojí.
 */
final readonly class GatewayClient
{
    public const PROTOCOL = 'shpd.raw.gateway.v1';

    /** Id balíku podle protokolu: UTC čas, pomlčka, šest hexadecimálních znaků. */
    public const PACKAGE_ID_PATTERN = '/^\d{8}T\d{6}Z-[0-9a-f]{6}\z/';

    public const float HELLO_TIMEOUT_SECONDS = 60.0;
    public const float CLEAN_TIMEOUT_SECONDS = 120.0;
    /** Nečinnost `rsync` v sekundách (`--timeout`). */
    public const int RSYNC_IO_TIMEOUT = 600;
    public const string PARTIAL_DIR = '.rsync-partial';
    /** Průběh celého přenosu na stdout — čte ho {@see RsyncProgress}. */
    public const string PROGRESS_OPTION = '--info=progress2';

    /** @var list<string> */
    private array $rsync;

    /** @param list<string> $rsync co se pouští jako `rsync` */
    public function __construct(
        private SshCommand $ssh,
        array $rsync = ['rsync'],
    ) {
        $this->rsync = array_values($rsync);
    }

    public function ssh(): SshCommand
    {
        return $this->ssh;
    }

    // ── Operace ────────────────────────────────────────────────────────────

    /** @throws TransportFailed */
    public function hello(string $alias): GatewayHello
    {
        $result = RelayedProcess::run($this->ssh->argv($alias, ['hello']), null, null, self::HELLO_TIMEOUT_SECONDS);
        $this->requireSuccess($result, $alias, 'hello');
        return GatewayHello::fromJson($result['stdout']);
    }

    /**
     * Nechá bránu vyrobit balík zdroje. Profil baliče jde na stdin. Pevný
     * časový limit nemá — spojení hlídá `ServerAliveInterval`.
     *
     * @param callable(string $line): void $progress výstup baliče po řádcích
     * @return array{package: string, files: int, bytes: int}
     * @throws TransportFailed
     */
    public function pack(string $alias, SourceCode $code, string $profileFile, callable $progress): array
    {
        $result = RelayedProcess::run(
            $this->ssh->argv($alias, ['pack', $code->code()]),
            $profileFile,
            self::relay($progress),
        );
        $this->requireSuccess($result, $alias, 'pack');

        $answer = json_decode(trim($result['stdout']), true);
        $package = is_array($answer) ? ($answer['package'] ?? null) : null;
        if (!is_string($package) || preg_match(self::PACKAGE_ID_PATTERN, $package) !== 1) {
            throw new TransportFailed("the gateway on '{$alias}' answered pack without a valid package id");
        }
        return [
            'package' => $package,
            'files' => is_int($answer['files'] ?? null) ? $answer['files'] : 0,
            'bytes' => is_int($answer['bytes'] ?? null) ? $answer['bytes'] : 0,
        ];
    }

    /**
     * Smaže balík na zdroji. Idempotentní — balík, který už není, chyba není.
     *
     * @throws TransportFailed
     */
    public function clean(string $alias, SourceCode $code, string $packageId): void
    {
        self::requirePackageId($packageId);
        $result = RelayedProcess::run(
            $this->ssh->argv($alias, ['clean', $code->code(), $packageId]),
            null,
            null,
            self::CLEAN_TIMEOUT_SECONDS,
        );
        $this->requireSuccess($result, $alias, 'clean');
    }

    /**
     * @param callable(string $line): void $progress
     * @param (callable(int $bytes): void)|null $onBytes kolik bajtů už `rsync` přenesl
     * @throws TransportFailed
     */
    public function downloadPackage(string $alias, SourceCode $code, string $packageId, string $targetDir, callable $progress, ?callable $onBytes = null): void
    {
        $this->rsync($this->packageArgv($alias, $code, $packageId, $targetDir), $alias, 'the download of the package', $progress, $onBytes);
    }

    /**
     * @param string|null $chown `uživatel:skupina` pro stažené soubory (běh pod rootem)
     * @param callable(string $line): void $progress
     * @param (callable(int $bytes): void)|null $onBytes kolik bajtů už `rsync` přenesl
     * @throws TransportFailed
     */
    public function downloadAttachments(string $alias, SourceCode $code, string $attDir, ?string $chown, callable $progress, ?callable $onBytes = null): void
    {
        $this->rsync($this->attachmentsArgv($alias, $code, $attDir, $chown), $alias, 'the download of attachments', $progress, $onBytes);
    }

    // ── Sestavení argv ─────────────────────────────────────────────────────

    /**
     * `rsync -a --info=progress2 --partial-dir=.rsync-partial --timeout=600 -e "<ssh …>" <alias>:pkg/<kód>/<id>/ <cíl>/`
     *
     * @return list<string>
     */
    public function packageArgv(string $alias, SourceCode $code, string $packageId, string $targetDir): array
    {
        SshCommand::requireAlias($alias);
        self::requirePackageId($packageId);
        return [
            ...$this->rsync,
            '-a',
            self::PROGRESS_OPTION,
            '--partial-dir=' . self::PARTIAL_DIR,
            '--timeout=' . self::RSYNC_IO_TIMEOUT,
            '-e', $this->ssh->remoteShell(),
            "{$alias}:pkg/{$code->code()}/{$packageId}/",
            self::localDir($targetDir),
        ];
    }

    /**
     * `rsync -a --safe-links --info=progress2 --no-inc-recursive --partial-dir=.rsync-partial --timeout=600 [--chown=…] -e "<ssh …>" <alias>:att/<kód>/ <att>/`
     *
     * Bez `--inplace` (změněný soubor dostane nový inode, hardlinky
     * převzatých příloh zůstanou) a bez `--delete` (v surové vrstvě se nic
     * nemaže) — `docs/raw-layer.md` kap. 7. `--no-inc-recursive` nechá
     * `rsync` projít celý strom předem, aby průběh počítal proti celku.
     *
     * @return list<string>
     */
    public function attachmentsArgv(string $alias, SourceCode $code, string $attDir, ?string $chown = null): array
    {
        SshCommand::requireAlias($alias);
        if ($chown !== null && preg_match('/^[A-Za-z0-9_.-]+:[A-Za-z0-9_.-]+\z/', $chown) !== 1) {
            throw new \InvalidArgumentException("Owner '{$chown}' is not <user>:<group>");
        }
        return [
            ...$this->rsync,
            '-a',
            '--safe-links',
            self::PROGRESS_OPTION,
            '--no-inc-recursive',
            '--partial-dir=' . self::PARTIAL_DIR,
            '--timeout=' . self::RSYNC_IO_TIMEOUT,
            ...($chown === null ? [] : ['--chown=' . $chown]),
            '-e', $this->ssh->remoteShell(),
            "{$alias}:att/{$code->code()}/",
            self::localDir($attDir),
        ];
    }

    // ── Pomocné ────────────────────────────────────────────────────────────

    /** @throws \InvalidArgumentException */
    public static function requirePackageId(string $packageId): void
    {
        if (preg_match(self::PACKAGE_ID_PATTERN, $packageId) !== 1) {
            throw new \InvalidArgumentException("'{$packageId}' is not a package id of the gateway");
        }
    }

    /** Lokální cíl `rsync`: absolutní cesta s koncovým lomítkem (obsah do adresáře). */
    private static function localDir(string $dir): string
    {
        if (!str_starts_with($dir, '/')) {
            throw new \InvalidArgumentException("Local directory '{$dir}' must be an absolute path");
        }
        return rtrim($dir, '/') . '/';
    }

    /**
     * @param list<string> $argv
     * @param callable(string $line): void $progress
     * @param (callable(int $bytes): void)|null $onBytes
     * @throws TransportFailed
     */
    private function rsync(array $argv, string $alias, string $what, callable $progress, ?callable $onBytes = null): void
    {
        $onOutput = $onBytes === null ? null : static function (string $line) use ($onBytes): void {
            $parsed = RsyncProgress::parse($line);
            if ($parsed !== null) {
                $onBytes($parsed->bytes);
            }
        };
        $result = RelayedProcess::run($argv, null, self::relay($progress), null, $onOutput);
        if ($result['exitCode'] === 0) {
            return;
        }
        $detail = self::lastLine($result['stderrTail']);
        throw new TransportFailed(
            "{$what} from '{$alias}' failed (" . self::exitText($result) . ')' . ($detail === '' ? '' : ': ' . $detail)
            . self::hint($result['stderrTail']),
        );
    }

    /**
     * @param array{exitCode: ?int, termSignal: ?int, timedOut: bool, stdout: string, stderrTail: string} $result
     * @throws TransportFailed
     */
    private function requireSuccess(array $result, string $alias, string $operation): void
    {
        if ($result['exitCode'] === 0) {
            return;
        }
        if ($result['timedOut']) {
            throw new TransportFailed("the gateway on '{$alias}' did not answer {$operation} in time");
        }
        $detail = self::lastLine($result['stderrTail']);
        $detail = $detail === '' ? '' : ': ' . preg_replace('/^ERROR:\s*/', '', $detail);
        throw new TransportFailed(match ($result['exitCode']) {
            1 => "{$operation} failed on the source server '{$alias}'{$detail}",
            2 => "the gateway on '{$alias}' refused {$operation}{$detail}",
            255 => "cannot connect to '{$alias}'{$detail}" . self::hint($result['stderrTail']),
            default => "{$operation} on '{$alias}' ended unexpectedly (" . self::exitText($result) . "){$detail}",
        });
    }

    /** @param array{exitCode: ?int, termSignal: ?int, timedOut: bool} $result */
    private static function exitText(array $result): string
    {
        return match (true) {
            $result['timedOut'] => 'timed out',
            $result['termSignal'] !== null => 'killed by signal ' . $result['termSignal'],
            $result['exitCode'] === null => 'could not be started',
            default => 'exit ' . $result['exitCode'],
        };
    }

    /** Co s nejčastějšími chybami spojení — rada, ne diagnóza. */
    private static function hint(string $stderr): string
    {
        return match (true) {
            str_contains($stderr, 'Host key verification failed'), str_contains($stderr, 'No ED25519 host key is known'),
            str_contains($stderr, 'host key is known') => ' — the host key of the source server is not in known_hosts (docs/raw-layer.md, chapter 13)',
            str_contains($stderr, 'Permission denied') => ' — the source server does not know the key of this server (shpd-ds raw-ssh-key, then shpd-raw-export key add on the source server)',
            str_contains($stderr, 'Could not resolve hostname') => ' — the alias is not in the ssh config of this server or its host name does not resolve',
            default => '',
        };
    }

    /** Poslední neprázdný řádek textu, bez řídicích znaků. */
    private static function lastLine(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), static fn (string $line): bool => $line !== ''));
        return $lines === [] ? '' : self::sanitize((string) end($lines));
    }

    /**
     * Řádky cizího procesu jdou na terminál — bez řídicích znaků.
     *
     * @param callable(string $line): void $progress
     * @return callable(string $line): void
     */
    private static function relay(callable $progress): callable
    {
        return static function (string $line) use ($progress): void {
            $line = self::sanitize($line);
            if ($line !== '') {
                $progress($line);
            }
        };
    }

    private static function sanitize(string $text): string
    {
        return trim((string) preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', mb_scrub($text, 'UTF-8')));
    }
}
