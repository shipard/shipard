<?php

declare(strict_types=1);

namespace Shipard\Module\Test\DisableChecks;

use Shipard\Core\Module\ModuleDisableCheck;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Core\Module\ModuleDisableFinding;

/** Fixture: blokující nález s počtem. */
final class FixtureBlockingCheck implements ModuleDisableCheck
{
    public function check(ModuleDisableCheckContext $context): array
    {
        return [ModuleDisableFinding::block('Fixture block', 5)];
    }
}
