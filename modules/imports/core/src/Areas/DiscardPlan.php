<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Co by Začít od začátku zahodilo (#196 D148) — počty pro dialog akce
 * a výpis příkazu; jen čtení, nic nemění. Skládá ho
 * {@see ConversionDiscard::plan()}.
 */
final readonly class DiscardPlan
{
    /**
     * @param int $maps mapy zdroje převodu
     * @param int $entries položky těch map
     * @param int $approved položky se schváleným rozhodnutím
     * @param int $aiProposals položky, které navrhla AI (v jakémkoli stavu)
     * @param int $decidedAreas oblasti se zvoleným způsobem plnění
     * @param int $lockedAreas oblasti označené Hotovo
     * @param string|null $firstYear první převáděný rok (klíč roku ve zdroji); `null` = nezvolený
     * @param list<string> $settings klíče Nastavení z oblastí plánu, které mají hodnotu
     * @param list<string>|null $scope vybraný rozsah převodu (volby a doplňky plánu, #225); `null` = nikdo nevybral
     */
    public function __construct(
        public int $maps,
        public int $entries,
        public int $approved,
        public int $aiProposals,
        public int $decidedAreas,
        public int $lockedAreas,
        public ?string $firstYear,
        public array $settings,
        public ?array $scope = null,
    ) {
    }
}
