<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

/**
 * Zámek tlačítka podle stavu kasy (`documentLockProviders` nad
 * `economy_pos_buttons`, #222 U8). Tlačítko vede ke kase přes skupinu,
 * proto se hodnoty jeho sloupce `button_group` nejdřív převedou na kasy —
 * jedním dotazem; důvod i texty jsou stejné jako u skupiny.
 */
class ButtonLockProvider extends GroupLockProvider
{
    protected function parentColumn(): string
    {
        return ButtonDocument::GROUP_COLUMN;
    }

    protected function stateHolderIds(array $ids): array
    {
        return $this->registersOfGroups($ids);
    }

    /**
     * Kasy skupin (přepsatelné v testech).
     *
     * @param list<int> $groupIds
     * @return list<int>
     */
    protected function registersOfGroups(array $groupIds): array
    {
        if ($this->db === null || $groupIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT DISTINCT [' . GroupDocument::REGISTER_COLUMN . '] AS [register] FROM [' . GroupDocument::TABLE . '] WHERE [id] IN %in',
            $groupIds,
        ) as $row) {
            $out[] = (int) $row['register'];
        }
        return $out;
    }
}
