<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Viewer\Detail\ActionsContent;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Core\Viewer\ViewerTabs;
use Shipard\Module\Imports\Core\Maps\FilledInProposals;
use Shipard\Module\Imports\Core\Maps\KeyConflicts;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Actions\ChooseTargetAction;
use Shipard\Module\Imports\Core\Actions\ResolveConflictAction;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;
use Shipard\Module\Imports\Core\Areas\ValueReferences;
use Shipard\Module\Imports\Core\Connector\CreateInputRules;
use Shipard\Module\Imports\Core\Connector\SourceStats;
use Shipard\Module\Imports\Core\Maps\CreateInputs;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryProposer;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\EntryTabs;
use Shipard\Module\Imports\Core\Maps\EntryUsage;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\MergedGroup;
use Shipard\Module\Imports\Core\Maps\MergedTargets;
use Shipard\Module\Imports\Core\Maps\NeededEntries;
use Shipard\Module\Imports\Core\Maps\PendingEntries;
use Shipard\Module\Imports\Core\Maps\PrefixProposals;
use Shipard\Module\Imports\Core\Maps\TargetChoices;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Položky map převodu (sekce Import dat, #185 D34, task U9): hodnota zdroje
 * (klíč, popis), její použití v převáděném období, navržená nebo schválená
 * akce s cílem, stav a kdo a proč to navrhl. Výchozí layout je tabulka.
 *
 * Důvod návrhu heuristiky se neukládá — skládá se tady z `proposed_by`
 * a statistiky v jazyce uživatele; uložený `reason` je volný text (AI).
 *
 * **Cíl neexistuje** (#195 D154): schválené „zmapovat“, jehož cíl
 * v cílové tabulce není, má filtr „Cíl neexistuje“, štítek ve stavu řádku
 * a odznak v detailu — všechno týmž pravidlem
 * {@see TargetTables::targetMissingCondition()} jako plán oblasti
 * (filtr podmínkou v dotazu, řádky a detail jedním dotazem na cílovou
 * tabulku stránky — {@see withTargetLabels()}).
 *
 * **Výběr cíle v řádku** (#225 D9): sloupec Cíl tabulky je u mapy, jejíž
 * oblast má v plánu `targetChoice` a jejíž položky jdou rozhodovat, výběr
 * z cílové tabulky — volá akci `chooseTarget` ({@see TargetChoices}).
 * Řádek po výběru zůstává na místě ({@see gridRecord()}).
 *
 * **Záložky nad seznamem** (#225 D10): Konflikty | S návrhem | K výběru |
 * Vybrané | Nepřevádí se | Ostatní — každá položka právě v jedné, pravidlo
 * je jen v {@see EntryTabs} (řádky záložky i její počet z téže podmínky).
 * Seznam se otevírá na první neprázdné zleva; pod záložkami je věta, co
 * v záložce je ({@see getListHeader()}). Sloupce tabulky: starý údaj,
 * použito u, cíl a proč — se zvolenou mapou je pojmenuje plán
 * (`entryColumns` oblasti), bez ní přibude sloupec Mapa.
 */
class MapEntriesViewer extends ImportsViewerBase
{
    private const string STATES = 'imports.core.entryStates';
    private const string ACTIONS = 'imports.core.entryActions';
    private const string PROPOSERS = 'imports.core.entryProposers';
    /** Akce záznamu mapy Schválit návrhy (#225 D11) — tlačítko nad seznamem. */
    private const string ACTION_APPROVE_PROPOSED = 'imports.core.approveMapProposed';
    /** Akce záznamu položky nad skupinou položek mířících na jeden cíl (#225 D13). */
    private const array MERGE_ACTIONS = ['imports.core.splitMerged', 'imports.core.keepMerged'];
    /** Kolik skupin sloučených položek upozornění vypíše. */
    private const int MERGES_SHOWN = 3;

    /** @var array<int, PrefixProposals> id mapy → kandidáti podle předpony (jedno čtení na mapu a odpověď) */
    private array $prefixes = [];
    /** @var array<string, AreaMode>|null způsoby oblastí */
    private ?array $areaModes = null;
    private ?KeyConflicts $keyConflicts = null;
    /** @var array<int, FilledInProposals> id mapy → hodnoty doplněné u odkazujících záznamů */
    private array $filledIn = [];
    /** @var array<int, list<int>> id mapy → položky s konfliktem klíče (jedno čtení plánu na mapu a odpověď) */
    private array $conflictIds = [];
    /** @var array{0: list<int>, 1: array<int, list<string>>}|null mapy bez „založit“ a povinné vstupy založení */
    private ?array $createRules = null;

    private const string SELECT = 'SELECT e.*, m.`map_id`, m.`target_table`, m.`area`, m.`source` AS `source_id`,'
        . ' s.`code` AS `source_code`, s.`source_kind`, u.`full_name` AS `approver_name`, u.`login` AS `approver_login`'
        . ' FROM `' . MapStore::ENTRIES . '` e'
        . ' JOIN `' . MapStore::MAPS . '` m ON m.`id` = e.`map`'
        . ' JOIN `' . RawRegistry::SOURCES . '` s ON s.`id` = m.`source`'
        . ' LEFT JOIN `core_system_users` u ON u.`id` = e.`approved_by`';

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $values = self::filterValues($filters);
        [$conditions, $params, $mapId] = $this->baseConditions($search, $values);
        $tab = $values[ViewerTabs::FILTER_ID] ?? null;
        if ($tab !== null && in_array($tab, EntryTabs::ORDER, true)) {
            [$tabSql, $tabParams] = $this->tabCondition($tab, $mapId);
            $conditions[] = $tabSql;
            $params = [...$params, ...$tabParams];
        }

        $sql = self::SELECT . ($conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '')
            . ' ORDER BY s.`code`, m.`id`, e.`source_key`';
        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->withTargetLabels($this->db->fetchAll($sql, ...$params));
    }

    /**
     * Podmínky hledání a filtrů lišty — bez záložky. Sdílí je výběr řádků
     * a počty záložek, takže se nemohou rozejít.
     *
     * @param array<string, string> $values filtry podle id
     * @return array{0: list<string>, 1: list<mixed>, 2: int|null} podmínky, jejich parametry a mapa zvolená filtrem
     */
    private function baseConditions(?string $search, array $values): array
    {
        $conditions = [];
        $params = [];
        $mapId = isset($values['map']) ? (int) $values['map'] : null;
        foreach ($values as $id => $value) {
            if ($id === 'map') {
                $conditions[] = 'e.`map` = %i';
                $params[] = $mapId;
            } elseif ($id === 'action') {
                $conditions[] = 'e.`action` = %s';
                $params[] = $value;
            } elseif ($id === 'proposed_by') {
                $conditions[] = 'e.`proposed_by` = %s';
                $params[] = $value;
            } elseif ($id === 'used_in_period' || $id === 'present') {
                $conditions[] = 'e.`' . $id . '` = %i';
                $params[] = $value === '1' ? 1 : 0;
            } elseif ($id === 'targetMissing') {
                [$missingSql, $missingParams] = $this->targetMissingCondition($mapId);
                $conditions[] = $value === '1' ? $missingSql : 'NOT ' . $missingSql;
                $params = array_merge($params, $missingParams);
            }
        }
        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = SearchCondition::anyContains(
                ['e.`source_key`', 'e.`source_label`', 'e.`target_ref`'],
                $search,
            );
            if ($searchSql !== '') {
                $conditions[] = $searchSql;
                $params = array_merge($params, $searchParams);
            }
        }
        return [$conditions, $params, $mapId];
    }

    /**
     * Podmínka záložky ({@see EntryTabs}) — s konflikty klíče mapy zvolené
     * filtrem a pravidly „založit“ z evidence oblastí a definic map.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function tabCondition(string $tab, ?int $mapId): array
    {
        [$withoutCreate, $requiredInputs] = $this->createRules();
        return EntryTabs::condition($tab, 'e', $this->conflictIdsOf($mapId), $withoutCreate, $requiredInputs);
    }

    /**
     * Mapy, kde schválené „založit“ neplatí, a povinné vstupy založení
     * podle map — jedno čtení na odpověď.
     *
     * @return array{0: list<int>, 1: array<int, list<string>>}
     */
    private function createRules(): array
    {
        if ($this->createRules === null) {
            $store = new MapStore($this->db);
            $this->createRules = [$store->mapsWithoutCreate($this->plan()), $store->requiredCreateInputs($this->connectors())];
        }
        return $this->createRules;
    }

    /**
     * Položky mapy s konfliktem klíče (#225 D12) — záložka Konflikty. Říká
     * je plán převodu mapy, proto **jen s jednou mapou zvolenou filtrem**
     * a jednou na odpověď; mapa bez schváleného „založit“ ve snímku konflikt
     * mít nemůže a plán se pro ni nečte.
     *
     * @return list<int>
     */
    private function conflictIdsOf(?int $mapId): array
    {
        if ($mapId === null) {
            return [];
        }
        if (isset($this->conflictIds[$mapId])) {
            return $this->conflictIds[$mapId];
        }
        $ids = [];
        $map = (new MapStore($this->db))->map($mapId);
        $creates = $map === null ? null : $this->db->fetchSingle(
            'SELECT 1 FROM `' . MapStore::ENTRIES . '` WHERE `map` = %i AND `state` = %s AND `action` = %s AND `present` = 1 LIMIT 1',
            $mapId,
            EntryState::Approved->value,
            EntryAction::Create->value,
        );
        if ($map !== null && $creates !== null) {
            foreach ($this->keyConflicts()->ofMap($map) as $id => $conflict) {
                if ($conflict->reason === AreaDiffItem::REASON_KEY_TAKEN) {
                    $ids[] = (int) $id;
                }
            }
        }
        return $this->conflictIds[$mapId] = $ids;
    }

    // ── Záložky nad seznamem (#225 D10) ────────────────────────────────────

    public function getBottomTabs(): array
    {
        return [
            // Konflikty jsou vidět, jen když nějaké jsou — a jen s jednou zvolenou mapou.
            ['id' => EntryTabs::CONFLICTS, 'label' => $this->text('tab.conflicts', 'Conflicts'), 'hideEmpty' => true],
            ['id' => EntryTabs::PROPOSED, 'label' => $this->text('tab.proposed', 'With a proposal')],
            ['id' => EntryTabs::TO_CHOOSE, 'label' => $this->text('tab.toChoose', 'To choose')],
            ['id' => EntryTabs::CHOSEN, 'label' => $this->text('tab.chosen', 'Chosen')],
            ['id' => EntryTabs::SKIPPED, 'label' => $this->text('tab.skipped', 'Not converted')],
            ['id' => EntryTabs::OTHER, 'label' => $this->text('tab.other', 'Others')],
        ];
    }

    public function getBottomTabsPlacement(): string
    {
        return ViewerTabs::PLACEMENT_TOP;
    }

    public function opensOnFirstNonEmptyTab(): bool
    {
        return true;
    }

    /** Počty záložek jedním dotazem — z týchž podmínek, kterými se vybírají řádky. */
    public function getBottomTabCounts(?string $search, array $filters): ?array
    {
        [$conditions, $params, $mapId] = $this->baseConditions($search, self::filterValues($filters));
        [$withoutCreate, $requiredInputs] = $this->createRules();
        [$columns, $countParams] = EntryTabs::countsSql('e', $this->conflictIdsOf($mapId), $withoutCreate, $requiredInputs);
        $row = $this->db->fetchRow(
            'SELECT ' . $columns . ' FROM `' . MapStore::ENTRIES . '` e'
            . ' JOIN `' . MapStore::MAPS . '` m ON m.`id` = e.`map`'
            . ($conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : ''),
            ...$countParams,
            ...$params,
        );
        $counts = [];
        foreach (EntryTabs::ORDER as $tab) {
            $counts[$tab] = (int) ($row[$tab] ?? 0);
        }
        return $counts;
    }

    /** Věta pod záložkami: co v otevřené záložce je a co s tím. */
    public function getListHeader(?string $search, array $filters): ?array
    {
        $values = self::filterValues($filters);
        $tab = $values[ViewerTabs::FILTER_ID] ?? null;
        $text = match ($tab) {
            EntryTabs::CONFLICTS => $this->text('tab.conflicts.hint', 'These entries are to be created, but their code is already taken in Shipard. Choose what to do with each of them.'),
            EntryTabs::PROPOSED => $this->text('tab.proposed.hint', 'Shipard has proposed what to do with these. Approve the proposals, or choose something else in the row.'),
            EntryTabs::TO_CHOOSE => $this->chooseHint($values),
            EntryTabs::CHOSEN => $this->text('tab.chosen.hint', 'These entries have their target. You can change the choice at any time.'),
            EntryTabs::SKIPPED => $this->text('tab.skipped.hint', 'These entries are not carried over to Shipard. You can take the decision back.'),
            EntryTabs::OTHER => $this->text('tab.other.hint', 'The conversion does not need these, or they are no longer in the old system. You do not have to do anything with them.'),
            default => null,
        };
        if ($text === null) {
            return null;
        }
        $blocks = [['type' => 'hint', 'text' => $text]];
        $actions = $tab === EntryTabs::PROPOSED ? $this->headerActions($values) : [];
        if ($actions !== []) {
            $blocks[] = ActionsContent::block($actions);
        }
        if (in_array($tab, [EntryTabs::PROPOSED, EntryTabs::CHOSEN], true)) {
            $blocks = [...$blocks, ...$this->mergeBlocks($values)];
        }
        return count($blocks) === 1 ? $blocks[0] : ['type' => 'composite', 'blocks' => $blocks];
    }

    /**
     * Upozornění na položky, které míří na jeden cíl (#225 D13) — nad
     * seznamem v záložkách „S návrhem“ a „Vybrané“, jen se zvolenou mapou
     * oblasti s `warnMerge`, jejíž položky jde měnit. Nejvýš
     * {@see MERGES_SHOWN} největší skupiny, zbytek počtem. Tlačítka jsou
     * akce záznamu první položky skupiny — platí pro celou skupinu.
     *
     * @param array<string, mixed> $values hodnoty filtrů
     * @return list<array<string, mixed>>
     */
    private function mergeBlocks(array $values): array
    {
        $mapId = isset($values['map']) ? (int) $values['map'] : 0;
        $map = $mapId > 0 ? (new MapStore($this->db))->map($mapId) : null;
        $warning = $map === null ? null : $this->plan()->area((string) ($map['area'] ?? ''))?->warnMerge;
        if ($map === null || $warning === null || $this->readOnlyReason($mapId) !== null) {
            return [];
        }
        $groups = (new MergedTargets($this->db))->groups($map);
        $shown = array_slice($groups, 0, self::MERGES_SHOWN);
        if ($shown === []) {
            return [];
        }
        $language = $this->language ?? 'en';
        $labels = MergedTargets::targetTexts(
            $this->targets(),
            (string) $map['target_table'],
            array_map(static fn (MergedGroup $group): string => $group->targetRef, $shown),
            $language,
        );
        $blocks = [];
        foreach ($shown as $group) {
            $blocks[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $warning->sentence(
                $group->count(),
                $labels[$group->targetRef],
                $language,
                $this->text('merge.notice', 'Entries that merge into {target}: {count}. You will not tell them apart after the conversion.'),
            )];
            $actions = [];
            $first = $group->entries[0];
            foreach ($this->recordActionsOf(MapStore::ENTRIES, $first, (int) $first['id']) as $action) {
                if (in_array($action['id'] ?? null, self::MERGE_ACTIONS, true)) {
                    $actions[] = $action;
                }
            }
            if ($actions !== []) {
                $blocks[] = ActionsContent::block($actions);
            }
        }
        if (count($groups) > count($shown)) {
            $blocks[] = ['type' => 'hint', 'text' => $this->text(
                'merge.more',
                'Other targets with merged entries: {count}.',
                ['count' => $this->count(count($groups) - count($shown))],
            )];
        }
        return $blocks;
    }

    /**
     * Tlačítka nad seznamem v záložce „S návrhem“ (#225 D11): Schválit
     * návrhy zvolené mapy — akce záznamu mapy, kterou provede sdílený
     * spouštěč akcí. Bez mapy zvolené filtrem tlačítko není.
     *
     * @param array<string, mixed> $values hodnoty filtrů
     * @return list<array<string, mixed>>
     */
    private function headerActions(array $values): array
    {
        $mapId = isset($values['map']) ? (int) $values['map'] : 0;
        $map = $mapId > 0 ? (new MapStore($this->db))->map($mapId) : null;
        if ($map === null) {
            return [];
        }
        foreach ($this->recordActionsOf(MapStore::MAPS, $map, $mapId) as $action) {
            if (($action['id'] ?? null) === self::ACTION_APPROVE_PROPOSED) {
                return [['variant' => 'primary'] + $action];
            }
        }
        return [];
    }

    /**
     * Věta záložky K výběru (#225 D21): se zvolenou mapou větu oblasti
     * z plánu (`chooseHint`) podle toho, jestli na některou položku bez
     * návrhu převod čeká; jinak obecnou — a když převod na žádnou nečeká,
     * řekne, že to nespěchá. Hledání ani ostatní filtry se do toho
     * nepočítají: rozhoduje celá záložka mapy.
     *
     * @param array<string, string> $values hodnoty filtrů
     */
    private function chooseHint(array $values): string
    {
        $mapId = isset($values['map']) ? (int) $values['map'] : 0;
        $map = $mapId > 0 ? (new MapStore($this->db))->map($mapId) : null;
        $waits = $map === null ? null : $this->chooseWaits($mapId);
        $hint = $map === null ? null : $this->plan()->area((string) ($map['area'] ?? ''))?->chooseHint;
        if ($hint !== null && $waits !== null) {
            return $hint->sentence($waits);
        }
        $text = $this->text('tab.toChoose.hint', 'Shipard has no proposal for these. Choose the target of each, or choose Do not convert.');
        return $waits === false ? $text . ' ' . $this->text('tab.toChoose.later', 'You do not have to do it right away.') : $text;
    }

    /**
     * Čeká převod na některou položku záložky K výběru? `null`, když v ní
     * mapa žádnou položku nemá.
     */
    private function chooseWaits(int $mapId): ?bool
    {
        [$sql, $params] = $this->tabCondition(EntryTabs::TO_CHOOSE, $mapId);
        $row = $this->db->fetchRow(
            'SELECT COUNT(*) AS `total`, COALESCE(SUM(CASE WHEN e.`' . NeededEntries::COLUMN . '` = %i THEN 1 ELSE 0 END), 0) AS `needed`'
            . ' FROM `' . MapStore::ENTRIES . '` e JOIN `' . MapStore::MAPS . '` m ON m.`id` = e.`map`'
            . ' WHERE e.`map` = %i AND ' . $sql,
            NeededEntries::NEEDED,
            $mapId,
            ...$params,
        );
        return (int) ($row['total'] ?? 0) === 0 ? null : (int) ($row['needed'] ?? 0) > 0;
    }

    /**
     * Podmínka filtru „Cíl neexistuje“ (#195 D154): schválené „zmapovat“
     * na cíl, který v cílové tabulce není — pravidlo
     * {@see TargetTables::targetMissingCondition()} pro každou cílovou
     * tabulku map (jen mapy zvolené filtrem Mapa), spojené `OR`.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function targetMissingCondition(?int $mapId): array
    {
        $tables = $this->db->fetchAll(
            'SELECT DISTINCT `target_table` FROM `' . MapStore::MAPS . '`' . ($mapId === null ? '' : ' WHERE `id` = %i'),
            ...($mapId === null ? [] : [$mapId]),
        );
        $parts = [];
        $params = [];
        foreach ($tables as $row) {
            $table = (string) $row['target_table'];
            [$sql, $args] = $this->targets()->targetMissingCondition($table, 'e');
            $parts[] = '(m.`target_table` = %s AND ' . $sql . ')';
            $params = [...$params, $table, ...$args];
        }
        return $parts === [] ? ['(1 = 0)', []] : ['(' . implode(' OR ', $parts) . ')', $params];
    }

    public function renderRow(array $rowData): array
    {
        $stats = self::stats($rowData);
        $stateStyle = $this->enumStyle(self::STATES, (string) $rowData['state']);

        $t2 = [['text' => (string) $rowData['source_key'], 'class' => 'muted'], $this->stateSpan($rowData)];
        if (!empty($rowData['target_missing'])) {
            $t2[] = $this->targetMissingSpan();
        }
        if (($rowData['conflict'] ?? null) !== null) {
            $t2[] = $this->conflictSpan();
        }
        $decision = $this->decisionText($rowData);
        if ($decision !== '') {
            $t2[] = ['text' => $decision];
        }
        if ((int) ($rowData['present'] ?? 1) === 0) {
            $t2[] = ['text' => $this->text('entry.absent', 'not in the snapshot'), 'class' => 'muted'];
        }
        $need = $this->needSpan($rowData);
        if ($need !== null) {
            $t2[] = $need;
        }
        if (is_string($rowData['inputs_text'] ?? null)) {
            $t2[] = ['text' => $rowData['inputs_text'], 'class' => 'muted'];
        }
        if ($this->missingInputs($rowData) !== []) {
            $t2[] = ['text' => $this->text('entry.inputMissing', 'input missing'), 'class' => 'warning'];
        }

        $t3 = [$this->mapName((string) $rowData['source_kind'], (string) $rowData['map_id'])];
        $t3[] = $this->text('entry.usedTimes', 'Used: {count}', ['count' => $stats->count]);
        $reason = $this->reason($rowData, $stats);
        if ($reason !== '') {
            $t3[] = $reason;
        }

        return [
            'id'         => (int) $rowData['id'],
            't1'         => $this->title($rowData),
            'i1'         => $this->formatDate($stats->lastUse ?? $stats->lastUseTotal),
            't2'         => $t2,
            't3'         => implode(' • ', $t3),
            'stateStyle' => $stateStyle,
        ];
    }

    /** Všechny sloupce tabulky — bez zvolené mapy s obecnými názvy a sloupcem Mapa. */
    public function getGridColumns(): ?array
    {
        return $this->gridColumns(null);
    }

    /** Se zvolenou mapou názvy z plánu („Starý účet“, „Účet v Shipardu“) a bez sloupce Mapa. */
    public function getGridColumnsFor(array $filters): ?array
    {
        $mapId = self::filterValues($filters)['map'] ?? null;
        $map = $mapId === null ? null : (new MapStore($this->db))->map((int) $mapId);
        return $map === null ? null : $this->gridColumns($map);
    }

    /**
     * @param array<string, mixed>|null $map mapa zvolená filtrem
     * @return list<array<string, mixed>>
     */
    private function gridColumns(?array $map): array
    {
        $names = $map === null ? null : $this->plan()->area((string) ($map['area'] ?? ''))?->entryColumns;
        $columns = [
            ['id' => 'source', 'label' => $names->source ?? $this->text('column.source', 'Old value'), 'grow' => true],
        ];
        if ($map === null) {
            $columns[] = ['id' => 'map', 'label' => $this->columnLabel('map', 'Map'), 'width' => 150];
        }
        return [
            ...$columns,
            ['id' => 'used_by', 'label' => $this->text('column.usedBy', 'Used by'), 'width' => 140, 'align' => 'right'],
            ['id' => 'target', 'label' => $names->target ?? $this->columnLabel('target_ref', 'Target'), 'grow' => true],
            ['id' => 'reason', 'label' => $this->text('column.reason', 'Why'), 'grow' => true],
        ];
    }

    public function getDefaultLayout(): string
    {
        return 'grid';
    }

    /**
     * Buňka „Použito u“ (#225 D9, D22): kolik převáděných záznamů na
     * hodnotu odkazuje a kolikrát je v dokladech, na které převod čeká —
     * hodnota používaná jen doklady tak nemá nulu. Co se počítá, říká jen
     * {@see EntryUsage}.
     *
     * @param array<string, mixed> $row
     */
    private function usedBy(array $row): ?string
    {
        $this->areaModes ??= AreaStore::modesOf((new AreaStore($this->db))->rows());
        $usage = EntryUsage::of($row, $this->plan()->area((string) ($row['area'] ?? '')), $this->plan(), $this->areaModes);
        $records = $usage->records > 0
            ? $this->text('usedBy.records', 'documents {count}×', ['count' => $this->count($usage->records)])
            : null;
        if (!isset($row[NeededEntries::COUNT_COLUMN])) {
            return $records;
        }
        $items = $this->count((int) $row[NeededEntries::COUNT_COLUMN]);
        return $records === null || $usage->items === 0 ? ($records ?? $items) : $items . ' · ' . $records;
    }

    public function renderGridRow(array $rowData): array
    {
        $stats = self::stats($rowData);
        // Starý údaj: klíč a popis v jedné buňce.
        $key = (string) $rowData['source_key'];
        $title = $this->title($rowData);
        $source = [['text' => $key, 'class' => 'primary']];
        if ($title !== $key) {
            $source[] = ['text' => $title];
        }
        if ((int) ($rowData['present'] ?? 1) === 0) {
            $source[] = ['text' => $this->text('entry.absent', 'not in the snapshot'), 'class' => 'muted'];
        }
        $need = $this->needSpan($rowData);
        if ($need !== null) {
            $source[] = $need;
        }
        if ($this->missingInputs($rowData) !== []) {
            $source[] = ['text' => $this->text('entry.inputMissing', 'input missing'), 'class' => 'warning'];
        }

        // Vstupy založení u cíle — doplnil je člověk a vzniknou s ním.
        $target = $this->targetSpans($rowData);
        if (is_string($rowData['inputs_text'] ?? null)) {
            $target[] = ['text' => $rowData['inputs_text'], 'class' => 'muted'];
        }

        // Proč: nález, který položka má, před důvodem návrhu.
        $why = [];
        if (($rowData['conflict'] ?? null) instanceof AreaDiffItem) {
            $why[] = [
                'text'  => ConvertTelling::conflict($this->config, $rowData['conflict'], $this->tables, (string) $rowData['target_table']),
                'class' => 'danger',
            ];
        }
        if (!empty($rowData['target_missing'])) {
            $why[] = $this->targetMissingSpan();
        }
        $reason = $this->reason($rowData, $stats);
        if ($why !== [] && $reason !== '') {
            $why[] = ['text' => $reason];
        }

        return [
            'id'         => (int) $rowData['id'],
            'stateStyle' => $this->enumStyle(self::STATES, (string) $rowData['state']),
            // Konflikt kódu se řeší rovnou z řádku (#225 D12) — bez otevření položky.
            'rowAction'  => $this->resolveConflictAction($rowData),
            'cells'      => [
                'source'  => $source,
                'map'     => $this->mapName((string) $rowData['source_kind'], (string) $rowData['map_id']),
                'used_by' => $this->usedBy($rowData),
                'target'  => $this->targetChoice($rowData) ?? $target,
                // Bez nálezu holý důvod návrhu, s nálezem nález červeně před ním.
                'reason'  => $why !== [] ? $why : ($reason !== '' ? $reason : null),
            ],
        ];
    }

    /**
     * Řádek po výběru cíle v buňce — bez ohledu na filtry a záložku, aby
     * rozhodnutá položka ze záložky „K výběru“ nezmizela pod rukama; mění
     * se jen počty záložek.
     */
    public function gridRecord(int $id): ?array
    {
        return $this->loadDetailRecord($id);
    }

    /**
     * Buňka sloupce Cíl jako výběr z cílové tabulky (#225 D9); `null` =
     * položka výběr nemá, nebo ho uživatel dostat nesmí — buňka je text.
     *
     * @param array<string, mixed> $row
     * @return array{choice: array<string, mixed>}|null
     */
    private function targetChoice(array $row): ?array
    {
        $area = $this->plan()->area((string) ($row['area'] ?? ''));
        if ($area === null || !TargetChoices::offered($area, $row, $this->readOnlyReason((int) $row['map']) !== null)) {
            return null;
        }
        $candidate = $row['same_code_candidate'] ?? null;
        $id = isset($row['target_id']) ? (int) $row['target_id'] : null;
        // Cíl, který v cílové tabulce není (#195 D154), výběr pojmenuje — vybrat jde jiný.
        $ref = trim((string) ($row['target_ref'] ?? ''));
        // Bez sloupce Akce říká zástupný text výběru, co se s položkou stane teď.
        $placeholder = match (true) {
            $id === null && $ref !== '' => $this->text('target.missing', '{target} — not in the data source', ['target' => $ref]),
            (string) ($row['action'] ?? '') === EntryAction::Create->value => $this->pendingTarget($row),
            (string) ($row['action'] ?? '') === EntryAction::Skip->value => $this->text('target.skip', 'Not converted'),
            default => $this->text('entry.chooseTarget', 'Choose the target'),
        };
        return $this->choiceCell(
            (int) $row['id'],
            ChooseTargetAction::ID,
            ChooseTargetAction::FIELD,
            TargetChoices::lookup($area, $this->targets(), (string) $row['target_table'], is_string($candidate) && $candidate !== '' ? $candidate : null),
            $id,
            $id === null ? null : ['primary' => (string) ($row['target_label'] ?? $ref)],
            $placeholder,
        );
    }

    /**
     * Akce **Vyřešit konflikt** na řádku položky, které plán hlásí konflikt
     * kódu; `null` = položka konflikt nemá, její mapu nejde měnit, nebo
     * akci uživatel dostat nesmí.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function resolveConflictAction(array $row): ?array
    {
        $conflict = $row['conflict'] ?? null;
        if (!$conflict instanceof AreaDiffItem
            || $conflict->reason !== AreaDiffItem::REASON_KEY_TAKEN
            || $this->readOnlyReason((int) $row['map']) !== null
        ) {
            return null;
        }
        return $this->rowRecordAction(
            (int) $row['id'],
            ResolveConflictAction::ID,
            $this->text('action.resolveConflict', 'Resolve'),
        );
    }

    /**
     * Otevřít a odkaz zpět na stránku Převod dat (#225 D9) — položky se
     * rozhodují z jejích kroků.
     */
    public function getToolbarActions(?array $selectedRow): array
    {
        return [
            ...parent::getToolbarActions($selectedRow),
            [
                'id'      => 'openConversion',
                'label'   => $this->text('action.backToPage', 'Data conversion'),
                'variant' => 'secondary',
                'kind'    => 'open_page',
                'target'  => ['pageId' => ConversionPage::PAGE_ID],
            ],
        ];
    }

    public function getFilters(): array
    {
        $maps = [];
        foreach ($this->db->fetchAll(
            'SELECT m.`id`, m.`map_id`, s.`code`, s.`source_kind` FROM `' . MapStore::MAPS . '` m'
            . ' JOIN `' . RawRegistry::SOURCES . '` s ON s.`id` = m.`source` ORDER BY s.`code`, m.`id`',
        ) as $row) {
            $maps[] = [
                'value' => (int) $row['id'],
                'label' => $this->mapName((string) $row['source_kind'], (string) $row['map_id']) . ' · ' . $row['code'],
            ];
        }
        // Stav, potřebu a „k rozhodnutí“ říkají záložky (#225 D10) — filtry zanikly.
        return [
            ['id' => 'map', 'label' => $this->columnLabel('map', 'Map'), 'type' => 'select', 'keyword' => 'map', 'placement' => ViewerFilter::PLACEMENT_BAR, 'options' => $maps],
            ['id' => 'action', 'label' => $this->columnLabel('action', 'Action'), 'type' => 'select', 'keyword' => 'action', 'placement' => ViewerFilter::PLACEMENT_BAR, 'options' => $this->enumOptions(self::ACTIONS)],
            ['id' => 'targetMissing', 'label' => $this->text('filter.targetMissing', 'Target missing'), 'type' => 'select', 'keyword' => 'missing-target', 'options' => $this->yesNoOptions()],
            ['id' => 'proposed_by', 'label' => $this->columnLabel('proposed_by', 'Proposed by'), 'type' => 'select', 'keyword' => 'proposed-by', 'options' => $this->enumOptions(self::PROPOSERS)],
            ['id' => 'used_in_period', 'label' => $this->columnLabel('used_in_period', 'Used in the period'), 'type' => 'select', 'keyword' => 'used', 'options' => $this->yesNoOptions()],
            ['id' => 'present', 'label' => $this->columnLabel('present', 'In the snapshot'), 'type' => 'select', 'keyword' => 'present', 'options' => $this->yesNoOptions()],
        ];
    }

    /**
     * Štítek položky ve snímku bez rozhodnutí, kterou člověk rozhodovat
     * nemusí (#225 D4) — potřebná a rozhodnutá položka štítek nemá.
     *
     * @param array<string, mixed> $row
     * @return array{text: string, class: string}|null
     */
    private function needSpan(array $row): ?array
    {
        $need = NeededEntries::of($row);
        if ($need === NeededEntries::NEEDED || !PendingEntries::isOpen($row, true)) {
            return null;
        }
        return [
            'text'  => $need === NeededEntries::OPTIONAL
                ? $this->text('entry.needOptional', 'the conversion does not wait for it')
                : $this->text('entry.needNone', 'not needed'),
            'class' => 'muted',
        ];
    }

    protected function loadDetailRecord(int $recordId): ?array
    {
        $row = $this->db->fetchRow(self::SELECT . ' WHERE e.`id` = %i', $recordId);
        return $row === null ? null : $this->withTargetLabels([$row])[0];
    }

    protected function detailHeader(array $record): DetailHeader
    {
        $title = $this->title($record);
        $key = (string) $record['source_key'];
        return new DetailHeader($title, $title !== $key ? $key : null);
    }

    protected function detailBadges(array $record): array
    {
        $state = (string) $record['state'];
        $badges = [['label' => $this->enumLabel(self::STATES, $state), 'style' => $this->enumStyle(self::STATES, $state)]];
        if ($this->missingInputs($record) !== []) {
            $badges[] = ['label' => $this->text('badge.inputMissing', 'Input missing'), 'style' => 'warning'];
        }
        if (!empty($record['target_missing'])) {
            $badges[] = ['label' => $this->text('badge.targetMissing', 'Target missing'), 'style' => 'danger'];
        }
        if (($record['conflict'] ?? null) !== null) {
            $badges[] = ['label' => $this->text('badge.conflict', 'Conflict'), 'style' => 'danger'];
        }
        return $badges;
    }

    protected function detailTabs(array $record): array
    {
        $stats = self::stats($record);

        $decision = [];
        $this->addItem($decision, $this->columnLabel('action', 'Action'), $this->enumLabel(self::ACTIONS, $record['action'] ?? null));
        $target = trim((string) ($record['target_ref'] ?? ''));
        if ($target !== '') {
            $this->addItem(
                $decision,
                $this->columnLabel('target_ref', 'Target'),
                $record['target_label'] ?? $this->text('target.missing', '{target} — not in the data source', ['target' => $target]),
            );
        } elseif (self::approvedCreate($record)) {
            $this->addItem($decision, $this->columnLabel('target_ref', 'Target'), $record['target_label'] ?? $record['target_pending'] ?? null);
        }
        // Potřeba říká něco jen u položky, na kterou převod nečeká (#225 D4).
        $need = NeededEntries::of($record);
        if ($need !== NeededEntries::NEEDED) {
            $this->addItem($decision, $this->columnLabel(NeededEntries::COLUMN, 'Need'), $need === NeededEntries::OPTIONAL
                ? $this->text('need.1', 'Offered — the conversion does not wait for it')
                : $this->text('need.0', 'Not needed by the scope of the conversion'));
        }
        // Klíč od člověka (řešení konfliktu, #225 D12) a konflikt, který plán položce hlásí.
        $this->addItem($decision, $this->columnLabel(MapStore::CREATE_KEY, 'Key of the new record'), MapStore::createKeyOf($record));
        if (($record['conflict'] ?? null) instanceof AreaDiffItem) {
            $this->addItem($decision, $this->text('badge.conflict', 'Conflict'), ConvertTelling::conflict($this->config, $record['conflict'], $this->tables, (string) $record['target_table']));
        }
        $this->addItem($decision, $this->columnLabel('proposed_by', 'Proposed by'), $this->enumLabel(self::PROPOSERS, $record['proposed_by'] ?? null));
        $this->addItem($decision, $this->columnLabel('reason', 'Reason'), $this->reason($record, $stats));
        $approver = trim((string) ($record['approver_name'] ?? '')) ?: trim((string) ($record['approver_login'] ?? ''));
        $this->addItem($decision, $this->columnLabel('approved_by', 'Approved by'), $approver);
        $this->addItem($decision, $this->columnLabel('approved_at', 'Approved at'), $this->formatDateTime($record['approved_at'] ?? null));

        $period = [];
        $this->addItem($period, $this->text('column.count', 'Uses'), $this->count($stats->count));
        $this->addItem($period, $this->text('column.amount', 'Turnover'), $stats->amount === null ? null : $this->money($stats->amount));
        $this->addItem($period, $this->text('stats.firstUse', 'First use'), $this->formatDate($stats->firstUse));
        $this->addItem($period, $this->text('column.lastUse', 'Last use'), $this->formatDate($stats->lastUse));

        $history = [];
        $this->addItem($history, $this->text('column.count', 'Uses'), $this->count($stats->countTotal));
        $this->addItem($history, $this->text('column.lastUse', 'Last use'), $this->formatDate($stats->lastUseTotal));
        $this->addItem($history, $this->columnLabel('present', 'In the snapshot'), $this->yesNoText((int) ($record['present'] ?? 1) === 1));

        $map = [];
        $this->addItem($map, $this->columnLabel('map', 'Map'), $this->mapName((string) $record['source_kind'], (string) $record['map_id']));
        $areaId = trim((string) ($record['area'] ?? ''));
        if ($areaId !== '') {
            $this->addItem($map, $this->columnLabel('area', 'Area', MapStore::MAPS), $this->areaName($areaId));
        }
        $this->addItem($map, $this->columnLabel('source', 'Import source', MapStore::MAPS), (string) $record['source_code']);
        $this->addItem($map, $this->columnLabel('target_table', 'Target table', MapStore::MAPS), $this->tableName((string) $record['target_table']));

        // Co konektor dodal pro založení v cíli: na co hodnoty odkazují (D103),
        // závislé záznamy po tabulkách, nebo důvod, proč záznam založit nejde
        // (etapa 3b). Před tím vstupy, které při „založit“ doplňuje člověk (D127).
        $create = [];
        foreach ($this->inputItems($record) as [$label, $value]) {
            $this->addItem($create, $label, $value);
        }
        foreach ($this->referenceItems($record) as [$label, $value]) {
            $this->addItem($create, $label, $value);
        }
        foreach (self::json($record['create_children'] ?? null) as $table => $rows) {
            $this->addItem($create, $this->tableName((string) $table), $this->count(is_array($rows) ? count($rows) : 0));
        }
        if (!empty($record['create_archived'])) {
            // Zdroj vede hodnotu v archivu — Převést ji tam založí i drží (D142).
            $this->addItem(
                $create,
                $this->columnLabel('create_archived', 'Created in the archive'),
                $this->text('create.archived', 'Archived in the source — the conversion creates the record in the archive'),
            );
        }
        $this->addItem($create, $this->columnLabel('create_blocked', 'Why the record cannot be created'), trim((string) ($record['create_blocked'] ?? '')));

        $overview = $this->propertiesTab([
            ['title' => $this->text('group.decision', 'Decision'), 'items' => $decision],
            ['title' => $this->text('group.create', 'Creating in the data source'), 'items' => $create],
            ['title' => $this->text('group.period', 'Use in the converted period'), 'items' => $period],
            ['title' => $this->text('group.history', 'Whole history'), 'items' => $history],
            ['title' => $this->text('group.map', 'Map'), 'items' => $map],
        ]);
        $readOnly = $this->readOnlyNotice((int) $record['map'], $areaId);
        if ($readOnly !== null) {
            $overview['content'] = ['type' => 'composite', 'blocks' => [$readOnly, $overview['content']]];
        }
        return [$overview];
    }

    // ── Pomocníci ──────────────────────────────────────────────────────────

    /**
     * Doplní řádkům popisek cílového záznamu (`target_label`) — jeden dotaz
     * na cílovou tabulku za stránku a jeden na řádky, které převodník
     * založil ze schválených „založit“ (podle původu záznamu, D68). Schválené
     * „založit“ bez řádku dostane `target_pending` — záznam teprve vznikne.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withTargetLabels(array $rows): array
    {
        $refs = [];
        $creates = [];
        foreach ($rows as $row) {
            $ref = trim((string) ($row['target_ref'] ?? ''));
            if ($ref !== '') {
                $refs[(string) $row['target_table']][] = $ref;
            } elseif (self::approvedCreate($row)) {
                $creates[(string) $row['target_table']][(string) $row['source_kind']][] = (string) $row['source_key'];
            }
        }
        $language = $this->language ?? 'en';
        $labels = [];
        $targetIds = [];
        foreach ($refs as $table => $tableRefs) {
            $labels[$table] = $this->targets()->labels($table, array_values(array_unique($tableRefs)), $language);
            // Výběr v řádku nese id cíle (#225 D9).
            $targetIds[$table] = $this->targets()->ids($table, array_values(array_unique($tableRefs)));
        }
        $converted = [];
        foreach ($creates as $table => $kinds) {
            foreach ($kinds as $kind => $sourceKeys) {
                $converted[$table][$kind] = $this->targets()->lineageRows($table, $kind, $sourceKeys, $language);
            }
        }
        // Schválené „zmapovat“ bez cíle (#195 D154) — jeden dotaz na cílovou
        // tabulku týmž pravidlem jako plán oblasti a filtr; popisek cíle
        // (`labels()`) by nejednoznačný klíč nepoznal.
        $missing = [];
        foreach ($this->approvedMapIds($rows) as $table => $ids) {
            [$sql, $args] = $this->targets()->targetMissingCondition($table, 'e');
            foreach ($this->db->fetchAll('SELECT e.`id` FROM `' . MapStore::ENTRIES . '` e WHERE e.`id` IN %in AND ' . $sql, $ids, ...$args) as $hit) {
                $missing[(int) $hit['id']] = true;
            }
        }
        $conflicts = $this->conflictsOf($rows);
        foreach ($rows as &$row) {
            $table = (string) $row['target_table'];
            $row['conflict'] = $conflicts[(int) $row['id']] ?? null;
            $row['target_label'] = $labels[$table][trim((string) ($row['target_ref'] ?? ''))] ?? null;
            $row['target_id'] = $targetIds[$table][trim((string) ($row['target_ref'] ?? ''))] ?? null;
            $row['target_missing'] = isset($missing[(int) $row['id']]);
            if (self::approvedCreate($row)) {
                $target = $converted[$table][(string) $row['source_kind']][(string) $row['source_key']] ?? null;
                $row['target_label'] = $target['label'] ?? null;
                $row['target_pending'] = $target === null ? $this->pendingTarget($row) : null;
            }
        }
        unset($row);
        return $this->withInputTexts($rows);
    }

    /**
     * Doplní řádkům vyplněné vstupy založení jedním textem (`inputs_text`,
     * #185 D127): „Měna: Euro · Účet: 221 …“ — enum názvem z číselníku
     * sloupce, odkaz popiskem záznamu (jeden dotaz na odkazovanou tabulku
     * za stránku), bez záznamu klíčem.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withInputTexts(array $rows): array
    {
        $inputs = [];
        $refs = [];
        foreach ($rows as $index => $row) {
            $stored = CreateInputs::stored($row);
            $table = $this->tables[(string) $row['target_table']] ?? null;
            $definition = $stored === [] || $table === null
                ? null
                : $this->connectors()->map((string) $row['source_kind'], (string) $row['map_id']);
            foreach ($definition?->createInputs ?? [] as $input) {
                $value = $stored[$input->column] ?? null;
                $column = CreateInputRules::column($table, $input->column);
                $kind = CreateInputs::kindOf($definition, $table, $this->tables, $input->column);
                if ($value === null || $column === null || $kind === null) {
                    continue;
                }
                $reference = $kind === CreateInputRules::KIND_REFERENCE ? (string) $column->reference : null;
                $inputs[$index][] = [$input->column, $value, $reference];
                if ($reference !== null) {
                    $refs[$reference][] = $value;
                }
            }
        }
        $language = $this->language ?? 'en';
        $labels = [];
        foreach ($refs as $table => $values) {
            $labels[$table] = $this->targets()->labels($table, array_values(array_unique($values)), $language);
        }
        foreach ($inputs as $index => $list) {
            $table = (string) $rows[$index]['target_table'];
            $parts = [];
            foreach ($list as [$column, $value, $reference]) {
                $text = $reference !== null
                    ? ($labels[$reference][$value] ?? $value)
                    : (string) (CreateInputs::enumOptions($this->tables[$table], $column, $this->config)[$value]['name'] ?? $value);
                $parts[] = ConvertTelling::columnName($this->tables, $table, $column) . ': ' . $text;
            }
            $rows[$index]['inputs_text'] = implode(' · ', $parts);
        }
        return $rows;
    }

    /**
     * Odkazy v hodnotách položky (`create_values`, #185 D103): sloupec
     * a na co odkazuje — vyřešený odkaz popiskem cílového záznamu,
     * nevyřešený důvodem, „založit“ odkazované položky bez řádku klíčem
     * s dovětkem „(založí se)“, odkaz do volitelné oblasti, která se
     * nepřevádí, dovětkem o prázdné hodnotě (D159). Vyhodnocuje je táž
     * služba jako plán převodu, tady bez ohledu na rozhodnutí položky.
     *
     * @param array<string, mixed> $record
     * @return list<array{0: string, 1: string}> název sloupce a cíl
     */
    private function referenceItems(array $record): array
    {
        $values = self::json($record['create_values'] ?? null);
        $table = (string) $record['target_table'];
        $known = [];
        foreach (($this->tables[$table] ?? null)?->columns ?? [] as $column) {
            $known[$column->id] = true;
        }
        // Sloupec, který tabulka ve zdroji dat nemá, převod vynechává.
        $references = array_intersect_key(ValueReferences::referencesIn($values), $known);
        if ($references === []) {
            return [];
        }
        $service = ValueReferences::forTables($this->db, $this->tables, $this->config);
        $sourceKey = (string) $record['source_key'];
        [$resolved, $unresolved] = $service->resolve(
            [['source_key' => $sourceKey, 'create_values' => array_intersect_key($values, $known), 'create_children' => null]],
            $table,
            [],
            (int) $record['source_id'],
            (string) $record['source_kind'],
            onlyApprovedCreates: false,
            plan: $this->plan(),
        );
        $open = [];
        foreach ($unresolved[$sourceKey]['values'] ?? [] as $reference) {
            $open[$reference->column] = $reference;
        }
        $tables = $service->referenceColumns($table);
        $language = $this->language ?? 'en';

        $items = [];
        foreach ($references as $column => $reference) {
            $problem = $open[$column] ?? null;
            if ($problem !== null) {
                $target = $problem->reason === UnresolvedReference::NOT_CREATED
                    ? $this->text('target.willBeCreated', '{target} (will be created)', ['target' => (string) $reference->key])
                    : ConvertTelling::unresolvedReason($this->config, $problem, $this->plan(), $this->tables);
            } elseif (($resolved[0]['create_values'][$column] ?? null) === null) {
                // Volitelná oblast, která se nepřevádí — hodnota zůstane prázdná (D159).
                $target = $this->text('target.emptyNotConverted', '{target} — not converted, the value stays empty', ['target' => $reference->isMap() ? (string) $reference->key : $reference->describe()]);
            } else {
                $id = (int) ($resolved[0]['create_values'][$column] ?? 0);
                $key = $service->keyOf($tables[$column] ?? '', $id);
                $target = $key === null
                    ? $reference->describe()
                    : ($this->targets()->labels($tables[$column], ['@' . $key], $language)['@' . $key] ?? $key);
            }
            $items[] = [ConvertTelling::columnName($this->tables, $table, $column), $target];
        }
        return $items;
    }

    /**
     * Povinné vstupy založení, které položce s akcí „založit“ chybí (#185
     * D127) — navržená ji bez nich neschválí hromadné schválení, schválená
     * čeká na rozhodnutí. Bez konektoru vstupy nejsou známé.
     *
     * @param array<string, mixed> $row
     * @return list<string> sloupce
     */
    private function missingInputs(array $row): array
    {
        if ((string) ($row['action'] ?? '') !== EntryAction::Create->value || (int) ($row['present'] ?? 1) === 0) {
            return [];
        }
        $definition = $this->connectors()->map((string) $row['source_kind'], (string) $row['map_id']);
        return $definition === null ? [] : CreateInputs::missing($definition, CreateInputs::stored($row));
    }

    /**
     * Vstupy založení položky pro detail: sloupec a hodnota — enum názvem
     * z číselníku, odkaz popiskem záznamu. Nevyplněný povinný vstup je
     * vidět slovem, nevyplněný nepovinný se nevypisuje.
     *
     * @param array<string, mixed> $record
     * @return list<array{0: string, 1: string}> název sloupce a hodnota
     */
    private function inputItems(array $record): array
    {
        $definition = $this->connectors()->map((string) $record['source_kind'], (string) $record['map_id']);
        $table = $this->tables[(string) $record['target_table']] ?? null;
        if ($definition === null || $table === null || $definition->createInputs === []) {
            return [];
        }
        $stored = CreateInputs::stored($record);
        $create = (string) ($record['action'] ?? '') === EntryAction::Create->value;
        $language = $this->language ?? 'en';

        $items = [];
        foreach ($definition->createInputs as $input) {
            $column = CreateInputRules::column($table, $input->column);
            $kind = CreateInputs::kindOf($definition, $table, $this->tables, $input->column);
            if ($column === null || $kind === null) {
                continue;
            }
            $value = $stored[$input->column] ?? null;
            if ($value === null) {
                $text = $input->required && $create ? $this->text('input.notFilled', 'not filled in') : '';
            } elseif ($kind === CreateInputRules::KIND_REFERENCE) {
                $text = $this->targets()->labels((string) $column->reference, [$value], $language)[$value]
                    ?? $this->text('target.missing', '{target} — not in the data source', ['target' => $value]);
            } else {
                $text = (string) (CreateInputs::enumOptions($table, $input->column, $this->config)[$value]['name'] ?? $value);
            }
            $items[] = [ConvertTelling::columnName($this->tables, (string) $record['target_table'], $input->column), $text];
        }
        return $items;
    }

    /** @return array<mixed> sloupec JSON položky jako pole (prázdné, když hodnotu nemá) */
    private static function json(mixed $value): array
    {
        $value = is_string($value) ? json_decode($value, true) : $value;
        return is_array($value) ? $value : [];
    }

    /** @param array<string, mixed> $row */
    private static function approvedCreate(array $row): bool
    {
        return (string) ($row['state'] ?? '') === EntryState::Approved->value
            && (string) ($row['action'] ?? '') === EntryAction::Create->value;
    }

    /**
     * Cíl schváleného „založit“, který ještě nevznikl: klíč záznamu
     * z hodnot konektoru s dovětkem „(založí se)“.
     *
     * @param array<string, mixed> $row
     */
    private function pendingTarget(array $row): string
    {
        $values = $row['create_values'] ?? null;
        $values = is_string($values) ? json_decode($values, true) : $values;
        $keyColumn = $this->targets()->keyColumn((string) $row['target_table']);
        $key = is_array($values) && $keyColumn !== null ? trim((string) ($values[$keyColumn] ?? '')) : '';
        return $this->text('target.willBeCreated', '{target} (will be created)', ['target' => $key !== '' ? $key : (string) $row['source_key']]);
    }

    /** @param array<string, mixed> $row */
    private function title(array $row): string
    {
        $label = trim((string) ($row['source_label'] ?? ''));
        return $label !== '' ? $label : (string) $row['source_key'];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{text: string, class: string}
     */
    private function stateSpan(array $row): array
    {
        $state = (string) $row['state'];
        return ['text' => $this->enumLabel(self::STATES, $state), 'class' => $this->rowStateClass($this->enumStyle(self::STATES, $state))];
    }

    /** Štítek „Cíl neexistuje“ ve stavu řádku (#195 D154). */
    private function conflictSpan(): array
    {
        return ['text' => $this->text('state.conflict', 'Conflict'), 'class' => 'danger'];
    }

    /**
     * Konflikty, které položkám stránky hlásí plán převodu jejich mapy
     * (#225 D12) — konflikt může mít jen schválené „založit“ ve snímku,
     * takže plán se čte jen pro mapy, které takový řádek na stránce mají,
     * a jednou na požadavek ({@see KeyConflicts}).
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, AreaDiffItem> id položky → nález
     */
    private function conflictsOf(array $rows): array
    {
        $maps = [];
        foreach ($rows as $row) {
            if (self::approvedCreate($row) && (int) ($row['present'] ?? 1) === 1) {
                $maps[(int) $row['map']] = true;
            }
        }
        $found = [];
        $store = new MapStore($this->db);
        foreach (array_keys($maps) as $mapId) {
            $map = $store->map($mapId);
            if ($map !== null) {
                $found += $this->keyConflicts()->ofMap($map);
            }
        }
        return $found;
    }

    private function keyConflicts(): KeyConflicts
    {
        return $this->keyConflicts ??= new KeyConflicts($this->db, $this->targets(), $this->plan(), $this->connectors(), $this->config);
    }

    private function targetMissingSpan(): array
    {
        return ['text' => $this->text('state.targetMissing', 'Target missing'), 'class' => 'danger'];
    }

    /**
     * Id schválených „zmapovat“ po cílových tabulkách — jen ty má smysl
     * ptát se na existenci cíle.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, list<int>> cílová tabulka → id položek
     */
    private static function approvedMapIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ((string) $row['state'] === EntryState::Approved->value && (string) ($row['action'] ?? '') === EntryAction::Map->value) {
                $ids[(string) $row['target_table']][] = (int) $row['id'];
            }
        }
        return $ids;
    }

    /**
     * Cíl položky: popisek cílového záznamu; reference, kterou cílová
     * tabulka nezná, je vidět červeně.
     *
     * @param array<string, mixed> $row
     * @return list<array{text: string, class?: string}>|null
     */
    private function targetSpans(array $row): ?array
    {
        $target = trim((string) ($row['target_ref'] ?? ''));
        if ($target === '') {
            // „Založit“: řádek z cíle, nebo klíč s dovětkem „(založí se)“ — i u návrhu,
            // seznam sloupec Akce nemá. „Nepřevádět“ slovem.
            $created = $row['target_label'] ?? null;
            $pending = $row['target_pending'] ?? null;
            $action = (string) ($row['action'] ?? '');
            return match (true) {
                is_string($created) => [['text' => $created]],
                is_string($pending) => [['text' => $pending, 'class' => 'muted']],
                $action === EntryAction::Create->value => [['text' => $this->pendingTarget($row), 'class' => 'muted']],
                $action === EntryAction::Skip->value => [['text' => $this->text('target.skip', 'Not converted'), 'class' => 'muted']],
                default => null,
            };
        }
        return isset($row['target_label'])
            ? [['text' => (string) $row['target_label']]]
            : [['text' => $target, 'class' => 'danger']];
    }

    /** Akce s cílem jedním textem — pro řádek seznamu. */
    private function decisionText(array $row): string
    {
        $action = $this->enumLabel(self::ACTIONS, $row['action'] ?? null);
        $target = trim((string) ($row['target_label'] ?? $row['target_pending'] ?? $row['target_ref'] ?? ''));
        return $target !== '' ? $action . ': ' . $target : $action;
    }

    /**
     * Důvod návrhu: u heuristik složený z druhu návrhu a statistiky, jinak
     * uložený text.
     *
     * @param array<string, mixed> $row
     */
    private function reason(array $row, SourceStats $stats): string
    {
        if ((string) ($row['state'] ?? '') === EntryState::Unmapped->value) {
            $choice = $this->filledInDiffersReason($row) ?? $this->prefixChoiceReason($row);
            if ($choice !== null) {
                return $choice;
            }
        }
        return match (EntryProposer::tryFrom((string) ($row['proposed_by'] ?? ''))) {
            EntryProposer::Unused => $stats->lastUseTotal !== null
                ? $this->text('reason.unusedSince', 'Unused in the converted period (last used {date})', ['date' => (string) $this->formatDate($stats->lastUseTotal)])
                : $this->text('reason.neverUsed', 'Never used in the source'),
            EntryProposer::SameCode => $this->text('reason.sameCode', 'Same code in the target'),
            EntryProposer::SamePrefix => $this->samePrefixReason($row),
            EntryProposer::FilledIn => $this->text('reason.filledIn', 'Filled in at the items that refer to it'),
            EntryProposer::SameType => $this->text('reason.sameType', 'The only default record of the same type'),
            EntryProposer::Create => $this->text('reason.create', 'Missing in the target — to be created from the source'),
            default => trim((string) ($row['reason'] ?? '')),
        };
    }

    /**
     * Důvod návrhu „jediný záznam pod předponou“ (#225 D5) — předponu dává
     * pravidlo oblasti mapy a kandidát položky („Jediný účet pod 518“).
     *
     * @param array<string, mixed> $row
     */
    private function samePrefixReason(array $row): string
    {
        $length = $this->plan()->area((string) ($row['area'] ?? ''))?->proposeByPrefix?->length;
        $candidate = (string) ($row['same_code_candidate'] ?? '');
        return $length === null || $candidate === ''
            ? $this->text('reason.samePrefixPlain', 'The only account under the same synthetic account')
            : $this->text('reason.samePrefix', 'The only account under {prefix}', ['prefix' => mb_substr($candidate, 0, $length)]);
    }

    /**
     * Důvod u položky bez návrhu, jejíž odkazující záznamy mají vyplněné
     * **různé** hodnoty (#225 D15) — návrh „doplněno u položek“ proto
     * nevznikl. `null` = mapa pravidlo nemá, ještě platí, nebo se hodnoty
     * neliší. Počítá viewer jedním načtením na mapu; do `reason` se neukládá.
     *
     * @param array<string, mixed> $row
     */
    private function filledInDiffersReason(array $row): ?string
    {
        if ((int) ($row['present'] ?? 1) !== 1 || trim((string) ($row['area'] ?? '')) === '') {
            return null;
        }
        $mapId = (int) $row['map'];
        if (!isset($this->filledIn[$mapId])) {
            $this->areaModes ??= AreaStore::modesOf((new AreaStore($this->db))->rows());
            $modes = $this->areaModes;
            $this->filledIn[$mapId] = FilledInProposals::load(
                $this->db,
                $this->targets(),
                $this->plan(),
                static fn (string $areaId): AreaMode => $modes[$areaId] ?? AreaMode::Undecided,
                ['id' => $mapId, 'source' => (int) $row['source_id'], 'map_id' => (string) $row['map_id'], 'area' => (string) $row['area'], 'target_table' => (string) $row['target_table']],
                (string) $row['source_kind'],
                $this->config,
            );
        }
        $keys = $this->filledIn[$mapId]->keysFor((string) $row['source_key']);
        return count($keys) < 2
            ? null
            : $this->text('reason.filledInDiffers', 'The items have different accounts: {keys}', ['keys' => implode(', ', $keys)]);
    }

    /**
     * Důvod u položky bez návrhu v mapě s návrhem podle předpony (#225 D9):
     * z kolika záznamů pod předponou se vybírá („Vyber z 3 účtů pod 518“).
     * `null` = mapa pravidlo nemá, nebo pod předponou nic není.
     *
     * @param array<string, mixed> $row
     */
    private function prefixChoiceReason(array $row): ?string
    {
        $area = $this->plan()->area((string) ($row['area'] ?? ''));
        if ($area?->proposeByPrefix === null || (int) ($row['present'] ?? 1) !== 1) {
            return null;
        }
        $mapId = (int) $row['map'];
        if (!isset($this->prefixes[$mapId])) {
            $this->areaModes ??= AreaStore::modesOf((new AreaStore($this->db))->rows());
            $this->prefixes[$mapId] = PrefixProposals::load(
                $this->targets(),
                $area,
                $this->areaModes[$area->id] ?? AreaMode::Undecided,
                (string) $row['target_table'],
                (string) $row['source_kind'],
                $this->config,
            );
        }
        $candidate = $row['same_code_candidate'] ?? null;
        $choice = $this->prefixes[$mapId]->choiceFor(is_string($candidate) ? $candidate : null, (string) $row['source_key']);
        return $choice['count'] < 2
            ? null
            : $this->text('reason.choosePrefix', 'Choose from {count} accounts under {prefix}', ['count' => $choice['count'], 'prefix' => $choice['prefix']]);
    }

    /** @param array<string, mixed> $row */
    private static function stats(array $row): SourceStats
    {
        $raw = $row['stats'] ?? null;
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : $raw;
        return SourceStats::fromArray(is_array($decoded) ? $decoded : []);
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2, ',', ' ');
    }
}
