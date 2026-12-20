<?php

declare(strict_types=1);

namespace Shipard\Core\MiniApp;

/**
 * Výsledek volání operace miniaplikace, jak ho vrací {@see MiniAppRunner}:
 * data, nebo důvod, proč operace neproběhla.
 */
final readonly class MiniAppOutcome
{
    public const string OK = 'ok';
    /** Třída operaci nezná (i miniaplikace bez třídy `api`). */
    public const string OPERATION_NOT_FOUND = 'operationNotFound';
    /** Operace existuje, ale volá se jinou metodou. */
    public const string METHOD_NOT_ALLOWED = 'methodNotAllowed';
    /** Vstup není platný — `details` nese chyby polí. */
    public const string INVALID = 'invalid';
    /** Výjimka třídy nebo výsledek mimo kontrakt — zalogováno. */
    public const string FAILED = 'failed';

    /**
     * @param array<string, mixed> $data
     * @param list<array{field: string, code: string, message: string}> $details
     */
    private function __construct(
        public string $status,
        public array $data = [],
        public array $details = [],
        public ?string $allowedMethod = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function ok(array $data): self
    {
        return new self(self::OK, data: $data);
    }

    public static function operationNotFound(): self
    {
        return new self(self::OPERATION_NOT_FOUND);
    }

    public static function methodNotAllowed(string $allowedMethod): self
    {
        return new self(self::METHOD_NOT_ALLOWED, allowedMethod: $allowedMethod);
    }

    /** @param list<array{field: string, code: string, message: string}> $details */
    public static function invalid(array $details): self
    {
        return new self(self::INVALID, details: $details);
    }

    public static function failed(): self
    {
        return new self(self::FAILED);
    }
}
