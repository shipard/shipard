<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Core\Module\ModuleProvisioner;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Základní daňové skupiny (#223 U1, U4, U10): řádek číselníku na každou
 * skupinu z `itemVatGroups` konfigurace země zdroje dat — `system_code`
 * i kód = klíč skupiny, název v jazyce zdroje dat, rovnou V pořádku.
 *
 * Skupina se zakládá, jen když její klíč nemá žádný řádek jako systémový
 * kód ani jako kód, v jakémkoli stavu: archivovaná ani smazaná se nevrací
 * a vlastní skupina se stejným kódem se nepřepisuje (existující řádek se
 * nikdy nemění). Země bez konfigurace DPH nezaloží nic.
 *
 * Deklarovaný v `provisioners` modulu, takže ho `ds-upgrade` volá vždy.
 * V režimu převodu ale nezakládá nic — tam `ds-upgrade` dělá jen schéma
 * a systémové věci a číselníky plní převod (#185 D65).
 */
class VatGroupsProvisioner implements ModuleProvisioner
{
    public const LABEL = 'item VAT groups';
    /** Rozestup pořadí základních skupin — vlastní skupiny mají výchozí 1000. */
    private const SORT_STEP = 10;

    public function provision(ModuleProvisionContext $context): array
    {
        $created = 0;
        $existing = 0;

        if ($context->config === null
            || $context->dsConfig->provisioningMode() === ProvisioningMode::Conversion
        ) {
            return [self::LABEL => ['created' => 0, 'existing' => 0]];
        }

        $groups = new VatRateResolver($context->config)->getItemVatGroups($context->dsConfig->getCountry());
        $position = 0;
        foreach ($groups as $systemCode => $group) {
            $position++;
            $row = $context->db->fetchRow(
                'SELECT `id` FROM `' . VatGroupDocument::TABLE . '` WHERE `system_code` = %s OR `code` = %s LIMIT 1',
                $systemCode,
                $systemCode,
            );
            if ($row !== null) {
                $existing++;
                continue;
            }

            $context->db->insertRow(VatGroupDocument::TABLE, [
                'name'         => $group['name'],
                'code'         => $systemCode,
                'system_code'  => $systemCode,
                'sort_order'   => $position * self::SORT_STEP,
                'docState'     => 40,
                'docStateMain' => 3,
            ]);
            $created++;
        }

        return [self::LABEL => ['created' => $created, 'existing' => $existing]];
    }
}
