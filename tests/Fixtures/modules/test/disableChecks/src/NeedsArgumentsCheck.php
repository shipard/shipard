<?php

declare(strict_types=1);

namespace Shipard\Module\Test\DisableChecks;

use Shipard\Core\Module\ModuleDisableCheck;
use Shipard\Core\Module\ModuleDisableCheckContext;

/** Fixture: konstruktor s povinným argumentem — pravidla ji odmítnou. */
final class NeedsArgumentsCheck implements ModuleDisableCheck
{
    public function __construct(private readonly string $required)
    {
    }

    public function check(ModuleDisableCheckContext $context): array
    {
        return [];
    }
}
