<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

/**
 * Výsledek obnovy jedné mapy (#185 task U5): kolik položek přibylo, kolik
 * se aktualizovalo a kolik v aktivním snímku chybí, rozpad všech položek
 * mapy po obnově podle stavu a akce a kolik schválených „stejný kód“ se
 * vrátilo k rozhodnutí, protože jejich cíl zmizel (#195 D153).
 */
final readonly class MapRefreshResult
{
    /**
     * @param array<string, int> $byState stav → počet položek po obnově
     * @param array<string, int> $byAction akce → počet (`none` = bez akce)
     */
    public function __construct(
        public string $mapId,
        public string $targetTable,
        public string $policy,
        public int $created,
        public int $updated,
        public int $vanished,
        public array $byState,
        public array $byAction,
        public int $revertedSameCode = 0,
    ) {
    }

    public function total(): int
    {
        return array_sum($this->byState);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'map' => $this->mapId,
            'targetTable' => $this->targetTable,
            'policy' => $this->policy,
            'entries' => $this->total(),
            'new' => $this->created,
            'updated' => $this->updated,
            'vanished' => $this->vanished,
            'byState' => $this->byState,
            'byAction' => $this->byAction,
            'revertedSameCode' => $this->revertedSameCode,
        ];
    }
}
