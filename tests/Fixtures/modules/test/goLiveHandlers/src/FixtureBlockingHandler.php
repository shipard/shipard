<?php

declare(strict_types=1);

namespace Shipard\Module\Test\GoLiveHandlers;

use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveFinding;
use Shipard\Core\DataSource\GoLiveHandler;

/** Fixture: blok při kontrole i při uzavírání starého režimu. */
final class FixtureBlockingHandler implements GoLiveHandler
{
    public function check(GoLiveContext $context): array
    {
        return [GoLiveFinding::block('Fixture block', 5)];
    }

    public function finishPrevious(GoLiveContext $context): array
    {
        return [GoLiveFinding::block('Fixture leftover', 1)];
    }
}
