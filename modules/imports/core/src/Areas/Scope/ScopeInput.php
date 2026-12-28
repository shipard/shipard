<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Scope;

use Shipard\Module\Imports\Core\Areas\AreaMode;

/**
 * Co uživatel chce od rozsahu převodu (#225 D8, task U9) — vstup služby
 * {@see ScopeSetup}:
 *
 * - **volby a doplňky** plánu, které se mají převést,
 * - **odkud vzít podklady**, které jde vzít ze zdroje i z výchozích dat
 *   Shipardu ({@see UNDERLAYS}): `source` / `standard`; bez odpovědi rozhodne
 *   služba (ze zdroje, když ho zdroj plní),
 * - **první rok dokladů** — klíč roku zdroje; má význam jen s Doklady
 *   v rozsahu, `null` = dosavadní první převáděný rok,
 * - **rok používaných** — klíč roku zdroje, od kterého se osoby a položky
 *   berou jako používané, nebo celá historie; bez odpovědi zůstává
 *   dosavadní.
 */
final readonly class ScopeInput
{
    /** Podklady, u kterých se uživatel ptá, odkud je vzít. */
    public const UNDERLAYS = ['accounts', 'itemKinds', 'numberSeries'];

    /** @var list<string> */
    public array $choices;

    /** @var array<string, AreaMode> oblast podkladu → `Source` / `Standard` */
    public array $underlays;

    /**
     * @param list<string> $choices vybrané volby a doplňky plánu
     * @param array<string, AreaMode> $underlays odkud vzít podklady
     * @param string|null $documentsYear klíč prvního roku dokladů; `null` = dosavadní
     * @param string|null $usageYear klíč roku, od kterého jsou osoby a položky používané; `null` = dosavadní
     * @param bool $wholeHistory používané za celou historii zdroje (místo `$usageYear`)
     */
    public function __construct(
        array $choices,
        array $underlays = [],
        public ?string $documentsYear = null,
        public ?string $usageYear = null,
        public bool $wholeHistory = false,
    ) {
        foreach ($choices as $choice) {
            if (!is_string($choice) || $choice === '') {
                throw new \InvalidArgumentException('The choices of the conversion scope must be a list of area ids.');
            }
        }
        foreach ($underlays as $area => $mode) {
            if (!in_array($area, self::UNDERLAYS, true)) {
                throw new \InvalidArgumentException("Area '{$area}' is not an underlay with a choice of where to take it from.");
            }
            if (!$mode instanceof AreaMode || !in_array($mode, [AreaMode::Source, AreaMode::Standard], true)) {
                throw new \InvalidArgumentException("The underlay '{$area}' is taken from the source or from the defaults of Shipard.");
            }
        }
        if ($wholeHistory && $usageYear !== null) {
            throw new \InvalidArgumentException('The used records start with a year of the source, or cover the whole history — not both.');
        }
        $this->choices = array_values(array_unique($choices));
        $this->underlays = $underlays;
    }

    /**
     * Dosavadní rozsah zdroje beze změny — základ pro změnu jedné věci
     * (výchozí hodnoty průvodce Co chci převést, příkaz `import-scope`).
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     * @throws \LogicException rozsah zdroje nikdo nevybral
     */
    public static function ofSource(array $source): self
    {
        $choices = SourceScope::ofSource($source)->choices
            ?? throw new \LogicException('The import source has no conversion scope chosen yet.');
        return new self($choices);
    }

    public function withDocumentsYear(?string $key): self
    {
        return new self($this->choices, $this->underlays, $key, $this->usageYear, $this->wholeHistory);
    }

    /** Uživatel říká, od kdy jsou osoby a položky používané (rokem, nebo celou historií). */
    public function givesUsage(): bool
    {
        return $this->wholeHistory || $this->usageYear !== null;
    }
}
