<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

/**
 * Co plniči výchozích dat v cíli chybí (#185 D84) — čistá data z
 * {@see StandardFill::missing()}.
 */
final readonly class StandardMissing
{
    /** Druh osnovy (`economy.accountChart`) není rozhodnutý — není jasné, kterou osnovu doplnit. */
    public const BLOCKED_NO_CHART_KIND = 'noChartKind';
    /** Seed soubor výchozích dat chybí. */
    public const BLOCKED_NO_SEED = 'noSeed';

    /**
     * @param int $count kolik řádků by plnič doplnil
     * @param list<string> $keys klíče chybějících řádků, které klíč mají
     *        (čísla účtů, kódy saldokont) — může jich být méně než `count`
     * @param string|null $blocked kód důvodu (`BLOCKED_*`), proč doplnit
     *        nejde; `null` = doplnit jde
     */
    public function __construct(
        public int $count = 0,
        public array $keys = [],
        public ?string $blocked = null,
    ) {
    }

    public static function none(): self
    {
        return new self();
    }

    /** @param list<string> $keys */
    public static function ofKeys(array $keys): self
    {
        return new self(count($keys), array_values($keys));
    }

    public static function blocked(string $reason): self
    {
        return new self(blocked: $reason);
    }

    /** Nic nechybí a nic doplnění nebrání. */
    public function isSettled(): bool
    {
        return $this->count === 0 && $this->blocked === null;
    }
}
