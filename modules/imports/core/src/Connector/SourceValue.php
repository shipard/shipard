<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Jedna hodnota mapy ve zdroji (#185 task U2): klíč, popis pro člověka,
 * statistika použití a podklady pro návrhy.
 */
final readonly class SourceValue
{
    public const KEY_MAX_LENGTH = 100;

    /**
     * @param string $key klíč hodnoty ve zdroji, v mapě unikátní
     * @param string $label popis pro člověka, např. `518100 — Ostatní služby`
     * @param string|null $sameCodeCandidate hodnota přirozeného klíče cíle,
     *     kterou by měl stejný kód — podklad návrhu „stejný kód“
     * @param array<string, mixed>|null $createValues hodnoty sloupců cílové
     *     tabulky pro „založit v cíli“ (jen u map s `canCreate`); musí nést
     *     i sloupec přirozeného klíče
     */
    public function __construct(
        public string $key,
        public string $label,
        public SourceStats $stats,
        public ?string $sameCodeCandidate = null,
        public ?array $createValues = null,
    ) {
        if ($key === '' || mb_strlen($key) > self::KEY_MAX_LENGTH) {
            throw new \InvalidArgumentException('Source value key must have 1–' . self::KEY_MAX_LENGTH . ' characters');
        }
        if ($sameCodeCandidate === '') {
            throw new \InvalidArgumentException("Source value '{$key}': sameCodeCandidate must not be an empty string");
        }
    }
}
