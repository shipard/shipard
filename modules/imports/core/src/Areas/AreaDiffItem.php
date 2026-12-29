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
    /** Položce chybí povinný vstup založení (D127) — sloupce nese `values`. */
    public const REASON_INPUT_MISSING = 'inputMissing';
    /** Parametr zdroje dat je rozhodnutý jinak, než navrhuje zdroj — nepřepisuje se (D71, D73). */
    public const REASON_SETTING_DIFFERS = 'settingDiffers';
    /** Parametr není rozhodnutý a zdroj pro něj nic nenavrhuje. */
    public const REASON_SETTING_MISSING = 'settingMissing';
    /** Návrh zdroje neprošel validací Nastavení. */
    public const REASON_SETTING_INVALID = 'settingInvalid';
    /** Konflikty oblasti `settings` — řeší se v Nastavení, ne v položkách mapy. */
    public const array SETTING_REASONS = [self::REASON_SETTING_DIFFERS, self::REASON_SETTING_MISSING, self::REASON_SETTING_INVALID];

    /**
     * @param string $sourceKey klíč položky ve zdroji (= `source_ref` řádku)
     * @param string $label popisek položky, u řádku bez položky přirozený klíč
     * @param int|null $entryId položka mapy; `null` u řádku, jehož položka zmizela
     * @param int|null $targetId řádek cílové tabulky; `null` u „založit“
     * @param string|null $key přirozený klíč v cíli
     * @param array<string, mixed> $values hodnoty k zápisu: celé u „založit“, jen rozdílné sloupce jinak
     * @param string|null $reason důvod konfliktu (`REASON_*`)
     * @param int|null $targetState stav řádku v cíli
     * @param string|null $childTable závislá tabulka — jen u skupin závislých
     *        řádků; `sourceKey`, `label`, `entryId` a `key` jsou pak
     *        nadřazené položky a `targetId` je řádek závislé tabulky
     * @param string|null $childKey klíč závislého řádku ve zdroji (= jeho `source_ref`)
     * @param int|null $parentId nadřazený řádek v cíli; `null`, když ho
     *        Převést teprve založí
     * @param list<UnresolvedReference> $unresolved odkazy, které nejdou
     *        vyřešit — u skupin `Unresolved` a `ChildUnresolved`
     * @param int|PendingReference|null $treeParent oblast se stromem (D123):
     *        nadřazený řádek položky — chtěný (id, nebo čekající odkaz na
     *        položku, která se teprve založí), u archivace uložený. Podle
     *        něj se řadí zápis ({@see TreeOrder}); `null` = kořen nebo
     *        oblast bez stromu
     * @param bool $archived záznam se drží **v archivu** (D142): „založit“
     *        ho po uložení přesune do archivu, „obnovit“ ho z koše vrací do
     *        archivu místo do V pořádku a „archivovat“ nese i změny hodnot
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
        public ?string $childTable = null,
        public ?string $childKey = null,
        public ?int $parentId = null,
        public array $unresolved = [],
        public int|PendingReference|null $treeParent = null,
        public bool $archived = false,
    ) {
    }
}
