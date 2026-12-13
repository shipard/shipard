<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\AddressKeys;

use Shipard\Core\Config\ConfigRuntime;

/**
 * Registr vlastníků adresních klíčů z cfgItem `hosting.core.addressKeyOwners`
 * (složený `ConfigCompiler` z polí `hostingAddressKeyOwners` aktivních
 * modulů, #191 D29). Instance vznikají líně a jen z aktivních modulů —
 * vypnutý doplněk v registru není a jeho klíče jsou pro `check` osiřelé.
 */
final class AddressKeyOwners
{
    public const string CFG_ITEM = 'hosting.core.addressKeyOwners';

    /** @var array<string, class-string<AddressKeyOwner>> */
    private array $classes;

    /** @var array<string, AddressKeyOwner> */
    private array $instances = [];

    /** @param array<string, class-string<AddressKeyOwner>> $classes */
    private function __construct(array $classes)
    {
        ksort($classes, SORT_STRING);
        $this->classes = $classes;
    }

    public static function fromConfig(?ConfigRuntime $config): self
    {
        $item = $config?->cfgItem(self::CFG_ITEM);
        $classes = [];
        if (is_array($item)) {
            foreach ($item as $id => $def) {
                $class = is_array($def) ? ($def['class'] ?? null) : null;
                if (is_string($id) && is_string($class) && $class !== '') {
                    $classes[$id] = $class;
                }
            }
        }
        return new self($classes);
    }

    /** @param list<AddressKeyOwner> $owners */
    public static function of(array $owners): self
    {
        $self = new self([]);
        foreach ($owners as $owner) {
            $self->classes[$owner->id()] = $owner::class;
            $self->instances[$owner->id()] = $owner;
        }
        ksort($self->classes, SORT_STRING);
        return $self;
    }

    /** @return list<string> id vlastníků v abecedním pořadí */
    public function ids(): array
    {
        return array_keys($this->classes);
    }

    public function has(string $id): bool
    {
        return isset($this->classes[$id]);
    }

    /** @throws \RuntimeException třída chybí, nejde vytvořit, nebo hlásí jiné id */
    public function get(string $id): AddressKeyOwner
    {
        if (!isset($this->classes[$id])) {
            throw new \RuntimeException("Address key owner '{$id}' is not registered (cfgItem " . self::CFG_ITEM . ')');
        }
        if (!isset($this->instances[$id])) {
            $class = $this->classes[$id];
            if (!class_exists($class) || !is_subclass_of($class, AddressKeyOwner::class)) {
                throw new \RuntimeException("Address key owner '{$id}': class {$class} does not implement " . AddressKeyOwner::class);
            }
            $instance = new $class();
            if ($instance->id() !== $id) {
                throw new \RuntimeException("Address key owner '{$id}': class {$class} reports id '{$instance->id()}'");
            }
            $this->instances[$id] = $instance;
        }
        return $this->instances[$id];
    }

    /** @return list<AddressKeyOwner> v pořadí id */
    public function all(): array
    {
        return array_map(fn (string $id): AddressKeyOwner => $this->get($id), $this->ids());
    }
}
