<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Převáděné období (#185 D33, D34, task U2): od začátku prvního převáděného
 * roku do konce snímku. Bez zvoleného roku (`from === null`) celá historie.
 * Statistika hodnot map se počítá v něm.
 */
final readonly class ImportPeriod
{
    /**
     * @param string|null $from začátek období `YYYY-MM-DD`, `null` = bez omezení
     * @param string $to konec období — datum snímku `YYYY-MM-DD`
     */
    public function __construct(
        public ?string $from,
        public string $to,
    ) {
        if ($from !== null && !self::isDate($from)) {
            throw new \InvalidArgumentException('Import period: from must be a date YYYY-MM-DD');
        }
        if (!self::isDate($to)) {
            throw new \InvalidArgumentException('Import period: to must be a date YYYY-MM-DD');
        }
    }

    /** Období od prvního převáděného roku do času snímku (datum i s časem). */
    public static function until(?string $from, string $snapshotAt): self
    {
        return new self($from === null || $from === '' ? null : substr($from, 0, 10), substr($snapshotAt, 0, 10));
    }

    /**
     * Převáděné období zdroje převodu nad snímkem: od začátku jeho prvního
     * převáděného roku (`convert_from`) do času snímku. Jediné místo, kde se
     * z řádku zdroje období skládá — mapy i návrhy parametrů ho mají stejné.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     */
    public static function ofSource(array $source, string $snapshotAt): self
    {
        $from = $source['convert_from'] ?? null;
        if ($from instanceof \DateTimeInterface) {
            $from = $from->format('Y-m-d');
        }
        return self::until(is_string($from) ? $from : null, $snapshotAt);
    }

    public function isWholeHistory(): bool
    {
        return $this->from === null;
    }

    /** Spodní hranice pro SQL — bez zvoleného roku datum před vší historií. */
    public function fromOrMin(): string
    {
        return $this->from ?? '0001-01-01';
    }

    public function contains(string $date): bool
    {
        $day = substr($date, 0, 10);
        return $day >= $this->fromOrMin() && $day <= $this->to;
    }

    public static function isDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
