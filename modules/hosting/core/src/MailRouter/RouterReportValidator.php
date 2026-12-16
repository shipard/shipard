<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\MailRouter;

/**
 * Sběr nálezů pro `RouterReport::fromArray()` — čtení jednoho pole
 * s typem a tvarem; chybné pole přidá nález s cestou a vrátí `null`.
 * Patří jen k `RouterReport`, jinde se nepoužívá.
 *
 * @internal
 */
final class RouterReportValidator
{
    /** @var list<array{path: string, code: string, message: string}> */
    private array $findings = [];

    public function add(string $path, string $code, string $message): void
    {
        $this->findings[] = ['path' => $path, 'code' => $code, 'message' => $message];
    }

    /** @return list<array{path: string, code: string, message: string}> */
    public function findings(): array
    {
        return $this->findings;
    }

    /**
     * Povinný objekt (JSON `{}`); chybějící nebo jiný typ = nález a prázdné pole.
     *
     * @param array<mixed> $in
     * @return array<mixed>
     */
    public function object(array $in, string $key, string $path): array
    {
        if (!array_key_exists($key, $in)) {
            $this->add($path, 'required', $path . ' is required');
            return [];
        }
        $value = $in[$key];
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->add($path, 'type', $path . ' must be an object');
            return [];
        }
        return $value;
    }

    /**
     * Povinné pole (JSON `[]`).
     *
     * @param array<mixed> $in
     * @return array<int, mixed>
     */
    public function list(array $in, string $key, string $path): array
    {
        if (!array_key_exists($key, $in)) {
            $this->add($path, 'required', $path . ' is required');
            return [];
        }
        $value = $in[$key];
        if (!is_array($value) || !array_is_list($value)) {
            $this->add($path, 'type', $path . ' must be an array');
            return [];
        }
        return $value;
    }

    /** @param array<mixed> $in */
    public function string(array $in, string $key, string $path, string $pattern, bool $nullable = false): ?string
    {
        if (!array_key_exists($key, $in)) {
            $this->add($path, 'required', $path . ' is required');
            return null;
        }
        $value = $in[$key];
        if ($value === null && $nullable) {
            return null;
        }
        if (!is_string($value) || preg_match($pattern, $value) !== 1) {
            $this->add($path, 'format', $path . ' has an invalid format');
            return null;
        }
        return $value;
    }

    /** Celé číslo ≥ 0. @param array<mixed> $in */
    public function count(array $in, string $key, string $path, bool $nullable = false): ?int
    {
        if (!array_key_exists($key, $in)) {
            $this->add($path, 'required', $path . ' is required');
            return null;
        }
        $value = $in[$key];
        if ($value === null && $nullable) {
            return null;
        }
        if (!is_int($value) || $value < 0) {
            $this->add($path, 'range', $path . ' must be a non-negative integer');
            return null;
        }
        return $value;
    }

    /** @param array<mixed> $in */
    public function bool(array $in, string $key, string $path): ?bool
    {
        if (!array_key_exists($key, $in)) {
            $this->add($path, 'required', $path . ' is required');
            return null;
        }
        if (!is_bool($in[$key])) {
            $this->add($path, 'type', $path . ' must be a boolean');
            return null;
        }
        return $in[$key];
    }

    /** Den `YYYY-MM-DD`, který v kalendáři existuje. @param array<mixed> $in */
    public function day(array $in, string $key, string $path): ?string
    {
        if (!array_key_exists($key, $in)) {
            $this->add($path, 'required', $path . ' is required');
            return null;
        }
        $value = $in[$key];
        if (!is_string($value) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
        ) {
            $this->add($path, 'format', $path . ' must be a date YYYY-MM-DD');
            return null;
        }
        return $value;
    }
}
