<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Docs\Core\NumberSeriesProvisioner;

/**
 * Plnič `numberSeries` (#185 D110): výchozí číselné řady Shipardu — jedna
 * řada každému typu dokladu, jehož řada se neváže na pokladnu ani sklad
 * a který žádnou řadu mimo Smazáno nemá. Řady zdroje se na ně mapují
 * (D86); vlastní řada jde založit navíc (D91) — její kód ale nesmí být
 * kódem výchozí řady, proto plnič dává klíče výchozích dat.
 *
 * Řady vázané na pokladnu (pokladní doklad, prodejka) plnič nezakládá —
 * přijdou s oblastí pokladen (D120).
 *
 * Které typy řadu dostanou a s jakým kódem, ví jen
 * `NumberSeriesProvisioner`. Typy dokladů čte ze zkompilované konfigurace
 * zdroje dat ({@see StandardContext::configuration()}) — bez ní plnič
 * doplnit nemůže.
 */
final class NumberSeriesFill implements StandardFill, StandardKeys
{
    /** @param ConfigRuntime|null $config konfigurace místo konfigurace zdroje dat — pro testy nad vlastními typy dokladů */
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
        return $this->provisioner($context)?->provision()['numberSeries']['created'] ?? 0;
    }

    public function keys(StandardContext $context): array
    {
        return $this->provisioner($context)?->codes() ?? [];
    }

    private function provisioner(StandardContext $context): ?NumberSeriesProvisioner
    {
        $config = $this->config ?? $context->configuration();
        return $config === null ? null : new NumberSeriesProvisioner($context->db, $config);
    }
}
