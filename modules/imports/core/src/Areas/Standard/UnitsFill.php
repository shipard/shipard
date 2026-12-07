<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Module\Core\Units\UnitsProvisioner;

/**
 * Plnič `units` (#185 D105): systémové měrné jednotky Shipardu. Položky na
 * ně odkazují systémovým kódem (`@system_code:pcs`), takže bez nich položku
 * založit nejde. Jednotky zdroje, které Shipard nemá, dodává mapa oblasti
 * (D137) — vlastní jednotka jde založit navíc (D91); její kód ale nesmí být
 * kódem výchozí jednotky, proto plnič dává klíče výchozích dat.
 *
 * Které jednotky seed má a která z nich chybí, ví jen `UnitsProvisioner`.
 */
final class UnitsFill implements StandardFill, StandardKeys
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

    public function keys(StandardContext $context): array
    {
        return $this->provisioner($context)?->codes() ?? [];
    }

    private function provisioner(StandardContext $context): ?UnitsProvisioner
    {
        return $this->seedFile !== null
            ? new UnitsProvisioner($context->db, $this->seedFile)
            : UnitsProvisioner::forDefaultSeed($context->db);
    }
}
