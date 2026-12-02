<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;

/**
 * Volitelné rozhraní konektoru (#185 D82): návrh **způsobu plnění**
 * volitelné oblasti plánu převodu — typicky „nepřevádí se“ u číselníku,
 * který se ve zdroji v převáděném období nepoužívá (střediska bez dokladů).
 *
 * Na rozdíl od {@see SettingsSource} se návrh opírá o použití, a to je
 * drahé počítat při každém čtení stavu plánu: počítá se jen při **celé
 * obnově map** (z téhož snímku a období jako statistiky položek) a ukládá
 * se do evidence oblastí. Konektor bez rozhraní nenavrhuje nic.
 *
 * Návrh je jen rada: způsob oblasti se sám nikdy nezmění — volí ho člověk
 * akcí Způsob, kde je návrh výchozí hodnotou, dokud o oblasti nerozhodl.
 * Pravidla návrhů hlídá {@see AreaModeSourceRules}; oblast, ke které zdroj
 * nic říct neumí, konektor prostě nenavrhne.
 */
interface AreaModeSource
{
    /**
     * @param ImportPeriod $period převáděné období: od začátku prvního převáděného roku do konce snímku
     * @return list<AreaModeProposal>
     * @throws RawSnapshotUnavailable podklad ve snímku nejde přečíst
     */
    public function areaModeProposals(RawSnapshotReader $raw, ImportPeriod $period): array;
}
