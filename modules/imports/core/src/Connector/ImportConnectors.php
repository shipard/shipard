<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Core\Config\ConfigRuntime;

/**
 * Registr konektorů zdroje dat (#185 task U1): druh zdroje → konektor.
 * Staví se z cfgItem `core.imports.connectors`, který `ConfigCompiler`
 * skládá z pole `importConnectors` aktivních modulů — konektor neaktivního
 * modulu tu není.
 */
final class ImportConnectors
{
    /** Shodné s `ConfigCompiler::IMPORT_CONNECTORS_ITEM`. */
    public const CFG_ITEM = 'core.imports.connectors';

    /** @var array<string, ImportConnector> */
    private array $connectors = [];

    /** @param iterable<string, ImportConnector> $connectors druh zdroje → konektor */
    public function __construct(iterable $connectors = [])
    {
        foreach ($connectors as $kind => $connector) {
            $kind = (string) $kind;
            if (!$connector instanceof ImportConnector) {
                throw new \LogicException("Import connector '{$kind}' does not implement ImportConnector");
            }
            $this->connectors[$kind] = $connector;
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
        $connectors = [];
        foreach ($declared as $kind => $entry) {
            $class = is_array($entry) ? ($entry['class'] ?? null) : null;
            if (!is_string($class) || $class === '') {
                continue;
            }
            if (!class_exists($class)) {
                throw new \LogicException("importConnectors '{$kind}': class {$class} not found");
            }
            $connector = new $class();
            if (!$connector instanceof ImportConnector) {
                throw new \LogicException("importConnectors '{$kind}': class {$class} does not implement ImportConnector");
            }
            $connectors[(string) $kind] = $connector;
        }
        return new self($connectors);
    }

    public function get(string $kind): ?ImportConnector
    {
        return $this->connectors[$kind] ?? null;
    }

    public function has(string $kind): bool
    {
        return isset($this->connectors[$kind]);
    }

    /** @return list<string> */
    public function kinds(): array
    {
        return array_keys($this->connectors);
    }

    /**
     * Definice jedné mapy konektoru, nebo `null` (druh bez konektoru, mapa,
     * kterou konektor už nemá).
     */
    public function map(string $kind, string $mapId): ?MapDefinition
    {
        foreach ($this->get($kind)?->maps() ?? [] as $map) {
            if ($map->id === $mapId) {
                return $map;
            }
        }
        return null;
    }
}
