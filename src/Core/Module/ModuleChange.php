<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

/**
 * Jedna změna modulů zdroje dat — řádek `core_system_module_changes`
 * ({@see ModuleChangeLog}, #178 D11, U1).
 *
 * Uložený stav je jen to, co proces stihl zapsat. Co stránka i příkaz
 * potřebují vědět, říká {@see effectiveState()}: změna, která zůstala
 * `running`, ačkoli zámek zdroje dat nikdo nedrží a od založení uběhla
 * lhůta na start procesu, je **přerušená** — po zápisu `main.json`
 * Nedokončená, před ním neúspěšná (nic se nestalo).
 */
final readonly class ModuleChange
{
    public const string ACTION_ENABLE = 'enable';
    public const string ACTION_DISABLE = 'disable';
    /** Dokončení nedokončené změny — `ds-upgrade` pod zámkem (`ds-module finish`). */
    public const string ACTION_UPGRADE = 'upgrade';

    public const string SOURCE_APP = 'app';
    public const string SOURCE_CLI = 'cli';

    public const string STATE_RUNNING = 'running';
    public const string STATE_DONE = 'done';
    public const string STATE_FAILED = 'failed';
    public const string STATE_INCOMPLETE = 'incomplete';

    /** Lhůta na start odpojeného procesu (sekundy) — do ní je `running` bez zámku živé. */
    public const int START_GRACE_SECONDS = 30;

    /**
     * @param list<array<string, mixed>> $findings nálezy kontrol před vypnutím
     */
    public function __construct(
        public int $id,
        public string $module,
        public string $action,
        public string $source,
        public ?int $user,
        public ?string $osUser,
        public string $state,
        public bool $configWritten,
        public bool $forced,
        public array $findings,
        public ?string $message,
        public ?string $outputTail,
        public \DateTimeImmutable $created,
        public ?\DateTimeImmutable $finished,
        public ?\DateTimeImmutable $completedLater,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $findings = $row['findings'] ?? null;
        if (is_string($findings)) {
            $findings = json_decode($findings, true);
        }

        return new self(
            id: (int) $row['id'],
            module: (string) $row['module'],
            action: (string) $row['action'],
            source: (string) $row['source'],
            user: ($row['user'] ?? null) !== null ? (int) $row['user'] : null,
            osUser: ($row['os_user'] ?? null) !== null ? (string) $row['os_user'] : null,
            state: (string) $row['state'],
            configWritten: (bool) ($row['config_written'] ?? false),
            forced: (bool) ($row['forced'] ?? false),
            findings: is_array($findings) ? array_values($findings) : [],
            message: ($row['message'] ?? null) !== null ? (string) $row['message'] : null,
            outputTail: ($row['output_tail'] ?? null) !== null ? (string) $row['output_tail'] : null,
            created: self::dateOf($row['created']) ?? new \DateTimeImmutable('@0'),
            finished: self::dateOf($row['finished'] ?? null),
            completedLater: self::dateOf($row['completed_later'] ?? null),
        );
    }

    /**
     * Stav, jak ho má vidět čtenář (U1).
     *
     * @param bool $lockHeld drží zámek zdroje dat někdo **jiný** než čtenář
     *     (čtenář, který zámek drží sám, ví, že žádná jiná změna neběží)
     */
    public function effectiveState(bool $lockHeld, \DateTimeImmutable $now): string
    {
        if ($this->state !== self::STATE_RUNNING || $lockHeld) {
            return $this->state;
        }
        if ($now->getTimestamp() - $this->created->getTimestamp() <= self::START_GRACE_SECONDS) {
            return self::STATE_RUNNING;
        }
        return $this->configWritten ? self::STATE_INCOMPLETE : self::STATE_FAILED;
    }

    /** Změna zůstala `running`, ale žádný proces ji už nedělá. */
    public function isInterrupted(bool $lockHeld, \DateTimeImmutable $now): bool
    {
        return $this->state === self::STATE_RUNNING
            && $this->effectiveState($lockHeld, $now) !== self::STATE_RUNNING;
    }

    /**
     * Nedokončená změna, kterou ještě žádný upgrade neuzavřel — stránka
     * ukáže *Nedokončeno* a nabídne Dokončit (D6, U3).
     */
    public function isOpenIncomplete(bool $lockHeld, \DateTimeImmutable $now): bool
    {
        return $this->completedLater === null
            && $this->effectiveState($lockHeld, $now) === self::STATE_INCOMPLETE;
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
