<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Overview;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Areas\AreaFocus;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\PlanScope;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Stav převodu jednoho zdroje načtený z evidence (#185 D40, task U2, U4):
 * aktivní snímek, mapy s počty položek a z toho {@see ConversionState}.
 * Tři dotazy do zdroje dat a z evidence úloh poslední úloha načtení snímku
 * (D61) a poslední z přestavby a Začít od začátku (D72, #196 D146); surovou
 * vrstvu nečte.
 *
 * Mapa je **neaktuální**, když nemá obnovu, její statistika je za jiné
 * období, než dává první převáděný rok, nebo byla obnovená dřív, než se
 * načetl dnešní aktivní snímek.
 */
final readonly class ConversionStatus
{
    /**
     * @param array<string, mixed>|null $snapshot aktivní snímek zdroje
     * @param list<array<string, mixed>> $maps řádky map zdroje
     * @param array<int, MapCounts> $counts id mapy → počty položek
     * @param list<int> $staleMaps id neaktuálních map
     * @param Job|null $lastFetch poslední úloha načtení snímku zdroje
     * @param string|null $lastFetchState její stav, jak ho má vidět čtenář
     *        (včetně odvozeného *Přerušeno*)
     * @param Job|null $runningJob úloha, která pro zdroj právě běží
     *        (jakéhokoli druhu)
     */
    private function __construct(
        public ?array $snapshot,
        public bool $hasConnector,
        public array $maps,
        public array $counts,
        public array $staleMaps,
        public ConversionState $state,
        public ?Job $lastFetch = null,
        public ?string $lastFetchState = null,
        public ?Job $runningJob = null,
    ) {
    }

    /**
     * @param array<string, mixed> $source řádek zdroje převodu
     * @param ConversionPlan $plan plán převodu, jak ho vidí zdroj dat — mapa
     *        pro oblast mimo něj (krok vypnutého modulu) se do stavu
     *        nepočítá: obnova ji přeskakuje ({@see PlanScope}, D125)
     * @param JobLog|null $jobs evidence úloh; bez ní (a bez její tabulky) se úlohy do stavu nepočítají
     */
    public static function load(
        DataSourceConnection $db,
        ImportConnectors $connectors,
        array $source,
        ConversionPlan $plan,
        ?JobLog $jobs = null,
    ): self {
        $sourceId = (int) $source['id'];
        $kind = (string) $source['source_kind'];
        $store = new MapStore($db);

        $snapshot = (new RawRegistry($db))->activeSnapshot($sourceId);
        $maps = $store->mapsOf($sourceId);
        $counts = $store->entryCounts($sourceId);

        // Mapy jsou spočítané za používané období (#225 D6) — u zdroje bez
        // vybraného rozsahu od prvního převáděného roku.
        $scope = SourceScope::ofSource($source);
        $usageFrom = $scope->usageStart();
        $loadedAt = self::stamp($snapshot['loaded_at'] ?? null);
        $stale = [];
        $byKey = [];
        foreach ($maps as $map) {
            $byKey[(string) $map['map_id']] = $map;
            if (self::isStale($map, $usageFrom, $loadedAt)) {
                $stale[] = (int) $map['id'];
            }
        }

        // Aktuální jsou mapy tehdy, když má řádek každá mapa konektoru
        // a žádná z nich není neaktuální. Mapy, které konektor už
        // nedefinuje, obnovit nejdou a krok neblokují — stejně jako mapy
        // pro oblast mimo plán zdroje dat, které obnova přeskakuje.
        $mapsCurrent = true;
        $connector = $connectors->get($kind);
        foreach ($connector === null ? [] : PlanScope::maps($connector, $plan) as $definition) {
            $map = $byKey[$definition->id] ?? null;
            if ($map === null || in_array((int) $map['id'], $stale, true)) {
                $mapsCurrent = false;
                break;
            }
        }

        $unmapped = 0;
        $proposed = [];
        foreach ($maps as $map) {
            if ((string) $map['policy'] === MapPolicy::Skip->value) {
                continue;
            }
            // Dříve obnovená mapa oblasti, kterou plán zdroje dat už nemá
            // (vypnutý modul): položky zůstávají, rozhodovat je není kde.
            if (is_string($map['area'] ?? null) && $map['area'] !== '' && !PlanScope::has($plan, $map['area'])) {
                continue;
            }
            $mapCounts = $counts[(int) $map['id']] ?? null;
            if ($mapCounts === null) {
                continue;
            }
            $unmapped += $mapCounts->pendingUnmapped;
            foreach ($mapCounts->pendingProposed as $proposer => $count) {
                $proposed[$proposer] = ($proposed[$proposer] ?? 0) + $count;
            }
        }

        $hasJobs = $jobs !== null && $jobs->available();
        // Na zdroj běží nejvýš jedna úloha — bez ohledu na druh (D59).
        $runningJob = $hasJobs ? $jobs->runningOf($sourceId) : null;
        $lastFetch = $hasJobs ? $jobs->lastOf($sourceId, Job::KIND_FETCH) : null;
        $lastFetchState = $lastFetch === null ? null : $jobs->effectiveState($lastFetch);
        // Z přestavby a Začít od začátku rozhoduje ta, která běžela naposled
        // (#196 D146) — starší selhaná úloha druhého druhu se nepočítá.
        $lastReset = $hasJobs ? $jobs->lastOfKinds($sourceId, [Job::KIND_REBUILD, Job::KIND_START_OVER]) : null;
        $lastResetState = $lastReset === null ? null : $jobs->effectiveState($lastReset);
        $unfinished = [Job::STATE_FAILED, Job::STATE_INTERRUPTED];
        $resetFailed = in_array($lastResetState, $unfinished, true);

        return new self(
            snapshot: $snapshot,
            hasConnector: $connectors->has($kind),
            maps: $maps,
            counts: $counts,
            staleMaps: $stale,
            state: new ConversionState(
                hasSnapshot: $snapshot !== null,
                hasConnector: $connectors->has($kind),
                redacted: $snapshot !== null && ($snapshot['redacted'] ?? null) !== null,
                yearChosen: $scope->isSet(),
                mapsCurrent: $mapsCurrent,
                unmapped: $unmapped,
                proposed: $proposed,
                jobRunning: $runningJob !== null,
                // Poslední úloha svého druhu — po ní tedy žádná úspěšná není.
                fetchFailed: in_array($lastFetchState, $unfinished, true),
                rebuildFailed: $resetFailed && $lastReset?->kind === Job::KIND_REBUILD,
                startOverFailed: $resetFailed && $lastReset?->kind === Job::KIND_START_OVER,
                sourceLocked: (string) ($source['state'] ?? '') === SourceState::Locked->value,
            ),
            lastFetch: $lastFetch,
            lastFetchState: $lastFetchState,
            runningJob: $runningJob,
        );
    }

    /**
     * Další krok převodu zdroje.
     *
     * @param AreaFocus|null $focus oblast plánu, na které převod stojí
     *        ({@see \Shipard\Module\Imports\Core\Areas\PlanStatus::focus()});
     *        `null` = plán je hotový, nebo se zdroje netýká (zamčený zdroj)
     */
    public function nextStep(?AreaFocus $focus): NextStep
    {
        return $this->state->withFocus($focus)->nextStep();
    }

    public function isStaleMap(int $mapId): bool
    {
        return in_array($mapId, $this->staleMaps, true);
    }

    /** Čas poslední obnovy kterékoli mapy zdroje. */
    public function lastRefresh(): mixed
    {
        $last = null;
        foreach ($this->maps as $map) {
            $stamp = self::stamp($map['refreshed_at'] ?? null);
            if ($stamp !== null && ($last === null || $stamp > self::stamp($last))) {
                $last = $map['refreshed_at'];
            }
        }
        return $last;
    }

    /** @param array<string, mixed> $map */
    private static function isStale(array $map, ?string $usageFrom, ?int $snapshotLoadedAt): bool
    {
        $refreshedAt = self::stamp($map['refreshed_at'] ?? null);
        if ($refreshedAt === null || self::day($map['period_from'] ?? null) !== $usageFrom) {
            return true;
        }
        return $snapshotLoadedAt !== null && $refreshedAt < $snapshotLoadedAt;
    }

    private static function day(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }

    private static function stamp(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        $stamp = strtotime((string) $value);
        return $stamp === false ? null : $stamp;
    }
}
