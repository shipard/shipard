<?php

declare(strict_types=1);

namespace Shipard\Core\Module;

/**
 * Nález kontroly před vypnutím modulu ({@see ModuleDisableCheck}, #178 D10).
 * Kontrola ho vytvoří továrnou {@see block()} / {@see warning()}; modul,
 * kterému nález patří, doplní běh kontrol ({@see ModuleDisableChecks}).
 */
final readonly class ModuleDisableFinding
{
    /** Vypnout nejde (v konzoli přebije `--force`). */
    public const string BLOCK = 'block';
    /** Vypnout jde, uživatel nález potvrdí. */
    public const string WARNING = 'warning';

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
