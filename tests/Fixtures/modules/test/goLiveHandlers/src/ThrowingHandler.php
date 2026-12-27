<?php

declare(strict_types=1);

namespace Shipard\Module\Test\GoLiveHandlers;

use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveHandler;

/** Fixture: handler, který spadne v obou fázích. */
final class ThrowingHandler implements GoLiveHandler
{
    public function check(GoLiveContext $context): array
    {
        throw new \RuntimeException('fixture check blew up');
    }

    public function finishPrevious(GoLiveContext $context): array
    {
        throw new \RuntimeException('fixture finish blew up');
    }
}
