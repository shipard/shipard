<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Core\Module\ModuleProvisioner;

/**
 * Kódy kas při `ds-upgrade` (#224 U1): kasa bez kódu ho dostane z názvu
 * ({@see RegisterCodeBackfill}). Druhý běh nic nemění.
 *
 * Doplnění je systémová věc, ne výchozí data — běží vždy, i v režimu
 * převodu. Do `DsUpgradeCommand` nepatří: jádro doplněk nejmenuje.
 */
class RegisterCodeProvisioner implements ModuleProvisioner
{
    public const LABEL = 'register codes';

    public function provision(ModuleProvisionContext $context): array
    {
        $filled = new RegisterCodeBackfill($context->db->getDibiConnection())->run();

        return [self::LABEL => ['created' => $filled, 'existing' => 0]];
    }
}
