<?php

declare(strict_types=1);

namespace Shipard\Core\Page;

use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;

/**
 * Stránky modulů zdroje dat z cfgItemu `core.pages` (`pages` aktivních
 * modulů složené v `ConfigCompiler`, #194 D1). Stránku vypnutého modulu
 * registr nezná — endpoint na ni odpoví 404.
 *
 * Registr drží jen deklarace; třídu stránky vytváří až {@see create()} pro
 * stránku, o kterou jde. Chybějící nebo cizí třída je tam výjimka — volající
 * (endpoint stránky) ji zaloguje a nahradí chybovou hláškou jako každé jiné
 * selhání stránky (D5).
 */
final class PageRegistry
{
    public const string CFG_ITEM = ConfigCompiler::PAGES_ITEM;

    /** @param array<string, PageDeclaration> $pages globální id → deklarace */
    private function __construct(private readonly array $pages)
    {
    }

    public static function fromConfig(?ConfigRuntime $config): self
    {
        $items = $config?->cfgItem(self::CFG_ITEM);
        if (!is_array($items)) {
            return new self([]); // zdroj dat před `ds-upgrade` — žádné stránky, ne chyba
        }

        $pages = [];
        foreach ($items as $id => $decl) {
            $id    = (string) $id;
            $class = is_array($decl) ? ($decl['class'] ?? null) : null;
            if (!is_string($class) || $class === '') {
                continue;
            }
            $name = $decl['name'] ?? null;
            $icon = $decl['icon'] ?? null;
            $pages[$id] = new PageDeclaration(
                id: $id,
                class: $class,
                name: is_string($name) && $name !== '' ? $name : $id,
                module: is_string($decl['module'] ?? null) ? $decl['module'] : '',
                icon: is_string($icon) && $icon !== '' ? $icon : null,
                adminOnly: ($decl['adminOnly'] ?? false) === true,
            );
        }
        return new self($pages);
    }

    public function get(string $pageId): ?PageDeclaration
    {
        return $this->pages[$pageId] ?? null;
    }

    /** @return array<string, PageDeclaration> */
    public function all(): array
    {
        return $this->pages;
    }

    /**
     * Instance třídy stránky.
     *
     * @throws \RuntimeException třída neexistuje nebo není stránka
     * @throws \Throwable chyba konstruktoru (i chybějící argumenty) projde beze změny
     */
    public function create(PageDeclaration $declaration): ContentPage
    {
        if (!class_exists($declaration->class)) {
            throw new \RuntimeException("Page '{$declaration->id}': class {$declaration->class} not found");
        }
        $page = new ($declaration->class)();
        if (!$page instanceof ContentPage) {
            throw new \RuntimeException(
                "Page '{$declaration->id}': class {$declaration->class} does not implement ContentPage",
            );
        }
        return $page;
    }
}
