<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Overview;

use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;

/**
 * Co po sobě nechala **změna výběru** (#225 D14): oblasti, které přibyly
 * a ještě nejsou hotové, oblasti převedené dřív a hotové oblasti, kterým
 * změna přidala hodnoty k rozhodnutí. Dokud něco přibylého hotové není,
 * říká stránka Převod dat i detail oblasti tenhle důvod místo „snímek
 * přinesl nové hodnoty“.
 *
 * Jen čte — seznam přibylých zapisuje `ScopeSetup::apply()` a oblast z něj
 * odebere Hotovo. Rozhodnutí se podle něj nemění.
 */
final readonly class ScopeAdded
{
    /**
     * @param list<AreaStatus> $added přibylé oblasti, které nejsou hotové —
     *        volby a doplňky; jsou-li hotové už všechny, zbylé podklady
     * @param list<AreaStatus> $kept volby a doplňky převedené před změnou
     * @param list<AreaStatus> $toDecide hotové oblasti s hodnotami k rozhodnutí
     */
    private function __construct(
        public array $added,
        public array $kept,
        public array $toDecide,
    ) {
    }

    /**
     * @param array<string, mixed> $source řádek zdroje převodu
     * @return self|null `null` = nic přibylého nečeká, platí hlášky o snímku
     */
    public static function of(array $source, PlanStatus $plan): ?self
    {
        $ids = SourceScope::ofSource($source)->added;
        $pending = [];
        foreach ($ids as $id) {
            $area = $plan->area($id);
            if ($area !== null && $area->state !== AreaState::Done) {
                $pending[] = $area;
            }
        }
        if ($pending === []) {
            return null;
        }
        $selectable = array_values(array_filter($pending, static fn (AreaStatus $area): bool => $area->area->scope->isSelectable()));

        $kept = [];
        $toDecide = [];
        foreach ($plan->areas() as $area) {
            if ($area->hasNewValues()) {
                $toDecide[] = $area;
            }
            if ($area->area->scope->isSelectable() && $area->mode !== AreaMode::Skip
                && !in_array($area->area->id, $ids, true) && $area->convertedAt() !== null) {
                $kept[] = $area;
            }
        }
        return new self($selectable !== [] ? $selectable : $pending, $kept, $toDecide);
    }

    /**
     * Jména oblastí seznamu.
     *
     * @param list<AreaStatus> $areas
     * @return list<string>
     */
    public static function names(array $areas): array
    {
        return array_map(static fn (AreaStatus $area): string => $area->area->name, $areas);
    }
}
