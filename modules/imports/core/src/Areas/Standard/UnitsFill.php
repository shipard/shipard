<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Module\Core\Units\UnitsProvisioner;

/**
 * Plnič `units` (#185 D105): systémové měrné jednotky Shipardu. Zdroj
 * převodu jednotky neplní — položky na ně odkazují systémovým kódem
 * (`@system_code:pcs`), takže bez nich položku založit nejde.
 *
 * Které jednotky seed má a která z nich chybí, ví jen `UnitsProvisioner`.
 */
final class UnitsFill implements StandardFill
{
    /** @param string|null $seedFile seed místo výchozího — pro testy nad vlastními jednotkami */
    public function __construct(private readonly ?string $seedFile = null)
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
        return $this->provisioner($context)?->provision()['units']['created'] ?? 0;
    }

    private function provisioner(StandardContext $context): ?UnitsProvisioner
    {
        return $this->seedFile !== null
            ? new UnitsProvisioner($context->db, $this->seedFile)
            : UnitsProvisioner::forDefaultSeed($context->db);
    }
}
