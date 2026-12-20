<?php

declare(strict_types=1);

namespace Shipard\Module\Test\MiniApps;

use Shipard\Core\MiniApp\MiniAppApi;
use Shipard\Core\MiniApp\MiniAppContext;

/** Fixture (#184 U3): třída, kterou nejde vytvořit bez argumentů konstruktoru. */
final class NeedsArgumentsApi implements MiniAppApi
{
    public function __construct(private readonly string $required)
    {
    }

    public function operations(): array
    {
        return ['info' => 'GET'];
    }

    public function run(string $operation, array $input, MiniAppContext $ctx): array
    {
        return ['required' => $this->required];
    }
}
