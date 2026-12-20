<?php

declare(strict_types=1);

namespace Shipard\Module\Test\MiniApps;

use Shipard\Core\MiniApp\MiniAppApi;
use Shipard\Core\MiniApp\MiniAppContext;
use Shipard\Core\MiniApp\MiniAppInputException;

/**
 * Fixture (#184 U4): operace čtení a zápisu, které vracejí, co dostaly,
 * a operace, na kterých se zkouší chyba vstupu a izolace selhání.
 */
final class DemoApi implements MiniAppApi
{
    public function operations(): array
    {
        return [
            'info' => 'GET',
            'save' => 'POST',
            'check' => 'POST',
            'fail' => 'GET',
            'badResult' => 'GET',
            'notAnArray' => 'GET',
        ];
    }

    public function run(string $operation, array $input, MiniAppContext $ctx): array
    {
        return match ($operation) {
            'info' => [
                'app' => $ctx->miniAppId,
                'input' => $input,
                'userId' => $ctx->userId,
                'isAdmin' => $ctx->isAdmin,
                'language' => $ctx->language,
                'now' => $ctx->now->format('Y-m-d H:i:s'),
            ],
            'save' => ['saved' => $input, 'bodyLength' => $ctx->bodyLength],
            'check' => throw MiniAppInputException::field('amount', 'required', 'Amount is required'),
            'fail' => throw new \RuntimeException('fixture operation failure'),
            // Nekonečno do JSON nejde — výsledek mimo kontrakt.
            'badResult' => ['value' => INF],
            'notAnArray' => self::notAnArray(),
        };
    }

    /** Výsledek jiného typu, než rozhraní slibuje — volající ho má zachytit. */
    private static function notAnArray(): array
    {
        /** @var mixed $value */
        $value = 'text';

        return $value;
    }
}
