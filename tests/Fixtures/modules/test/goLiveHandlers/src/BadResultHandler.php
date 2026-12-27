<?php

declare(strict_types=1);

namespace Shipard\Module\Test\GoLiveHandlers;

use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveHandler;

/** Fixture: výsledek mimo kontrakt — text místo nálezu. */
final class BadResultHandler implements GoLiveHandler
{
    public function check(GoLiveContext $context): array
    {
        return ['not a finding'];
    }

    public function finishPrevious(GoLiveContext $context): array
    {
        return ['not a finding'];
    }
}
