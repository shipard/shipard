<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Core\Module\ModuleProvisioner;

/**
 * Řádky evidence oblastí převodu (#185 D67, task U3): každá oblast plánu,
 * jak ho vidí zdroj dat, má řádek se způsobem `undecided`. Běží s každým
 * `ds-upgrade` — po zapnutí modulu, který plánu přidá oblast, doplní jen ji;
 * rozhodnuté oblasti nechává být.
 */
final class AreasProvisioner implements ModuleProvisioner
{
    public function provision(ModuleProvisionContext $context): array
    {
        $plan = ConversionPlan::forDataSource($context->config, $context->dsConfig);
        return ['conversion areas' => (new AreaStore($context->db))->ensure($plan)];
    }
}
