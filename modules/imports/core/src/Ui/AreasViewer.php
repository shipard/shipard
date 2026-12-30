<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Records\RecordStore;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Areas\SettingsRead;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Areas\StepStatus;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\EntryTabs;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Overview\ScopeAdded;

/**
 * Oblasti převodu (#185 D67, task U9) — viewer nad `imports_core_areas`:
 * oblasti plánu kroků v pořadí plánu se způsobem plnění a stavem. Detail
 * oblasti je místo, kde se s ní pracuje — akce **Způsob**, **Převést**,
 * **Hotovo** a **Odemknout** (`recordActions`) a **plán převodu**: co
 * Převést v cílové tabulce udělá, po skupinách s prvními řádky. Hotová
 * oblast, jejíž cíl neodpovídá rozhodnutím (`lockedToConvert`, D72), varuje
 * v seznamu i v detailu a Převést se u ní nabízí dál.
 *
 * Stav oblasti se dopočítává nad otevřeným zdrojem převodu
 * ({@see PlanStatus}); bez něj viewer ukáže jen uložený způsob a zámek.
 * Řádky evidence zakládá provisioner doplňku — oblast mimo plán zdroje dat
 * (vypnutý modul) se nevypisuje.
 */
class AreasViewer extends ImportsViewerBase
{
    /** Kolik řádků každé skupiny plánu převodu detail vypíše. */
    public const int ROWS_SHOWN = 20;
    /** Kolik nálezů posledního běhu Převést se v upozornění vypíše slovy. */
    private const int FINDINGS_SHOWN = 3;

    private bool $planLoaded = false;
    private ?PlanStatus $planStatusMemo = null;

    /** Oblast nemá formulář — pracuje se s ní akcemi detailu. */
    public function getToolbarActions(?array $selectedRow): array
    {
        return [];
    }

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        // Oblastí je jen pár a jejich pořadí dává plán — jedna stránka.
        if ($pageNumber > 0) {
            return [];
        }
        $stored = array_column($this->db->fetchAll('SELECT * FROM %n', AreaStore::TABLE), null, 'area');
        $needle = mb_strtolower(trim((string) $search));
        $rows = [];
        foreach ($this->plan()->steps() as $step) {
            foreach ($step->areas as $area) {
                $row = $stored[$area->id] ?? null;
                if ($row === null) {
                    continue;
                }
                if ($needle !== '' && !str_contains(mb_strtolower($area->name . ' ' . $step->name . ' ' . $area->id), $needle)) {
                    continue;
                }
                $rows[] = $row;
            }
        }
        return $rows;
    }

    public function renderRow(array $rowData): array
    {
        $areaId = (string) $rowData['area'];
        $status = $this->areaStatus($areaId);
        $step = $this->plan()->stepOf($areaId);

        $t2 = [];
        if ($step !== null) {
            $t2[] = ['text' => $step->name, 'class' => 'muted'];
        }
        $t2[] = ['text' => $this->enumLabel(self::AREA_MODES_CFG_ITEM, AreaStore::modeOf($rowData)->value), 'class' => 'muted'];

        $stateStyle = 'concept';
        $t3 = '';
        if ($status !== null) {
            $stateStyle = $this->enumStyle(self::AREA_STATES_CFG_ITEM, $status->state->value);
            $t2[] = [
                'text'  => $this->enumLabel(self::AREA_STATES_CFG_ITEM, $status->state->value),
                // Hotová oblast, kterou je třeba znovu převést, v seznamu varuje.
                'class' => in_array($status->state, [AreaState::LockedToConvert, AreaState::Mismatch], true) ? 'warning' : $this->rowStateClass($stateStyle),
            ];
            $newValues = $this->telling()->newValues($status);
            if ($newValues !== null) {
                $t2[] = ['text' => $newValues, 'class' => 'warning'];
            }
            // Mapa, výchozí data Shipardu i položky, které v oblasti plněné jinak čekají na rozhodnutí.
            $t3 = implode(' • ', array_filter([
                (string) $this->telling()->areaCounts($status),
                // Položky bez rozhodnutí, na které převod nečeká (#225 D4).
                (string) $this->telling()->notWaitedFor($status),
            ]));
        } elseif (AreaStore::isLocked($rowData)) {
            $stateStyle = $this->enumStyle(self::AREA_STATES_CFG_ITEM, 'done');
            $t2[] = ['text' => $this->enumLabel(self::AREA_STATES_CFG_ITEM, 'done'), 'class' => $this->rowStateClass($stateStyle)];
        }

        return [
            'id'         => (int) $rowData['id'],
            't1'         => $this->areaName($areaId),
            'i1'         => $this->formatDateTime($rowData['converted_at'] ?? null),
            't2'         => $t2,
            't3'         => $t3,
            'stateStyle' => $stateStyle,
        ];
    }

    protected function detailHeader(array $record): DetailHeader
    {
        $areaId = (string) $record['area'];
        return new DetailHeader($this->areaName($areaId), $this->plan()->stepOf($areaId)?->name);
    }

    protected function detailBadges(array $record): array
    {
        $state = $this->areaStatus((string) $record['area'])?->state->value ?? (AreaStore::isLocked($record) ? 'done' : null);
        return $state === null
            ? []
            : [['label' => $this->enumLabel(self::AREA_STATES_CFG_ITEM, $state), 'style' => $this->enumStyle(self::AREA_STATES_CFG_ITEM, $state)]];
    }

    protected function detailTabs(array $record): array
    {
        $areaId = (string) $record['area'];
        $planArea = $this->plan()->area($areaId);
        $status = $this->areaStatus($areaId);
        $step = $this->planStatusOfOpenSource()?->stepOf($areaId);
        $users = $this->userNamesOf([$record['mode_by'] ?? null, $record['locked_by'] ?? null]);
        $who = static fn (mixed $id): string => $users[(int) $id] ?? '';

        $area = [];
        if ($step !== null) {
            $this->addItem($area, $this->text('area.stepState', 'State of the step'), $this->enumLabel(self::STEP_STATES_CFG_ITEM, $step->state->value));
        }
        $this->addItem($area, $this->columnLabel('mode', 'Mode'), $this->enumLabel(self::AREA_MODES_CFG_ITEM, AreaStore::modeOf($record)->value));
        $this->addItem($area, $this->columnLabel('mode_at', 'Mode chosen at'), $this->formatDateTime($record['mode_at'] ?? null));
        $this->addItem($area, $this->columnLabel('mode_by', 'Mode chosen by'), $who($record['mode_by'] ?? null));
        if ($planArea !== null) {
            if ($planArea->table !== null) {
                $this->addItem($area, $this->text('area.table', 'Target table'), $this->tableName($planArea->table));
            }
            if ($planArea->isSettings()) {
                $this->addItem($area, $this->text('area.parameters', 'Parameters'), implode(', ', array_map($this->parameterName(...), $planArea->parameters)));
            }
            $this->addItem($area, $this->text('area.optional', 'Optional'), $this->yesNoText($planArea->optional));
        }

        $conversion = [];
        if ($status?->map !== null) {
            $source = $this->openSource();
            $this->addItem($conversion, $this->text('area.map', 'Map'), $this->mapName((string) ($source['source_kind'] ?? ''), (string) $status->map['map_id']));
            $this->addItem($conversion, $this->text('area.mapRefreshed', 'Map refreshed at'), $this->formatDateTime($status->map['refreshed_at'] ?? null));
        }
        $this->addItem($conversion, $this->columnLabel('converted_at', 'Converted at'), $this->formatDateTime($record['converted_at'] ?? null));
        // Oblast záznamů: výsledky zůstávají do dalšího běhu — kdy naposled proběhla kontrola a převod záznamu.
        $this->addItem($conversion, $this->text('area.recordsCheckedAt', 'Last check'), $this->formatDateTime($status?->records?->checkedAt));
        $this->addItem($conversion, $this->text('area.recordsConvertedAt', 'Last converted record'), $this->formatDateTime($status?->records?->convertedAt));
        if (AreaStore::isLocked($record)) {
            $this->addItem($conversion, $this->columnLabel('locked_at', 'Marked as done at'), $this->formatDateTime($record['locked_at'] ?? null));
            $this->addItem($conversion, $this->columnLabel('locked_by', 'Marked as done by'), $who($record['locked_by'] ?? null));
        }

        $overview = $this->propertiesTab([
            ['title' => $this->text('group.area', 'Area'), 'items' => $area],
            ['title' => $this->text('group.conversion', 'Conversion'), 'items' => $conversion],
        ]);
        // Oblast `settings`: plán po parametrech — u nerozhodnuté oblasti náhled toho, co by dal zdroj.
        $settings = $status?->area->isSettings() === true ? $this->settingsOf($status) : null;
        $notices = $this->notices($record, $status, $step, $settings);
        if ($notices !== []) {
            $overview['content'] = ['type' => 'composite', 'blocks' => [...$notices, $overview['content']]];
        }

        $tabs = [$overview];
        $plan = match (true) {
            $status === null => null,
            $status->records !== null => $status->records->problem !== null
                ? null
                : ['type' => 'composite', 'blocks' => $this->telling()->recordsBlocks($status->records)],
            $status->area->isSettings() => $this->settingsPlanContent($status, $settings),
            $status->diff !== null => $this->planContent($status->diff, $status->area),
            default => null,
        };
        // Výchozí data Shipardu a parametry způsobu (D84) — pod plánem podle mapy, nebo samy.
        $standard = $status?->standard === null ? [] : $this->standardBlocks($status->standard);
        if ($standard !== []) {
            $plan = ['type' => 'composite', 'blocks' => [...($plan['blocks'] ?? []), ...$standard]];
        }
        if ($plan !== null) {
            $tabs[] = ['id' => AreaTelling::PLAN_TAB, 'label' => $this->text('tab.plan', 'Conversion plan'), 'content' => $plan];
        }
        $findings = $status?->records === null ? null : $this->recordFindingsContent($record, $status);
        if ($findings !== null) {
            $tabs[] = ['id' => 'findings', 'label' => $this->text('tab.findings', 'Findings'), 'content' => $findings];
        }
        return $tabs;
    }

    /** Položky mapy oblasti — tam se rozhoduje; u oblasti záznamů její výsledky po záznamech. */
    protected function detailActions(array $record): array
    {
        $status = $this->areaStatus((string) $record['area']);
        // Rozhodnout položky jen s nenulovým počtem — první; celá mapa zůstává druhá.
        return array_values(array_filter([
            $this->decideEntriesAction($status),
            $this->telling()->targetMissingEntriesAction($status),
            $this->telling()->conflictEntriesAction($status),
            $this->telling()->openEntriesAction($status),
            $this->telling()->recordFindingsAction($status),
            $this->telling()->openRecordsAction($status),
        ]));
    }

    // ── Pomocníci ──────────────────────────────────────────────────────────

    /**
     * Záložka Nálezy oblasti záznamů (#185 D119, task import-records U9):
     * nálezy seskupené podle stavu, skupiny a kódu prvního nálezu — počet
     * a jeden příklad. Jednotlivé záznamy ukáže agenda Doklady převodu
     * (akce Nálezy). `null`, když oblast nález nemá.
     *
     * @param array<string, mixed> $record řádek evidence oblasti
     * @return array<string, mixed>|null
     */
    private function recordFindingsContent(array $record, AreaStatus $status): ?array
    {
        $source = $this->openSource();
        if ($source === null || $status->records === null || $status->records->findings() === 0) {
            return null;
        }
        $groups = [];
        foreach ($status->records->groups as $group) {
            $groups[$group->id] = $group->nameIn($this->language ?? 'en');
        }
        $rows = [];
        foreach ((new RecordStore($this->db))->findingSummary((int) $source['id'], (string) $record['area']) as $finding) {
            $rows[] = [
                'state'   => $this->enumLabel(RecordsViewer::STATES, $finding['state']->value),
                'group'   => $groups[$finding['group']] ?? $finding['group'],
                'code'    => $finding['code'],
                'count'   => $this->count($finding['count']),
                'example' => trim($finding['label'] . ($finding['message'] !== '' ? ': ' . $finding['message'] : '')),
            ];
        }
        if ($rows === []) {
            return null;
        }
        return ['type' => 'composite', 'blocks' => [
            ['type' => 'hint', 'text' => $this->text(
                'findings.hint',
                'Findings of the last run, grouped by the state of the record, its group and the code of its first finding. The action Findings shows the records one by one.',
            )],
            [
                'type'    => 'table',
                'columns' => [
                    ['id' => 'state', 'label' => $this->text('findings.state', 'State')],
                    ['id' => 'group', 'label' => $this->text('records.group', 'Group')],
                    ['id' => 'code', 'label' => $this->text('findings.code', 'Code')],
                    ['id' => 'count', 'label' => $this->text('findings.count', 'Records'), 'align' => 'right'],
                    ['id' => 'example', 'label' => $this->text('findings.example', 'Example')],
                ],
                'rows'    => $rows,
            ],
        ]];
    }

    /** Stav plánu nad otevřeným zdrojem převodu — jedno čtení na odpověď. */
    private function planStatusOfOpenSource(): ?PlanStatus
    {
        if (!$this->planLoaded) {
            $this->planLoaded = true;
            $source = $this->openSource();
            $this->planStatusMemo = $source === null ? null : $this->planStatus($source);
        }
        return $this->planStatusMemo;
    }

    private function areaStatus(string $areaId): ?AreaStatus
    {
        return $this->planStatusOfOpenSource()?->area($areaId);
    }

    /**
     * Plán převodu oblasti `settings` pro detail: ten ze stavu plánu,
     * u oblasti bez zvoleného způsobu to, co by dostala ze zdroje (návrhy
     * jsou vidět dřív, než se o způsobu rozhodne).
     */
    private function settingsOf(AreaStatus $status): ?SettingsRead
    {
        if ($status->settings !== null || $status->mode !== AreaMode::Undecided) {
            return $status->settings;
        }
        $source = $this->openSource();
        return $source === null ? null : $this->settingsReader()?->fromSource($status->area, $source);
    }

    /**
     * Záložka Plán převodu oblasti `settings`: tabulka parametrů a nálezy
     * slovy. `null`, když plán spočítat nejde — důvod říká upozornění Přehledu.
     *
     * @return array<string, mixed>|null
     */
    private function settingsPlanContent(AreaStatus $status, ?SettingsRead $settings): ?array
    {
        if ($settings?->diff === null) {
            return null;
        }
        $blocks = [];
        if ($status->mode === AreaMode::Undecided) {
            $blocks[] = ['type' => 'hint', 'text' => $this->text(
                'settings.preview',
                'Nobody has chosen the mode of the area yet — the table shows what the area would get from the source.',
            )];
        }
        $blocks[] = $this->settingsTable($settings->diff);
        return ['type' => 'composite', 'blocks' => [...$blocks, ...$this->settingsFindings($settings->diff)]];
    }

    /**
     * Co o oblasti stojí za upozornění — nejvýš jedno od každého druhu
     * (nálezy posledního běhu Převést v {@see lastConvertNotices()}).
     *
     * @param array<string, mixed> $record
     * @param SettingsRead|null $settings plán oblasti `settings` ({@see settingsOf()})
     * @return list<array<string, mixed>>
     */
    private function notices(array $record, ?AreaStatus $status, ?StepStatus $step, ?SettingsRead $settings = null): array
    {
        if ($status === null) {
            return [['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                'area.noOpenSource',
                'The data source has no single open import source — the state of the area cannot be told and nothing can be converted.',
            )]];
        }
        $notices = [];
        if ($step?->state === StepState::Locked) {
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                'area.stepWaits',
                'The step {step} waits for the previous steps — the area can be converted and marked as done when they are done.',
                ['step' => $step->step->name],
            )];
        }
        if ($status->proposedMode() !== null) {
            // Návrh způsobu od zdroje (D82): u nerozhodnuté oblasti rada, co zvolit,
            // u rozhodnuté jinak jen informace — způsob se sám nemění.
            $proposal = [
                'mode'   => $this->enumLabel(self::AREA_MODES_CFG_ITEM, $status->proposedMode()->value),
                'reason' => $status->proposedReason(),
            ];
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => $status->mode === AreaMode::Undecided
                ? $this->text(
                    'area.modeProposed',
                    'The source proposes the mode {mode} — the action Mode offers it, the choice is yours. Reason: {reason}',
                    $proposal,
                )
                : $this->text('area.modeProposedOther', 'The source proposes the mode {mode}. Reason: {reason}', $proposal)];
        }
        if ($status->state === AreaState::Mismatch) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'area.mismatch',
                'The area holds records converted from the source ({count}), but it is filled another way now. The change of the mode reaches the data only with the action Rebuild from decisions on the import source — or return the mode From the source to the area.',
                ['count' => $this->count($status->lineageRows)],
            )];
        }
        // Položky k rozhodnutí v oblasti, kterou neplní zdroj: „ručně“ je počítá
        // evidence mapy (D86), „výchozí Shipardu“ plán převodu (D91).
        $pending = $status->toDecide() + $status->mapPending;
        if (!$status->locked && $pending > 0 && $status->state !== AreaState::Mismatch && in_array($status->mode, [AreaMode::Manual, AreaMode::Standard], true)) {
            $count = ['count' => $this->count($pending)];
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => match (true) {
                $status->state === AreaState::ToConvert => $this->text(
                    'area.mapPendingAfterConvert',
                    'Entries of the map wait for a decision ({count}) — run Convert first: the proposals to map them come with the default rows. The action Decide entries shows them then.',
                    $count,
                ),
                $status->mode === AreaMode::Standard => $this->text(
                    'area.standardPending',
                    'Entries of the map wait for a decision ({count}) — map each entry to an existing record, do not convert it, or approve creating it as a record of its own on top of the defaults. The action Decide entries shows them.',
                    $count,
                ),
                default => $this->text(
                    'area.mapPending',
                    'Entries of the map wait for a decision ({count}). Nothing is created from the map in this area — map each entry to an existing record, or do not convert it. The action Decide entries shows them.',
                    $count,
                ),
            }];
        }
        // Položky, na které převod nečeká (#225 D4): po Hotovo jdou jen číst.
        if (!$status->locked && $status->mode !== AreaMode::Skip && $status->optionalToDecide() > 0) {
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                'area.optionalNotice',
                'Entries of the map are left to choose ({count}) — only records that can be created without them refer to them, so the conversion does not wait for them. A record referring to an entry that is not chosen is created without it: an item without an account, and an invoice from a contract with such an item is posted with an error. Decide them now if you want them: after Done the entries are read-only.',
                ['count' => $this->count($status->optionalToDecide())],
            )];
        }
        if ($status->hasNewValues()) {
            // Po změně výběru říká pravý důvod (#225 D14), jinak platí text o snímku.
            $source = $this->openSource();
            $plan = $this->planStatusOfOpenSource();
            $added = $source === null || $plan === null ? null : ScopeAdded::of($source, $plan);
            $notices[] = $added === null
                ? ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                    'notice.newValues',
                    'The snapshot brought new values to the area {area}, which is marked as done ({count}) — unlock the area and decide them.',
                    ['area' => $status->area->name, 'count' => $this->count($status->toDecide())],
                )]
                : ['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                    'notice.scopeValues',
                    'The scope of the conversion grew ({added}), so the area {area}, which is marked as done, has values to decide ({count}) — unlock the area and decide them.',
                    ['added' => implode(', ', ScopeAdded::names($added->added)), 'area' => $status->area->name, 'count' => $this->count($status->toDecide())],
                )];
        }
        if ($status->state === AreaState::LockedToConvert) {
            // Konflikty kódu položek mapy; u oblasti `settings` parametry rozhodnuté jinak.
            $conflicts = $status->area->isSettings() ? ($status->diff?->count(AreaDiffGroup::Conflict) ?? 0) : $status->conflicts();
            // Schválené „zmapovat“ bez cíle (#195 D152) — až když Převést nemá co dělat; do té
            // doby platí „spusť Převést“ (ve způsobu „výchozí Shipardu“ cíl doplní výchozí data).
            $targetMissing = $status->targetMissingToDecide();
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => match (true) {
                $targetMissing > 0 => $this->text(
                    'area.lockedTargetMissing',
                    'The area is marked as done, but its entries point to a target that does not exist ({count}) — unlock the area and decide them again.',
                    ['count' => $this->count($targetMissing)],
                ),
                // Rozhodnutí parametru se nemění odemčením oblasti, ale v Nastavení.
                $conflicts > 0 && $status->area->isSettings() => $this->text(
                    'area.settingsLockedConflicts',
                    'The area is marked as done, but its parameters do not match what the source proposes ({count}) — the conversion never overwrites a decided parameter. See the conversion plan.',
                    ['count' => $this->count($conflicts)],
                ),
                $conflicts > 0 => $this->text(
                    'area.lockedConflicts',
                    'The area is marked as done, but its records do not match its decisions and Convert cannot settle the conflicts ({count}) — unlock the area and change the decisions.',
                    ['count' => $this->count($conflicts)],
                ),
                $status->findingsToShow() > 0 => $this->text(
                    'area.lockedFindings',
                    'The area is marked as done, but Convert cannot settle its findings ({count}) — see the conversion plan.',
                    ['count' => $this->count($status->findingsToShow())],
                ),
                default => $this->text(
                    'area.lockedToConvert',
                    'The area is marked as done, but its records do not match its decisions — run Convert. The decisions stay locked.',
                ),
            }];
        }
        // Schválené „zmapovat“ na cíl, který neexistuje (#195 D152) — i v oblasti plněné
        // ručně; až když Převést nemá co dělat (výchozí data doplní cíl „stejného kódu“).
        if (!$status->locked && $status->state !== AreaState::Mismatch && $status->targetMissingToDecide() > 0) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'area.targetMissing',
                'Entries of the map point to a target that does not exist ({count}) — it was deleted, or two records hold its key. Decide them again; the action Entries without a target shows them.',
                ['count' => $this->count($status->targetMissingToDecide())],
            )];
        }
        // Oblast stojí na konfliktu kódu položky mapy (#225 D12, D19): Převést ho nezmění — řeší se u položek.
        if ($status->state === AreaState::Conflict) {
            $notices[] = ['type' => 'notice', 'tone' => 'danger', 'text' => $this->text(
                'area.conflicts',
                'Convert has nothing more to write, the remaining entries of the map are in a conflict ({count}). The action Conflicts shows them — an entry whose key is held by another record offers the action Resolve the conflict.',
                ['count' => $this->count($status->conflictsToResolve())],
            )];
        }
        if (!$status->locked && in_array($status->mode, [AreaMode::Source, AreaMode::Standard], true) && $status->state !== AreaState::Mismatch) {
            // Blokované založení a závislý záznam, který ve zdroji zmizel: Převést je nevyřeší.
            // U parametrů nevyřeší ani konflikt — rozhodnutý parametr se nepřepisuje. Stejně
            // výchozí data, která doplnit nejdou, a parametr způsobu rozhodnutý jinak (D84).
            // Položky bez cíle mají hlášku výše.
            // Jediné místo počtu ({@see AreaStatus::stuckFindings()}, #225 D19): konflikty kódu mají hlášku výše.
            $findings = $status->stuckFindings();
            if ($findings > 0) {
                $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                    'area.findings',
                    'The area has findings ({count}) Convert cannot settle — it cannot be marked as done while they last. See the conversion plan.',
                    ['count' => $this->count($findings)],
                )];
            }
        }
        $notices = [...$notices, ...$this->lastConvertNotices($status)];
        if ($status->area->hasDerivedDecisions() && $status->mode === AreaMode::Source) {
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => EntryDecisions::derivedText($this->config)];
        }
        if ($status->area->isSettings()) {
            return [...$notices, ...$this->settingsNotices($status, $settings)];
        }
        if ($status->area->isRecords()) {
            return [...$notices, ...$this->recordsNotices($status)];
        }
        if ($status->mode === AreaMode::Source && $status->stale) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'area.staleMap',
                'The map of the area is not refreshed for the active snapshot and the converted period — refresh the maps of the source.',
            )];
        }
        if (AreaStore::modeOf($record) === AreaMode::Undecided && !$status->area->fromSource) {
            // Oblast, kterou zdroj převodu neplní (D85): výchozí data Shipardu, nebo ručně.
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                'area.notFromSource',
                'The import source does not fill this area — choose the Shipard defaults, or fill it manually.',
            )];
        } elseif (AreaStore::modeOf($record) === AreaMode::Undecided && !$status->area->sourceMode) {
            // Mapa bez způsobu „ze zdroje“ (D137): zdroj dodává jen hodnoty navíc.
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                'area.noSourceMode',
                'The import source only delivers values on top of the default data — choose the Shipard defaults, or fill the area manually.',
            )];
        } elseif (!$status->hasDefinition && AreaStore::modeOf($record) === AreaMode::Undecided) {
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => $status->area->standard !== null
                ? $this->text(
                    'area.noMapStandard',
                    'The connector of the source has no map for this area — choose the Shipard defaults, or fill it manually.',
                )
                : $this->text(
                    'area.noMap',
                    'The connector of the source has no map for this area — it can only be filled manually.',
                )];
        }
        return $notices;
    }

    /**
     * Nálezy posledního běhu Převést, které plán převodu nezná — zápis,
     * který selhal (celá oblast se vrátila), a řádek, který se po zápisu
     * stále liší. Drží je evidence oblasti, dokud má oblast co převádět
     * ({@see AreaStatus::convertFindings()}). Záznam, který nešel založit,
     * dostane radu: založení se opakováním nespraví, mění se rozhodnutí.
     *
     * @return list<array<string, mixed>>
     */
    private function lastConvertNotices(AreaStatus $status): array
    {
        $saved = $status->convertFindings();
        if ($saved === []) {
            return [];
        }
        $notices = [];
        $messages = static fn (string $kind): array => array_values(array_map(
            static fn (array $finding): string => $finding['message'],
            array_filter($saved, static fn (array $finding): bool => $finding['kind'] === $kind),
        ));
        $told = fn (array $all): string => implode(' ', array_slice($all, 0, self::FINDINGS_SHOWN))
            . (count($all) > self::FINDINGS_SHOWN
                ? ' ' . $this->text('plan.more', 'and {count} more', ['count' => $this->count(count($all) - self::FINDINGS_SHOWN)])
                : '');
        $failed = $messages(AreaConvertFinding::FAILED);
        if ($failed !== []) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'area.convertFailed',
                'The last Convert wrote nothing — the whole area was rolled back. {problems}',
                ['problems' => $told($failed)],
            )];
            $toCreate = [];
            foreach ($status->diff?->items(AreaDiffGroup::Create) ?? [] as $item) {
                $toCreate[$item->sourceKey] = true;
            }
            foreach ($saved as $finding) {
                if ($finding['kind'] === AreaConvertFinding::FAILED && isset($toCreate[$finding['sourceKey']])) {
                    $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                        'area.convertFailedAdvice',
                        'A record that cannot be created does not get created by running Convert again. If the data source already has it, choose the mode Manually for the area, or map the entry to the existing record.',
                    )];
                    break;
                }
            }
        }
        $unsettled = $messages(AreaConvertFinding::UNSETTLED);
        if ($unsettled !== []) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'area.convertUnsettled',
                'The records still differ from the source after the last Convert. {problems}',
                ['problems' => $told($unsettled)],
            )];
        }
        return $notices;
    }

    /**
     * Upozornění oblasti záznamů (#185 D118, D119): proč její stav nejde
     * přečíst (konektor záznamy nedodává, mapy odkazovaných oblastí nejsou
     * aktuální, snímek nejde číst), že ji ještě nikdo nezkontroloval,
     * a záznamy s nálezem, které Převést nevyřeší.
     *
     * @return list<array<string, mixed>>
     */
    private function recordsNotices(AreaStatus $status): array
    {
        if (!$status->hasDefinition) {
            return [['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'area.recordsNotSupported',
                'The connector of the source does not supply the records of this area — the area cannot be converted.',
            )]];
        }
        if ($status->mode !== AreaMode::Source) {
            return [];
        }
        $records = $status->records;
        if ($records === null) {
            return [['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'area.recordsStaleMaps',
                'A map of an area the records refer to is not refreshed for the active snapshot and the converted period — refresh the maps of the source.',
            )]];
        }
        if ($records->problem !== null) {
            return [['type' => 'notice', 'tone' => 'warning', 'text' => trim($this->text(
                'area.recordsUnavailable',
                'The records of the source cannot be read — the source has no active snapshot, or the connector failed.',
            ) . ' ' . (string) $records->detail)]];
        }
        $notices = [];
        if ($records->counts->total() === 0 && $records->convertible() > 0) {
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                'area.recordsUnchecked',
                'Nothing is checked yet. The action Check goes through every record of the source without writing anything and says what Convert creates and what has a finding.',
            )];
        }
        if ($records->findings() > 0) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $this->text(
                'area.recordFindings',
                'Records with a finding: {count}. Convert does not settle them and the area cannot be marked as done while they last — the tab Findings groups them, the action Findings shows them one by one.',
                ['count' => $this->count($records->findings())],
            )];
        } elseif ($records->outdated && $records->counts->total() > 0 && $records->toConvert() === 0) {
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                'area.recordsOutdated',
                'The results are not from a full Convert over the active snapshot — run Convert: it goes through every record of the source, a converted record stays as it is.',
            )];
        }
        return $notices;
    }

    /**
     * Upozornění oblasti `settings`: proč návrhy zdroje nejdou přečíst
     * (konektor je nenavrhuje, zdroj nemá snímek, konfigurační soubor není
     * platný JSON) a parametry, které ve způsobu „ručně“ čekají na rozhodnutí.
     *
     * @return list<array<string, mixed>>
     */
    private function settingsNotices(AreaStatus $status, ?SettingsRead $settings): array
    {
        $notices = [];
        if ($settings?->problem !== null) {
            // Oblast plněná ze zdroje kvůli tomu stojí; u nerozhodnuté je to jen zpráva, co zdroj neumí.
            $notices[] = [
                'type' => 'notice',
                'tone' => $status->mode === AreaMode::Source ? 'warning' : 'info',
                'text' => AreaRuleTexts::of($this->config, $settings->problem, $status->area->name),
            ];
            if ($settings->detail !== null) {
                $notices[] = ['type' => 'hint', 'text' => $settings->detail];
            }
        }
        if ($status->mode === AreaMode::Manual && !$status->locked && $status->toDecide() > 0) {
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => $this->text(
                'area.settingsToDecide',
                'Parameters of the area wait for a decision ({count}) — set them in Settings → Data source setup. The area can be marked as done when all of them are decided.',
                ['count' => $this->count($status->toDecide())],
            )];
        }
        return $notices;
    }

    /**
     * Plán převodu oblasti: počty skupin a prvních pár řádků každé z nich.
     *
     * @return array<string, mixed>
     */
    private function planContent(AreaDiff $diff, ?PlanArea $area = null): array
    {
        $summary = [];
        foreach (AreaDiffGroup::cases() as $group) {
            // Závislé řádky mají vlastní skupinu po tabulkách; blokace, nevyřešené odkazy a chybějící cíle jen když nějaké jsou.
            if ($group->isChild() || (in_array($group, [AreaDiffGroup::Blocked, AreaDiffGroup::Unresolved, AreaDiffGroup::TargetMissing], true) && $diff->count($group) === 0)) {
                continue;
            }
            $this->addItem($summary, $this->groupLabel($group), $this->count($diff->count($group)));
        }
        $groups = [['title' => $this->text('plan.summary', 'What Convert does'), 'items' => $summary]];
        $childCounts = $diff->childCounts();
        foreach ($area?->children ?? [] as $child) {
            $items = [];
            foreach (AreaDiffGroup::children() as $group) {
                $count = $childCounts[$child->table][$group->value] ?? 0;
                // Nevyřešené odkazy jako v souhrnu oblasti: jen když nějaké jsou.
                if ($group === AreaDiffGroup::ChildUnresolved && $count === 0) {
                    continue;
                }
                $this->addItem($items, $this->groupLabel($group), $this->count($count));
            }
            $groups[] = ['title' => $this->tableName($child->table), 'items' => $items];
        }
        $blocks = [['type' => 'properties', 'groups' => $groups]];

        // Zobrazené řádky skupin — a odkazy nálezů mezi nimi, jedním dotazem.
        $shown = [];
        foreach (AreaDiffGroup::cases() as $group) {
            // Řádky beze změny se nevypisují — jejich počet je v souhrnu.
            if ($group !== AreaDiffGroup::Unchanged) {
                $shown[$group->value] = array_slice($diff->items($group), 0, self::ROWS_SHOWN);
            }
        }
        $links = $this->entryLinks($diff, array_merge(...array_values($shown)));

        foreach (AreaDiffGroup::cases() as $group) {
            $items = $diff->items($group);
            if ($items === [] || $group === AreaDiffGroup::Unchanged) {
                continue;
            }
            $blocks[] = ['type' => 'heading', 'text' => $this->text('plan.groupHeading', '{group}: {count}', [
                'group' => $this->groupLabel($group),
                'count' => $this->count(count($items)),
            ])];
            $blocks[] = [
                'type'    => 'table',
                'columns' => [
                    ['id' => 'key', 'label' => $this->text('plan.key', 'Key in the source')],
                    // Název nálezu je odkaz na položku mapy (#225 D19) — řádek bez `_action` zůstává textem.
                    ['id' => 'label', 'label' => $this->text('plan.label', 'Name')] + (in_array($group, AreaDiffGroup::findings(), true) ? ['link' => true] : []),
                    ['id' => 'note', 'label' => $this->text('plan.note', 'Note')],
                ],
                'rows'    => array_map(fn (AreaDiffItem $item): array => [
                    'key'   => $item->sourceKey,
                    'label' => $item->label,
                    'note'  => $this->note($item, (string) $area?->table),
                ] + ($item->entryId !== null && isset($links[$item->entryId]) && in_array($group, AreaDiffGroup::findings(), true)
                    ? ['_action' => $links[$item->entryId]]
                    : []), $shown[$group->value]),
            ];
            if (count($items) > self::ROWS_SHOWN) {
                $blocks[] = ['type' => 'hint', 'text' => $this->text('plan.more', 'and {count} more', ['count' => $this->count(count($items) - self::ROWS_SHOWN)])];
            }
        }
        return ['type' => 'composite', 'blocks' => $blocks];
    }

    private function groupLabel(AreaDiffGroup $group): string
    {
        return match ($group) {
            AreaDiffGroup::ToDecide => $this->text('steps.toDecide', 'To decide'),
            AreaDiffGroup::Create => $this->text('steps.create', 'Create'),
            AreaDiffGroup::Update => $this->text('steps.update', 'Update'),
            AreaDiffGroup::Archive => $this->text('steps.archive', 'Archive'),
            AreaDiffGroup::Restore => $this->text('steps.restore', 'Restore'),
            AreaDiffGroup::Conflict => $this->text('steps.conflict', 'Conflicts'),
            AreaDiffGroup::Unchanged => $this->text('plan.unchanged', 'Unchanged'),
            AreaDiffGroup::ChildCreate => $this->text('plan.childCreate', 'Dependent records — create'),
            AreaDiffGroup::ChildUpdate => $this->text('plan.childUpdate', 'Dependent records — update'),
            AreaDiffGroup::ChildGone => $this->text('plan.childGone', 'Dependent records — missing in the source'),
            AreaDiffGroup::Blocked => $this->text('plan.blocked', 'Blocked'),
            AreaDiffGroup::Unresolved => $this->text('plan.unresolved', 'Unresolved references'),
            AreaDiffGroup::ChildUnresolved => $this->text('plan.childUnresolved', 'Dependent records — unresolved references'),
            AreaDiffGroup::TargetMissing => $this->text('plan.targetMissing', 'Target missing'),
        };
    }

    /**
     * Odkazy řádků nálezů na položku mapy (#225 D19, D24) — tam jde vybrat
     * jiný cíl nebo Nepřevádět. Odkaz **otevírá Položky map** (ne čtecí
     * náhled bez tlačítek): mapa položky ve filtru, záznam otevřený a seznam
     * na záložce, kde položka je. Záložku říká {@see EntryTabs} — jedním
     * dotazem pro všechny zobrazené nálezy, s konflikty klíče z téhož plánu.
     * Jen nálezy; řádek bez položky (zmizelá ze snímku, parametr) odkaz nemá.
     *
     * @param list<AreaDiffItem> $items zobrazené řádky plánu
     * @return array<int, array<string, mixed>> id položky → akce `open_viewer`
     */
    private function entryLinks(AreaDiff $diff, array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if ($item->entryId !== null && in_array($item->group, AreaDiffGroup::findings(), true)) {
                $ids[$item->entryId] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        // Konflikt klíče je záložka Konflikty — říká ho tenhle plán, jako seznamu.
        $conflicts = [];
        foreach ($diff->items(AreaDiffGroup::Conflict) as $item) {
            if ($item->entryId !== null && $item->reason === AreaDiffItem::REASON_KEY_TAKEN) {
                $conflicts[] = $item->entryId;
            }
        }
        $store = new MapStore($this->db);
        [$tabSql, $tabParams] = EntryTabs::tabSql(
            'e',
            $conflicts,
            $store->mapsWithoutCreate($this->plan()),
            $store->requiredCreateInputs($this->connectors()),
        );
        $rows = $this->db->fetchAll(
            'SELECT e.`id`, e.`map`, ' . $tabSql . ' AS `tab` FROM `' . MapStore::ENTRIES . '` e WHERE e.`id` IN %in',
            ...[...$tabParams, array_keys($ids)],
        );

        $links = [];
        foreach ($rows as $row) {
            $links[(int) $row['id']] = [
                'kind'   => 'open_viewer',
                'target' => [
                    'viewerId' => AreaTelling::ENTRIES_VIEWER,
                    'recordId' => (int) $row['id'],
                    'filters'  => ['map' => (string) (int) $row['map']],
                    'tab'      => (string) $row['tab'],
                ],
            ];
        }
        return $links;
    }

    /** @return list<string> id oblastí označených Hotovo — text nálezu k nim radí „nejdřív odemknout“ */
    private function doneAreas(): array
    {
        $done = [];
        foreach ($this->planStatusOfOpenSource()?->areas() ?? [] as $area) {
            if ($area->locked) {
                $done[] = $area->area->id;
            }
        }
        return $done;
    }

    /** Poznámka řádku plánu: důvod konfliktu, blokace, nevyřešeného odkazu nebo chybějícího cíle, měněné sloupce, klíč v cíli, závislý řádek. */
    private function note(AreaDiffItem $item, string $areaTable = ''): string
    {
        $child = ['table' => $this->tableName((string) $item->childTable), 'key' => (string) $item->childKey];
        return match ($item->group) {
            AreaDiffGroup::Conflict => ConvertTelling::conflict($this->config, $item, $this->tables, $areaTable),
            AreaDiffGroup::Blocked => (string) $item->reason,
            AreaDiffGroup::ChildCreate => $this->text('plan.childRow', '{table}: {key}', $child),
            AreaDiffGroup::ChildUpdate => $this->text('plan.childChanges', '{table}: {key} — changes: {columns}', $child + [
                'columns' => implode(', ', array_map(strval(...), array_keys($item->values))),
            ]),
            AreaDiffGroup::ChildGone => ConvertTelling::childGone($this->config, $item, $child['table']),
            AreaDiffGroup::Unresolved, AreaDiffGroup::ChildUnresolved => ConvertTelling::unresolved(
                $this->config,
                $item,
                $this->plan(),
                $this->tables,
                $areaTable,
                $this->doneAreas(),
            ),
            AreaDiffGroup::TargetMissing => ConvertTelling::targetMissing($this->config, $item),
            AreaDiffGroup::Update => $this->text('plan.changes', 'changes: {columns}', ['columns' => implode(', ', array_map(strval(...), array_keys($item->values)))]),
            AreaDiffGroup::Create, AreaDiffGroup::Archive, AreaDiffGroup::Restore => $item->key !== null && $item->key !== $item->sourceKey
                ? $this->text('plan.targetKey', 'key in the data source: {key}', ['key' => $item->key])
                : '',
            default => '',
        };
    }
}
