<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Dataset;

/**
 * Výsledek kontroly doplňků sady ({@see DatasetAddons}).
 */
final readonly class DatasetAddonsCheck
{
    /**
     * @param list<string> $errors chyby kontroly — nahrání nezačne
     * @param list<string> $enable doplňky, které nahrání zapne, v pořadí
     *        manifestu; prázdné, když kontrola skončila chybou
     */
    public function __construct(
        public array $errors,
        public array $enable,
    ) {}
}
