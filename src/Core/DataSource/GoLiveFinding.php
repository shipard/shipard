<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

/**
 * Nález handleru přechodu do ostrého provozu ({@see GoLiveHandler}, #56 D13,
 * U12). Handler ho vytvoří továrnou {@see block()} / {@see warning()} /
 * {@see info()}; modul, kterému nález patří, doplní běh handlerů
 * ({@see GoLiveHandlers}).
 */
final readonly class GoLiveFinding
{
    /** Přechod nejde provést. */
    public const string BLOCK = 'block';
    /** Přechod jde provést, uživatel má nález vidět před potvrzením. */
    public const string WARNING = 'warning';
    /** Co se při přechodu stane — bez rizika. */
    public const string INFO = 'info';

    private function __construct(
        public string $severity,
        public string $message,
        public ?int $count = null,
        public ?string $module = null,
    ) {
    }

    public static function block(string $message, ?int $count = null): self
    {
        return new self(self::BLOCK, $message, $count);
    }

    public static function warning(string $message, ?int $count = null): self
    {
        return new self(self::WARNING, $message, $count);
    }

    public static function info(string $message, ?int $count = null): self
    {
        return new self(self::INFO, $message, $count);
    }

    public function isBlock(): bool
    {
        return $this->severity === self::BLOCK;
    }

    public function forModule(string $moduleId): self
    {
        return new self($this->severity, $this->message, $this->count, $moduleId);
    }

    /** @return array{severity: string, message: string, count: ?int, module: ?string} */
    public function toArray(): array
    {
        return [
            'severity' => $this->severity,
            'message' => $this->message,
            'count' => $this->count,
            'module' => $this->module,
        ];
    }
}
