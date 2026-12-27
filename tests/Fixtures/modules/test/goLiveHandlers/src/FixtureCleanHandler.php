<?php

declare(strict_types=1);

namespace Shipard\Module\Test\GoLiveHandlers;

use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveHandler;

/** Fixture: modul, který k přechodu nic neříká. */
final class FixtureCleanHandler implements GoLiveHandler
{
    public function check(GoLiveContext $context): array
    {
        return [];
    }

    public function finishPrevious(GoLiveContext $context): array
    {
        return [];
    }
}
