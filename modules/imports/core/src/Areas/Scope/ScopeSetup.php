<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Scope;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaModeRules;
use Shipard\Module\Imports\Core\Areas\AreaModes;
use Shipard\Module\Imports\Core\Areas\AreaResetRules;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Records\RecordsReader;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\SourceYears;
use Shipard\Module\Imports\Core\Maps\TargetTables;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Nastavení a změna rozsahu převodu (#225 D8, task U9) — **jediná cesta
 * zápisu rozsahu**. {@see plan()} jen čte a říká, co by se stalo;
 * {@see apply()} totéž zapíše v jedné transakci:
 *
 * 1. uloží rozsah, začátek používaného období a s Doklady první převáděný
 *    rok (bez Dokladů ho vyprázdní); jiný rok hlídá
 *    {@see AreaLocks::guardFirstYearChange()},
 * 2. nastaví způsoby oblastí (tabulka níže),
 * 3. obnoví mapy — a s nimi přepočítá, které položky převod potřebuje.
 *
 * | Oblast | Způsob po změně |
 * |---|---|
 * | mimo rozsah | „nepřevádí se“ — i zamčená, Hotovo se sundá |
 * | v rozsahu, dnes „nepřevádí se“ nebo nerozhodnutá | odpověď uživatele u podkladů ({@see ScopeInput::UNDERLAYS}); jinak {@see defaultMode()} |
 * | nerozhodnutá oblast kroku Úvodní nastavení | beze změny — řeší ji ten krok |
 * | v rozsahu s jiným způsobem | beze změny; jiná odpověď uživatele = Reset oblasti (Hotovo oblasti a navazujících kroků se sundá) a nový způsob |
 *
 * Způsoby se ověřují proti **cílovému stavu všech oblastí najednou**
 * ({@see AreaModeRules}) — pořadí zápisu tak nerozhoduje.
 *
 * Oblast, která po změně není „ze zdroje“ a má v cíli záznamy převedené
 * z mapy (nebo převedené doklady), zůstane s daty z jiného způsobu
 * ({@see AreaState::Mismatch}) — srovná ji Přestavět z rozhodnutí. Ta jde
 * jen v režimu převodu, proto změnu, která by takovou oblast vyrobila,
 * služba mimo režim převodu **odmítne**. Přidat oblast jde vždy. Na zdroji
 * s běžící úlohou se rozsah nemění.
 */
final class ScopeSetup
{
    private readonly AreaStore $areas;
    private readonly MapStore $maps;
    private readonly RawRegistry $registry;
    private readonly AreaModes $modes;

    /**
     * @param ConversionPlan $plan plán převodu, jak ho vidí zdroj dat
     * @param JobLog|null $jobs evidence úloh; `null` = výchozí se sondou zámku zdroje
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DataSourceConfig $dsConfig,
        private readonly ImportConnectors $connectors,
        private readonly TargetTables $targets,
        private readonly ConversionPlan $plan,
        private readonly ?ConfigRuntime $config = null,
        ?StandardFills $fills = null,
        private readonly ?JobLog $jobs = null,
    ) {
        $this->areas = new AreaStore($db);
        $this->maps = new MapStore($db);
        $this->registry = new RawRegistry($db);
        $this->modes = new AreaModes($db, $dsConfig, $connectors, $targets, $plan, $fills);
    }

    /** @param array<string, TableDefinition>|null $tables */
    public static function forDataSource(
        DataSourceConnection $db,
        DataSourceConfig $dsConfig,
        ?ConfigRuntime $config,
        ?array $tables = null,
        ?StandardFills $fills = null,
    ): self {
        return new self(
            $db,
            $dsConfig,
            ImportConnectors::fromConfig($config),
            TargetTables::forDataSource($db, $dsConfig, $tables),
            ConversionPlan::forDataSource($config, $dsConfig),
            $config,
            $fills,
        );
    }

    /**
     * Co by změna udělala — nic nezapisuje.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     * @param SourceYears|null $years roky zdroje, když je volající už přečetl
     *        (průvodce rozsahem) — bez nich si je služba přečte, jen když je potřebuje
     * @throws ScopeRefused rozsah nejde nastavit
     * @throws AreaRuleException způsob některé oblasti porušuje pravidla, nebo jiný rok při zamčené oblasti roků
     */
    public function plan(array $source, ScopeInput $input, ?SourceYears $years = null): ScopeChange
    {
        return $this->compute($source, $input, $years);
    }

    /**
     * @param array<string, mixed> $source řádek zdroje převodu
     * @throws ScopeRefused rozsah nejde nastavit
     * @throws AreaRuleException způsob některé oblasti porušuje pravidla, nebo jiný rok při zamčené oblasti roků
     * @throws \LogicException konektor porušuje pravidla definic map (z obnovy map)
     */
    public function apply(array $source, ScopeInput $input, ?int $userId, ?SourceYears $years = null): ScopeChange
    {
        $change = $this->compute($source, $input, $years);
        $sourceId = (int) $source['id'];
        $refresher = new MapRefresher($this->db, $this->dsConfig, $this->connectors, $this->targets, $this->plan);

        return NestedTransaction::run($this->db->getDibiConnection(), function () use ($change, $source, $sourceId, $userId, $refresher): ScopeChange {
            $this->registry->setScope($sourceId, $change->scope->choices);
            $this->registry->setUsageFrom($sourceId, $change->usageFrom);
            // Co změna výběru přidala (#225 D14) — jen u zdroje, který rozsah už měl:
            // první výběr nic „nepřidává“. Co z dřívější změny ještě není hotové, zůstává.
            $current = SourceScope::ofSource($source);
            if ($current->isChosen()) {
                $this->registry->setScopeAdded($sourceId, array_values(array_unique(array_diff(
                    [...$current->added, ...$change->added],
                    $change->removed,
                ))));
            }
            if ($change->firstYear === null) {
                $this->registry->clearFirstYear($sourceId);
            } else {
                $this->registry->setFirstYear($sourceId, $change->firstYear, (string) $change->convertFrom);
            }

            foreach ($change->unlocked as $areaId) {
                $this->areas->setLocked($areaId, false, $userId);
            }
            // Způsoby jsou ověřené proti cílovému stavu; mapy se obnoví
            // jednou na konci, ne po každé oblasti.
            foreach ($change->changed as $areaId => [, $mode]) {
                $this->modes->change($areaId, $mode, $userId, $change->modes, refreshMaps: false);
            }

            return $change->applied($refresher->refresh((string) $source['code']));
        });
    }

    /**
     * Způsob oblasti, která do rozsahu patří a rozhodnutá není: ze zdroje,
     * když ji zdroj plní; jinak výchozí data Shipardu; oblast, která nemá
     * ani jedno, se plní ručně. Oblast záznamů plní jen zdroj.
     */
    public function defaultMode(PlanArea $area): AreaMode
    {
        return match (true) {
            $area->isRecords() => AreaMode::Source,
            $area->fromSource && $area->sourceMode && $this->modes->hasSource($area) => AreaMode::Source,
            $area->standard !== null => AreaMode::Standard,
            default => AreaMode::Manual,
        };
    }

    /** @param array<string, mixed> $source */
    private function compute(array $source, ScopeInput $input, ?SourceYears $years = null): ScopeChange
    {
        $sourceId = (int) $source['id'];
        $kind = (string) ($source['source_kind'] ?? '');
        if (($this->jobs ?? JobLog::forDataSource($this->db, $this->dsConfig))->runningOf($sourceId) !== null) {
            throw new ScopeRefused(ScopeRefused::JOB_RUNNING, 'A job of the import source is running — wait until it ends.');
        }
        try {
            $scope = ScopeResolver::resolve($this->plan, $input->choices);
        } catch (\InvalidArgumentException $e) {
            throw new ScopeRefused(ScopeRefused::INVALID_CHOICES, $e->getMessage(), ['detail' => $e->getMessage()]);
        }
        if (!$this->connectors->has($kind)) {
            throw new ScopeRefused(ScopeRefused::NO_CONNECTOR, "The source kind '{$kind}' has no connector in this data source.", ['kind' => $kind]);
        }
        if ($this->registry->activeSnapshot($sourceId) === null) {
            throw new ScopeRefused(ScopeRefused::NO_SNAPSHOT, 'The import source has no active snapshot.');
        }

        $current = SourceScope::ofSource($source);
        [$firstYear, $convertFrom, $usageFrom] = $this->period($source, $current, $input, $scope->includes(SourceScope::DOCUMENTS), $years);

        // Způsoby po změně.
        $rows = $this->areas->rows();
        $now = [];
        $target = [];
        $ignored = [];
        foreach ($this->plan->areas() as $area) {
            $mode = AreaStore::modeOf($rows[$area->id] ?? null);
            $answer = $input->underlays[$area->id] ?? null;
            $now[$area->id] = $mode;
            $target[$area->id] = match (true) {
                !$scope->includes($area->id) => AreaMode::Skip,
                $mode === AreaMode::Undecided && $answer === null && $this->plan->stepOf($area->id)?->id === ConversionPlan::STEP_SETUP => $mode,
                in_array($mode, [AreaMode::Skip, AreaMode::Undecided], true) => $answer ?? $this->defaultMode($area),
                default => $answer ?? $mode,
            };
            if ($answer !== null && !$scope->includes($area->id)) {
                $ignored[] = $area->id;
            }
        }
        foreach (array_keys($input->underlays) as $areaId) {
            if (!isset($target[$areaId])) {
                // Podklad, který plán zdroje dat nemá (vypnutý modul).
                $ignored[] = (string) $areaId;
            }
        }

        $locked = array_map(strval(...), array_keys(array_filter($rows, AreaStore::isLocked(...))));
        $changed = [];
        $unlocked = [];
        foreach ($this->plan->areas() as $area) {
            $id = $area->id;
            if ($target[$id] === $now[$id]) {
                continue;
            }
            $changed[$id] = [$now[$id], $target[$id]];
            // Proti cílovému stavu — zámek se při změně způsobu sundává.
            $neededBy = ScopeResolver::neededBy($this->plan, $id, $target);
            $rule = AreaModeRules::violation($area, false, $target[$id], $this->modes->hasSource($area), $neededBy);
            if ($rule !== null) {
                throw new AreaRuleException($rule, "Area '{$id}' cannot be switched to the mode '{$target[$id]->value}' ({$rule}).", [
                    'area' => $area->name,
                    'areas' => implode(', ', array_map(fn (string $needing): string => $this->plan->area($needing)?->name ?? $needing, $neededBy)),
                ]);
            }
            if ($target[$id] === AreaMode::Skip) {
                // Oblast, která se nepřevádí, je hotová bez zámku.
                $unlocked[$id] = true;
            } elseif (!in_array($now[$id], [AreaMode::Skip, AreaMode::Undecided], true)) {
                // Jiná odpověď na podklad: Reset oblasti — Hotovo oblasti a navazujících kroků.
                foreach (AreaResetRules::scope($this->plan, $id, $locked) as $reset) {
                    $unlocked[$reset->id] = true;
                }
            }
        }
        $unlocked = array_values(array_intersect(array_map(strval(...), array_keys($unlocked)), $locked));

        $previous = null;
        if ($current->isChosen()) {
            try {
                $previous = ScopeResolver::resolve($this->plan, array_values(array_filter(
                    $current->choices ?? [],
                    fn (string $id): bool => $this->plan->area($id)?->scope->isSelectable() === true,
                )));
            } catch (\InvalidArgumentException) {
                // Uložený rozsah plánu neodpovídá (vypnutý modul) — „přibylo“ se pak řídí jen způsobem.
            }
        }
        $added = [];
        $removed = [];
        foreach ($this->plan->areas() as $area) {
            $id = $area->id;
            if ($target[$id] === AreaMode::Skip) {
                if ($now[$id] !== AreaMode::Skip) {
                    $removed[] = $id;
                }
            } elseif ($now[$id] === AreaMode::Skip || ($previous !== null && !$previous->includes($id))) {
                $added[] = $id;
            }
        }

        $mismatched = $this->mismatched($source, $target);
        if (!$this->dsConfig->isConversion()) {
            $caused = array_values(array_intersect(array_map(strval(...), array_keys($mismatched)), array_map(strval(...), array_keys($changed))));
            if ($caused !== []) {
                $names = implode(', ', array_map(fn (string $id): string => $this->plan->area($id)?->name ?? $id, $caused));
                throw new ScopeRefused(
                    ScopeRefused::KEEPS_CONVERTED_DATA,
                    "The change would leave converted data in the areas {$names} and the conversion can be rebuilt only in the conversion mode.",
                    ['areas' => $names],
                );
            }
        }

        return new ScopeChange($scope, $firstYear, $convertFrom, $usageFrom, $target, $changed, $added, $removed, $unlocked, $mismatched, array_values(array_unique($ignored)));
    }

    /**
     * První převáděný rok a začátek používaného období po změně.
     *
     * @param array<string, mixed> $source
     * @return array{0: ?string, 1: ?string, 2: ?string} [klíč prvního roku, jeho začátek, začátek používaného období]
     */
    private function period(array $source, SourceScope $current, ScopeInput $input, bool $documents, ?SourceYears $years = null): array
    {
        $yearOf = function (string $key) use ($source, &$years): \Shipard\Module\Imports\Core\Connector\SourceFiscalYear {
            $years ??= SourceYears::load($this->db, $this->dsConfig, $this->connectors, (string) $source['code'], (string) $source['source_kind']);
            if (!$years->available()) {
                throw new ScopeRefused(ScopeRefused::NO_SNAPSHOT, 'The import source has no active snapshot.');
            }
            return $years->find($key)
                ?? throw new ScopeRefused(ScopeRefused::YEAR_UNKNOWN, "The source has no fiscal year '{$key}'.", ['year' => $key]);
        };

        $firstYear = null;
        $convertFrom = null;
        if ($documents) {
            $stored = (string) ($source['first_fiscal_year'] ?? '');
            $key = $input->documentsYear ?? $stored;
            if ($key === '') {
                throw new ScopeRefused(ScopeRefused::DOCUMENTS_YEAR_MISSING, 'The scope with documents needs the first converted year.');
            }
            if ($key === $stored && $current->convertFrom !== null) {
                [$firstYear, $convertFrom] = [$stored, $current->convertFrom];
            } else {
                // O položkách zamčené oblasti roků rozhoduje první rok — jiný zvolit nejde.
                (new AreaLocks($this->db, $this->plan))->guardFirstYearChange();
                $year = $yearOf($key);
                [$firstYear, $convertFrom] = [$year->key, $year->dateBegin];
            }
        }

        $usageFrom = match (true) {
            $input->wholeHistory => null,
            $input->usageYear !== null => $yearOf($input->usageYear)->dateBegin,
            $current->isChosen() => $current->usageFrom,
            // První výběr rozsahu: používané období začíná jako dosud prvním převáděným rokem.
            default => $documents ? $convertFrom : $current->convertFrom,
        };
        if ($documents && SourceScope::usageStartsTooLate($usageFrom, $convertFrom)) {
            if ($input->givesUsage()) {
                throw new ScopeRefused(
                    ScopeRefused::USAGE_TOO_LATE,
                    'The used records cannot start later than the documents — a person of a converted document would miss its proposal.',
                );
            }
            // Dosavadní začátek se posouvá s prvním rokem.
            $usageFrom = $convertFrom;
        }
        return [$firstYear, $convertFrom, $usageFrom];
    }

    /**
     * Oblasti, které ve způsobu po změně zůstanou s daty z jiného způsobu:
     * řádky cíle s původem z položek mapy v oblasti, která se ze zdroje
     * neplní (D89), a převedené záznamy oblasti záznamů, která se nepřevádí.
     *
     * @param array<string, mixed> $source
     * @param array<string, AreaMode> $target způsoby po změně
     * @return array<string, int> oblast → počet záznamů
     */
    private function mismatched(array $source, array $target): array
    {
        $kind = (string) $source['source_kind'];
        $definitions = [];
        foreach ($this->connectors->get($kind)?->maps() ?? [] as $definition) {
            $definitions[$definition->areaId()] = $definition->id;
        }
        $reader = null;
        $records = null;
        $found = [];
        foreach ($this->plan->areas() as $area) {
            $mode = $target[$area->id];
            if ($area->isSettings() || !AreaState::watchesLineage($mode)) {
                continue;
            }
            if ($area->isRecords()) {
                $records ??= new RecordsReader($this->db, $this->dsConfig, $this->connectors);
                $count = $mode === AreaMode::Skip ? $records->converted($source, $area) : 0;
            } else {
                $map = isset($definitions[$area->id]) ? $this->maps->findMap((int) $source['id'], $definitions[$area->id]) : null;
                $reader ??= new AreaDiffReader($this->db, $this->targets->tables(), $this->config);
                $count = $map === null ? 0 : $reader->lineageRows($map, $kind, $mode === AreaMode::Standard);
            }
            if ($count > 0) {
                $found[$area->id] = $count;
            }
        }
        return $found;
    }
}
