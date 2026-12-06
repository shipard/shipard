<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Module\Imports\Core\Maps\MapPolicy;

/**
 * Definice mapy, kterou zdroj má (#185 task U2): co se mapuje, do které
 * tabulky nového Shipardu a jak se mapa po založení chová. Jestli cílová
 * tabulka existuje a má přirozený klíč, hlídá {@see MapDefinitionRules}.
 *
 * Mapa patří k **oblasti plánu převodu** (D66, D67): oblast je jednotka
 * převodu se způsobem plnění a zámkem Hotovo. Jestli jde oblast
 * nepřevádět, říká plán (`optional` oblasti), ne mapa.
 */
final readonly class MapDefinition
{
    public const ID_PATTERN = '/^[a-z][a-zA-Z0-9]*$/';
    public const ID_MAX_LENGTH = 40;

    /**
     * @param string $name název anglicky (záložní)
     * @param array<string, string> $names název podle jazyka (`cs`, `en`)
     * @param string $targetTable tabulka s `exchangeKey`
     * @param bool $canCreate smí schválení položky založit záznam v cíli (D35)
     * @param bool $proposeCreate navrhovat „založit“ u hodnot bez shody
     * @param string|null $area id oblasti plánu převodu, ke které se mapa
     *        připojuje; výchozí je id mapy ({@see areaId()})
     * @param bool $proposeUnused navrhovat „nepřevádět“ u hodnot, které se
     *        v převáděném období nepoužily; `false` u mapy, jejíž hodnoty
     *        jsou „použité“ vždy (vlastní firma, D78) — statistika se dál
     *        ukládá, jen z ní návrh nevzniká
     * @param list<CreateInput> $createInputs vstupy založení (D127) — sloupce
     *        cílové tabulky, které zdroj nenese a u „založit“ je doplní
     *        člověk; pravidla hlídá {@see CreateInputRules}
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $targetTable,
        public array $names = [],
        public int $order = 0,
        public MapPolicy $defaultPolicy = MapPolicy::Block,
        public bool $canCreate = false,
        public bool $proposeCreate = false,
        public ?string $area = null,
        public bool $proposeUnused = true,
        public array $createInputs = [],
    ) {
        if (preg_match(self::ID_PATTERN, $id) !== 1 || strlen($id) > self::ID_MAX_LENGTH) {
            throw new \InvalidArgumentException("Map id '{$id}' must be an identifier of at most " . self::ID_MAX_LENGTH . ' characters');
        }
        if ($name === '') {
            throw new \InvalidArgumentException("Map '{$id}': name must not be empty");
        }
        if ($targetTable === '') {
            throw new \InvalidArgumentException("Map '{$id}': targetTable must not be empty");
        }
        if ($proposeCreate && !$canCreate) {
            throw new \InvalidArgumentException("Map '{$id}': proposeCreate requires canCreate");
        }
        if ($area !== null && (preg_match(self::ID_PATTERN, $area) !== 1 || strlen($area) > self::ID_MAX_LENGTH)) {
            throw new \InvalidArgumentException("Map '{$id}': area '{$area}' must be an identifier of at most " . self::ID_MAX_LENGTH . ' characters');
        }
        foreach ($createInputs as $input) {
            if (!$input instanceof CreateInput) {
                throw new \InvalidArgumentException("Map '{$id}': createInputs must be CreateInput objects");
            }
        }
    }

    /** Vstup založení pro sloupec, nebo `null`. */
    public function createInput(string $column): ?CreateInput
    {
        foreach ($this->createInputs as $input) {
            if ($input->column === $column) {
                return $input;
            }
        }
        return null;
    }

    /** Oblast plánu převodu, ke které mapa patří. */
    public function areaId(): string
    {
        return $this->area ?? $this->id;
    }

    /** Název v jazyce uživatele: požadovaný → `en` → záložní. */
    public function nameIn(string $language): string
    {
        return $this->names[$language] ?? $this->names['en'] ?? $this->name;
    }
}
