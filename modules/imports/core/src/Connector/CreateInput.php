<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

/**
 * Vstup založení (#185 D127): sloupec cílové tabulky, který zdroj nenese
 * a při rozhodnutí „založit“ ho doplní člověk — typ smlouvy, výchozí místo.
 * Mapa je jmenuje v {@see MapDefinition::$createInputs}; hodnota se ukládá
 * u položky mapy (`create_inputs`) a Převést ji přidá k hodnotám konektoru.
 *
 * Sloupec musí být enum s `cfgItem`, nebo odkaz na tabulku s přirozeným
 * klíčem — hlídá {@see CreateInputRules}.
 */
final readonly class CreateInput
{
    /**
     * @param string $column sloupec cílové tabulky mapy
     * @param bool $required bez hodnoty položku „založit“ nejde schválit
     */
    public function __construct(
        public string $column,
        public bool $required = false,
    ) {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column) !== 1) {
            throw new \InvalidArgumentException("Create input: '{$column}' is not a column name");
        }
    }
}
