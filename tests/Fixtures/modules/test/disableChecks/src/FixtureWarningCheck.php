<?php

declare(strict_types=1);

namespace Shipard\Module\Test\DisableChecks;

use Shipard\Core\Module\ModuleDisableCheck;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Core\Module\ModuleDisableFinding;

/** Fixture: jedno varování s počtem; text nese jazyk kontextu. */
final class FixtureWarningCheck implements ModuleDisableCheck
{
    public function check(ModuleDisableCheckContext $context): array
    {
        return [ModuleDisableFinding::warning("Fixture warning ({$context->language})", 2)];
    }
}
