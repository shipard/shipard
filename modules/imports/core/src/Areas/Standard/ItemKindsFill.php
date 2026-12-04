<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Module\Economy\Items\ItemKindsProvisioner;

/**
 * Plnič `itemKinds` (#185 D105): systémové druhy položek Shipardu (služba,
 * zásoba, účetní položka, ostatní). Typy položek zdroje se na ně mapují;
 * vlastní typ jde založit jako druh navíc (D91) — jeho kód ale nesmí být
 * kódem systémového druhu, proto plnič dává klíče výchozích dat.
 *
 * Které druhy seed má a který z nich chybí, ví jen `ItemKindsProvisioner`.
 */
final class ItemKindsFill implements StandardFill, StandardKeys
{
    /** @param string|null $seedFile seed místo výchozího — pro testy nad vlastními druhy */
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
        return $this->provisioner($context)?->provision()['kinds']['created'] ?? 0;
    }

    public function keys(StandardContext $context): array
    {
        return $this->provisioner($context)?->codes() ?? [];
    }

    private function provisioner(StandardContext $context): ?ItemKindsProvisioner
    {
        return $this->seedFile !== null
            ? new ItemKindsProvisioner($context->db, $this->seedFile)
            : ItemKindsProvisioner::forDefaultSeed($context->db);
    }
}
