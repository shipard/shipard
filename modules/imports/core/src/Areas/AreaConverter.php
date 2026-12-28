<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;
use Shipard\Core\Database\RecordLineage;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Settings\LayerCParameterWriter;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Core\Exchange\Common\TransactionlessTableGateway;
use Shipard\Module\Imports\Core\Areas\Records\RecordsReader;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\Standard\StandardPlan;
use Shipard\Module\Imports\Core\Areas\Standard\StandardReader;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\TargetTables;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Texts;

/**
 * **Převést** (#185 D68, D72, task U5): srovná cílovou tabulku oblasti
 * s rozhodnutími položek její mapy podle plánu převodu ({@see AreaDiff}).
 * Jediné místo, kde převodník zapisuje do tabulek nastavení.
 *
 * Každý zápis jde **cestou Document třídy cílové tabulky** (D35) — její
 * validace a hooky, jako uložení formuláře:
 *
 * - **založit** — hodnoty konektoru, přirozený klíč a původ záznamu (D70),
 *   rovnou V pořádku,
 * - **aktualizovat** — jen sloupce, které se liší; klíč nikdy,
 * - **archivovat / obnovit** — přechod stavu po povolené cestě sady stavů
 *   ({@see StatePath}); obnova zároveň srovná hodnoty,
 * - **záznam držený v archivu** (D142, položka plánu s `archived`) —
 *   „založit“ ho uloží V pořádku, takže handlery cílové tabulky běží jako
 *   u každého založení (pokladna dostane číselné řady), a hned ho přesune
 *   do prvního stavu archivu; „archivovat“ zapíše s přechodem i změny
 *   hodnot a „obnovit“ vrací řádek z koše do archivu. Nepovedený přesun je
 *   selhaný zápis jako každý jiný — oblast se vrací,
 * - **konflikt** — nic se nezapíše, nález řekne proč,
 * - **závislé záznamy** (etapa 3b) — po nadřazených záznamech, cestou
 *   Document třídy závislé tabulky: nejdřív aktualizace, pak nové řádky
 *   v pořadí konektoru, se sloupcem odkazu na nadřazený záznam a vlastním
 *   původem. Řádek, který zdroj už nedodává, se nemaže — je to nález,
 *   stejně jako založení, které konektor zablokoval.
 *
 * **Výchozí data Shipardu** (D84, D85, D91): ve způsobu „výchozí Shipardu“
 * doplní řádky plnič oblasti a **po něm** se z mapy zapíšou vlastní
 * záznamy navíc — položky se schváleným „založit“, týmž plánem převodu
 * a s původem jako ve způsobu „ze zdroje“ („založit“ na klíč výchozích dat
 * je proto konflikt). Po zápisu oblasti (i „ze zdroje“) běží plniče
 * `ensure` a nakonec se nastaví parametry způsobu (`modeParameters`)
 * cestou Nastavení — rozhodnutý parametr s jinou hodnotou se nepřepíše
 * a je nález. Řádky plničů nemají původ (patří lidem, D71) a zapisují je
 * provisionery modulů přímo jako `ds-upgrade` — jediná výjimka z cesty
 * dokumentu. Po doplnění řádků se obnoví mapa oblasti: návrh „stejný kód“
 * potřebuje cílové řádky.
 *
 * Oblast je **jedna transakce**: selže-li zápis kteréhokoli řádku, vrátí
 * se celá a výsledek nese nálezy všech řádků, které selhaly. Konflikt
 * oblast nevrací. Opakované spuštění nad srovnaným cílem nic nezapisuje.
 */
final class AreaConverter
{
    /** Stav „V pořádku“ — převedený záznam je hned použitelné nastavení. */
    private const STATE_OK = 40;

    private readonly AreaDiffReader $reader;
    private readonly SettingsDiffReader $settingsReader;
    private readonly StandardReader $standardReader;
    private readonly RecordsReader $recordsReader;
    private readonly AreaStore $areas;

    /**
     * @param array<string, TableDefinition> $tables aktivní tabulky zdroje dat
     * @param StandardFills|null $fills registr plničů výchozích dat; `null` = výchozí
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly DocumentRegistry $documents,
        private readonly ConfigRuntime $config,
        private readonly DataSourceConfig $dsConfig,
        private readonly array $tables,
        private readonly ConversionPlan $plan,
        private readonly ImportConnectors $connectors,
        private readonly ?DocumentEventDispatcher $dispatcher = null,
        ?StandardFills $fills = null,
    ) {
        $this->reader = new AreaDiffReader($db, $tables, $config);
        $this->settingsReader = new SettingsDiffReader($db, $dsConfig, $connectors, $config);
        $this->standardReader = new StandardReader($db, $dsConfig, $fills);
        $this->recordsReader = new RecordsReader($db, $dsConfig, $connectors);
        $this->areas = new AreaStore($db);
    }

    /** Stav plánu převodu zdroje — podklad podmínek i přehledu. */
    public function status(array $source): PlanStatus
    {
        return PlanStatus::load(
            $this->db,
            $this->plan,
            $this->connectors,
            $this->reader,
            $source,
            ConversionStatus::load($this->db, $this->connectors, $source, $this->plan),
            $this->settingsReader,
            $this->standardReader,
            $this->recordsReader,
        );
    }

    /**
     * Převede jednu oblast zdroje převodu.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     * @param bool $dryRun jen plán převodu, nic se nezapíše
     * @throws AreaRuleException oblast v plánu není
     */
    public function convert(array $source, string $areaId, bool $dryRun = false): AreaConvertResult
    {
        $status = $this->status($source);
        $area = $status->area($areaId);
        $step = $status->stepOf($areaId);
        if ($area === null || $step === null) {
            throw new AreaRuleException(AreaRuleException::UNKNOWN_AREA, "Conversion plan has no area '{$areaId}'.", ['area' => $areaId]);
        }
        return $this->convertArea($source, $area, $step, $dryRun);
    }

    /**
     * **Převést vše** (D72): oblasti ve způsobu „ze zdroje“ a „výchozí
     * Shipardu“ v odemčených krocích, zamčené i nezamčené, **krok za krokem** v pořadí plánu. Po
     * každém kroku, který se převáděl, se stav plánu čte znovu — převedený
     * zamčený krok tak odemkne navazující a jedno volání postaví celý plán
     * (Přestavět z rozhodnutí).
     *
     * Každá oblast má vlastní transakci a chyba jedné ostatní oblasti kroku
     * nezastaví; navazující krok se ale neodemkne, protože oblast s chybou
     * není hotová. Zamčený krok se přeskočí — další může stát na jiném.
     *
     * Nanečisto se nic nezapíše, takže se ani nic neodemkne: plán nese jen
     * kroky, které jsou odemčené teď.
     *
     * @param array<string, mixed> $source
     * @return list<AreaConvertResult> výsledky převáděných oblastí (přeskočené chybí)
     */
    public function convertAll(array $source, bool $dryRun = false): array
    {
        $results = [];
        $status = $this->status($source);
        foreach (array_keys($status->steps) as $index) {
            // Kroky jsou v pořadí plánu — po novém čtení stavu na stejném místě.
            $converted = $this->convertStepAreas($source, $status->steps[$index], $dryRun);
            if ($converted !== [] && !$dryRun) {
                $status = $this->status($source);
            }
            $results = [...$results, ...$converted];
        }
        return $results;
    }

    /**
     * Převést vše jen pro **jeden krok** plánu (D73 — akce Převzít úvodní
     * nastavení ze zdroje): oblasti kroku ve způsobu „ze zdroje“, které
     * převést jdou. Zamčený krok a krok mimo plán nedají nic.
     *
     * @param array<string, mixed> $source
     * @return list<AreaConvertResult> výsledky převáděných oblastí (přeskočené chybí)
     */
    public function convertStep(array $source, string $stepId, bool $dryRun = false): array
    {
        foreach ($this->status($source)->steps as $step) {
            if ($step->step->id === $stepId) {
                return $this->convertStepAreas($source, $step, $dryRun);
            }
        }
        return [];
    }

    /**
     * @param array<string, mixed> $source
     * @return list<AreaConvertResult>
     */
    private function convertStepAreas(array $source, StepStatus $step, bool $dryRun): array
    {
        $results = [];
        foreach ($step->areas as $area) {
            // Oblast záznamů převádí vlastní běh po záznamech (úloha), ne krok.
            if (!$area->area->isRecords() && AreaConvertRules::violation($area, $step) === null) {
                $results[] = $this->convertArea($source, $area, $step, $dryRun);
            }
        }
        return $results;
    }

    /** @param array<string, mixed> $source */
    private function convertArea(array $source, AreaStatus $area, StepStatus $step, bool $dryRun): AreaConvertResult
    {
        $rule = $area->area->isRecords() ? AreaRuleException::RECORDS_BY_JOB : AreaConvertRules::violation($area, $step);
        if ($rule !== null) {
            return AreaConvertResult::refused($area->area, $rule, $dryRun);
        }
        $result = $area->area->isSettings()
            ? $this->convertSettings($source, $area, $dryRun)
            : $this->convertTable($source, $area, $dryRun);
        if (!$dryRun && $result->refused === null) {
            // Co plán převodu nezná — zápis, který selhal, a řádek, který se
            // po zápisu stále liší — si oblast pamatuje pro svůj detail
            // (po vrácené transakci se zapisuje mimo ni). Čistý běh je maže.
            $this->areas->setConvertFindings($area->area->id, array_values(array_filter(
                $result->findings,
                static fn (AreaConvertFinding $finding): bool => in_array(
                    $finding->kind,
                    [AreaConvertFinding::FAILED, AreaConvertFinding::UNSETTLED],
                    true,
                ),
            )));
        }
        return $result;
    }

    /**
     * Převést u oblasti s tabulkou — v jedné transakci:
     *
     * 1. vlastní plnič oblasti (jen způsob „výchozí Shipardu“),
     * 2. plán převodu podle mapy — ve způsobu „ze zdroje“ celý cíl, ve
     *    způsobu „výchozí Shipardu“ vlastní záznamy ze schválených
     *    „založit“ (D91; oblast bez mapy u zdroje má jen výchozí data),
     * 3. plniče `ensure` a parametry způsobu ({@see settleStandard()}).
     *
     * Nanečisto se plán z mapy počítá nad cílem, jak je — „založit“ na
     * klíč výchozích dat, která teprve přibudou, ukáže jako založení;
     * konflikt z něj udělá až zápis.
     *
     * @param array<string, mixed> $source
     */
    private function convertTable(array $source, AreaStatus $area, bool $dryRun): AreaConvertResult
    {
        $kind = (string) $source['source_kind'];
        $map = match ($area->mode) {
            AreaMode::Source => $area->map ?? throw new \LogicException('An area converted from the source has a map'),
            AreaMode::Standard => $area->map,
            default => null,
        };
        if ($dryRun) {
            $diff = $map === null ? null : ($area->diff ?? $this->reader->read($map, $kind, $area->area, $this->definitionOf($kind, $map), $this->plan));
            $standard = $area->standard ?? $this->standardReader->read($area->area, $area->mode);
            return new AreaConvertResult(
                $area->area,
                dryRun: true,
                counts: $diff?->counts() ?? [],
                findings: [...($diff === null ? [] : $this->planFindings($diff, $area->area)), ...$this->standardFindings($standard)],
                locked: $area->locked,
                standardRows: $standard?->missingRows() ?? 0,
                parametersSet: count($standard?->parametersToSet() ?? []),
                skippedChildren: $diff?->skippedChildren() ?? 0,
            );
        }

        $failed = null;
        try {
            $result = NestedTransaction::run($this->db->getDibiConnection(), function () use ($area, $map, $kind, &$failed): AreaConvertResult {
                $findings = [];
                $diff = null;
                // Výchozí řádky dřív než plán z mapy: „založit“ na jejich klíč je konflikt (D91).
                $rows = $this->fill($area->area, $area->mode, $area->area->ownFills($area->mode));
                if ($map !== null) {
                    // Plán se čte znovu uvnitř transakce — rozhoduje stav v okamžiku zápisu.
                    $diff = $this->reader->read($map, $kind, $area->area, $this->definitionOf($kind, $map), $this->plan);
                    $findings = $this->apply($map, $kind, $diff, $area->area);
                    if ($findings !== []) {
                        $failed = new AreaConvertResult($area->area, counts: $diff->counts(), findings: [...$findings, ...$this->planFindings($diff, $area->area)], locked: $area->locked);
                        throw new \RuntimeException('Area conversion rolled back');
                    }
                    $findings = $this->planFindings($diff, $area->area);
                    if ($diff->operations() > 0) {
                        // Dokument cíle mohl hodnotu při uložení přepsat (normalizace) —
                        // pak by se stejný rozdíl hlásil při každém běhu.
                        $findings = [...$findings, ...$this->unsettled($this->reader->read($map, $kind, $area->area, $this->definitionOf($kind, $map), $this->plan), (string) $area->area->table)];
                    }
                }
                // Plniče `ensure` až po zápisu podle mapy — účet, který přišel ze zdroje, se nedoplňuje.
                $rows += $this->fill($area->area, $area->mode, $area->area->ensureFills($area->mode));
                [$set, $more] = $this->settleStandard($area->area, $area->mode);
                $this->areas->markConverted($area->area->id);
                return new AreaConvertResult(
                    $area->area,
                    written: true,
                    counts: $diff?->counts() ?? [],
                    findings: [...$findings, ...$more],
                    locked: $area->locked,
                    standardRows: $rows,
                    parametersSet: $set,
                    skippedChildren: $diff?->skippedChildren() ?? 0,
                );
            });
        } catch (\RuntimeException $e) {
            if ($failed === null) {
                throw $e;
            }
            return $failed;
        }
        if ($result->standardRows > 0 && $area->map !== null) {
            $this->refreshMap($source, (string) $area->map['map_id']);
        }
        return $result;
    }

    /**
     * Spustí vyjmenované plniče oblasti — uvnitř transakce oblasti. Stav
     * se čte v okamžiku zápisu, ne z přehledu.
     *
     * @param list<string> $ids `id` plničů v pořadí spuštění
     * @return int doplněné řádky
     */
    private function fill(PlanArea $area, AreaMode $mode, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        $before = $this->standardReader->read($area, $mode);
        $context = $this->standardReader->context();
        foreach ($ids as $id) {
            $missing = $before?->fills[$id] ?? null;
            // Plnič, který doplnit nemůže, nic nezapíše — nález ponese stav po zápisu.
            if ($missing !== null && $missing->count > 0 && $missing->blocked === null) {
                $this->standardReader->fills()->get($id)->fill($context);
            }
        }

        // Počítá se rozdíl plánu, ne součet plničů: řádek, který chtějí dva
        // plniče, je jeden, a plán i výsledek mluví o stejných řádcích. Co
        // mezi dvěma voláními založil plán z mapy, se do výchozích nepočítá.
        $after = $this->standardReader->read($area, $mode);
        return max(0, ($before?->missingRows() ?? 0) - ($after?->missingRows() ?? 0));
    }

    /**
     * Po plničích: co výchozím datům stále chybí, a parametry způsobu —
     * uvnitř transakce oblasti.
     *
     * @return array{0: int, 1: list<AreaConvertFinding>} nastavené parametry, nálezy
     */
    private function settleStandard(PlanArea $area, AreaMode $mode): array
    {
        $after = $this->standardReader->read($area, $mode);
        $findings = $this->standardFindings($after);
        if ($after !== null && $after->missingRows() > 0 && $after->blocked() === []) {
            $findings[] = new AreaConvertFinding(
                AreaConvertFinding::UNSETTLED,
                $area->id,
                $area->name,
                Texts::t(
                    $this->config,
                    'convert.standardUnsettled',
                    'Default rows are still missing after the conversion ({count}): {keys}',
                    ['count' => $after->missingRows(), 'keys' => implode(', ', array_slice($after->missingKeys(), 0, ConvertTelling::KEYS_SHOWN))],
                ),
            );
        }

        $values = [];
        foreach ($after?->parametersToSet() ?? [] as $row) {
            $values[$row->key] = $row->value;
        }
        if ($values !== []) {
            (new LayerCParameterWriter(new SettingsStore($this->db)))->write($values);
        }
        return [count($values), $findings];
    }

    /**
     * Nálezy výchozích dat slovy: plnič, který doplnit nemůže, a parametr
     * rozhodnutý jinak, než způsob oblasti potřebuje. Převést je nevyřeší.
     *
     * @return list<AreaConvertFinding>
     */
    private function standardFindings(?StandardPlan $standard): array
    {
        $findings = [];
        foreach ($standard?->blocked() ?? [] as $id => $reason) {
            $findings[] = new AreaConvertFinding(AreaConvertFinding::BLOCKED, $id, $id, ConvertTelling::standardBlocked($this->config, $reason));
        }
        foreach ($standard?->parameterConflicts() ?? [] as $row) {
            $findings[] = new AreaConvertFinding(AreaConvertFinding::CONFLICT, $row->key, $row->key, ConvertTelling::modeParameter($this->config, $row));
        }
        return $findings;
    }

    /**
     * Obnova mapy oblasti po doplnění výchozích řádků — mimo transakci
     * oblasti. Nepovede-li se (zdroj bez snímku), převod tím neselhal:
     * mapa zůstane neaktuální a přehled poradí Obnovit mapy.
     *
     * @param array<string, mixed> $source
     */
    private function refreshMap(array $source, string $mapId): void
    {
        try {
            (new MapRefresher(
                $this->db,
                $this->dsConfig,
                $this->connectors,
                TargetTables::forDataSource($this->db, $this->dsConfig, $this->tables),
                $this->plan,
            ))->refresh((string) $source['code'], $mapId);
        } catch (RawSnapshotUnavailable | ConnectorMissing) {
            // Bez snímku nebo konektoru není z čeho obnovit.
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, 'Map refresh after the default data of an area');
        }
    }

    /**
     * Převést u oblasti `settings` (D73): nerozhodnuté parametry s platným
     * návrhem zdroje zapíše **cestou Nastavení** ({@see LayerCParameterWriter}
     * — tatáž validace jako stránka Nastavení). Rozhodnutý parametr nikdy
     * nepřepíše: odlišný je konflikt, parametr bez návrhu a neplatný návrh
     * jsou nálezy. Provisionery výchozích dat se nepouštějí — v režimu
     * převodu dává data zdroj.
     *
     * @param array<string, mixed> $source
     */
    private function convertSettings(array $source, AreaStatus $area, bool $dryRun): AreaConvertResult
    {
        if ($dryRun) {
            $plan = $area->settings?->diff ?? throw new \LogicException('A convertible settings area has a plan');
            return new AreaConvertResult($area->area, dryRun: true, counts: $plan->diff()->counts(), findings: $this->settingsFindings($plan), locked: $area->locked);
        }

        return NestedTransaction::run($this->db->getDibiConnection(), function () use ($source, $area): AreaConvertResult {
            // Návrhy i hodnoty se čtou znovu uvnitř transakce — rozhoduje stav v okamžiku zápisu.
            $read = $this->settingsReader->fromSource($area->area, $source);
            $plan = $read->diff;
            if ($plan === null) {
                return AreaConvertResult::refused($area->area, $read->problem ?? AreaRuleException::SETTINGS_UNAVAILABLE);
            }

            $values = [];
            foreach ($plan->rows(AreaDiffGroup::Create) as $row) {
                $values[$row->key] = $row->value;
            }
            $findings = $this->settingsFindings($plan);
            if ($values !== []) {
                (new LayerCParameterWriter(new SettingsStore($this->db)))->write($values);
                $stored = (new SettingsStore($this->db))->getMany(array_keys($values));
                foreach ($values as $key => $value) {
                    if (!SettingsDiff::same($key, $value, $stored[$key] ?? null)) {
                        $findings[] = new AreaConvertFinding(
                            AreaConvertFinding::UNSETTLED,
                            $key,
                            $key,
                            Texts::t($this->config, 'convert.settingUnsettled', 'The parameter {key} still differs from the proposal of the source after the conversion.', ['key' => $key]),
                        );
                    }
                }
            }
            $this->areas->markConverted($area->area->id);
            return new AreaConvertResult($area->area, written: true, counts: $plan->diff()->counts(), findings: $findings, locked: $area->locked);
        });
    }

    /**
     * Nálezy plánu oblasti `settings` slovy — Převést je nevyřeší.
     *
     * @return list<AreaConvertFinding>
     */
    private function settingsFindings(SettingsDiff $plan): array
    {
        $findings = [];
        foreach ([[AreaDiffGroup::Conflict, AreaConvertFinding::CONFLICT], [AreaDiffGroup::Blocked, AreaConvertFinding::BLOCKED]] as [$group, $kind]) {
            foreach ($plan->rows($group) as $row) {
                $findings[] = new AreaConvertFinding($kind, $row->key, $row->key, (string) ConvertTelling::setting($this->config, $row));
            }
        }
        return $findings;
    }

    /**
     * Zapíše plán převodu do cílové tabulky.
     *
     * @param array<string, mixed> $map
     * @return list<AreaConvertFinding> řádky, jejichž zápis selhal
     */
    private function apply(array $map, string $kind, AreaDiff $diff, PlanArea $area): array
    {
        if ($diff->operations() === 0) {
            return [];
        }
        $table = (string) $map['target_table'];
        $definition = $this->tables[$table];
        $keyColumn = (string) $definition->exchangeKey;
        $gateway = TransactionlessTableGateway::forTable(
            $table,
            $this->db->getDibiConnection(),
            $this->documents,
            $this->config,
            $this->dsConfig,
            $this->tables,
            $this->dispatcher,
        );
        $states = $definition->docStates === null
            ? null
            : DocStateConfig::fromCfgItem($this->config->cfgItem($definition->docStates->cfgItem));
        $stateColumn = $definition->docStates?->stateColumn;

        $archive = $states?->getViewGroupStates('archive')[0] ?? null;
        $treeColumn = $area->treeColumn;
        $lineage = RecordLineage::importKind($kind);

        $findings = [];
        // Nově založené nadřazené záznamy: klíč položky → id řádku.
        $createdIds = [];
        $write = function (AreaDiffItem $item) use (&$findings, &$createdIds, $gateway, $table, $keyColumn, $stateColumn, $states, $archive, $treeColumn, $lineage): void {
            $values = $item->values;
            $pending = $treeColumn === null ? null : ($values[$treeColumn] ?? null);
            if ($pending instanceof PendingReference) {
                // Čekající odkaz (D123): nadřazený řádek založil tento běh.
                $parentId = $createdIds[$pending->key] ?? null;
                if ($parentId === null) {
                    // Nadřazený záznam se založit nepodařilo — oblast se stejně vrací.
                    return;
                }
                $values[$treeColumn] = $parentId;
            }
            $noStates = $states === null || $stateColumn === null;
            switch ($item->group) {
                case AreaDiffGroup::Create:
                    $payload = $values;
                    unset($payload['id']);
                    $payload[$keyColumn] = $item->key;
                    // Původ dává převodník, ne hodnoty konektoru (D70).
                    $payload[RecordLineage::KIND_COLUMN] = $lineage;
                    $payload[RecordLineage::REF_COLUMN] = $item->sourceKey;
                    if ($stateColumn !== null) {
                        $payload[$stateColumn] = self::STATE_OK;
                    }
                    $savedId = null;
                    $problem = $this->save($gateway, $table, $payload, $savedId);
                    if ($problem === null && $savedId !== null) {
                        $createdIds[$item->sourceKey] = $savedId;
                        if ($item->archived) {
                            // Zdroj vede záznam v archivu (D142): založený
                            // V pořádku jde hned tam.
                            $problem = $noStates || $archive === null
                                ? Texts::t($this->config, 'convert.noArchive', 'the table {table} has no archive state', ['table' => $table])
                                : $this->move($gateway, $table, $stateColumn, $states, $savedId, self::STATE_OK, $archive, []);
                        }
                    }
                    if ($problem !== null) {
                        $findings[] = $this->failed($item, $problem);
                    }
                    return;
                case AreaDiffGroup::Update:
                    $problem = $this->saveRow($gateway, $table, (int) $item->targetId, $values);
                    if ($problem !== null) {
                        $findings[] = $this->failed($item, $problem);
                    }
                    return;
                case AreaDiffGroup::Archive:
                    $problem = $noStates || $archive === null
                        ? Texts::t($this->config, 'convert.noArchive', 'the table {table} has no archive state', ['table' => $table])
                        // Řádek držený v archivu (D142) nese s přechodem i změny hodnot.
                        : $this->move($gateway, $table, $stateColumn, $states, (int) $item->targetId, (int) $item->targetState, $archive, $values);
                    if ($problem !== null) {
                        $findings[] = $this->failed($item, $problem);
                    }
                    return;
                case AreaDiffGroup::Restore:
                    // Strom: dokument hlídá nadřazený řádek už při prvním
                    // přechodu z archivu — nový nadřazený jde hned s ním.
                    $first = $treeColumn === null ? [] : array_intersect_key($values, [$treeColumn => true]);
                    // Řádek držený v archivu (D142) se z koše vrací do archivu.
                    $to = $item->archived ? $archive : self::STATE_OK;
                    $problem = $noStates || $to === null
                        ? Texts::t($this->config, 'convert.noArchive', 'the table {table} has no archive state', ['table' => $table])
                        : $this->move($gateway, $table, $stateColumn, $states, (int) $item->targetId, (int) $item->targetState, $to, $values, $first);
                    if ($problem !== null) {
                        $findings[] = $this->failed($item, $problem);
                    }
                    return;
                default:
                    return;
            }
        };

        if ($treeColumn !== null) {
            // Oblast se stromem (D123): nadřazené před podřízenými, archivace od listů.
            $order = [...TreeOrder::write($diff), ...TreeOrder::archive($diff)];
        } else {
            $order = [
                ...$diff->items(AreaDiffGroup::Create),
                ...$diff->items(AreaDiffGroup::Update),
                ...$diff->items(AreaDiffGroup::Archive),
                ...$diff->items(AreaDiffGroup::Restore),
            ];
        }
        foreach ($order as $item) {
            $write($item);
        }
        return [...$findings, ...$this->applyChildren($kind, $diff, $area, $createdIds)];
    }

    /**
     * Zapíše závislé řádky plánu: nejdřív aktualizace, pak nové řádky
     * v pořadí konektoru — zkrácený měsíc tak uvolní místo tomu novému.
     * Řádek, jehož nadřazený záznam se nepodařilo založit, se přeskočí
     * (oblast se stejně vrací).
     *
     * @param array<string, int> $createdIds klíč položky → id právě založeného nadřazeného řádku
     * @return list<AreaConvertFinding> řádky, jejichž zápis selhal
     */
    private function applyChildren(string $kind, AreaDiff $diff, PlanArea $area, array $createdIds): array
    {
        $findings = [];
        $gateways = [];
        $gateway = function (string $table) use (&$gateways): TableGateway {
            return $gateways[$table] ??= TransactionlessTableGateway::forTable(
                $table,
                $this->db->getDibiConnection(),
                $this->documents,
                $this->config,
                $this->dsConfig,
                $this->tables,
                $this->dispatcher,
            );
        };

        foreach ($diff->items(AreaDiffGroup::ChildUpdate) as $item) {
            $table = (string) $item->childTable;
            $problem = $this->saveRow($gateway($table), $table, (int) $item->targetId, $item->values);
            if ($problem !== null) {
                $findings[] = $this->failed($item, $problem);
            }
        }

        foreach ($diff->items(AreaDiffGroup::ChildCreate) as $item) {
            $table = (string) $item->childTable;
            $child = $area->child($table);
            $parentId = $item->parentId ?? ($createdIds[$item->sourceKey] ?? null);
            if ($child === null || $parentId === null) {
                continue;
            }
            $payload = $item->values;
            unset($payload['id']);
            $payload[$child->foreignKey] = $parentId;
            $payload[RecordLineage::KIND_COLUMN] = RecordLineage::importKind($kind);
            $payload[RecordLineage::REF_COLUMN] = $item->childKey;
            $stateColumn = $this->tables[$table]->docStates?->stateColumn;
            if ($stateColumn !== null && !array_key_exists($stateColumn, $payload)) {
                $payload[$stateColumn] = self::STATE_OK;
            }
            $problem = $this->save($gateway($table), $table, $payload);
            if ($problem !== null) {
                $findings[] = $this->failed($item, $problem);
            }
        }
        return $findings;
    }

    /**
     * Převede řádek do stavu po povolené cestě; hodnoty se zapíšou
     * s posledním přechodem.
     *
     * @param int $id řádek cílové tabulky
     * @param int $from stav, ve kterém řádek je
     * @param array<string, mixed> $values
     * @param array<string, mixed> $first hodnoty, které musí jít už
     *        s prvním přechodem (sloupec stromu, D123)
     * @return string|null proč to nejde
     */
    private function move(
        TableGateway $gateway,
        string $table,
        string $stateColumn,
        DocStateConfig $states,
        int $id,
        int $from,
        int $to,
        array $values,
        array $first = [],
    ): ?string {
        $path = StatePath::find($states, $from, $to);
        if ($path === null) {
            return Texts::t(
                $this->config,
                'convert.noPath',
                'the state {from} does not lead to the state {to}',
                ['from' => self::stateName($states, $from), 'to' => self::stateName($states, $to)],
            );
        }
        if ($path === []) {
            return $values === [] ? null : $this->saveRow($gateway, $table, $id, $values);
        }
        foreach ($path as $index => $state) {
            $last = $index === count($path) - 1;
            $problem = $this->saveRow(
                $gateway,
                $table,
                $id,
                [$stateColumn => $state] + ($last ? $values : []) + ($index === 0 ? $first : []),
            );
            if ($problem !== null) {
                return $problem;
            }
        }
        return null;
    }

    /**
     * Uloží změnu existujícího řádku tak, jak by ho uložil formulář — celý
     * řádek se změněnými sloupci (dokument cíle validuje všechna pole).
     *
     * @param array<string, mixed> $changes
     */
    private function saveRow(TableGateway $gateway, string $table, int $id, array $changes): ?string
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', $table, $id);
        if ($row === null) {
            return Texts::t($this->config, 'convert.rowGone', 'the record no longer exists');
        }
        return $this->save($gateway, $table, $changes + $this->plain($table, $row));
    }

    /**
     * Řádek z databáze v podobě, v jaké ho posílá formulář: datum a čas
     * jako text. Dokument cíle porovnává data jako texty — objekt data
     * vedle textu od konektoru by den začátku a konce vyhodnotil špatně.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function plain(string $table, array $row): array
    {
        foreach ($this->tables[$table]->columns ?? [] as $column) {
            $value = $row[$column->id] ?? null;
            if ($value instanceof \DateTimeInterface) {
                $row[$column->id] = $value->format($column->type === 'date' ? 'Y-m-d' : 'Y-m-d H:i:s');
            }
        }
        return $row;
    }

    /**
     * @param string $table ukládaná tabulka — problémy jmenují její sloupce názvem
     * @param array<string, mixed> $payload
     * @param int|null $savedId id uloženého řádku
     * @return string|null problémy uložení jedním textem
     */
    private function save(TableGateway $gateway, string $table, array $payload, ?int &$savedId = null): ?string
    {
        try {
            $result = $gateway->saveDocument($payload);
        } catch (\Dibi\UniqueConstraintViolationException) {
            return Texts::t($this->config, 'convert.unique', 'the key is taken by another record');
        }
        if ($result->isSuccess()) {
            $id = $result->getData()['id'] ?? null;
            $savedId = $id === null ? null : (int) $id;
            return null;
        }
        $problems = ConvertTelling::problems($result->getValidation()?->getErrors() ?? [], $this->tables, $table);
        return $problems !== '' ? $problems : (string) $result->getErrorMessage();
    }

    private function failed(AreaDiffItem $item, string $problems): AreaConvertFinding
    {
        return new AreaConvertFinding(
            AreaConvertFinding::FAILED,
            $item->sourceKey,
            $item->label,
            ConvertTelling::writeFailed($this->config, $item, $problems),
        );
    }

    /**
     * Definice mapy od konektoru — kvůli vstupům založení (D127).
     *
     * @param array<string, mixed> $map řádek mapy
     */
    private function definitionOf(string $kind, array $map): ?MapDefinition
    {
        return $this->connectors->map($kind, (string) ($map['map_id'] ?? ''));
    }

    /**
     * Nálezy plánu převodu slovy: konflikty (i chybějící vstup založení),
     * blokovaná založení, závislé řádky, které zdroj už nedodává, odkazy,
     * které nejdou vyřešit na záznam cíle, a schválené „zmapovat“ na cíl,
     * který v cílové tabulce není (#195 D151). Převést je nevyřeší a oblast
     * kvůli nim nevrací.
     *
     * @return list<AreaConvertFinding>
     */
    private function planFindings(AreaDiff $diff, PlanArea $area): array
    {
        $findings = [];
        foreach ($diff->items(AreaDiffGroup::Conflict) as $item) {
            $findings[] = new AreaConvertFinding(AreaConvertFinding::CONFLICT, $item->sourceKey, $item->label, ConvertTelling::conflict($this->config, $item, $this->tables, (string) $area->table));
        }
        foreach ($diff->items(AreaDiffGroup::Blocked) as $item) {
            $findings[] = new AreaConvertFinding(AreaConvertFinding::BLOCKED, $item->sourceKey, $item->label, ConvertTelling::blocked($this->config, $item));
        }
        foreach ($diff->items(AreaDiffGroup::ChildGone) as $item) {
            $findings[] = new AreaConvertFinding(AreaConvertFinding::CHILD_GONE, $item->sourceKey, $item->label, ConvertTelling::childGone($this->config, $item, $this->tableName($item)));
        }
        foreach ([AreaDiffGroup::Unresolved, AreaDiffGroup::ChildUnresolved] as $group) {
            foreach ($diff->items($group) as $item) {
                $findings[] = new AreaConvertFinding(
                    AreaConvertFinding::UNRESOLVED,
                    $item->sourceKey,
                    $item->label,
                    ConvertTelling::unresolved($this->config, $item, $this->plan, $this->tables, (string) $area->table),
                );
            }
        }
        foreach ($diff->items(AreaDiffGroup::TargetMissing) as $item) {
            $findings[] = new AreaConvertFinding(AreaConvertFinding::TARGET_MISSING, $item->sourceKey, $item->label, ConvertTelling::targetMissing($this->config, $item));
        }
        return $findings;
    }

    /** Název závislé tabulky položky plánu v jazyce konfigurace. */
    private function tableName(AreaDiffItem $item): string
    {
        $table = (string) $item->childTable;
        return (string) (($this->tables[$table] ?? null)?->name ?? $table);
    }

    /**
     * @param string $table tabulka oblasti
     * @return list<AreaConvertFinding> řádky, které se po zápisu stále liší
     */
    private function unsettled(AreaDiff $after, string $table): array
    {
        $findings = [];
        foreach (AreaDiffGroup::operations() as $group) {
            foreach ($after->items($group) as $item) {
                $findings[] = new AreaConvertFinding(
                    AreaConvertFinding::UNSETTLED,
                    $item->sourceKey,
                    $item->label,
                    ConvertTelling::unsettled($this->config, $item, $this->tables, $table),
                );
            }
        }
        return $findings;
    }

    private static function stateName(DocStateConfig $states, int $state): string
    {
        $name = $states->getState($state)['stateName'] ?? null;
        return is_string($name) && $name !== '' ? $name : (string) $state;
    }
}
