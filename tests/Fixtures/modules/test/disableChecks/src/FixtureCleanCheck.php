<?php

declare(strict_types=1);

namespace Shipard\Module\Test\DisableChecks;

use Shipard\Core\Module\ModuleDisableCheck;
use Shipard\Core\Module\ModuleDisableCheckContext;

/** Fixture: kontrola bez nálezu. */
final class FixtureCleanCheck implements ModuleDisableCheck
{
    public function check(ModuleDisableCheckContext $context): array
    {
        return [];
    }
}
