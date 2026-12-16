<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\MailRouter;

/**
 * Snímek posledního reportu mail-routeru (#208 U17) nad sloupci
 * `hosting_core_mail_routers.last_report` a `last_report_at`. **Jediná
 * třída, která čte JSON snímku** — upozornění i viewery dostávají odsud
 * typované hodnoty. Chybějící, poškozený nebo neúplný snímek = „bez
 * reportu“ (`hasReport()` false), nikdy výjimka.
 *
 * Tvar snímku zapisuje `RouterReport::snapshot()`.
 */
final class RouterSnapshot
{
    /**
     * @param array<string, string> $services
     */
    private function __construct(
        private readonly ?\DateTimeImmutable $reportedAt,
        public readonly ?string $generatedAt,
        public readonly ?string $version,
        public readonly ?string $revision,
        public readonly ?int $schemaVersion,
        public readonly array $services,
        public readonly int $pending,
        public readonly int $inFlight,
        public readonly int $inFlightStale,
        public readonly int $deadLetter,
        public readonly ?int $oldestPendingAge,
        public readonly bool $lookupValid,
        public readonly int $lookupHosts,
        public readonly int $lookupDataSources,
        public readonly bool $lookupSyncConfigured,
        public readonly ?\DateTimeImmutable $lookupLastSyncOkAt,
        public readonly ?\DateTimeImmutable $lookupChangedAt,
    ) {}

    /** @param array<string, mixed> $row řádek routeru (stačí `last_report`, `last_report_at`) */
    public static function fromRow(array $row): self
    {
        $reportedAt = self::localTime($row['last_report_at'] ?? null);
        $raw = $row['last_report'] ?? null;
        $data = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);

        if ($reportedAt === null || !is_array($data)
            || !is_array($data['router'] ?? null)
            || !is_array($data['queue'] ?? null)
            || !is_array($data['lookup'] ?? null)
            || !is_array($data['services'] ?? null)
        ) {
            return self::empty();
        }

        $router = $data['router'];
        $queue = $data['queue'];
        $lookup = $data['lookup'];
        $services = [];
        foreach ($data['services'] as $name => $state) {
            if (is_string($state)) {
                $services[(string) $name] = $state;
            }
        }

        return new self(
            $reportedAt,
            self::str($data['generatedAt'] ?? null),
            self::str($router['version'] ?? null),
            self::str($router['revision'] ?? null),
            self::int($router['schemaVersion'] ?? null),
            $services,
            self::int($queue['pending'] ?? null) ?? 0,
            self::int($queue['inFlight'] ?? null) ?? 0,
            self::int($queue['inFlightStale'] ?? null) ?? 0,
            self::int($queue['deadLetter'] ?? null) ?? 0,
            self::int($queue['oldestPendingAge'] ?? null),
            ($lookup['valid'] ?? false) === true,
            self::int($lookup['hosts'] ?? null) ?? 0,
            self::int($lookup['dataSources'] ?? null) ?? 0,
            ($lookup['syncConfigured'] ?? false) === true,
            self::isoTime($lookup['lastSyncOkAt'] ?? null),
            self::isoTime($lookup['changedAt'] ?? null),
        );
    }

    /**
     * Stáří posledního reportu jen z `last_report_at` (řádek seznamu, který
     * snímek nenačítá); bez reportu `null`.
     *
     * @param array<string, mixed> $row
     */
    public static function reportAge(array $row, \DateTimeImmutable $now): ?int
    {
        $reportedAt = self::localTime($row['last_report_at'] ?? null);
        return $reportedAt === null ? null : $now->getTimestamp() - $reportedAt->getTimestamp();
    }

    public static function empty(): self
    {
        return new self(null, null, null, null, null, [], 0, 0, 0, 0, null, false, 0, 0, false, null, null);
    }

    public function hasReport(): bool
    {
        return $this->reportedAt !== null;
    }

    /** Čas hostingu, kdy report přišel (`last_report_at`). */
    public function reportedAt(): ?\DateTimeImmutable
    {
        return $this->reportedAt;
    }

    /** Stáří reportu v sekundách vůči `$now`; bez reportu `null`. */
    public function ageSeconds(\DateTimeImmutable $now): ?int
    {
        return $this->reportedAt === null ? null : $now->getTimestamp() - $this->reportedAt->getTimestamp();
    }

    /** @return array<string, string> služba → stav, jen služby, které nejsou `active` */
    public function servicesDown(): array
    {
        return array_filter($this->services, static fn (string $state): bool => $state !== 'active');
    }

    private static function str(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    /** Sloupec datetime — Dibi vrací DateTime i řetězec. */
    private static function localTime(mixed $value): ?\DateTimeImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /** Čas ISO 8601 z reportu (s časovou zónou). */
    private static function isoTime(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
