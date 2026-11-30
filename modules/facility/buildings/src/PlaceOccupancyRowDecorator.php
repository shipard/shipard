<?php

declare(strict_types=1);

namespace Shipard\Module\Facility\Buildings;

use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Viewer\RowDecorator;

/**
 * Štítek obsazenosti v řádku místa (`rowDecorators` nad
 * `base_places_places`, #174 D42): „Pronajato“, „Pronajato od …“ nebo
 * „Pronajato 2×“ u místa, které je přímo ve smlouvě — obsazenost se nedědí
 * nahoru ani dolů stromem. Volné místo štítek nemá.
 *
 * Ve stromu skončí štítek za názvem a štítkem stavu místa, v seznamu na
 * konci druhého řádku. Registrace je per tabulka, platí tedy v Nastavení →
 * Místa i v sekci Budovy.
 *
 * Stavy všech míst odpovědi čte **jedním dotazem** — strom jich dostává
 * stovky najednou včetně předků v kontextu ({@see PlaceOccupancy::states()}).
 */
class PlaceOccupancyRowDecorator implements RowDecorator
{
    public function decorate(string $table, array $rawRows, ModuleExtensionContext $context): array
    {
        $placeIds = [];
        foreach ($rawRows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $placeIds[] = $id;
            }
        }
        if ($placeIds === []) {
            return [];
        }

        $spans = [];
        foreach ($this->occupancy($context)->states($placeIds, $this->today()) as $placeId => $state) {
            $label = OccupancyLabel::of($state, $context->config, $context->language);
            if ($label !== null) {
                $spans[$placeId] = [$label->span()];
            }
        }
        return $spans;
    }

    // ── Čtení (přepsatelné v testech) ───────────────────────────────────────

    protected function occupancy(ModuleExtensionContext $context): PlaceOccupancy
    {
        return new PlaceOccupancy($context->db->getDibiConnection(), new ContractTypes($context->config));
    }

    protected function today(): string
    {
        return date('Y-m-d');
    }
}
