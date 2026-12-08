<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Jobs;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSourceLock;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Evidence úloh převodu — **jediný zápis** do `imports_core_jobs` (#185
 * D59, task U1; vzor `Core\Module\ModuleChangeLog`).
 *
 *   start() ─ running ─ takeOver() ─ phase()/progress()… ─┬─ finish(done)
 *                                                         └─ finish(failed)
 *
 * Úlohu z aplikace založí request ({@see start()} s původem `app`)
 * a odpojený `shpd-ds raw-fetch <kód> --job=<id>` ji převezme
 * ({@see takeOver()}). Běh z konzole si řádek zakládá sám, rovnou převzatý.
 *
 * Stav *Přerušeno* se neukládá, odvozuje ho {@see Job::effectiveState()};
 * jestli zámek zdroje někdo drží, zjišťuje sonda z konstruktoru.
 */
final class JobLog
{
    public const string TABLE = 'imports_core_jobs';

    /** Kolik bajtů konce výpisu se ukládá. */
    public const int OUTPUT_TAIL_BYTES = 4096;

    /** Nejkratší odstup dvou zápisů průběhu (sekundy). */
    public const int PROGRESS_INTERVAL_SECONDS = 5;

    private const string SELECT = 'SELECT j.*, [s.code] AS [source_code] FROM [' . self::TABLE . '] AS [j]'
        . ' LEFT JOIN [' . RawRegistry::SOURCES . '] AS [s] ON [s.id] = [j.source]';

    /** @var \Closure(string $sourceCode): bool */
    private readonly \Closure $lockHeld;
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;
    /** @var \Closure(callable): mixed */
    private readonly \Closure $transaction;

    /** @var array<int, int> id úlohy → čas posledního zápisu průběhu */
    private array $progressWritten = [];

    /**
     * @param (\Closure(string $sourceCode): bool)|null $lockHeld drží zámek
     *     zdroje nějaký proces? Bez sondy se bere, že ne.
     * @param (\Closure(): \DateTimeImmutable)|null $clock šev pro testy
     * @param (\Closure(callable): mixed)|null $transaction šev pro testy
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        ?\Closure $lockHeld = null,
        ?\Closure $clock = null,
        ?\Closure $transaction = null,
    ) {
        $this->lockHeld = $lockHeld ?? static fn (string $sourceCode): bool => false;
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
        $this->transaction = $transaction
            ?? static fn (callable $work): mixed => NestedTransaction::run($db->getDibiConnection(), $work);
    }

    /**
     * Produkční zapojení: sonda zámku nad `raw/<kód>/.lock` zdroje dat.
     * Bez konfigurace zdroje dat (viewer v testu) sonda chybí.
     */
    public static function forDataSource(DataSourceConnection $db, ?DataSourceConfig $dsConfig): self
    {
        if ($dsConfig === null) {
            return new self($db);
        }
        $paths = new RawPaths($dsConfig->getDataSourceDir());
        return new self($db, static function (string $sourceCode) use ($paths): bool {
            try {
                return RawSourceLock::isHeldAt($paths->lockFile(SourceCode::parse($sourceCode)));
            } catch (\InvalidArgumentException) {
                return false;
            }
        });
    }

    /**
     * Má zdroj dat tabulku evidence? Chybí před prvním `ds-upgrade` na
     * verzi, která ji zavedla — konzole pak běží bez záznamu.
     */
    public function available(): bool
    {
        try {
            return $this->db->getTableColumns(self::TABLE) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    public function now(): \DateTimeImmutable
    {
        return ($this->clock)();
    }

    // ── Zápis ──────────────────────────────────────────────────────────────

    /**
     * Založí běžící úlohu. Že pro zdroj neběží jiná, ověří atomicky —
     * v transakci se zámkem řádku zdroje.
     *
     * @param bool $taken proces, který řádek zakládá, úlohu rovnou dělá (konzole)
     * @param string|null $area oblast plánu převodu — jen úloha převodu záznamů, a ta ji mít musí
     * @throws JobConflict pro zdroj už úloha běží
     * @throws \RuntimeException zdroj převodu neexistuje
     */
    public function start(
        string $kind,
        int $sourceId,
        ?string $mode,
        string $origin,
        ?int $user = null,
        ?string $osUser = null,
        bool $taken = false,
        ?string $area = null,
    ): Job {
        if (!in_array($kind, Job::KINDS, true)) {
            throw new \InvalidArgumentException("Unknown import job kind '{$kind}'");
        }
        if ($mode !== null && !in_array($mode, Job::MODES[$kind] ?? [], true)) {
            throw new \InvalidArgumentException("Unknown mode '{$mode}' of import job kind '{$kind}'");
        }
        if (!in_array($origin, Job::ORIGINS, true)) {
            throw new \InvalidArgumentException("Unknown import job origin '{$origin}'");
        }
        if (($kind === Job::KIND_RECORDS) !== ($area !== null && $area !== '')) {
            throw new \InvalidArgumentException("Import job kind '{$kind}' " . ($kind === Job::KIND_RECORDS ? 'needs the' : 'has no') . ' area of the conversion plan');
        }

        $id = ($this->transaction)(function () use ($kind, $sourceId, $mode, $origin, $user, $osUser, $taken, $area): int {
            $source = $this->db->fetchRow('SELECT [id] FROM [' . RawRegistry::SOURCES . '] WHERE [id] = %i FOR UPDATE', $sourceId);
            if ($source === null) {
                throw new \RuntimeException("Import source {$sourceId} does not exist");
            }
            $running = $this->runningOf($sourceId);
            if ($running !== null) {
                throw new JobConflict($running);
            }
            $now = $this->now();
            return $this->db->insertRow(self::TABLE, [
                'kind' => $kind,
                'source' => $sourceId,
                'mode' => $mode,
                'area' => $area,
                'state' => Job::STATE_RUNNING,
                'origin' => $origin,
                'user' => $origin === Job::ORIGIN_APP ? $user : null,
                'os_user' => $origin === Job::ORIGIN_CLI ? self::clip($osUser, 64) : null,
                'started_at' => $now,
                'taken_at' => $taken ? $now : null,
            ]);
        });

        return $this->get($id) ?? throw new \RuntimeException('Import job row disappeared after insert');
    }

    /**
     * Převezme úlohu založenou aplikací — jen řádek ve stavu `running`,
     * dosud nepřevzatý, stejného druhu, zdroje, režimu a oblasti. Zápis je
     * podmíněný, takže dva procesy jednu úlohu nepřevezmou.
     *
     * @throws \RuntimeException úlohu převzít nejde
     */
    public function takeOver(int $id, string $kind, int $sourceId, ?string $mode, ?string $area = null): Job
    {
        $job = $this->get($id);
        if ($job === null) {
            throw new \RuntimeException("Job {$id} does not exist");
        }
        if ($job->state !== Job::STATE_RUNNING) {
            throw new \RuntimeException("Job {$id} is not running (state '{$job->state}')");
        }
        if ($job->takenAt !== null) {
            throw new \RuntimeException("Job {$id} has already been taken over by another process");
        }
        if ($job->kind !== $kind || $job->sourceId !== $sourceId || $job->mode !== $mode || $job->area !== $area) {
            throw new \RuntimeException(sprintf(
                "Job %d belongs to '%s %s'%s of source %s, not to this run",
                $id,
                $job->kind,
                $job->mode ?? '-',
                $job->area === null ? '' : " of area '{$job->area}'",
                $job->sourceCode ?? (string) $job->sourceId,
            ));
        }

        $this->db->updateWhere(
            self::TABLE,
            ['taken_at' => $this->now()],
            '[id] = %i AND [state] = %s AND [taken_at] IS NULL',
            $id,
            Job::STATE_RUNNING,
        );
        if ($this->db->getAffectedRows() !== 1) {
            throw new \RuntimeException("Job {$id} has already been taken over by another process");
        }
        return $this->get($id) ?? $job;
    }

    /** Úloha vstoupila do další fáze; průběh předchozí fáze se zahodí. */
    public function phase(int $id, string $phase): void
    {
        if (!in_array($phase, Job::PHASES, true)) {
            throw new \InvalidArgumentException("Unknown import job phase '{$phase}'");
        }
        unset($this->progressWritten[$id]);
        $this->db->updateWhere(
            self::TABLE,
            ['phase' => $phase, 'progress_done' => null, 'progress_total' => null, 'progress_at' => null],
            '[id] = %i',
            $id,
        );
    }

    /**
     * Průběh fáze: bajty při stahování, počet záznamů při převodu záznamů
     * ({@see Job::progress()}). Zapisuje nejvýš jednou za
     * {@see PROGRESS_INTERVAL_SECONDS} — `rsync` hlásí několikrát za sekundu;
     * `$force` zapíše vždy (první hlášení fáze má být vidět hned).
     *
     * @return bool zapsalo se
     */
    public function progress(int $id, int $done, ?int $total, bool $force = false): bool
    {
        $now = $this->now();
        $last = $this->progressWritten[$id] ?? null;
        if (!$force && $last !== null && $now->getTimestamp() - $last < self::PROGRESS_INTERVAL_SECONDS) {
            return false;
        }
        $this->progressWritten[$id] = $now->getTimestamp();
        $this->db->updateWhere(
            self::TABLE,
            ['progress_done' => max(0, $done), 'progress_total' => $total === null ? null : max(0, $total), 'progress_at' => $now],
            '[id] = %i',
            $id,
        );
        return true;
    }

    /**
     * Uzavře úlohu: `done` nebo `failed`, výsledek (aktivní snímek a stav
     * příloh), hláška a u chyby konec výpisu.
     */
    public function finish(
        int $id,
        string $state,
        ?int $snapshot = null,
        ?string $attState = null,
        ?string $message = null,
        ?string $outputTail = null,
    ): void {
        if (!in_array($state, Job::FINAL_STATES, true)) {
            throw new \InvalidArgumentException("'{$state}' is not a final import job state");
        }
        unset($this->progressWritten[$id]);
        $this->db->updateWhere(self::TABLE, [
            'state' => $state,
            'snapshot' => $snapshot,
            'att_state' => $attState,
            'message' => $message === null || trim($message) === '' ? null : trim($message),
            'output_tail' => $outputTail === null || trim($outputTail) === '' ? null : self::tail($outputTail),
            'finished_at' => $this->now(),
        ], '[id] = %i', $id);
    }

    /**
     * Přejmenování druhu úlohy v celé evidenci (#196 D146): staré řádky
     * `restart` na `rebuild`. Pro idempotentní krok `ds-upgrade`
     * ({@see JobsProvisioner}); vrací počet přepsaných řádků — druhý běh 0.
     */
    public function renameKind(string $from, string $to): int
    {
        if (!in_array($to, Job::KINDS, true)) {
            throw new \InvalidArgumentException("Unknown import job kind '{$to}'");
        }
        if ($from === $to) {
            return 0;
        }
        $this->db->updateWhere(self::TABLE, ['kind' => $to], '[kind] = %s', $from);
        return $this->db->getAffectedRows();
    }

    // ── Čtení ──────────────────────────────────────────────────────────────

    public function get(int $id): ?Job
    {
        $row = $this->db->fetchRow(self::SELECT . ' WHERE [j.id] = %i', $id);
        return $row === null ? null : Job::fromRow($row);
    }

    /** @return list<Job> posledních `$limit` úloh zdroje, od nejnovější */
    public function recentOf(int $sourceId, int $limit = 50): array
    {
        $rows = $this->db->fetchAll(self::SELECT . ' WHERE [j.source] = %i ORDER BY [j.id] DESC LIMIT %i', $sourceId, max(1, $limit));
        return array_map(Job::fromRow(...), array_values($rows));
    }

    /** Poslední úloha zdroje — nepovinně jen daného druhu —, nebo `null`. */
    public function lastOf(int $sourceId, ?string $kind = null): ?Job
    {
        if ($kind === null) {
            return $this->recentOf($sourceId, 1)[0] ?? null;
        }
        $row = $this->db->fetchRow(
            self::SELECT . ' WHERE [j.source] = %i AND [j.kind] = %s ORDER BY [j.id] DESC LIMIT 1',
            $sourceId,
            $kind,
        );
        return $row === null ? null : Job::fromRow($row);
    }

    /**
     * Poslední úloha zdroje z daných druhů — jedním dotazem; které z nich
     * byla, říká `kind`.
     *
     * @param list<string> $kinds
     */
    public function lastOfKinds(int $sourceId, array $kinds): ?Job
    {
        if ($kinds === []) {
            return null;
        }
        $row = $this->db->fetchRow(
            self::SELECT . ' WHERE [j.source] = %i AND [j.kind] IN %in ORDER BY [j.id] DESC LIMIT 1',
            $sourceId,
            $kinds,
        );
        return $row === null ? null : Job::fromRow($row);
    }

    /** Živá běžící úloha zdroje (nejvýš jedna) — přerušená se nepočítá. */
    public function runningOf(int $sourceId): ?Job
    {
        $rows = $this->db->fetchAll(
            self::SELECT . ' WHERE [j.source] = %i AND [j.state] = %s ORDER BY [j.id] DESC',
            $sourceId,
            Job::STATE_RUNNING,
        );
        foreach ($rows as $row) {
            $job = Job::fromRow($row);
            if ($this->isRunning($job)) {
                return $job;
            }
        }
        return null;
    }

    /** @return list<Job> živé běžící úlohy všech zdrojů, od nejnovější */
    public function runningAll(): array
    {
        $rows = $this->db->fetchAll(self::SELECT . ' WHERE [j.state] = %s ORDER BY [j.id] DESC', Job::STATE_RUNNING);
        $jobs = [];
        foreach ($rows as $row) {
            $job = Job::fromRow($row);
            if ($this->isRunning($job)) {
                $jobs[] = $job;
            }
        }
        return $jobs;
    }

    /** Stav úlohy, jak ho má vidět čtenář — včetně odvozeného *Přerušeno*. */
    public function effectiveState(Job $job): string
    {
        return $job->effectiveState(
            fn (): bool => $job->sourceCode !== null && ($this->lockHeld)($job->sourceCode),
            $this->now(),
        );
    }

    public function isRunning(Job $job): bool
    {
        return $this->effectiveState($job) === Job::STATE_RUNNING;
    }

    /** Konec výpisu v mezích {@see OUTPUT_TAIL_BYTES}, bez rozseknutého znaku. */
    public static function tail(string $output): string
    {
        $output = rtrim($output);
        if (strlen($output) <= self::OUTPUT_TAIL_BYTES) {
            return $output;
        }
        return mb_strcut($output, strlen($output) - self::OUTPUT_TAIL_BYTES, null, 'UTF-8');
    }

    private static function clip(?string $value, int $length): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $length);
    }
}
