<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Scope;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Connector\SourceFiscalYear;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\SourceYears;

/**
 * Průvodce **Co chci převést** (#225 D1, D8) — z rozepsaných hodnot dialogu
 * spočítá, co dialog ukáže a co by změna udělala. Nic nezapisuje; zápis je
 * {@see ScopeSetup::apply()} se vstupem {@see ScopeWizardView::$input}.
 *
 * Hodnoty dialogu jsou podle id pole: `area_<id oblasti>` (zaškrtnutí volby
 * nebo doplňku), `underlay_<id oblasti>` (způsob podkladu),
 * {@see DOCUMENTS_YEAR} a {@see USAGE_YEAR}. Hodnota, kterou dialog nenese
 * nebo která neplatí, je **výchozí** — podle toho, odkud zdroj začíná:
 *
 * | Zdroj | Volby a doplňky | Podklady | Roky |
 * |---|---|---|---|
 * | s vybraným rozsahem | uložený rozsah | skutečné způsoby | první rok a uložené používané období |
 * | bez rozsahu, s rozhodnutým způsobem | oblasti, které nejsou „nepřevádí se“ | skutečné způsoby | dosavadní první rok pro obě období |
 * | nový | žádná volba; doplňky podle návrhu zdroje (#185 D82), jinak `preselected` z plánu | výchozí Shipardu, {@see SOURCE_FIRST} ze zdroje | poslední rok zdroje |
 *
 * Závislosti (co s čím jde, které pole je vidět) počítá {@see ScopeResolver}
 * a plán — průvodce žádné vlastní pravidlo nemá. **Surovou vrstvu čte jen
 * pro roky zdroje** ({@see SourceYears}); počty u voleb jsou z poslední
 * obnovy map a jen pro období, pro které statistika platí.
 */
final class ScopeWizard
{
    public const string AREA = 'area_';
    public const string UNDERLAY = 'underlay_';
    public const string DOCUMENTS_YEAR = 'documents_year';
    public const string USAGE_YEAR = 'usage_year';

    /** Hodnota {@see USAGE_YEAR}: používané za celou historii. */
    public const string USAGE_ALL = 'all';

    public const string COUNT_USED = 'used';
    public const string COUNT_TOTAL = 'total';
    public const string COUNT_DOCUMENTS = 'documents';

    /** Podklady, které průvodce novému převodu nabízí ze zdroje; ostatní výchozími daty. */
    private const array SOURCE_FIRST = ['numberSeries'];

    private const string START_STORED = 'stored';
    private const string START_LEGACY = 'legacy';
    private const string START_FRESH = 'fresh';

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DataSourceConfig $dsConfig,
        private readonly ImportConnectors $connectors,
        private readonly ConversionPlan $plan,
        private readonly ScopeSetup $setup,
    ) {
    }

    /**
     * @param array<string, mixed> $source řádek zdroje převodu
     * @param array<string, mixed> $values rozepsané hodnoty dialogu podle id pole; prázdné = otevření dialogu
     */
    public function view(array $source, array $values): ScopeWizardView
    {
        $sourceId = (int) $source['id'];
        $kind = (string) ($source['source_kind'] ?? '');
        $stored = SourceScope::ofSource($source);
        $rows = (new AreaStore($this->db))->rows();
        $modes = [];
        foreach ($this->plan->areas() as $area) {
            $modes[$area->id] = AreaStore::modeOf($rows[$area->id] ?? null);
        }
        /** @var array<string, MapDefinition> $definitions */
        $definitions = [];
        foreach ($this->connectors->get($kind)?->maps() ?? [] as $definition) {
            $definitions[$definition->areaId()] = $definition;
        }
        $start = match (true) {
            $stored->isChosen() => self::START_STORED,
            array_filter($modes, static fn (AreaMode $mode): bool => $mode !== AreaMode::Undecided) !== [] => self::START_LEGACY,
            default => self::START_FRESH,
        };

        // Vlastní volby uživatele — i u pole, které teď není vidět nebo je vynucené.
        $own = [];
        foreach ($this->plan->areas() as $area) {
            if ($area->scope->isSelectable()) {
                $given = $values[self::AREA . $area->id] ?? null;
                $own[$area->id] = is_bool($given) ? $given : $this->defaultChoice($area, $start, $stored, $modes, $rows);
            }
        }
        [$scope, $on] = $this->resolve($own);

        $choices = [];
        foreach ($this->plan->areas() as $area) {
            if (!$area->scope->choice) {
                continue;
            }
            $choices[] = $area;
            foreach ($this->plan->areas() as $extra) {
                // Doplněk je vidět, jen když se převádí jeho volba.
                if ($extra->scope->extraOf === $area->id && in_array($area->id, $on, true)) {
                    $choices[] = $extra;
                }
            }
        }

        [$underlays, $answers] = $this->underlays($scope, $modes, $definitions, $values);

        // Oblasti, kde o návrzích rozhoduje použití v období.
        $usageAreas = [];
        foreach ($scope->inScope() as $id) {
            $area = $this->plan->area($id);
            $definition = $definitions[$id] ?? null;
            if ($area === null || $definition === null || !$definition->proposeCreate || !$definition->proposeUnused) {
                continue;
            }
            $planned = $answers[$id] ?? (in_array($modes[$id], [AreaMode::Undecided, AreaMode::Skip], true) ? $this->setup->defaultMode($area) : $modes[$id]);
            if ($planned === AreaMode::Source) {
                $usageAreas[] = $id;
            }
        }
        $documents = $scope->includes(SourceScope::DOCUMENTS);

        // Roky zdroje — jediné čtení surové vrstvy.
        $years = SourceYears::load($this->db, $this->dsConfig, $this->connectors, (string) ($source['code'] ?? ''), $kind);
        $sorted = $years->available() ? $years->years : [];
        usort($sorted, static fn (SourceFiscalYear $a, SourceFiscalYear $b): int => strcmp($a->dateBegin, $b->dateBegin));
        $find = static function (mixed $key) use ($sorted): ?SourceFiscalYear {
            foreach ($sorted as $year) {
                if (is_scalar($key) && $year->key === (string) $key) {
                    return $year;
                }
            }
            return null;
        };
        $last = $sorted === [] ? null : $sorted[count($sorted) - 1];
        $storedYear = $start === self::START_FRESH ? null : $find((string) ($source['first_fiscal_year'] ?? ''));

        $documentsYear = null;
        $usageYear = null;
        $usageStart = false;
        if ($last !== null) {
            $documentsFrom = $find($values[self::DOCUMENTS_YEAR] ?? null) ?? $storedYear ?? $last;
            if ($documents) {
                $documentsYear = ['options' => $sorted, 'value' => $documentsFrom->key];
            }
            // Používané období nezačíná později než doklady — osobě z dokladu by chyběl návrh.
            $offered = $documents
                ? array_values(array_filter($sorted, static fn (SourceFiscalYear $year): bool => $year->dateBegin <= $documentsFrom->dateBegin))
                : $sorted;
            $default = match ($start) {
                self::START_STORED => $stored->usageFrom === null ? self::USAGE_ALL : self::yearAt($offered, $stored->usageFrom)->key,
                default => ($storedYear ?? $last)->key,
            };
            $offeredKeys = array_map(static fn (SourceFiscalYear $year): string => $year->key, $offered);
            if ($default !== self::USAGE_ALL && !in_array($default, $offeredKeys, true)) {
                $default = $documents ? $documentsFrom->key : $last->key;
            }
            $given = $values[self::USAGE_YEAR] ?? null;
            $usage = is_scalar($given) && ((string) $given === self::USAGE_ALL || in_array((string) $given, $offeredKeys, true))
                ? (string) $given
                : $default;
            $usageStart = $usage === self::USAGE_ALL ? null : $find($usage)?->dateBegin;
            if ($usageAreas !== []) {
                $usageYear = ['options' => $offered, 'value' => $usage];
            }
        }

        $input = null;
        $change = null;
        $refused = null;
        $yearsMissing = $last === null && ($documents || $usageAreas !== []);
        if ($scope->choices !== [] && !$yearsMissing) {
            $input = new ScopeInput(
                $scope->choices,
                $answers,
                $documentsYear['value'] ?? null,
                $usageYear !== null && $usageYear['value'] !== self::USAGE_ALL ? $usageYear['value'] : null,
                $usageYear !== null && $usageYear['value'] === self::USAGE_ALL,
            );
            try {
                $change = $this->setup->plan($source, $input, $years);
            } catch (ScopeRefused | AreaRuleException $e) {
                $refused = $e;
            }
        }

        $counts = $this->counts($sourceId, $definitions, $usageStart, $documentsYear);
        return new ScopeWizardView(
            scope: $scope,
            choices: array_map(fn (PlanArea $area): array => [
                'area' => $area,
                'value' => $own[$area->id],
                'forcedBy' => $scope->area($area->id)?->forced === true
                    ? array_values(array_diff($scope->area($area->id)->reasons, [$area->id]))
                    : [],
                'count' => $counts[$area->id] ?? null,
            ], $choices),
            underlays: $underlays,
            documentsYear: $documentsYear,
            usageYear: $usageYear,
            input: $input,
            change: $change,
            refused: $refused,
            yearsMissing: $yearsMissing,
            modes: $modes,
            years: $years,
        );
    }

    /**
     * Výchozí zaškrtnutí volby nebo doplňku. Doplněk, jehož volba se dosud
     * nepřeváděla, začíná jako u nového zdroje — až se volba zapne, nabídne
     * se podle návrhu zdroje.
     *
     * @param array<string, AreaMode> $modes
     * @param array<string, array<string, mixed>> $rows
     */
    private function defaultChoice(PlanArea $area, string $start, SourceScope $stored, array $modes, array $rows): bool
    {
        $parent = $area->scope->extraOf;
        $fresh = $parent !== null && match (AreaStore::proposedModeOf($rows[$area->id] ?? null)) {
            AreaMode::Source => true,
            AreaMode::Skip => false,
            default => $area->scope->preselected,
        };
        $chosen = $stored->choices ?? [];
        return match ($start) {
            self::START_STORED => in_array($area->id, $chosen, true)
                || ($parent !== null && !in_array($parent, $chosen, true) && $fresh),
            self::START_LEGACY => $modes[$area->id] !== AreaMode::Skip
                || ($parent !== null && ($modes[$parent] ?? AreaMode::Skip) === AreaMode::Skip && $fresh),
            default => $fresh,
        };
    }

    /**
     * Rozsah z vlastních voleb: zapnuté volby a doplňky těch voleb, které se
     * převádějí — i vynucených (pak s doplňkem jde i jeho volba).
     *
     * @param array<string, bool> $own
     * @return array{0: ScopePlan, 1: list<string>} rozsah a volby, které se převádějí
     */
    private function resolve(array $own): array
    {
        $choices = [];
        $extras = [];
        foreach ($this->plan->areas() as $area) {
            if (($own[$area->id] ?? false) && $area->scope->choice) {
                $choices[] = $area->id;
            } elseif (($own[$area->id] ?? false) && $area->scope->extraOf !== null) {
                $extras[$area->id] = $area->scope->extraOf;
            }
        }
        $chosen = $choices;
        // Doplněk může do rozsahu přivést další volbu — pár kol do ustálení.
        for ($round = 0; ; $round++) {
            $scope = ScopeResolver::resolve($this->plan, $chosen);
            $on = array_values(array_unique([...$choices, ...$scope->forced()]));
            $next = $choices;
            foreach ($extras as $id => $parent) {
                if (in_array($parent, $on, true)) {
                    $next[] = $id;
                    if (!in_array($parent, $next, true)) {
                        $next[] = $parent;
                    }
                }
            }
            if ($round >= 3 || array_diff($next, $chosen) === [] && array_diff($chosen, $next) === []) {
                return [$scope, $on];
            }
            $chosen = $next;
        }
    }

    /**
     * Podklady v rozsahu, u kterých je z čeho vybírat.
     *
     * @param array<string, AreaMode> $modes
     * @param array<string, MapDefinition> $definitions
     * @param array<string, mixed> $values
     * @return array{0: list<array{area: PlanArea, options: list<string>, value: string}>, 1: array<string, AreaMode>} pole dialogu a odpovědi pro službu
     */
    private function underlays(ScopePlan $scope, array $modes, array $definitions, array $values): array
    {
        $fields = [];
        $answers = [];
        foreach (ScopeInput::UNDERLAYS as $id) {
            $area = $this->plan->area($id);
            if ($area === null || !$scope->includes($id)) {
                continue;
            }
            $options = [];
            if ($area->standard !== null) {
                $options[] = AreaMode::Standard->value;
            }
            if ($area->fromSource && $area->allowsSourceMode() && isset($definitions[$id])) {
                $options[] = AreaMode::Source->value;
            }
            // Oblast plněná ručně tak smí zůstat — průvodce ji sám nepřepne.
            if ($modes[$id] === AreaMode::Manual) {
                $options[] = AreaMode::Manual->value;
            }
            if (count($options) < 2) {
                continue;
            }
            $default = match (true) {
                in_array($modes[$id]->value, $options, true) => $modes[$id]->value,
                in_array($id, self::SOURCE_FIRST, true) && in_array(AreaMode::Source->value, $options, true) => AreaMode::Source->value,
                default => $options[0],
            };
            $given = $values[self::UNDERLAY . $id] ?? null;
            $value = is_string($given) && in_array($given, $options, true) ? $given : $default;
            $fields[] = ['area' => $area, 'options' => $options, 'value' => $value];
            if ($value !== AreaMode::Manual->value) {
                $answers[$id] = AreaMode::from($value);
            }
        }
        return [$fields, $answers];
    }

    /**
     * Počty u voleb z toho, co je spočítané: položky map z poslední obnovy
     * (použité jen pro období, pro které je mapa počítala) a doklady z roků
     * zdroje od zvoleného roku.
     *
     * @param array<string, MapDefinition> $definitions
     * @param string|false|null $usageStart začátek používaného období z dialogu; `null` = celá historie, `false` = neznámý
     * @param array{options: list<SourceFiscalYear>, value: string}|null $documentsYear
     * @return array<string, array{kind: string, count: int}> id oblasti → počet
     */
    private function counts(int $sourceId, array $definitions, string|false|null $usageStart, ?array $documentsYear): array
    {
        $counts = [];
        $maps = (new MapStore($this->db))->usageCounts($sourceId);
        foreach ($definitions as $areaId => $definition) {
            $map = $maps[$definition->id] ?? null;
            if ($map === null || !$map['refreshed']) {
                continue;
            }
            if (!$definition->proposeCreate || !$definition->proposeUnused) {
                $counts[$areaId] = ['kind' => self::COUNT_TOTAL, 'count' => $map['total']];
            } elseif ($usageStart !== false && $map['periodFrom'] === $usageStart) {
                $counts[$areaId] = ['kind' => self::COUNT_USED, 'count' => $map['used']];
            }
        }
        if ($documentsYear !== null) {
            $from = '';
            foreach ($documentsYear['options'] as $year) {
                if ($year->key === $documentsYear['value']) {
                    $from = $year->dateBegin;
                }
            }
            $counts[SourceScope::DOCUMENTS] = ['kind' => self::COUNT_DOCUMENTS, 'count' => array_sum(array_map(
                static fn (SourceFiscalYear $year): int => $year->dateBegin >= $from ? $year->docsCount : 0,
                $documentsYear['options'],
            ))];
        }
        return $counts;
    }

    /**
     * Rok, do kterého datum patří: poslední začínající nejpozději v ten den,
     * jinak první nabízený.
     *
     * @param non-empty-list<SourceFiscalYear> $years vzestupně podle začátku
     */
    private static function yearAt(array $years, string $date): SourceFiscalYear
    {
        $found = $years[0];
        foreach ($years as $year) {
            if ($year->dateBegin <= $date) {
                $found = $year;
            }
        }
        return $found;
    }
}
