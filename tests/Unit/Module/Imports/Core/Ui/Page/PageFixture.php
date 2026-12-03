<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Ui\Page;

use Shipard\Core\Feed\FeedTexts;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\PlanStep;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Areas\StepStatus;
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
    ): AreaStatus {
        $items = [];
        foreach ($groups as $group => $count) {
            for ($i = 0; $i < $count; $i++) {
                $items[] = new AreaDiffItem(AreaDiffGroup::from($group), "{$group}-{$i}", "{$group} {$i}");
            }
        }
        return new AreaStatus(
            area: $settings
                ? new PlanArea($id, ucfirst($id), null, 'setup', kind: PlanArea::KIND_SETTINGS, parameters: ['economy.homeCurrency'])
                : new PlanArea($id, ucfirst($id), 'economy_codebooks_cost_centers', 'codebooks'),
            row: $row === [] ? null : $row,
            mode: $mode,
            locked: in_array($state, [AreaState::Done, AreaState::LockedToConvert], true),
            map: $map && !$settings ? ['id' => 31] : null,
            hasDefinition: true,
            stale: false,
            diff: $groups === [] ? null : new AreaDiff($items),
            state: $state,
            mapPending: $mapPending,
        );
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
