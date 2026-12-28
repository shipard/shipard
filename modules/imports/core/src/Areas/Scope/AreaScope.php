<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Scope;

/**
 * Role oblasti v rozsahu převodu (#225 D2) — klíč `scope` oblasti plánu:
 *
 * ```jsonc
 * "scope": { "choice": true }                          // volba uživatele
 * "scope": { "choice": true, "with": ["fiscalYears"] } // a co navíc potřebuje
 * "scope": { "extraOf": "documents" }                  // volitelný doplněk volby
 * "scope": { "always": true }                          // v rozsahu vždy
 * ```
 *
 * Volba a doplněk smějí nést `description` (věta pod volbou v průvodci
 * „Co chci převést“) a doplněk `preselected` (průvodce ho nabízí zapnutý).
 *
 * Oblast bez klíče je **podklad**: v rozsahu je, jen když ji něco potřebuje.
 * `with` smí mít i podklad — jmenuje oblasti, které potřebuje a na které
 * neodkazuje (oblast `settings`, fiskální roky). Čistá data; že se role
 * vylučují a kam `extraOf` a `with` míří, hlídá
 * {@see \Shipard\Module\Imports\Core\Areas\ConversionPlanRules}, rozsah počítá
 * {@see ScopeResolver}.
 */
final readonly class AreaScope
{
    /**
     * @param bool $choice volba uživatele
     * @param bool $always v rozsahu vždy
     * @param string|null $extraOf id volby, jejíž je oblast volitelný doplněk
     * @param list<string> $with oblasti, které oblast v rozsahu potřebuje navíc k odkazům
     * @param string|null $description věta pod volbou v průvodci rozsahem (jen volba a doplněk)
     * @param bool $preselected doplněk, který průvodce nabízí zapnutý, dokud o něm zdroj neřekne jinak
     */
    public function __construct(
        public bool $choice = false,
        public bool $always = false,
        public ?string $extraOf = null,
        public array $with = [],
        public ?string $description = null,
        public bool $preselected = false,
    ) {
    }

    /**
     * @param mixed $value hodnota klíče `scope`; `null` = podklad
     * @throws \InvalidArgumentException klíč nemá tvar objektu se známými vlastnostmi
     */
    public static function fromArray(mixed $value, string $areaId): self
    {
        if ($value === null) {
            return new self();
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new \InvalidArgumentException("Conversion plan: scope of the area '{$areaId}' must be an object");
        }
        foreach (array_keys($value) as $key) {
            if (!in_array($key, ['choice', 'always', 'extraOf', 'with', 'description', 'preselected'], true)) {
                throw new \InvalidArgumentException("Conversion plan: scope of the area '{$areaId}' has an unknown key '{$key}'");
            }
        }
        foreach (['choice', 'always', 'preselected'] as $flag) {
            if (array_key_exists($flag, $value) && !is_bool($value[$flag])) {
                throw new \InvalidArgumentException("Conversion plan: scope.{$flag} of the area '{$areaId}' must be a boolean");
            }
        }
        $extraOf = $value['extraOf'] ?? null;
        if ($extraOf !== null && (!is_string($extraOf) || $extraOf === '')) {
            throw new \InvalidArgumentException("Conversion plan: scope.extraOf of the area '{$areaId}' must be a non-empty string");
        }
        $with = $value['with'] ?? [];
        if (!is_array($with) || !array_is_list($with)) {
            throw new \InvalidArgumentException("Conversion plan: scope.with of the area '{$areaId}' must be a list");
        }
        foreach ($with as $id) {
            if (!is_string($id) || $id === '') {
                throw new \InvalidArgumentException("Conversion plan: scope.with of the area '{$areaId}' must be non-empty strings");
            }
        }
        $description = $value['description'] ?? null;
        if ($description !== null && (!is_string($description) || trim($description) === '')) {
            throw new \InvalidArgumentException("Conversion plan: scope.description of the area '{$areaId}' must be a non-empty string");
        }
        return new self(
            ($value['choice'] ?? false) === true,
            ($value['always'] ?? false) === true,
            $extraOf,
            $with,
            $description,
            ($value['preselected'] ?? false) === true,
        );
    }

    /** Volitelný doplněk jiné volby. */
    public function isExtra(): bool
    {
        return $this->extraOf !== null;
    }

    /** Oblast, kterou uživatel vybírá — volba nebo doplněk. */
    public function isSelectable(): bool
    {
        return $this->choice || $this->isExtra();
    }

    /** Podklad — v rozsahu jen, když ho něco potřebuje. */
    public function isUnderlay(): bool
    {
        return !$this->choice && !$this->always && !$this->isExtra();
    }

    /**
     * Táž role s jiným seznamem `with` — plán zdroje dat vypouští oblasti,
     * kterým chybí modul.
     *
     * @param list<string> $with
     */
    public function withAreas(array $with): self
    {
        return $this->withExtraOf($this->extraOf, $with);
    }

    /**
     * Táž role s jinou volbou doplňku a seznamem `with` — plán zdroje dat
     * vypouští oblasti, kterým chybí modul. Doplněk bez své volby doplňkem
     * přestává být, proto nezůstává ani předvybraný.
     *
     * @param list<string> $with
     */
    public function withExtraOf(?string $extraOf, array $with): self
    {
        return new self($this->choice, $this->always, $extraOf, $with, $this->description, $extraOf !== null && $this->preselected);
    }
}
