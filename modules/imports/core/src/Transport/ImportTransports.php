<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

use Shipard\Core\Config\ConfigRuntime;

/**
 * Registr druhů přenosu zdroje dat (#185 D50, task U1): druh přenosu →
 * instance. Staví se z cfgItem `core.imports.transports`, který
 * `ConfigCompiler` skládá z pole `importTransports` aktivních modulů —
 * přenos neaktivního modulu tu není.
 */
final class ImportTransports
{
    /** Shodné s `ConfigCompiler::IMPORT_TRANSPORTS_ITEM`. */
    public const CFG_ITEM = 'core.imports.transports';

    /** @var array<string, ImportTransport> */
    private array $transports = [];

    /** @param iterable<string, ImportTransport> $transports druh přenosu → instance */
    public function __construct(iterable $transports = [])
    {
        foreach ($transports as $type => $transport) {
            $type = (string) $type;
            if (!$transport instanceof ImportTransport) {
                throw new \LogicException("Import transport '{$type}' does not implement ImportTransport");
            }
            $this->transports[$type] = $transport;
        }
    }

    public static function empty(): self
    {
        return new self();
    }

    public static function fromConfig(?ConfigRuntime $config): self
    {
        $declared = $config?->cfgItem(self::CFG_ITEM);
        if (!is_array($declared)) {
            return self::empty();
        }
        $transports = [];
        foreach ($declared as $type => $entry) {
            $class = is_array($entry) ? ($entry['class'] ?? null) : null;
            if (!is_string($class) || $class === '') {
                continue;
            }
            if (!class_exists($class)) {
                throw new \LogicException("importTransports '{$type}': class {$class} not found");
            }
            $transport = new $class();
            if (!$transport instanceof ImportTransport) {
                throw new \LogicException("importTransports '{$type}': class {$class} does not implement ImportTransport");
            }
            $transports[(string) $type] = $transport;
        }
        return new self($transports);
    }

    public function get(string $type): ?ImportTransport
    {
        return $this->transports[$type] ?? null;
    }

    public function has(string $type): bool
    {
        return isset($this->transports[$type]);
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_keys($this->transports);
    }
}
