<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Jedna položka plánu převodu oblasti ({@see AreaDiff}).
 */
final readonly class AreaDiffItem
{
    /** Klíč drží řádek, který převodníku nepatří (lidí, jiné položky, v koši). */
    public const REASON_KEY_TAKEN = 'keyTaken';
    /** Řádek s původem položky má jiný přirozený klíč, než dává konektor. */
    public const REASON_KEY_CHANGED = 'keyChanged';
    /** Konektor nedal hodnoty, ze kterých jde záznam založit. */
    public const REASON_NO_VALUES = 'noValues';

    /**
     * @param string $sourceKey klíč položky ve zdroji (= `source_ref` řádku)
     * @param string $label popisek položky, u řádku bez položky přirozený klíč
     * @param int|null $entryId položka mapy; `null` u řádku, jehož položka zmizela
     * @param int|null $targetId řádek cílové tabulky; `null` u „založit“
     * @param string|null $key přirozený klíč v cíli
     * @param array<string, mixed> $values hodnoty k zápisu: celé u „založit“, jen rozdílné sloupce jinak
     * @param string|null $reason důvod konfliktu (`REASON_*`)
     * @param int|null $targetState stav řádku v cíli
     */
    public function __construct(
        public AreaDiffGroup $group,
        public string $sourceKey,
        public string $label,
        public ?int $entryId = null,
        public ?int $targetId = null,
        public ?string $key = null,
        public array $values = [],
        public ?string $reason = null,
        public ?int $targetState = null,
    ) {
    }
}
