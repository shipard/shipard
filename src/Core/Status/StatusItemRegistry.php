<?php

declare(strict_types=1);

namespace Shipard\Core\Status;

use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Logging\ErrorLogger;

/**
 * Instance poskytovatelů položek stavového řádku z cfgItemu
 * `core.status.providers` (`statusItems` aktivních modulů složené
 * v ConfigCompiler).
 *
 * Chybějící nebo cizí třída (zdroj dat před `ds-upgrade`, modul bez kódu)
 * se zaloguje a přeskočí — stavový řádek se ptá s každým pollingem a kvůli
 * jednomu poskytovateli nesmí vracet 500 (vzor `OverviewBlockRegistry`).
 */
final class StatusItemRegistry
{
    public const CFG_ITEM = ConfigCompiler::STATUS_PROVIDERS_ITEM;

    /** @var list<array{id: string, order: int, provider: StatusItemProvider}> */
    private array $entries = [];

    public function add(string $id, int $order, StatusItemProvider $provider): void
    {
        $this->entries[] = ['id' => $id, 'order' => $order, 'provider' => $provider];
    }

    /** @return list<array{id: string, order: int, provider: StatusItemProvider}> seřazené [order, id] */
    public function entries(): array
    {
        $entries = $this->entries;
        usort($entries, static fn (array $a, array $b): int
            => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
        return $entries;
    }

    public static function fromConfig(?ConfigRuntime $config): self
    {
        $registry = new self();
        $items    = $config?->cfgItem(self::CFG_ITEM);
        if (!is_array($items)) {
            return $registry; // bez compiled configu — řádek bez položek ze serveru, ne chyba
        }

        foreach ($items as $id => $decl) {
            $id    = (string) $id;
            $class = is_array($decl) ? ($decl['class'] ?? null) : null;
            if (!is_string($class) || !class_exists($class)) {
                ErrorLogger::warn('Status item provider class not found', ['provider' => $id, 'class' => $class]);
                continue;
            }
            try {
                $provider = new $class();
            } catch (\Throwable $e) {
                ErrorLogger::logException($e, 'Status item provider could not be constructed: ' . $id);
                continue;
            }
            if (!$provider instanceof StatusItemProvider) {
                ErrorLogger::warn('Status item provider does not implement StatusItemProvider', [
                    'provider' => $id, 'class' => $class,
                ]);
                continue;
            }
            $registry->add(
                $id,
                is_int($decl['order'] ?? null) ? $decl['order'] : StatusItem::ORDER_DEFAULT,
                $provider,
            );
        }

        return $registry;
    }
}
