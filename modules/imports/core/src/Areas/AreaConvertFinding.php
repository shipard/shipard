<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas;

/**
 * Nález akce Převést u jedné položky (#185 task U5): konflikt, chyba
 * validace cílové tabulky, stav, do kterého záznam nejde převést, a nálezy
 * závislých záznamů (etapa 3b) — blokované založení a řádek, který ve
 * zdroji zmizel —, odkaz, který nejde vyřešit na záznam cíle (D103),
 * a schválené „zmapovat“ na cíl, který v cílové tabulce není (#195 D151).
 */
final readonly class AreaConvertFinding
{
    /** Konflikt z plánu převodu — nic se nezapsalo, oblast se nevrací. */
    public const CONFLICT = 'conflict';
    /** Zápis řádku selhal — celá oblast se vrátila. */
    public const FAILED = 'failed';
    /** Po zápisu se cíl stále liší od hodnot konektoru. */
    public const UNSETTLED = 'unsettled';
    /** Konektor říká, že záznam založit nejde (neúplné závislé záznamy ve zdroji). */
    public const BLOCKED = 'blocked';
    /** Závislý řádek, který zdroj už nedodává — převod ho nemaže. */
    public const CHILD_GONE = 'childGone';
    /** Odkaz v hodnotě záznamu nebo závislého řádku nejde vyřešit na záznam cíle — řádek se nezapsal (D103). */
    public const UNRESOLVED = 'unresolved';
    /** Schválené „zmapovat“ na cíl, který v cílové tabulce není (#195 D151) — Převést ho nevyřeší, položka se rozhoduje znovu. */
    public const TARGET_MISSING = 'targetMissing';

    public function __construct(
        public string $kind,
        public string $sourceKey,
        public string $label,
        public string $message,
    ) {
    }

    /**
     * Zpráva položku jmenuje sama (popiskem a klíčem zdroje, parametr
     * a výchozí řádky klíčem) — výpis před ni klíč zdroje nepředřazuje.
     * Nálezy plánu převodu položku ve zprávě nenesou: tytéž texty stojí
     * v tabulce plánu vedle ní.
     */
    public function namesItem(): bool
    {
        return in_array($this->kind, [self::FAILED, self::UNSETTLED], true);
    }

    /** @return array{kind: string, sourceKey: string, label: string, message: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'sourceKey' => $this->sourceKey, 'label' => $this->label, 'message' => $this->message];
    }
}
