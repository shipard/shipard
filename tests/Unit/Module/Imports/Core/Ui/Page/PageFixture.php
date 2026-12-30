<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Ui\Page;

use Shipard\Core\Feed\FeedTexts;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\EntryNoun;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Overview\MapCounts;
use Shipard\Module\Imports\Core\Areas\PlanStep;
use Shipard\Module\Imports\Core\Areas\Preview\PlanPreview;
use Shipard\Module\Imports\Core\Areas\Records\RecordCounts;
use Shipard\Module\Imports\Core\Areas\Records\RecordsRead;
use Shipard\Module\Imports\Core\Areas\Records\RecordState;
use Shipard\Module\Imports\Core\Areas\SettingsDiff;
use Shipard\Module\Imports\Core\Areas\SettingsRead;
use Shipard\Module\Imports\Core\Areas\Standard\StandardPlan;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Areas\StepStatus;
use Shipard\Module\Imports\Core\Connector\RecordGroup;
use Shipard\Module\Imports\Core\Connector\SettingProposal;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Ui\AreaTelling;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Stav kroků a oblastí pro testy stránky Převod dat — bez databáze.
 * Texty jdou bez katalogu (anglické fallbacky zdroje), číselníky stavů
 * z malé konfigurace.
 */
final class PageFixture
{
    public static function texts(): FeedTexts
    {
        return new FeedTexts(null, 'imports.core.pageTexts', 'en');
    }

    public static function telling(): AreaTelling
    {
        return new AreaTelling(ConfigRuntimeFactory::fromItems([
            AreaTelling::STEP_STATES_CFG_ITEM => [
                'locked'   => ['name' => 'Waiting', 'stateStyle' => 'neutral'],
                'toDecide' => ['name' => 'To decide', 'stateStyle' => 'edit'],
                'mismatch' => ['name' => 'Data from another mode', 'stateStyle' => 'edit'],
                'done'     => ['name' => 'Done', 'stateStyle' => 'done'],
            ],
            AreaTelling::AREA_STATES_CFG_ITEM => [
                'toDecide'        => ['name' => 'To decide', 'stateStyle' => 'edit'],
                'findings'        => ['name' => 'Cannot be converted', 'stateStyle' => 'cancelled'],
                'lockedToConvert' => ['name' => 'Done — to convert', 'stateStyle' => 'done'],
                'done'            => ['name' => 'Done', 'stateStyle' => 'done'],
            ],
            AreaTelling::AREA_MODES_CFG_ITEM => [
                'undecided' => ['name' => 'Undecided'],
                'source'    => ['name' => 'From the source'],
                'manual'    => ['name' => 'By hand'],
            ],
        ]), 'en');
    }

    /**
     * @param array<string, int> $groups skupina plánu převodu → počet položek
     * @param array<string, mixed> $row řádek evidence oblasti (bez `id` = oblast řádek nemá)
     * @param list<string> $changed sloupce, ve kterých se liší záznamy skupiny `update`
     * @param array<string, mixed> $parameters oblast `settings`: parametr → hodnota ve zdroji dat (`null` = nerozhodnuto)
     * @param array<string, string> $reasons skupina → důvod jejích položek; konflikt je bez něj konflikt kódu, blokace „No unit“
     * @param string|null $preview druh náhledu oblasti v plánu (`persons` = oblast s osobními údaji)
     * @param AreaDiff|null $plan hotový plán převodu místo položek ze `$groups`
     */
    public static function area(
        string $id,
        AreaState $state,
        AreaMode $mode = AreaMode::Source,
        array $groups = [],
        array $row = [],
        bool $map = true,
        bool $settings = false,
        int $mapPending = 0,
        ?MapCounts $counts = null,
        array $changed = [],
        array $parameters = [],
        array $reasons = [],
        ?StandardPlan $standard = null,
        ?string $preview = null,
        ?AreaDiff $plan = null,
        ?string $noun = null,
        array $proposals = [],
    ): AreaStatus {
        $reasons += [
            AreaDiffGroup::Conflict->value => AreaDiffItem::REASON_KEY_TAKEN,
            AreaDiffGroup::Blocked->value  => 'No unit',
        ];
        $items = [];
        foreach ($groups as $group => $count) {
            for ($i = 0; $i < $count; $i++) {
                $items[] = new AreaDiffItem(
                    AreaDiffGroup::from($group),
                    "{$group}-{$i}",
                    "{$group} {$i}",
                    entryId: 100 + count($items),
                    values: $group === AreaDiffGroup::Update->value ? array_fill_keys($changed, 'x') : [],
                    reason: $reasons[$group] ?? null,
                );
            }
        }
        $keys = $parameters === [] ? ['economy.homeCurrency'] : array_keys($parameters);
        return new AreaStatus(
            area: $settings
                ? new PlanArea($id, ucfirst($id), null, 'setup', kind: PlanArea::KIND_SETTINGS, parameters: $keys)
                : new PlanArea(
                    $id,
                    ucfirst($id),
                    'economy_codebooks_cost_centers',
                    'codebooks',
                    preview: $preview === null ? null : new PlanPreview($preview),
                    entryNoun: $noun === null ? null : new EntryNoun($noun),
                ),
            row: $row === [] ? null : $row,
            mode: $mode,
            locked: in_array($state, [AreaState::Done, AreaState::LockedToConvert], true),
            map: $map && !$settings ? ['id' => 31] : null,
            hasDefinition: true,
            stale: false,
            diff: $plan ?? ($groups === [] ? null : new AreaDiff($items)),
            state: $state,
            settings: $settings && $parameters !== [] ? SettingsRead::of(SettingsDiff::fromSource(
                $keys,
                array_map(static fn (string $key, string|int|bool $value): SettingProposal => new SettingProposal($key, $value, 'config'), array_keys($proposals), $proposals),
                $parameters,
            )) : null,
            standard: $standard,
            mapPending: $mapPending,
            counts: $counts,
        );
    }

    /**
     * Podklad stavu oblasti záznamů: faktury vydané (3) a přijaté (2)
     * se převádějí, pokladna (4) ne.
     *
     * @param list<array{0: RecordState, 1: string, 2: int, 3?: int}> $rows stav, skupina, počet, z toho s nálezem
     */
    public static function records(array $rows = [], bool $outdated = false): RecordsRead
    {
        return new RecordsRead(
            groups: [
                new RecordGroup('FV', 'Invoices issued', 3, ['cs' => 'Faktury vydané']),
                new RecordGroup('FP', 'Invoices received', 2),
                new RecordGroup('POK', 'Cash', 4, convertible: false, reason: 'Cash documents are not converted yet.'),
            ],
            counts: new RecordCounts(array_map(
                static fn (array $row): array => ['state' => $row[0], 'group' => $row[1], 'count' => $row[2], 'withFindings' => $row[3] ?? 0],
                $rows,
            )),
            checkedAt: $rows === [] ? null : new \DateTimeImmutable('2026-12-04 10:15:00'),
            outdated: $outdated,
        );
    }

    /**
     * Oblast záznamů ve způsobu „ze zdroje“ — stav dává podklad.
     *
     * @param array<string, mixed> $row řádek evidence oblasti
     */
    public static function recordsArea(RecordsRead $records, bool $locked = false, array $row = []): AreaStatus
    {
        return new AreaStatus(
            area: new PlanArea('documents', 'Documents', 'docs_core_heads', 'documents', kind: PlanArea::KIND_RECORDS, format: 'shpd.docs.document.v1'),
            row: $row === [] ? null : $row,
            mode: AreaMode::Source,
            locked: $locked,
            map: null,
            hasDefinition: true,
            stale: false,
            diff: null,
            state: AreaState::ofRecords(AreaMode::Source, $locked, true, false, $records),
            records: $records,
        );
    }

    /** Běžící úloha převodu (nebo kontroly) záznamů oblasti `documents`. */
    public static function recordsJob(string $mode = Job::MODE_CONVERT, ?string $phase = null, ?int $done = null, ?int $total = null): Job
    {
        return Job::fromRow([
            'id' => 5, 'kind' => Job::KIND_RECORDS, 'source' => 1, 'mode' => $mode, 'state' => Job::STATE_RUNNING,
            'origin' => Job::ORIGIN_APP, 'started_at' => '2026-12-04 10:20:00', 'taken_at' => '2026-12-04 10:20:01',
            'phase' => $phase, 'progress_done' => $done, 'progress_total' => $total, 'area' => 'documents',
        ]);
    }

    /**
     * @param list<AreaStatus> $areas
     * @param list<string> $requires
     */
    public static function step(string $id, StepState $state, array $areas = [], array $requires = []): StepStatus
    {
        return new StepStatus(new PlanStep($id, ucfirst($id), requires: $requires), $state, $areas);
    }

    /** @return array<string, mixed> akce záznamu, jak ji dává kontext stránky */
    public static function recordAction(string $id, string $label, string $table = 'imports_core_areas', string $variant = 'secondary'): array
    {
        return [
            'id'      => $id,
            'kind'    => 'record_action',
            'label'   => $label,
            'variant' => $variant,
            'confirm' => null,
            'dialog'  => false,
            'target'  => ['table' => $table, 'recordId' => 7],
        ];
    }
}
