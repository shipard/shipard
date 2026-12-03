<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Module\Economy\Accbal\BalancesProvisioner;
use Shipard\Module\Economy\Accbal\ClearingInfrastructureProvisioner;

/**
 * Plnič `balances` (#185 D87): výchozí saldokonta ve **výchozí variantě**
 * (ne `legacy` — ta patří importu 1:1) a skupina nespárovaných plateb
 * `unmatched_payments`, bez které přeúčtování clearingu nenajde kandidáty.
 *
 * Počítají se skupiny, které chybí, a řádky, které chybí existujícím
 * skupinám; řádky nově zakládané skupiny se zvlášť nepočítají.
 */
final class BalancesFill implements StandardFill
{
    /** @param string|null $seedFile seed místo výchozího — pro testy nad vlastními skupinami */
    public function __construct(private readonly ?string $seedFile = null)
    {
    }

    public function missing(StandardContext $context): StandardMissing
    {
        $provisioner = $this->provisioner($context);
        if ($provisioner === null) {
            return StandardMissing::blocked(StandardMissing::BLOCKED_NO_SEED);
        }
        $plan = $provisioner->plan();
        $keys = $plan['groups'];
        $count = count($plan['groups']) + array_sum($plan['accounts']);

        // Skupinu nespárovaných plateb zpravidla nese už seed — pak ji
        // podruhé nepočítat.
        $code = ClearingInfrastructureProvisioner::GROUP['code'];
        if (!in_array($code, $plan['groups'], true) && !isset($plan['accounts'][$code])) {
            $group = (new ClearingInfrastructureProvisioner($context->db))->planGroup();
            if ($group['group']) {
                $keys[] = $code;
                $count++;
            }
            $count += $group['accounts'];
        }
        return new StandardMissing($count, $keys);
    }

    public function fill(StandardContext $context): int
    {
        $provisioner = $this->provisioner($context);
        if ($provisioner === null) {
            return 0;
        }
        $balances = $provisioner->provision();
        $group = (new ClearingInfrastructureProvisioner($context->db))->provisionGroup();
        return $balances['balances']['created'] + $balances['accounts']['added']
            + $group['created'] + $group['accountsAdded'];
    }

    private function provisioner(StandardContext $context): ?BalancesProvisioner
    {
        return $this->seedFile !== null
            ? new BalancesProvisioner($context->db, $this->seedFile)
            : BalancesProvisioner::forDefaultSeed($context->db);
    }
}
