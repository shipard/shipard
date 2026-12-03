<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\NestedTransaction;

/**
 * **Reset oblasti** (#185 D88): oblast a zamčené oblasti navazujících
 * kroků ({@see AreaResetRules::scope()}) se v jedné transakci odemknou
 * a vrátí na „nerozhodnuto“.
 *
 * Způsob mění {@see AreaModes::change()} — mapě oblasti, která se
 * nepřeváděla, vrátí politiku konektoru a mapu obnoví (návrhy položek na
 * způsobu závisí). **Rozhodnutí map ani data se nemění**: schválené
 * a nepřeváděné položky zůstávají, do cílových tabulek se nezapisuje
 * a parametry oblasti `settings` v Nastavení zůstávají.
 */
final class AreaReset
{
    private readonly AreaStore $areas;

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly ConversionPlan $plan,
        private readonly AreaModes $modes,
    ) {
        $this->areas = new AreaStore($db);
    }

    /**
     * Oblasti, které Reset oblasti vrátí — oblast první.
     *
     * @return list<PlanArea> prázdné = oblast v plánu není
     */
    public function scope(string $areaId): array
    {
        $locked = [];
        foreach ($this->areas->rows() as $id => $row) {
            if (AreaStore::isLocked($row)) {
                $locked[] = (string) $id;
            }
        }
        return AreaResetRules::scope($this->plan, $areaId, $locked);
    }

    /**
     * @return list<PlanArea> vrácené oblasti
     * @throws AreaRuleException oblast v plánu není
     * @throws \LogicException konektor porušuje pravidla definic map (z obnovy mapy)
     */
    public function reset(string $areaId, ?int $userId): array
    {
        $scope = $this->scope($areaId);
        if ($scope === []) {
            throw new AreaRuleException(AreaRuleException::UNKNOWN_AREA, "The conversion plan has no area '{$areaId}'.", ['area' => $areaId]);
        }
        NestedTransaction::run($this->db->getDibiConnection(), function () use ($scope, $userId): void {
            foreach ($scope as $area) {
                $row = $this->areas->row($area->id);
                if (AreaStore::isLocked($row)) {
                    $this->areas->setLocked($area->id, false, $userId);
                }
                if (AreaStore::modeOf($row) !== AreaMode::Undecided) {
                    $this->modes->change($area->id, AreaMode::Undecided, $userId);
                }
            }
        });
        return $scope;
    }
}
