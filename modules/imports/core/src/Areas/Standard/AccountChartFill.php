<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Core\Settings\AccountChartParameters;
use Shipard\Module\Economy\Accounting\AccountChartProvisioner;

/**
 * Plnič `accountChart` (#185 D85): výchozí účtová osnova druhu
 * z `economy.accountChart`. Bez rozhodnutého druhu nedoplní nic a řekne
 * proč — druh nastavuje oblast Parametry osnovy téhož kroku.
 *
 * Který seed patří kterému druhu, ví jen `AccountChartProvisioner`.
 */
final class AccountChartFill implements StandardFill, StandardKeys
{
    /** @param string|null $seedFile seed místo výchozího podle druhu — pro testy nad vlastní osnovou */
    public function __construct(private readonly ?string $seedFile = null)
    {
    }

    public function missing(StandardContext $context): StandardMissing
    {
        $provisioner = $this->provisioner($context);
        return is_string($provisioner)
            ? StandardMissing::blocked($provisioner)
            : StandardMissing::ofKeys($provisioner->plan());
    }

    public function fill(StandardContext $context): int
    {
        $provisioner = $this->provisioner($context);
        return is_string($provisioner) ? 0 : $provisioner->provision()['accountChart']['created'];
    }

    public function keys(StandardContext $context): array
    {
        $provisioner = $this->provisioner($context);
        return is_string($provisioner) ? [] : $provisioner->numbers();
    }

    /** @return AccountChartProvisioner|string provisioner, nebo kód důvodu, proč doplnit nejde */
    private function provisioner(StandardContext $context): AccountChartProvisioner|string
    {
        $kind = AccountChartParameters::kind($context->settings());
        if ($kind === null) {
            return StandardMissing::BLOCKED_NO_CHART_KIND;
        }
        if ($this->seedFile !== null) {
            return new AccountChartProvisioner($context->db, $this->seedFile);
        }
        return AccountChartProvisioner::forKind($context->db, $kind) ?? StandardMissing::BLOCKED_NO_SEED;
    }
}
