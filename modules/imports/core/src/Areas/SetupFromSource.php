<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\NeededEntries;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\InputsMissing;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\SkippedInputs;

/**
 * **Převzít úvodní nastavení ze zdroje** (#185 D73, D81): oblastem kroku
 * Úvodní nastavení, o kterých zatím nikdo nerozhodl a které zdroj umí
 * dodat, dá způsob „ze zdroje“, **schválí návrhy jejich map** a krok
 * převede — totéž, co by člověk udělal akcí Způsob u každé oblasti,
 * hromadným schválením návrhů a pak Převést vše.
 *
 * Zamčené oblasti a oblasti s jiným způsobem nechává být — ani jejich
 * položky neschvaluje. Způsob mění {@see AreaModes} (stejná pravidla jako
 * ruční volba), schvaluje {@see EntryDecisions::approve()} (stejná cesta
 * jako hromadné schválení), převádí {@see AreaConverter::convertStep()}.
 * Položka bez návrhu zůstává na člověku; mapu, o jejíchž položkách
 * rozhoduje plán (fiskální roky), akce přeskočí.
 */
final class SetupFromSource
{
    public function __construct(
        private readonly AreaModes $modes,
        private readonly AreaConverter $converter,
        private readonly MapStore $maps,
        private readonly EntryDecisions $decisions,
        private readonly ConversionPlan $plan,
        private readonly ?ConfigRuntime $config = null,
    ) {
    }

    /**
     * Mapy oblastí, jejichž návrhy akce schválí — bez map jen ke čtení
     * (zámek oblasti, rozhodnutí odvozená plánem).
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     * @param list<string> $areaIds oblasti, které akce přebírá
     * @return list<array<string, mixed>> řádky map
     */
    public static function mapsToApprove(MapStore $maps, ConversionPlan $plan, array $source, array $areaIds): array
    {
        if ($areaIds === []) {
            return [];
        }
        $sourceId = (int) $source['id'];
        $readOnly = $maps->readOnlyMaps($plan, $sourceId);
        return array_values(array_filter(
            $maps->mapsOf($sourceId),
            static fn (array $map): bool => in_array((string) ($map['area'] ?? ''), $areaIds, true) && !isset($readOnly[(int) $map['id']]),
        ));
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

        // Návrhy map převzatých oblastí (D81): jedna odmítnutá položka ostatní nezastaví.
        $approved = 0;
        $warnings = [];
        $skipped = new SkippedInputs();
        $areaIds = array_map(static fn (PlanArea $area): string => $area->id, $taken);
        // Potřeba položek se přepočítá jednou za všechna schválení (#225 D4).
        $this->decisions->deferNeed(function () use ($source, $areaIds, $userId, &$approved, &$warnings, $skipped): void {
            $this->approveProposals($source, $areaIds, $userId, $approved, $warnings, $skipped);
        });

        return new SetupFromSourceResult(
            $taken,
            $this->converter->convertStep($source, ConversionPlan::STEP_SETUP),
            $approved,
            [...$warnings, ...array_filter([$skipped->sentence($this->config)])],
        );
    }

    /**
     * @param array<string, mixed> $source
     * @param list<string> $areaIds
     * @param list<string> $warnings
     */
    private function approveProposals(array $source, array $areaIds, ?int $userId, int &$approved, array &$warnings, SkippedInputs $skipped): void
    {
        foreach (self::mapsToApprove($this->maps, $this->plan, $source, $areaIds) as $map) {
            foreach ($this->maps->entriesOf((int) $map['id']) as $entry) {
                // Položku, kterou výběr nepotřebuje, hromadné schválení nebere.
                if ((string) $entry['state'] !== EntryState::Proposed->value || empty($entry['present']) || NeededEntries::of($entry) === NeededEntries::NONE) {
                    continue;
                }
                try {
                    $this->decisions->approve($entry, $map, $userId);
                    $approved++;
                } catch (InputsMissing $e) {
                    // Položka bez povinného vstupu založení se přeskočí (D127).
                    $skipped->add($this->decisions, $map, $e);
                } catch (DecisionRefused $e) {
                    $warnings[] = ((string) ($entry['source_label'] ?? '') ?: (string) $entry['source_key']) . ': ' . $e->getMessage();
                }
            }
        }
    }
}
