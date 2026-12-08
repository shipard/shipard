<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Jobs;

use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Core\Module\ModuleProvisioner;

/**
 * Evidence úloh převodu po přejmenování druhů (#196 D146): řádky starého
 * druhu `restart` (Začít znovu) jsou od té doby `rebuild` (Přestavět
 * z rozhodnutí). Běží s každým `ds-upgrade` — i v režimu převodu —
 * a druhý běh nic nemění. Jediný zápis do evidence zůstává {@see JobLog}.
 */
final class JobsProvisioner implements ModuleProvisioner
{
    /** Druh úlohy před #196 D146. */
    public const string LEGACY_KIND_RESTART = 'restart';

    public function provision(ModuleProvisionContext $context): array
    {
        $log = new JobLog($context->db);
        if (!$log->available()) {
            return [];
        }
        $renamed = $log->renameKind(self::LEGACY_KIND_RESTART, Job::KIND_REBUILD);
        return $renamed === 0 ? [] : ['import jobs renamed from restart to rebuild' => ['created' => $renamed, 'existing' => 0]];
    }
}
