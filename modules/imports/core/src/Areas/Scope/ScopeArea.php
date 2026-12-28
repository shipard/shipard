<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Scope;

/**
 * Oblast plánu ve spočítaném rozsahu převodu ({@see ScopePlan}, #225 D2).
 */
final readonly class ScopeArea
{
    /**
     * @param string $id id oblasti
     * @param bool $inScope oblast se převádí
     * @param list<string> $reasons proč je v rozsahu: id voleb a doplňků,
     *        které ji potřebují (ne mezilehlých oblastí); u vybrané volby
     *        i ona sama. Oblast `always` je v rozsahu i bez důvodu —
     *        důvod má, jen když ji potřebuje některá volba
     * @param bool $chosen oblast vybral uživatel (volba nebo doplněk)
     * @param bool $forced volba, kterou potřebuje jiná volba — jde s ní, ať
     *        ji uživatel vybral, nebo ne (Osoby u Dokladů)
     * @param bool $always oblast je v rozsahu vždy
     */
    public function __construct(
        public string $id,
        public bool $inScope,
        public array $reasons = [],
        public bool $chosen = false,
        public bool $forced = false,
        public bool $always = false,
    ) {
    }

    /**
     * @return array{id: string, inScope: bool, reasons: list<string>, chosen: bool, forced: bool, always: bool}
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
