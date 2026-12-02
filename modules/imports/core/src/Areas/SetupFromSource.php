<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * **Převzít úvodní nastavení ze zdroje** (#185 D73, task U7): oblastem
 * kroku Úvodní nastavení, o kterých zatím nikdo nerozhodl a které zdroj
 * umí dodat, dá způsob „ze zdroje“ a krok převede — totéž, co by člověk
 * udělal akcí Způsob u každé oblasti a pak Převést vše.
 *
 * Zamčené oblasti a oblasti s jiným způsobem nechává být. Způsob mění
 * {@see AreaModes} (stejná pravidla jako ruční volba), převádí
 * {@see AreaConverter::convertStep()}.
 */
final class SetupFromSource
{
    public function __construct(
        private readonly AreaModes $modes,
        private readonly AreaConverter $converter,
    ) {
    }

    /**
     * Oblasti kroku Úvodní nastavení, které akce převezme: nerozhodnuté,
     * nezamčené a zdroj je umí dodat (mapa konektoru, u oblasti `settings`
     * návrhy parametrů).
     *
     * @return list<AreaStatus>
     */
    public static function candidates(PlanStatus $status): array
    {
        foreach ($status->steps as $step) {
            if ($step->step->id !== ConversionPlan::STEP_SETUP) {
                continue;
            }
            return array_values(array_filter(
                $step->areas,
                static fn (AreaStatus $area): bool => $area->mode === AreaMode::Undecided && !$area->locked && $area->hasDefinition,
            ));
        }
        return [];
    }

    /**
     * @param array<string, mixed> $source řádek zdroje převodu
     * @throws AreaRuleException oblast způsob „ze zdroje“ dostat nesmí
     */
    public function apply(array $source, ?int $userId): SetupFromSourceResult
    {
        $taken = [];
        foreach (self::candidates($this->converter->status($source)) as $area) {
            $this->modes->change($area->area->id, AreaMode::Source, $userId);
            $taken[] = $area->area;
        }
        return new SetupFromSourceResult($taken, $this->converter->convertStep($source, ConversionPlan::STEP_SETUP));
    }
}
