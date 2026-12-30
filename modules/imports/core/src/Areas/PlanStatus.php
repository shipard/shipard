<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Areas\Records\RecordsReader;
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
 * jeden dotaz na plnič oblasti. Oblast `records` (D113) mapu ani plán
 * převodu nemá: ve způsobu „ze zdroje“ čte {@see RecordsReader} skupiny
 * záznamů zdroje a výsledky po záznamech; „aktuální“ znamená aktuální mapy
 * oblastí, na které záznamy odkazují.
 *
 * Oblast, která se nepřevádí (způsob `skip`), je hotová bez zámku (#225
 * D2) — krok z vynechaných oblastí nikoho nezdrží. U oblasti záznamů se
 * pak čte jen počet převedených záznamů (data z jiného způsobu, D89).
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
     * @param RecordsReader|null $records čtečka oblastí záznamů; bez ní se
     *        oblast záznamů bere jako bez zdroje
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
        ?RecordsReader $records = null,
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
                if ($area->isRecords()) {
                    $areas[] = self::recordsArea($area, $row, $mode, $locked, $source, $status, $defined, $maps, $records);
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
                    ? $reader->read($map, $kind, $area, $connectors->map($kind, (string) $map['map_id']), $plan)
                    : null;
                $extra = $standard?->read($area, $mode);
                // Oblast, kde se z mapy nezakládá: položky mapy bez platného rozhodnutí (D86).
                $pending = $map !== null && !$area->allowsCreate($mode)
                    ? ($status->counts[(int) $map['id']] ?? null)?->toDecide(false) ?? 0
                    : 0;
                // Schválené „zmapovat“ bez cíle (#195 D151): s plánem převodu je nález v něm,
                // oblast plněná ručně plán nemá — jeden dotaz na její mapu.
                $targetMissing = $diff === null && $map !== null && $mode === AreaMode::Manual
                    ? $reader->targetMissingCount($map)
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
                    state: AreaState::of($mode, $locked, $map !== null, $stale, $diff, $extra, $pending, $lineage, $targetMissing),
                    standard: $extra,
                    mapPending: $pending,
                    lineageRows: $lineage,
                    targetMissingEntries: $targetMissing,
                    counts: $map === null ? null : ($status->counts[(int) $map['id']] ?? null),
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

    /**
     * Oblast záznamů: zdrojem je konektor s `RecordSource`, „aktuální“
     * znamená aktuální mapy odkazovaných oblastí a čitelný snímek. Podklad
     * se čte jen ve způsobu „ze zdroje“ a s aktuálními mapami — jinak stav
     * nepotřebuje.
     *
     * @param array<string, mixed>|null $row
     * @param array<string, mixed> $source
     * @param array<string, string> $defined id oblasti → id mapy konektoru
     * @param array<string, array<string, mixed>> $maps id mapy → řádek mapy zdroje
     */
    private static function recordsArea(
        PlanArea $area,
        ?array $row,
        AreaMode $mode,
        bool $locked,
        array $source,
        ConversionStatus $status,
        array $defined,
        array $maps,
        ?RecordsReader $records,
    ): AreaStatus {
        $hasSource = $records?->hasSource((string) $source['source_kind'], $area->id) ?? false;
        $stale = false;
        foreach ($area->references as $referenced) {
            if (!isset($defined[$referenced])) {
                continue;
            }
            $map = $maps[$defined[$referenced]] ?? null;
            if ($map === null || $status->isStaleMap((int) $map['id'])) {
                $stale = true;
                break;
            }
        }
        $read = $mode === AreaMode::Source && $hasSource && !$stale
            ? $records?->read($area, $source, $row, $status->snapshot)
            : null;
        $stale = $stale || ($read !== null && $read->problem !== null);
        // Záznamy převedené do cíle u oblasti, která se nepřevádí (D89, #225 D2).
        $converted = $mode === AreaMode::Skip ? ($records?->converted($source, $area) ?? 0) : 0;
        return new AreaStatus(
            area: $area,
            row: $row,
            mode: $mode,
            locked: $locked,
            map: null,
            hasDefinition: $hasSource,
            stale: $stale,
            diff: null,
            state: AreaState::ofRecords($mode, $locked, $hasSource, $stale, $read, $converted),
            lineageRows: $converted,
            records: $read,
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

    /**
     * Způsoby oblastí — podklad pravidla, kdy jde oblast nepřevádět
     * ({@see Scope\ScopeResolver::neededBy()}).
     *
     * @return array<string, AreaMode> id oblasti → způsob
     */
    public function modes(): array
    {
        $modes = [];
        foreach ($this->areas() as $area) {
            $modes[$area->area->id] = $area->mode;
        }
        return $modes;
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
            records: $area->records,
            targetMissing: $area->targetMissingToDecide(),
            conflicts: $area->conflictsToResolve(),
            proposals: $area->proposalsToApprove(),
            toChoose: $area->offeredToChoose(),
            findings: $area->findingsToShow(),
            otherFindings: $area->stuckFindings(),
            entryNoun: $area->area->entryNoun,
        );
    }

    /**
     * Zamčené oblasti, jejichž cíl neodpovídá rozhodnutím — celý plán,
     * i kroky, které na převod předchozích teprve čekají (D72). Oblast,
     * kterou drží mimo vyrovnání jen položky bez cíle (#195 D152), se
     * nepočítá: Převést ji nezmění, řeší se odemčením a novým rozhodnutím.
     * Stejně oblast, která stojí na konfliktu položky mapy (#225 D12)
     * nebo na nálezech, které převést nejdou (D19) — Převést nemá co zapsat.
     *
     * @return list<AreaStatus>
     */
    public function lockedToConvert(): array
    {
        return array_values(array_filter(
            $this->areas(),
            static fn (AreaStatus $area): bool => $area->state === AreaState::LockedToConvert
                && $area->targetMissingToDecide() === 0 && $area->conflictsToResolve() === 0
                && $area->findingsToShow() === 0,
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
