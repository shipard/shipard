<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Skupina položek mapy, které míří na jeden cíl (#225 D13) — v cíli se
 * sloučí do jednoho záznamu.
 */
final readonly class MergedGroup
{
    /**
     * @param string $targetRef společný cíl — reference `@klíč`
     * @param list<array<string, mixed>> $entries řádky položek skupiny, podle klíče zdroje
     */
    public function __construct(public string $targetRef, public array $entries)
    {
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /** @return list<string> klíče zdroje položek skupiny */
    public function sourceKeys(): array
    {
        return array_map(static fn (array $entry): string => (string) $entry['source_key'], $this->entries);
    }

    /** Je položka členem skupiny? */
    public function has(int $entryId): bool
    {
        foreach ($this->entries as $entry) {
            if ((int) $entry['id'] === $entryId) {
                return true;
            }
        }
        return false;
    }
}
