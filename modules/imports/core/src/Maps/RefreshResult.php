<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Výsledek obnovy map zdroje převodu (#185 task U5): období, za které se
 * počítala statistika, výsledek po mapách a čas běhu.
 */
final readonly class RefreshResult
{
    /** @param list<MapRefreshResult> $maps */
    public function __construct(
        public string $source,
        public int $snapshotId,
        public ?string $periodFrom,
        public string $periodTo,
        public array $maps,
        public float $seconds,
    ) {
    }

    public function created(): int
    {
        return array_sum(array_map(static fn (MapRefreshResult $map): int => $map->created, $this->maps));
    }

    public function updated(): int
    {
        return array_sum(array_map(static fn (MapRefreshResult $map): int => $map->updated, $this->maps));
    }

    public function vanished(): int
    {
        return array_sum(array_map(static fn (MapRefreshResult $map): int => $map->vanished, $this->maps));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'snapshot' => $this->snapshotId,
            'period' => ['from' => $this->periodFrom, 'to' => $this->periodTo],
            'seconds' => round($this->seconds, 3),
            'maps' => array_map(static fn (MapRefreshResult $map): array => $map->toArray(), $this->maps),
        ];
    }
}
