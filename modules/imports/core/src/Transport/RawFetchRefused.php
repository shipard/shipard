<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

/**
 * `raw-fetch` nezačal a nic nezměnil (#185 task U7): zdroj není spárovaný,
 * párování neprošlo kontrolou, zdroj je zamčený nebo ho právě zpracovává
 * jiný proces, přenos neprošel kontrolou spojení.
 */
final class RawFetchRefused extends \RuntimeException
{
    /**
     * @param list<string> $problems jednotlivé důvody, je-li jich víc
     * @param list<string> $info co se o zdroji zjistilo, než běh skončil
     */
    public function __construct(string $message, public readonly array $problems = [], public readonly array $info = [])
    {
        parent::__construct($message);
    }
}
