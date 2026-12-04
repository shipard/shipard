<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;

/**
 * Volitelné rozhraní konektoru (#185 D113, task import-records U2): záznamy
 * pro **oblast záznamů** plánu převodu (`kind: records`) — doklady. Oblast
 * nemá mapu ani rozhodování o jednotlivých záznamech: konektor dodá pokyn
 * formátu oblasti s odkazy na své mapy a převodník ho po vyhodnocení odkazů
 * uloží aplikátorem formátu.
 *
 * Konektor bez rozhraní oblast záznamů neplní — Převést ji odmítne nálezem
 * `records.notSupported`.
 *
 * Co je jak drahé:
 *
 * - {@see recordGroups()} se volá při **každém čtení stavu plánu** — jen
 *   agregační dotazy,
 * - {@see recordKeys()} jednou na běh — jeden dotaz; podklad pro „zmizelé“
 *   záznamy a pro průběh úlohy,
 * - {@see records()} staví pokyny. Konektor čte **po dávkách** (hlavičky,
 *   řádky, osoby po stovkách), ne dotaz na záznam, a vrací generátor —
 *   převodník ho spotřebovává průběžně a celý seznam v paměti nedrží.
 *
 * Pravidla hlídá {@see RecordSourceRules}. Vada jednoho záznamu běh
 * nezastaví: záznam skončí nálezem `records.connectorError`.
 */
interface RecordSource
{
    /**
     * Oblasti záznamů, které konektor plní. Nesmí záviset na snímku.
     *
     * @return list<RecordDefinition>
     */
    public function recordDefinitions(): array;

    /**
     * Skupiny záznamů oblasti v převáděném období s počty — převoditelné
     * i ty, které se nepřevádějí (s důvodem).
     *
     * @return list<RecordGroup>
     * @throws RawSnapshotUnavailable podklad ve snímku nejde přečíst
     */
    public function recordGroups(string $area, RawSnapshotReader $raw, ImportPeriod $period): array;

    /**
     * Klíče všech převoditelných záznamů oblasti v převáděném období.
     *
     * @return iterable<RecordKey>
     * @throws RawSnapshotUnavailable podklad ve snímku nejde přečíst
     */
    public function recordKeys(string $area, RawSnapshotReader $raw, ImportPeriod $period): iterable;

    /**
     * Převoditelné záznamy oblasti v pořadí převodu (u dokladů účetní
     * datum, klíč) — týž výběr jako {@see recordKeys()}, zúžený filtrem.
     *
     * @return iterable<SourceRecord>
     * @throws RawSnapshotUnavailable podklad ve snímku nejde přečíst
     */
    public function records(string $area, RawSnapshotReader $raw, ImportPeriod $period, RecordFilter $filter): iterable;
}
