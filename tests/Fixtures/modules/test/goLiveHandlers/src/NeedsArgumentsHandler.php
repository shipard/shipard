<?php

declare(strict_types=1);

namespace Shipard\Module\Test\GoLiveHandlers;

use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveHandler;

/** Fixture: handler, který nejde vytvořit bez argumentů. */
final class NeedsArgumentsHandler implements GoLiveHandler
{
    public function __construct(private readonly string $required)
    {
    }

    public function check(GoLiveContext $context): array
    {
        return [];
    }

    public function finishPrevious(GoLiveContext $context): array
    {
        return [];
    }
}
