<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Page;

use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Areas\Scope\ScopePlan;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeResolver;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Areas\StepStatus;

/**
 * Rozsah převodu, jak ho vidí stránka Převod dat (#225 D2, task U3): které
 * oblasti stránka mezi kroky neukazuje a které volby jmenuje v hlavičce.
 *
 * Oblast stránka vynechá, když je **mimo vybraný rozsah a nepřevádí se** —
 * oblast mimo rozsah, kterou někdo přepnul na jiný způsob nebo která drží
 * data z jiného způsobu, zůstává ve svém kroku vidět (je na ní co dělat).
 * Zdroj bez vybraného rozsahu nevynechává nic: vypadá jako dřív. Seznam
 * oblastí a jejich detail jsou úplné vždy.
 */
final readonly class PageScope
{
    private function __construct(
        public SourceScope $scope,
        private ?ScopePlan $resolved,
    ) {
    }

    /** @param array<string, mixed> $source řádek zdroje převodu */
    public static function of(array $source, ConversionPlan $plan): self
    {
        $scope = SourceScope::ofSource($source);
        if ($scope->choices === null) {
            return new self($scope, null);
        }
        try {
            // Volba, kterou plán zdroje dat nemá (vypnutý modul), se nepočítá.
            $resolved = ScopeResolver::resolve($plan, array_values(array_filter(
                $scope->choices,
                static fn (string $id): bool => $plan->area($id)?->scope->isSelectable() === true,
            )));
        } catch (\InvalidArgumentException) {
            // Uložený rozsah plánu neodpovídá — stránka nic nevynechá.
            $resolved = null;
        }
        return new self($scope, $resolved);
    }

    /** Rozsah někdo vybral — stránka se jím řídí. */
    public function isChosen(): bool
    {
        return $this->resolved !== null;
    }

    /** Oblast, kterou stránka mezi kroky neukazuje. */
    public function hides(AreaStatus $area): bool
    {
        return $this->resolved !== null
            && !$this->resolved->includes($area->area->id)
            && $area->mode === AreaMode::Skip
            && $area->state === AreaState::Done;
    }

    /** @return list<AreaStatus> oblasti kroku, které stránka ukazuje */
    public function shown(StepStatus $step): array
    {
        return array_values(array_filter($step->areas, fn (AreaStatus $area): bool => !$this->hides($area)));
    }

    /** @return list<AreaStatus> vynechané oblasti v pořadí plánu */
    public function hidden(PlanStatus $plan): array
    {
        return array_values(array_filter($plan->areas(), fn (AreaStatus $area): bool => $this->hides($area)));
    }

    /**
     * Názvy vybraných voleb a doplňků v pořadí plánu.
     *
     * @return list<string>
     */
    public function chosenNames(ConversionPlan $plan): array
    {
        $names = [];
        foreach ($this->resolved === null ? [] : $plan->areas() as $area) {
            if (in_array($area->id, $this->resolved->choices, true)) {
                $names[] = $area->name;
            }
        }
        return $names;
    }
}
