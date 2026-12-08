<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Jobs;

/**
 * Jedna úloha převodu — řádek `imports_core_jobs` ({@see JobLog}, #185 D59,
 * task U1).
 *
 * Uložený stav je jen to, co proces stihl zapsat. Co má vidět čtenář, říká
 * {@see effectiveState()}: úloha, která zůstala `running`, ačkoli ji žádný
 * proces nedělá, je **přerušená** —
 *
 * - nikdo ji do lhůty nepřevzal (proces se nespustil nebo spadl před
 *   převzetím), nebo
 * - zámek zdroje nikdo nedrží a od založení uběhla lhůta (proces spadl
 *   uprostřed běhu).
 *
 * Do lhůty je `running` živá bez dotazu na zámek: proces teprve startuje
 * a sonda zámku by se s ním mohla srazit.
 */
final readonly class Job
{
    public const string KIND_FETCH = 'fetch';
    /** Přestavět z rozhodnutí (#185 D72, #196 D146): reset zdroje dat, `ds-upgrade`, obnova map a převod z rozhodnutí. */
    public const string KIND_REBUILD = 'rebuild';
    /** Převod záznamů oblasti `records` (#185 D113, D118) — Převést a Zkontrolovat. */
    public const string KIND_RECORDS = 'records';
    /**
     * Začít od začátku (#196 D146–D148): zahození rozhodnutí převodu, reset
     * zdroje dat a `ds-upgrade` — zdroj je pak jako hned po načtení snímku.
     */
    public const string KIND_START_OVER = 'startOver';
    public const array KINDS = [self::KIND_FETCH, self::KIND_REBUILD, self::KIND_RECORDS, self::KIND_START_OVER];

    public const string MODE_SNAPSHOT = 'snapshot';
    public const string MODE_ATTACHMENTS = 'attachments';
    /** Jediný režim úloh Přestavět z rozhodnutí a Začít od začátku — reset se týká celého zdroje dat. */
    public const string MODE_ALL = 'all';
    /** Převod záznamů: Převést. */
    public const string MODE_CONVERT = 'convert';
    /** Převod záznamů: Zkontrolovat — tentýž běh bez zápisu do cíle (D118). */
    public const string MODE_CHECK = 'check';
    /** Režimy podle druhu úlohy. */
    public const array MODES = [
        self::KIND_FETCH => [self::MODE_SNAPSHOT, self::MODE_ATTACHMENTS],
        self::KIND_REBUILD => [self::MODE_ALL],
        self::KIND_RECORDS => [self::MODE_CONVERT, self::MODE_CHECK],
        self::KIND_START_OVER => [self::MODE_ALL],
    ];

    public const string STATE_RUNNING = 'running';
    public const string STATE_DONE = 'done';
    public const string STATE_FAILED = 'failed';
    /** Jen odvozený stav — do databáze se nezapisuje. */
    public const string STATE_INTERRUPTED = 'interrupted';
    public const array STATES = [self::STATE_RUNNING, self::STATE_DONE, self::STATE_FAILED, self::STATE_INTERRUPTED];
    public const array FINAL_STATES = [self::STATE_DONE, self::STATE_FAILED];

    public const string ORIGIN_APP = 'app';
    public const string ORIGIN_CLI = 'cli';
    public const array ORIGINS = [self::ORIGIN_APP, self::ORIGIN_CLI];

    public const string PHASE_CHECK = 'check';
    public const string PHASE_PACKAGE = 'package';
    public const string PHASE_LOAD = 'load';
    public const string PHASE_ATTACHMENTS = 'attachments';
    public const string PHASE_ATTACHMENTS_CHECK = 'attachmentsCheck';
    /** Zahození rozhodnutí převodu (#196 D148) — první fáze úlohy Začít od začátku, před resetem. */
    public const string PHASE_DISCARD = 'discard';
    /** Fáze úloh Přestavět z rozhodnutí a Začít od začátku: mazání dat a zakládání schématu; mapy sdílí přestavba s načtením snímku. */
    public const string PHASE_RESET = 'reset';
    public const string PHASE_UPGRADE = 'upgrade';
    public const string PHASE_MAPS = 'maps';
    /** Převod oblastí z rozhodnutí — fáze přestavby (D72). */
    public const string PHASE_CONVERT = 'convert';
    /** Převod záznamů (D113) — fáze úlohy `records` v režimu `convert` a poslední fáze přestavby. */
    public const string PHASE_RECORDS = 'records';
    /** Kontrola záznamů bez zápisu (D118) — fáze úlohy `records` v režimu `check`. */
    public const string PHASE_RECORDS_CHECK = 'recordsCheck';
    public const array PHASES = [
        self::PHASE_CHECK, self::PHASE_PACKAGE, self::PHASE_LOAD,
        self::PHASE_ATTACHMENTS, self::PHASE_ATTACHMENTS_CHECK,
        self::PHASE_DISCARD, self::PHASE_RESET, self::PHASE_UPGRADE, self::PHASE_MAPS, self::PHASE_CONVERT,
        self::PHASE_RECORDS, self::PHASE_RECORDS_CHECK,
    ];
    /** Fáze, ve kterých se stahuje a průběh v bajtech dává smysl. */
    public const array DOWNLOAD_PHASES = [self::PHASE_PACKAGE, self::PHASE_ATTACHMENTS];
    /** Fáze, jejichž průběh je počet záznamů. */
    public const array COUNT_PHASES = [self::PHASE_RECORDS, self::PHASE_RECORDS_CHECK];

    public const string UNIT_BYTES = 'bytes';
    public const string UNIT_COUNT = 'count';

    /** Lhůta na start a převzetí odpojeného procesu (sekundy). */
    public const int START_GRACE_SECONDS = 30;

    public function __construct(
        public int $id,
        public string $kind,
        public int $sourceId,
        public ?string $sourceCode,
        public ?string $mode,
        public string $state,
        public string $origin,
        public ?int $user,
        public ?string $osUser,
        public \DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $takenAt,
        public ?\DateTimeImmutable $finishedAt,
        public ?string $phase,
        public ?int $progressDone,
        public ?int $progressTotal,
        public ?\DateTimeImmutable $progressAt,
        public ?int $snapshot,
        public ?string $attState,
        public ?string $message,
        public ?string $outputTail,
        public ?string $area = null,
    ) {
    }

    /** @param array<string, mixed> $row řádek úlohy, nepovinně s `source_code` */
    public static function fromRow(array $row): self
    {
        $int = static fn (string $key): ?int => ($row[$key] ?? null) !== null ? (int) $row[$key] : null;
        $string = static fn (string $key): ?string => ($row[$key] ?? null) !== null ? (string) $row[$key] : null;

        return new self(
            id: (int) $row['id'],
            kind: (string) $row['kind'],
            sourceId: (int) $row['source'],
            sourceCode: $string('source_code'),
            mode: $string('mode'),
            state: (string) $row['state'],
            origin: (string) $row['origin'],
            user: $int('user'),
            osUser: $string('os_user'),
            startedAt: self::dateOf($row['started_at'] ?? null) ?? new \DateTimeImmutable('@0'),
            takenAt: self::dateOf($row['taken_at'] ?? null),
            finishedAt: self::dateOf($row['finished_at'] ?? null),
            phase: $string('phase'),
            progressDone: $int('progress_done'),
            progressTotal: $int('progress_total'),
            progressAt: self::dateOf($row['progress_at'] ?? null),
            snapshot: $int('snapshot'),
            attState: $string('att_state'),
            message: $string('message'),
            outputTail: $string('output_tail'),
            area: $string('area'),
        );
    }

    /**
     * Stav, jak ho má vidět čtenář (U1).
     *
     * @param \Closure(): bool $lockHeld drží zámek zdroje nějaký proces?
     *     Volá se jen u `running` úlohy po lhůtě — dřív není potřeba.
     */
    public function effectiveState(\Closure $lockHeld, \DateTimeImmutable $now): string
    {
        if ($this->state !== self::STATE_RUNNING) {
            return $this->state;
        }
        if ($now->getTimestamp() - $this->startedAt->getTimestamp() <= self::START_GRACE_SECONDS) {
            return self::STATE_RUNNING;
        }
        if ($this->takenAt === null) {
            return self::STATE_INTERRUPTED;
        }
        return $lockHeld() ? self::STATE_RUNNING : self::STATE_INTERRUPTED;
    }

    /**
     * Průběh stahování `{done, total}`, jen ve fázi stahování se známým
     * celkem; `done` nepřeroste `total` (zdroj mohl mezitím narůst).
     *
     * @return array{done: int, total: int}|null
     */
    public function downloadProgress(): ?array
    {
        $progress = $this->progress();
        return $progress === null || $progress['unit'] !== self::UNIT_BYTES
            ? null
            : ['done' => $progress['done'], 'total' => $progress['total']];
    }

    /**
     * Průběh fáze `{done, total, unit}` — bajty při stahování, počet
     * záznamů při převodu záznamů; jen se známým celkem. `done` nepřeroste
     * `total`.
     *
     * @return array{done: int, total: int, unit: string}|null
     */
    public function progress(): ?array
    {
        $unit = match (true) {
            in_array($this->phase, self::DOWNLOAD_PHASES, true) => self::UNIT_BYTES,
            in_array($this->phase, self::COUNT_PHASES, true) => self::UNIT_COUNT,
            default => null,
        };
        if ($unit === null || $this->progressDone === null || $this->progressTotal === null || $this->progressTotal <= 0) {
            return null;
        }
        return ['done' => max(0, min($this->progressDone, $this->progressTotal)), 'total' => $this->progressTotal, 'unit' => $unit];
    }

    /**
     * Je to úloha převodu (nebo kontroly) záznamů této oblasti? Přestavba
     * oblast nenese — záznamy převádí jako svou poslední fázi po oblastech.
     */
    public function isRecordsOf(string $areaId): bool
    {
        return $this->kind === self::KIND_RECORDS && $this->area === $areaId;
    }

    /** Trvání v sekundách: do konce, u neukončené úlohy do `$now`. */
    public function durationSeconds(\DateTimeImmutable $now): int
    {
        return max(0, ($this->finishedAt ?? $now)->getTimestamp() - $this->startedAt->getTimestamp());
    }

    private static function dateOf(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeImmutable) {
            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }
        try {
            return new \DateTimeImmutable((string) $value);
        } catch (\Exception) {
            return null;
        }
    }
}
