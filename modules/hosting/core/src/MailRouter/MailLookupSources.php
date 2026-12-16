<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\MailRouter;

use Shipard\Core\Config\ConfigRuntime;

/**
 * Registr zdrojů záznamů lookupu z cfgItem `hosting.core.mailLookupSources`
 * (#191 D30) — jen aktivní moduly zdroje dat, instance líně, pořadí podle id.
 */
final class MailLookupSources
{
    public const string CFG_ITEM = 'hosting.core.mailLookupSources';

    /** @var array<string, class-string<MailLookupSource>> */
    private array $classes;

    /** @var array<string, MailLookupSource> */
    private array $instances = [];

    /** @param array<string, class-string<MailLookupSource>> $classes */
    private function __construct(array $classes, private readonly ?ConfigRuntime $config = null)
    {
        ksort($classes, SORT_STRING);
        $this->classes = $classes;
    }

    /** Konfigurace zdroje dat, ze které registr vznikl — zdroje ji dostávají do `entries()`. */
    public function config(): ?ConfigRuntime
    {
        return $this->config;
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
        return new self($classes, $config);
    }

    public static function none(): self
    {
        return new self([]);
    }

    /** @param list<MailLookupSource> $sources */
    public static function of(array $sources, ?ConfigRuntime $config = null): self
    {
        $self = new self([], $config);
        foreach ($sources as $source) {
            $self->classes[$source->id()] = $source::class;
            $self->instances[$source->id()] = $source;
        }
        ksort($self->classes, SORT_STRING);
        return $self;
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->classes);
    }

    /** @throws \RuntimeException třída chybí, nejde vytvořit, nebo hlásí jiné id */
    public function get(string $id): MailLookupSource
    {
        if (!isset($this->classes[$id])) {
            throw new \RuntimeException("Mail lookup source '{$id}' is not registered (cfgItem " . self::CFG_ITEM . ')');
        }
        if (!isset($this->instances[$id])) {
            $class = $this->classes[$id];
            if (!class_exists($class) || !is_subclass_of($class, MailLookupSource::class)) {
                throw new \RuntimeException("Mail lookup source '{$id}': class {$class} does not implement " . MailLookupSource::class);
            }
            $instance = new $class();
            if ($instance->id() !== $id) {
                throw new \RuntimeException("Mail lookup source '{$id}': class {$class} reports id '{$instance->id()}'");
            }
            $this->instances[$id] = $instance;
        }
        return $this->instances[$id];
    }

    /** @return list<MailLookupSource> v pořadí id */
    public function all(): array
    {
        return array_map(fn (string $id): MailLookupSource => $this->get($id), $this->ids());
    }
}
