<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;

/**
 * Konektor cizího systému (#185 D38, task U1, U2): říká, jaké mapy zdroj má,
 * a dodává jejich hodnoty ze surové vrstvy. Registruje se polem
 * `importConnectors` v `module.jsonc` (`{id, class}`), kde `id` je druh
 * zdroje — `source.kind` balíku surové vrstvy. Smí ležet i v privátním
 * modulu.
 *
 * Třída vzniká bez argumentů konstruktoru. Konektor surovou vrstvu **jen
 * čte** přes {@see RawSnapshotReader} a do zdroje dat nic nezapisuje (D5) —
 * o tom, co se s hodnotami stane, rozhodují mapy.
 */
interface ImportConnector
{
    /**
     * Fiskální roky zdroje, od nejstaršího — podklad pro výběr prvního
     * převáděného roku (D33).
     *
     * @return list<SourceFiscalYear>
     */
    public function fiscalYears(RawSnapshotReader $raw): array;

    /**
     * Mapy, které zdroj má. Nesmí záviset na snímku — čte se i bez něj.
     *
     * @return list<MapDefinition>
     */
    public function maps(): array;

    /**
     * Hodnoty jedné mapy z aktivního snímku se statistikou použití v období.
     * Klíč hodnoty je v mapě unikátní.
     *
     * @return iterable<SourceValue>
     */
    public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable;
}
