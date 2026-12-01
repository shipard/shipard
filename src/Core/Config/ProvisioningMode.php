<?php

declare(strict_types=1);

namespace Shipard\Core\Config;

/**
 * Jak `ds-upgrade` zachází s výchozími daty Shipardu (#185 D65) — jediné
 * rozhodnutí je {@see DataSourceConfig::provisioningMode()}.
 */
enum ProvisioningMode: string
{
    /** Běžný zdroj dat — referenční data zakládají provisionery. */
    case Standard = 'standard';

    /**
     * Import 1:1 ze starého Shipardu (`skipProvisioning`): referenční data
     * dodá import, `ds-upgrade` zakládá jen výjimky, bez kterých enginy
     * nad převzatým rozvrhem neběží.
     */
    case LegacyImport = 'legacyImport';

    /**
     * Režim převodu (`conversion`): jen schéma a systémové věci; referenční
     * data včetně systémových účtů a saldokont zakládají oblasti převodu.
     */
    case Conversion = 'conversion';
}
