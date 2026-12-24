<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Database\DataSourceConnection;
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
 * a systémové věci a číselníky plní převod (#185 D65): plnič `vatGroups`
 * volá {@see plan()} a {@see create()} přímo (#223 U34). Pravidlo, která
 * skupina chybí, je tu jednou.
 */
class VatGroupsProvisioner implements ModuleProvisioner
{
    public const LABEL = 'item VAT groups';
    /** Rozestup pořadí základních skupin — vlastní skupiny mají výchozí 1000. */
    private const SORT_STEP = 10;

    public function provision(ModuleProvisionContext $context): array
    {
        if ($context->config === null
            || $context->dsConfig->provisioningMode() === ProvisioningMode::Conversion
        ) {
            return [self::LABEL => ['created' => 0, 'existing' => 0]];
        }

        return [self::LABEL => $this->create($context->db, $context->config, $context->dsConfig->getCountry())];
    }

    /**
     * Systémové kódy skupin, které by {@see create()} založil — jen čte.
     *
     * @param ConfigRuntime $config konfigurace v jazyce výchozích dat zdroje dat
     * @return list<string>
     */
    public function plan(DataSourceConnection $db, ConfigRuntime $config, string $country): array
    {
        $missing = [];
        foreach (array_keys($this->groups($config, $country)) as $systemCode) {
            if (!$this->exists($db, (string) $systemCode)) {
                $missing[] = (string) $systemCode;
            }
        }
        return $missing;
    }

    /**
     * Založí základní skupiny, které chybí — bez ohledu na režim zdroje dat.
     * Pořadí skupiny je její pozice v konfiguraci, takže skupina přidaná
     * později dostane pořadí za dřívějšími.
     *
     * @param ConfigRuntime $config konfigurace v jazyce výchozích dat zdroje dat
     * @return array{created: int, existing: int}
     */
    public function create(DataSourceConnection $db, ConfigRuntime $config, string $country): array
    {
        $created = 0;
        $existing = 0;
        $position = 0;
        foreach ($this->groups($config, $country) as $systemCode => $group) {
            $position++;
            $systemCode = (string) $systemCode;
            if ($this->exists($db, $systemCode)) {
                $existing++;
                continue;
            }

            $db->insertRow(VatGroupDocument::TABLE, [
                'name'         => $group['name'],
                'code'         => $systemCode,
                'system_code'  => $systemCode,
                'sort_order'   => $position * self::SORT_STEP,
                'docState'     => 40,
                'docStateMain' => 3,
            ]);
            $created++;
        }

        return ['created' => $created, 'existing' => $existing];
    }

    /**
     * Základní skupiny země v pořadí konfigurace; země bez konfigurace DPH žádné nemá.
     *
     * @return array<string, array<string, mixed>>
     */
    private function groups(ConfigRuntime $config, string $country): array
    {
        return new VatRateResolver($config)->getItemVatGroups($country);
    }

    /** Klíč skupiny už nese řádek — jako systémový kód nebo jako kód, v jakémkoli stavu. */
    private function exists(DataSourceConnection $db, string $systemCode): bool
    {
        return $db->fetchRow(
            'SELECT `id` FROM `' . VatGroupDocument::TABLE . '` WHERE `system_code` = %s OR `code` = %s LIMIT 1',
            $systemCode,
            $systemCode,
        ) !== null;
    }
}
