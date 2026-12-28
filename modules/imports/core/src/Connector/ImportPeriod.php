<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;

/**
 * Převáděné období (#185 D33, D34, task U2): od začátku roku do konce
 * snímku. Bez začátku (`from === null`) celá historie.
 *
 * Zdroj převodu má období dvě (#225 D6): **používané** ({@see ofUsage()} —
 * statistika a návrhy map) a **záznamů** ({@see ofRecords()} — doklady).
 * Konektor dostává vždy jedno z nich a rozdíl neřeší.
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
     * **Používané období** zdroje převodu nad snímkem (#225 D6): od začátku
     * roku, od kterého se osoby a položky berou jako používané
     * (`usage_from`), do času snímku — statistika a návrhy map, návrhy
     * způsobu oblastí. U zdroje bez vybraného rozsahu od začátku prvního
     * převáděného roku, jako dřív.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     */
    public static function ofUsage(array $source, string $snapshotAt): self
    {
        return self::until(SourceScope::ofSource($source)->usageStart(), $snapshotAt);
    }

    /**
     * **Období záznamů** zdroje převodu nad snímkem (#225 D6): od začátku
     * prvního převáděného roku (`convert_from`) do času snímku — doklady
     * a návrhy parametrů. Když se doklady nepřevádějí, používané období.
     *
     * Z řádku zdroje se období skládá jen tady a v {@see ofUsage()}.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     */
    public static function ofRecords(array $source, string $snapshotAt): self
    {
        return self::until(SourceScope::ofSource($source)->recordsStart(), $snapshotAt);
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
