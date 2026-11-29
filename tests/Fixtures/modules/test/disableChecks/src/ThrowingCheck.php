<?php

declare(strict_types=1);

namespace Shipard\Module\Test\DisableChecks;

use Shipard\Core\Module\ModuleDisableCheck;
use Shipard\Core\Module\ModuleDisableCheckContext;

/** Fixture: kontrola, která spadne — musí dát blokující nález (fail-closed). */
final class ThrowingCheck implements ModuleDisableCheck
{
    public function check(ModuleDisableCheckContext $context): array
    {
        throw new \RuntimeException('table is missing');
    }
}
