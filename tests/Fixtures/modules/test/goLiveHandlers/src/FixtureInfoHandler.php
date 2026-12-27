<?php

declare(strict_types=1);

namespace Shipard\Module\Test\GoLiveHandlers;

use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveFinding;
use Shipard\Core\DataSource\GoLiveHandler;

/** Fixture: informace a varování při kontrole (text nese jazyk kontextu), čisté uzavření; pamatuje si volání. */
final class FixtureInfoHandler implements GoLiveHandler
{
    /** @var list<string> fáze v pořadí volání, s režimem a volbou dat z kontextu */
    public static array $calls = [];

    public function check(GoLiveContext $context): array
    {
        self::$calls[] = 'check:' . $context->from()->value . ($context->empty ? ':empty' : '');
        return [
            GoLiveFinding::info("Fixture info ({$context->language})", 2),
            GoLiveFinding::warning('Fixture warning'),
        ];
    }

    public function finishPrevious(GoLiveContext $context): array
    {
        self::$calls[] = 'finish:' . $context->from()->value;
        return [];
    }
}
