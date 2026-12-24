<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Economy\Items\VatGroupsProvisioner;

/**
 * Plnič `vatGroups` (#223 U34): základní daňové skupiny položek Shipardu —
 * skupina na každou položku `itemVatGroups` konfigurace země zdroje dat.
 * Zdroj převodu skupiny neplní (starý systém má jen sazbu na položce);
 * položky na ně odkazují systémovým kódem (`@system_code:reduced`), takže
 * bez nich by zařazení položky nešlo vyřešit.
 *
 * `ds-upgrade` základní skupiny v režimu převodu nezakládá, proto je doplní
 * až tenhle plnič. Které skupiny země má a která chybí, ví jen
 * `VatGroupsProvisioner`. Konfiguraci čte **v jazyce výchozích dat** zdroje
 * dat — skupina nese název z konfigurace a mimo režim převodu ji v témže
 * jazyce zakládá `ds-upgrade`. Bez konfigurace nebo země doplnit nemůže;
 * země bez konfigurace DPH žádné skupiny nemá a oblast je vyrovnaná.
 * Klíče výchozích dat nedává: oblast Daňové skupiny mapu nemá.
 */
final class VatGroupsFill implements StandardFill
{
    /** @param ConfigRuntime|null $config konfigurace místo konfigurace zdroje dat — pro testy nad vlastními skupinami */
    public function __construct(private readonly ?ConfigRuntime $config = null)
    {
    }

    public function missing(StandardContext $context): StandardMissing
    {
        $config = $this->config($context);
        return $config === null || $context->country === null
            ? StandardMissing::blocked(StandardMissing::BLOCKED_NO_SEED)
            : StandardMissing::ofKeys(new VatGroupsProvisioner()->plan($context->db, $config, $context->country));
    }

    public function fill(StandardContext $context): int
    {
        $config = $this->config($context);
        return $config === null || $context->country === null
            ? 0
            : new VatGroupsProvisioner()->create($context->db, $config, $context->country)['created'];
    }

    private function config(StandardContext $context): ?ConfigRuntime
    {
        return $this->config ?? $context->configuration($context->dataSourceLanguage);
    }
}
