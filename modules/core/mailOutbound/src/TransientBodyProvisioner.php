<?php

declare(strict_types=1);

namespace Shipard\Module\Core\MailOutbound;

use Shipard\Core\Mail\TransientBody;
use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Core\Module\ModuleProvisioner;

/**
 * Fronta odchozí pošty po zavedení jednorázového obsahu (#220 D9): zprávy
 * pozvánek a obnovy hesla zařazené dřív nesou v těle odkaz s tokenem.
 * Odeslaným ho `ds-upgrade` jednou odstraní, neodeslané označí. Běží
 * s každým `ds-upgrade` — i pod `skipProvisioning` a v režimu převodu,
 * jde o údržbu existujících dat — a druhý běh nic nemění. Pravidlo samo je
 * v {@see TransientBody::purgeLegacy()}.
 */
final class TransientBodyProvisioner implements ModuleProvisioner
{
    public function provision(ModuleProvisionContext $context): array
    {
        $result = TransientBody::purgeLegacy($context->db);

        $report = [];
        if ($result['purged'] > 0) {
            $report['one-time links removed from sent mail'] = ['created' => $result['purged'], 'existing' => 0];
        }
        if ($result['flagged'] > 0) {
            $report['unsent mail with a one-time link marked'] = ['created' => $result['flagged'], 'existing' => 0];
        }

        return $report;
    }
}
