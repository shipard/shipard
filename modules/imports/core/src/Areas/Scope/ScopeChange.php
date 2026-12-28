<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Scope;

use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Maps\RefreshResult;

/**
 * Co nastavení nebo změna rozsahu převodu udělá — nebo udělala (#225 D8,
 * task U9). Výsledek {@see ScopeSetup::plan()} i {@see ScopeSetup::apply()}:
 * rozsah s důvody, způsoby všech oblastí po změně a co se proti dnešku mění.
 */
final readonly class ScopeChange
{
    /**
     * @param ScopePlan $scope rozsah po změně — oblasti, důvody, vynucené volby
     * @param string|null $firstYear klíč prvního převáděného roku; `null` = doklady se nepřevádějí
     * @param string|null $convertFrom začátek prvního převáděného roku
     * @param string|null $usageFrom začátek používaného období; `null` = celá historie
     * @param array<string, AreaMode> $modes způsob každé oblasti plánu po změně
     * @param array<string, array{0: AreaMode, 1: AreaMode}> $changed oblasti, kterým se způsob mění: [dnes, po změně]
     * @param list<string> $added oblasti, které do rozsahu přibyly
     * @param list<string> $removed oblasti, které z rozsahu vypadly — dál se nepřevádějí
     * @param list<string> $unlocked oblasti, kterým změna sundá Hotovo
     * @param array<string, int> $mismatched oblasti, které po změně zůstanou
     *        s daty z jiného způsobu a chtějí Přestavět z rozhodnutí: oblast → počet záznamů
     * @param list<string> $ignored odpovědi na podklady, které rozsah nepotřebuje
     * @param bool $applied změna je zapsaná (`false` = jen plán)
     * @param RefreshResult|null $refresh obnova map po zápisu
     */
    public function __construct(
        public ScopePlan $scope,
        public ?string $firstYear,
        public ?string $convertFrom,
        public ?string $usageFrom,
        public array $modes,
        public array $changed = [],
        public array $added = [],
        public array $removed = [],
        public array $unlocked = [],
        public array $mismatched = [],
        public array $ignored = [],
        public bool $applied = false,
        public ?RefreshResult $refresh = null,
    ) {
    }

    /** Mění se něco proti dnešku (rozsah, období, nebo způsob některé oblasti)? */
    public function changesModes(): bool
    {
        return $this->changed !== [];
    }

    public function applied(RefreshResult $refresh): self
    {
        return new self(...['applied' => true, 'refresh' => $refresh] + get_object_vars($this));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $areas = [];
        foreach ($this->scope->areas() as $area) {
            $areas[] = [
                'area' => $area->id,
                'inScope' => $area->inScope,
                'reasons' => $area->reasons,
                'chosen' => $area->chosen,
                'forced' => $area->forced,
                'always' => $area->always,
                'mode' => ($this->modes[$area->id] ?? AreaMode::Undecided)->value,
                'was' => isset($this->changed[$area->id]) ? $this->changed[$area->id][0]->value : null,
            ];
        }
        return [
            'applied' => $this->applied,
            'choices' => $this->scope->choices,
            'firstYear' => $this->firstYear,
            'convertFrom' => $this->convertFrom,
            'usageFrom' => $this->usageFrom,
            'areas' => $areas,
            'added' => $this->added,
            'removed' => $this->removed,
            'unlocked' => $this->unlocked,
            'mismatched' => $this->mismatched,
            'ignored' => $this->ignored,
        ];
    }
}
