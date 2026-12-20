<?php

declare(strict_types=1);

namespace Shipard\Module\Dev\MiniAppDemo;

use Shipard\Core\MiniApp\MiniAppApi;
use Shipard\Core\MiniApp\MiniAppContext;
use Shipard\Core\MiniApp\MiniAppInputException;

/**
 * Vlastní endpointy miniaplikace Hodiny (#184 U7): čas zdroje dat a zápis
 * nanečisto. Nic nečte z databáze a nic neukládá — slouží k odladění vrstvy
 * miniaplikací, ne jako vzor práce s daty.
 */
final class ClockApi implements MiniAppApi
{
    /** Největší tělo operace `echo` v bajtech. */
    public const int ECHO_MAX_BYTES = 4096;

    public function operations(): array
    {
        return [
            'now' => 'GET',
            // Zápis = POST: ve zdroji dat jen ke čtení ho odmítne už
            // ReadOnlyPolicy (403 DS_READ_ONLY) a sem se nedostane.
            'echo' => 'POST',
        ];
    }

    public function run(string $operation, array $input, MiniAppContext $ctx): array
    {
        return match ($operation) {
            'now' => self::now($ctx),
            'echo' => self::echo($input, $ctx),
        };
    }

    /**
     * Okamžik volání: místní čas zdroje dat, jeho zóna a týž okamžik
     * nezávisle na zóně (`epochMs`) — podle něj prohlížeč pozná, o kolik
     * se jeho hodiny liší.
     *
     * @return array<string, mixed>
     */
    private static function now(MiniAppContext $ctx): array
    {
        $now = $ctx->now;

        return [
            'now' => $now->format('Y-m-d H:i:s'),
            'timeZone' => $now->getTimezone()->getName(),
            'utcOffset' => $now->getOffset(),
            'epochMs' => (int) $now->format('Uv'),
            'dataSource' => $ctx->dsConfig?->getName(),
        ];
    }

    /**
     * Vrátí, co dostala — zkouška operace zápisu bez zápisu.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function echo(array $input, MiniAppContext $ctx): array
    {
        if ($ctx->bodyLength > self::ECHO_MAX_BYTES) {
            throw MiniAppInputException::field(
                '_form',
                'too_large',
                sprintf('The request body is larger than %d bytes', self::ECHO_MAX_BYTES),
            );
        }

        return [
            'echo' => $input,
            'bodyLength' => $ctx->bodyLength,
            'receivedAt' => $ctx->now->format('Y-m-d H:i:s'),
        ];
    }
}
