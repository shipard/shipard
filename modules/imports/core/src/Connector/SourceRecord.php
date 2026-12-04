<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Jeden záznam zdroje pro oblast záznamů (#185 D113, task import-records
 * U2) — doklad: buď **pokyn** formátu oblasti, nebo věta, proč ho převést
 * nejde.
 *
 * Pokyn smí místo id nést odkaz na položku mapy konektoru
 * `{"map": "<mapa>", "key": "<klíč>"}` ({@see ValueReference}) kdekoli ve
 * stromu — převodník ho nahradí id záznamu v cíli. Reference výměnného
 * formátu (`"@klíč"`, objekt s `ref`) jsou věc formátu a vyhodnotí je až
 * aplikátor. Pokyn nenese `source` — původ doplní převodník.
 *
 * Konstruktor **nevaliduje**: konektor záznamy vydává z generátoru a výjimka
 * by ukončila celý běh. Pravidla hlídá {@see RecordSourceRules::recordViolations()}
 * a vadný záznam skončí nálezem `records.connectorError`.
 */
final readonly class SourceRecord
{
    public const KEY_MAX_LENGTH = 60;
    public const LABEL_MAX_LENGTH = 100;

    /**
     * @param string $key klíč záznamu ve zdroji, 1–60 znaků — stane se
     *        `source_ref` záznamu v cíli
     * @param string $group id skupiny ({@see RecordGroup::$id})
     * @param string $label popis pro člověka do 100 znaků — u dokladu číslo
     * @param string|null $date datum záznamu `YYYY-MM-DD` — u dokladu účetní datum
     * @param array<string, mixed>|null $payload pokyn formátu oblasti
     * @param string|null $blocked věta, proč záznam převést nejde; s pokynem se vylučuje
     */
    public function __construct(
        public string $key,
        public string $group,
        public string $label,
        public ?string $date = null,
        public ?array $payload = null,
        public ?string $blocked = null,
    ) {
    }
}
