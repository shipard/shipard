<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Texts;

/**
 * Výsledek obnovy map zdroje převodu (#185 task U5): období, za které se
 * počítala statistika, výsledek po mapách, počet návrhů způsobu oblastí
 * a čas běhu. Mapy konektoru pro oblast, kterou plán zdroje dat nemá
 * (D125), obnova přeskakuje — nese je `skipped` a souhrn je vypíše
 * ({@see skippedLines()}); schválená „stejný kód“ vrácená k rozhodnutí
 * (#195 D153) sčítá {@see revertedSameCode()} a souhrn je ohlásí jednou
 * větou ({@see revertedLines()}).
 */
final readonly class RefreshResult
{
    /**
     * @param list<MapRefreshResult> $maps
     * @param int|null $areaModeProposals kolik oblastí má od zdroje návrh
     *        způsobu (D82); `null` = obnova jedné mapy, návrhy se nepočítaly
     * @param list<array{map: string, area: string}> $skipped mapy konektoru
     *        mimo plán zdroje dat ({@see \Shipard\Module\Imports\Core\Connector\PlanScope})
     */
    public function __construct(
        public string $source,
        public int $snapshotId,
        public ?string $periodFrom,
        public string $periodTo,
        public array $maps,
        public float $seconds,
        public ?int $areaModeProposals = null,
        public array $skipped = [],
    ) {
    }

    /**
     * Řádky souhrnu o přeskočených mapách — jedna věta na mapu, stejná
     * v konzoli i v odpovědi akce.
     *
     * @return list<string>
     */
    public function skippedLines(?ConfigRuntime $config): array
    {
        return array_map(
            static fn (array $skipped): string => Texts::t(
                $config,
                'refresh.skipped',
                'Skipped: map {map} — the plan of the data source has no area {area}.',
                $skipped,
            ),
            $this->skipped,
        );
    }

    /**
     * Řádek souhrnu o schválených „stejný kód“, která obnova vrátila
     * k rozhodnutí (#195 D153) — jedna věta, prázdné bez takových položek.
     *
     * @return list<string>
     */
    public function revertedLines(?ConfigRuntime $config): array
    {
        $count = $this->revertedSameCode();
        return $count === 0 ? [] : [Texts::t(
            $config,
            'refresh.revertedSameCode',
            'Approved “same code” entries returned to decision: {count} — their target is not in the data.',
            ['count' => $count],
        )];
    }

    /** Schválená „stejný kód“ vrácená k rozhodnutí přes všechny mapy (#195 D153). */
    public function revertedSameCode(): int
    {
        return array_sum(array_map(static fn (MapRefreshResult $map): int => $map->revertedSameCode, $this->maps));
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
            'skipped' => $this->skipped,
            'revertedSameCode' => $this->revertedSameCode(),
        ] + ($this->areaModeProposals === null ? [] : ['areaModeProposals' => $this->areaModeProposals]);
    }
}
