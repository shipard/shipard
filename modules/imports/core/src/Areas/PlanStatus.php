<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Areas\Standard\StandardReader;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;

/**
 * Stav plánu převodu u jednoho zdroje převodu (#185 D66, D67, task U4):
 * oblasti se způsobem, zámkem a plánem převodu a z nich stavy kroků.
 *
 * Mapy a jejich aktuálnost bere z {@see ConversionStatus} — nečtou se
 * dvakrát. Navíc jeden dotaz na evidenci oblastí a dva na každou oblast ve
 * způsobu „ze zdroje“ a „výchozí Shipardu“ ({@see AreaDiffReader}, D91) —
 * mimo způsob „ze zdroje“ další dva na počet řádků s původem z její mapy
 * (D89). Oblast `settings` (D73) mapu
 * nemá — její plán čte {@see SettingsDiffReader} z návrhů konektoru
 * a nastavení zdroje dat. Co oblasti chybí mimo mapu — výchozí data
 * Shipardu a parametry podle způsobu (D84) — čte {@see StandardReader}:
 * jeden dotaz na plnič oblasti.
 */
final readonly class PlanStatus
{
    /** @param list<StepStatus> $steps kroky v pořadí plánu */
    private function __construct(public array $steps)
    {
    }

    /**
     * @param array<string, mixed> $source řádek zdroje převodu
     * @param ConversionStatus $status stav zdroje z evidence
     * @param StandardReader|null $standard čtečka výchozích dat a parametrů
     *        způsobu; bez ní se stav počítá jen z mapy
     */
    public static function load(
        DataSourceConnection $db,
        ConversionPlan $plan,
        ImportConnectors $connectors,
        AreaDiffReader $reader,
        array $source,
        ConversionStatus $status,
        ?SettingsDiffReader $settings = null,
        ?StandardReader $standard = null,
    ): self {
        $kind = (string) $source['source_kind'];
        $rows = (new AreaStore($db))->rows();

        $defined = [];
        foreach ($connectors->get($kind)?->maps() ?? [] as $definition) {
            $defined[$definition->areaId()] = $definition->id;
        }
        $maps = [];
        foreach ($status->maps as $map) {
            $maps[(string) $map['map_id']] = $map;
        }

        $done = [];
        $steps = [];
        foreach ($plan->steps() as $step) {
            $areas = [];
            foreach ($step->areas as $area) {
                $row = $rows[$area->id] ?? null;
                $mode = AreaStore::modeOf($row);
                $locked = AreaStore::isLocked($row);
                if ($area->isSettings()) {
                    $areas[] = self::settingsArea($area, $row, $mode, $locked, $source, $settings);
                    continue;
                }
                $map = isset($defined[$area->id]) ? ($maps[$defined[$area->id]] ?? null) : null;
                $stale = $map === null || $status->isStaleMap((int) $map['id']);
                // Řádky převedené z mapy v oblasti, která se ze zdroje neplní (D89) — ve
                // způsobu „výchozí Shipardu“ mimo řádky schválených „založit“ (D91).
                $lineage = $map !== null && AreaState::watchesLineage($mode)
                    ? $reader->lineageRows($map, $kind, $mode === AreaMode::Standard)
                    : 0;
                // Plán převodu z mapy: „ze zdroje“ celý cíl, „výchozí Shipardu“ vlastní
                // záznamy navíc k výchozím datům (D91). S daty z jiného způsobu se
                // nepočítá — oblast převést nejde.
                $diff = $map !== null && ($mode === AreaMode::Source || ($mode === AreaMode::Standard && $lineage === 0))
                    ? $reader->read($map, $kind, $area)
                    : null;
                $extra = $standard?->read($area, $mode);
                // Oblast, kde se z mapy nezakládá: položky mapy bez platného rozhodnutí (D86).
                $pending = $map !== null && !$area->allowsCreate($mode)
                    ? ($status->counts[(int) $map['id']] ?? null)?->toDecide(false) ?? 0
                    : 0;
                $areas[] = new AreaStatus(
                    area: $area,
                    row: $row,
                    mode: $mode,
                    locked: $locked,
                    map: $map,
                    hasDefinition: isset($defined[$area->id]),
                    stale: $stale,
                    diff: $diff,
                    state: AreaState::of($mode, $locked, $map !== null, $stale, $diff, $extra, $pending, $lineage),
                    standard: $extra,
                    mapPending: $pending,
                    lineageRows: $lineage,
                );
            }

            $unlocked = array_diff($step->requires, array_keys($done)) === [];
            $state = StepState::of(
                $unlocked,
                array_map(static fn (AreaStatus $area): AreaState => $area->state, $areas),
                // Úvodní nastavení je hotové až se zvoleným prvním rokem.
                $step->id !== ConversionPlan::STEP_SETUP || $status->state->yearChosen,
            );
            if ($state === StepState::Done) {
                $done[$step->id] = true;
            }
            $steps[] = new StepStatus($step, $state, $areas);
        }
        return new self($steps);
    }

    /**
     * Oblast bez tabulky: zdrojem jsou návrhy konektoru, „aktuální“ znamená,
     * že je jde přečíst. Bez čtečky se oblast bere jako bez zdroje.
     *
     * @param array<string, mixed>|null $row
     * @param array<string, mixed> $source
     */
    private static function settingsArea(
        PlanArea $area,
        ?array $row,
        AreaMode $mode,
        bool $locked,
        array $source,
        ?SettingsDiffReader $settings,
    ): AreaStatus {
        $hasSource = $settings?->hasSource((string) $source['source_kind']) ?? false;
        $read = $settings?->read($area, $source, $mode);
        $diff = $read?->diff?->diff();
        $stale = $mode === AreaMode::Source && $diff === null;
        return new AreaStatus(
            area: $area,
            row: $row,
            mode: $mode,
            locked: $locked,
            map: null,
            hasDefinition: $hasSource,
            stale: $stale,
            diff: $diff,
            state: AreaState::of($mode, $locked, $hasSource, $stale, $diff),
            settings: $read,
        );
    }

    /** @return list<AreaStatus> oblasti všech kroků v pořadí plánu */
    public function areas(): array
    {
        $areas = [];
        foreach ($this->steps as $step) {
            foreach ($step->areas as $area) {
                $areas[] = $area;
            }
        }
        return $areas;
    }

    public function area(string $areaId): ?AreaStatus
    {
        foreach ($this->areas() as $area) {
            if ($area->area->id === $areaId) {
                return $area;
            }
        }
        return null;
    }

    public function stepOf(string $areaId): ?StepStatus
    {
        foreach ($this->steps as $step) {
            foreach ($step->areas as $area) {
                if ($area->area->id === $areaId) {
                    return $step;
                }
            }
        }
        return null;
    }

    /** První odemčený krok, který ještě není hotový. */
    public function currentStep(): ?StepStatus
    {
        foreach ($this->steps as $step) {
            if ($step->state !== StepState::Done && $step->state !== StepState::Locked) {
                return $step;
            }
        }
        return null;
    }

    /**
     * Oblast, na které převod stojí: první nedokončená oblast aktuálního
     * kroku. `null` = plán je hotový, nebo aktuálnímu kroku nezbývá žádná
     * oblast (úvodní nastavení bez zvoleného prvního roku).
     */
    public function focus(): ?AreaFocus
    {
        $step = $this->currentStep();
        $area = $step?->firstOpenArea();
        if ($step === null || $area === null) {
            return null;
        }
        return new AreaFocus(
            stepName: $step->step->name,
            areaId: $area->area->id,
            areaName: $area->area->name,
            state: $area->state,
            recordId: isset($area->row['id']) ? (int) $area->row['id'] : null,
            toDecide: $area->toDecide() + $area->mapPending,
            lockedToConvert: count($this->lockedToConvert()),
            takeSetup: $step->step->id === ConversionPlan::STEP_SETUP ? count(SetupFromSource::candidates($this)) : 0,
            proposedMode: $area->proposedMode(),
            proposedReason: $area->proposedReason(),
        );
    }

    /**
     * Zamčené oblasti, jejichž cíl neodpovídá rozhodnutím — celý plán,
     * i kroky, které na převod předchozích teprve čekají (D72).
     *
     * @return list<AreaStatus>
     */
    public function lockedToConvert(): array
    {
        return array_values(array_filter(
            $this->areas(),
            static fn (AreaStatus $area): bool => $area->state === AreaState::LockedToConvert,
        ));
    }

    public function isDone(): bool
    {
        foreach ($this->steps as $step) {
            if ($step->state !== StepState::Done) {
                return false;
            }
        }
        return true;
    }
}
