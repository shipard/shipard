<?php

declare(strict_types=1);

namespace Shipard\Module\Test\MiniApps;

use Shipard\Core\MiniApp\MiniAppApi;
use Shipard\Core\MiniApp\MiniAppContext;

/** Fixture (#184 U4): výčet operací mimo kontrakt — metoda, kterou endpoint nezná. */
final class BadOperationsApi implements MiniAppApi
{
    public function operations(): array
    {
        return ['remove' => 'DELETE'];
    }

    public function run(string $operation, array $input, MiniAppContext $ctx): array
    {
        return [];
    }
}
