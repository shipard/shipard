<?php

declare(strict_types=1);

namespace Shipard\Core\Page;

/**
 * Deklarace stránky modulu, jak ji nese cfgItem `core.pages` (#194 D1) —
 * `pages` aktivních modulů pod globálním id `<id modulu>.<id>`. Název je
 * v jazyce konfigurace, ze které deklarace pochází.
 */
final readonly class PageDeclaration
{
    public function __construct(
        public string $id,
        public string $class,
        public string $name,
        public string $module = '',
        public ?string $icon = null,
        public bool $adminOnly = false,
    ) {
    }
}
