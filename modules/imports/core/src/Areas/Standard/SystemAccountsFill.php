<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Standard;

use Shipard\Module\Economy\Accbal\ClearingInfrastructureProvisioner;
use Shipard\Module\Economy\Accounting\OffBalanceAccountsProvisioner;
use Shipard\Module\Economy\Accounting\TransitAccountsProvisioner;

/**
 * Plnič `systemAccounts` (#185 D85): účty, na které míří účtovací předpis
 * pevnou maskou — peníze na cestě, podrozvaha a clearing nespárovaných
 * plateb. Rozvrh převedený ze starého systému je zpravidla nemá, proto je
 * oblast Účty doplňuje v obou způsobech.
 *
 * Seznamy účtů drží provisionery (enginový kontrakt). Clearingové účty se
 * doplňují jen se saldokonty — stejná podmínka jako v `ds-upgrade`.
 *
 * **Povahu účtů skupin 75–79 plnič neopravuje**, i když ji
 * `OffBalanceAccountsProvisioner` v `ds-upgrade` opravuje: plnič existující
 * řádky nemění a u účtu ze zdroje by oprava bojovala s hodnotou konektoru
 * (plán převodu by se nikdy nevyrovnal).
 */
final class SystemAccountsFill implements StandardFill
{
    private const MODULE_ACCBAL = 'economy.accbal';

    public function missing(StandardContext $context): StandardMissing
    {
        $keys = [
            ...(new TransitAccountsProvisioner($context->db))->plan(),
            ...(new OffBalanceAccountsProvisioner($context->db))->plan()['missing'],
        ];
        if ($context->hasModule(self::MODULE_ACCBAL)) {
            array_push($keys, ...(new ClearingInfrastructureProvisioner($context->db))->planAccounts());
        }
        return StandardMissing::ofKeys($keys);
    }

    public function fill(StandardContext $context): int
    {
        $created = (new TransitAccountsProvisioner($context->db))->provision()['created']
            + (new OffBalanceAccountsProvisioner($context->db))->provision(fixKinds: false)['created'];
        if ($context->hasModule(self::MODULE_ACCBAL)) {
            $created += (new ClearingInfrastructureProvisioner($context->db))->provisionAccounts()['created'];
        }
        return $created;
    }
}
