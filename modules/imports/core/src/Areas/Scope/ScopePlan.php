<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Scope;

/**
 * Spočítaný rozsah převodu (#225 D2) — u každé oblasti plánu, jestli se
 * převádí a proč. Počítá ho {@see ScopeResolver::resolve()}.
 */
final readonly class ScopePlan
{
    /** @var array<string, ScopeArea> id oblasti → oblast, v pořadí plánu */
    private array $areas;

    /**
     * @param list<string> $choices vybrané volby a doplňky, v pořadí plánu
     * @param list<ScopeArea> $areas všechny oblasti plánu v jeho pořadí
     */
    public function __construct(public array $choices, array $areas)
    {
        $byId = [];
        foreach ($areas as $area) {
            $byId[$area->id] = $area;
        }
        $this->areas = $byId;
    }

    /** @return list<ScopeArea> všechny oblasti plánu v jeho pořadí */
    public function areas(): array
    {
        return array_values($this->areas);
    }

    public function area(string $id): ?ScopeArea
    {
        return $this->areas[$id] ?? null;
    }

    /** Převádí se oblast? Oblast mimo plán ne. */
    public function includes(string $id): bool
    {
        return ($this->areas[$id] ?? null)?->inScope === true;
    }

    /** @return list<string> id oblastí v rozsahu, v pořadí plánu */
    public function inScope(): array
    {
        return array_values(array_map(
            static fn (ScopeArea $area): string => $area->id,
            array_filter($this->areas, static fn (ScopeArea $area): bool => $area->inScope),
        ));
    }

    /** @return list<string> id oblastí mimo rozsah, v pořadí plánu */
    public function outOfScope(): array
    {
        return array_values(array_map(
            static fn (ScopeArea $area): string => $area->id,
            array_filter($this->areas, static fn (ScopeArea $area): bool => !$area->inScope),
        ));
    }

    /** @return list<string> volby, které jdou s jinou volbou */
    public function forced(): array
    {
        return array_values(array_map(
            static fn (ScopeArea $area): string => $area->id,
            array_filter($this->areas, static fn (ScopeArea $area): bool => $area->forced),
        ));
    }
}
