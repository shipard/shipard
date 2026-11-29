<?php

declare(strict_types=1);

namespace Shipard\Module\Test\DisableChecks;

use Shipard\Core\Module\ModuleDisableCheck;
use Shipard\Core\Module\ModuleDisableCheckContext;

/** Fixture: výsledek mimo kontrakt — musí dát blokující nález. */
final class BadResultCheck implements ModuleDisableCheck
{
    public function check(ModuleDisableCheckContext $context): array
    {
        return ['not a finding'];
    }
}
