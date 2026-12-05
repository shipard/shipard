<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Base\Places\PlaceKindsProvisioner;
use Shipard\Module\Base\Places\PlaceTypes;

/**
 * Plnič `placeKinds` (#185 D121): seedové druhy míst Shipardu — jeden druh
 * na typ místa. Zdroj převodu druhy neplní; místa na ně odkazují systémovým
 * kódem (`@system_code:room`), takže bez nich místo založit nejde.
 *
 * Seed druhů běží v `ds-upgrade` bezpodmínečně (i v režimu převodu), takže
 * plnič typicky nic nezakládá. Je tu kvůli pravidlu odkazů — odkaz smí
 * mířit jen do tabulky oblasti z `references` — a aby zdroj dat, kterému
 * seedový druh chybí, šel doplnit.
 *
 * Které druhy seed má a který z nich chybí, ví jen `PlaceKindsProvisioner`.
 * Typy míst čte ze zkompilované konfigurace zdroje dat **v jazyce zdroje
 * dat** — druh nese název typu a `ds-upgrade` ho zakládá v témže jazyce.
 * Bez konfigurace plnič doplnit nemůže. Klíče výchozích dat nedává: oblast
 * Druhy míst mapu nemá.
 */
final class PlaceKindsFill implements StandardFill
{
    /** @param ConfigRuntime|null $config konfigurace místo konfigurace zdroje dat — pro testy nad vlastními typy míst */
    public function __construct(private readonly ?ConfigRuntime $config = null)
    {
    }

    public function missing(StandardContext $context): StandardMissing
    {
        $provisioner = $this->provisioner($context);
        return $provisioner === null
            ? StandardMissing::blocked(StandardMissing::BLOCKED_NO_SEED)
            : StandardMissing::ofKeys($provisioner->plan());
    }

    public function fill(StandardContext $context): int
    {
        return $this->provisioner($context)?->provision()['kinds']['created'] ?? 0;
    }

    private function provisioner(StandardContext $context): ?PlaceKindsProvisioner
    {
        $config = $this->config ?? $context->configuration($context->dataSourceLanguage);
        $types = $config === null ? [] : (new PlaceTypes($config))->all();
        // Bez typů není co zakládat — konfigurace chybí, nebo modul míst typy nedal.
        return $types === [] ? null : new PlaceKindsProvisioner($context->db, $types);
    }
}
