<?php

declare(strict_types=1);

namespace Shipard\Core\MiniApp;

/**
 * Vstup operace miniaplikace není platný (#184 U4) — endpoint odpoví 422
 * `MINI_APP_INVALID` s `details[]` ve stejném tvaru jako akce záznamu.
 */
final class MiniAppInputException extends \RuntimeException
{
    /** @param list<array{field: string, code: string, message: string}> $details */
    public function __construct(public readonly array $details)
    {
        parent::__construct($details[0]['message'] ?? 'Mini app input is not valid');
    }

    /** Jedna chyba jednoho pole. */
    public static function field(string $field, string $code, string $message): self
    {
        return new self([['field' => $field, 'code' => $code, 'message' => $message]]);
    }
}
