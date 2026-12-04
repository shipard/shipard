<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Zúžení běhu převodu záznamů (#185 D118, task import-records U2, U7) — pro
 * konzoli a ladění: klíče, skupiny, datum od–do a limit. Prázdný filtr je
 * celý běh; jen ten pozná záznamy, které ze zdroje zmizely.
 */
final readonly class RecordFilter
{
    /**
     * @param list<string> $keys jen tyto klíče záznamů
     * @param list<string> $groups jen tyto skupiny
     * @param string|null $from datum záznamu od `YYYY-MM-DD` (včetně)
     * @param string|null $to datum záznamu do `YYYY-MM-DD` (včetně)
     * @param int|null $limit nejvýš tolik záznamů
     */
    public function __construct(
        public array $keys = [],
        public array $groups = [],
        public ?string $from = null,
        public ?string $to = null,
        public ?int $limit = null,
    ) {
        foreach (['from' => $from, 'to' => $to] as $name => $date) {
            if ($date !== null && !ImportPeriod::isDate($date)) {
                throw new \InvalidArgumentException("Record filter: {$name} must be a date YYYY-MM-DD");
            }
        }
        if ($from !== null && $to !== null && $from > $to) {
            throw new \InvalidArgumentException('Record filter: from must not be after to');
        }
        if ($limit !== null && $limit < 1) {
            throw new \InvalidArgumentException('Record filter: limit must be at least 1');
        }
    }

    public static function all(): self
    {
        return new self();
    }

    /** Celý běh — bez zúžení. */
    public function isAll(): bool
    {
        return $this->keys === [] && $this->groups === [] && $this->from === null && $this->to === null && $this->limit === null;
    }

    /**
     * Projde záznam filtrem? Limit sem nepatří — počítá ho ten, kdo záznamy
     * vydává.
     */
    public function matches(string $key, string $group, ?string $date): bool
    {
        if ($this->keys !== [] && !in_array($key, $this->keys, true)) {
            return false;
        }
        if ($this->groups !== [] && !in_array($group, $this->groups, true)) {
            return false;
        }
        if ($this->from !== null && ($date === null || $date < $this->from)) {
            return false;
        }
        return $this->to === null || ($date !== null && $date <= $this->to);
    }
}
