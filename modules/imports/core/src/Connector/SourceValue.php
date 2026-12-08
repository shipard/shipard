<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Core\Database\RecordLineage;

/**
 * Jedna hodnota mapy ve zdroji (#185 task U2): klíč, popis pro člověka,
 * statistika použití a podklady pro návrhy a pro založení záznamu v cíli —
 * včetně závislých záznamů oblasti (etapa 3b).
 */
final readonly class SourceValue
{
    public const KEY_MAX_LENGTH = 100;

    /** Klíč závislého řádku se stane jeho `source_ref`. */
    public const CHILD_KEY_MAX_LENGTH = RecordLineage::REF_LENGTH;

    /**
     * @param string $key klíč hodnoty ve zdroji, v mapě unikátní
     * @param string $label popis pro člověka, např. `518100 — Ostatní služby`
     * @param string|null $sameCodeCandidate hodnota přirozeného klíče cíle,
     *     kterou by měl stejný kód — podklad návrhu „stejný kód“
     * @param array<string, mixed>|null $createValues hodnoty sloupců cílové
     *     tabulky pro „založit v cíli“ (jen u map s `canCreate`); musí nést
     *     i sloupec přirozeného klíče. Hodnota je skalár, nebo **odkaz**
     *     na záznam cíle ({@see ValueReference}, D102) — jiné pole je chyba
     * @param array<string, list<array{key: string, values: array<string, mixed>}>>|null $createChildren
     *     závislé záznamy hodnoty: klíč pole = tabulka z `children` oblasti,
     *     `key` = klíč řádku ve zdroji (nejvýš 60 znaků, v tabulce jedinečný
     *     přes celou mapu — stane se z něj `source_ref`), `values` = sloupce
     *     bez `id`, bez sloupce odkazu na nadřazený záznam a bez sloupců
     *     původu; hodnota smí být odkaz jako v `createValues`. Vynechaná
     *     tabulka = žádné závislé záznamy. Pravidla proti plánu hlídají
     *     {@see SourceChildrenRules} a {@see SourceReferenceRules}
     * @param string|null $createBlocked proč hodnota nejde založit, přestože
     *     by měla (měsíce roku jsou ve zdroji neúplné) — text pro člověka;
     *     `createValues` i `createChildren` jsou pak `null`
     * @param bool $createArchived zdroj vede hodnotu **v archivu** (D142):
     *     Převést ji založí V pořádku — handlery cílové tabulky běží jako
     *     u každého založení — a hned přesune do archivu; archivovaný řádek
     *     pak neobnovuje a živý archivuje. Jen s `createValues` a jen u mapy
     *     nad tabulkou se stavem archivu ({@see SourceArchiveRules})
     */
    public function __construct(
        public string $key,
        public string $label,
        public SourceStats $stats,
        public ?string $sameCodeCandidate = null,
        public ?array $createValues = null,
        public ?array $createChildren = null,
        public ?string $createBlocked = null,
        public bool $createArchived = false,
    ) {
        if ($key === '' || mb_strlen($key) > self::KEY_MAX_LENGTH) {
            throw new \InvalidArgumentException('Source value key must have 1–' . self::KEY_MAX_LENGTH . ' characters');
        }
        if ($sameCodeCandidate === '') {
            throw new \InvalidArgumentException("Source value '{$key}': sameCodeCandidate must not be an empty string");
        }
        if ($createBlocked !== null) {
            if (trim($createBlocked) === '') {
                throw new \InvalidArgumentException("Source value '{$key}': createBlocked must not be an empty string");
            }
            if ($createValues !== null || $createChildren !== null) {
                throw new \InvalidArgumentException("Source value '{$key}': a blocked value carries neither createValues nor createChildren");
            }
        }
        if ($createArchived && ($createValues === null || $createValues === [])) {
            throw new \InvalidArgumentException("Source value '{$key}': createArchived needs createValues");
        }
        self::checkReferences($createValues ?? [], "Source value '{$key}'");
        foreach ($createChildren ?? [] as $table => $rows) {
            if (!is_string($table) || $table === '' || !is_array($rows) || !array_is_list($rows)) {
                throw new \InvalidArgumentException("Source value '{$key}': createChildren must map a table name to a list of rows");
            }
            foreach ($rows as $row) {
                $childKey = is_array($row) ? ($row['key'] ?? null) : null;
                if (!is_string($childKey) || $childKey === '' || mb_strlen($childKey) > self::CHILD_KEY_MAX_LENGTH) {
                    throw new \InvalidArgumentException(
                        "Source value '{$key}': a row of '{$table}' needs a key of 1–" . self::CHILD_KEY_MAX_LENGTH . ' characters',
                    );
                }
                if (!is_array($row['values'] ?? null) || ($row['values'] !== [] && array_is_list($row['values']))) {
                    throw new \InvalidArgumentException("Source value '{$key}': row '{$childKey}' of '{$table}' needs values keyed by column");
                }
                self::checkReferences($row['values'], "Source value '{$key}': row '{$childKey}' of '{$table}'");
            }
        }
    }

    /**
     * Pole mezi hodnotami sloupců je odkaz v platném tvaru (D102).
     *
     * @param array<array-key, mixed> $values sloupec → hodnota
     * @throws \InvalidArgumentException pole, které odkaz není
     */
    private static function checkReferences(array $values, string $where): void
    {
        foreach ($values as $column => $value) {
            try {
                ValueReference::parse($value);
            } catch (\InvalidArgumentException $e) {
                throw new \InvalidArgumentException("{$where}: column '{$column}' — {$e->getMessage()}", previous: $e);
            }
        }
    }
}
