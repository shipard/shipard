<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Connector;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocStateConfig;

/**
 * Pravidlo hodnoty „založit v archivu“ (#185 D142) — hodnota s příznakem
 * {@see SourceValue::$createArchived} smí být jen v mapě nad tabulkou, jejíž
 * sada stavů má skupinu `archive`: jinak by ji Převést nemělo kam přesunout.
 *
 * Porušení je chyba konektoru: obnova map ji hlásí jako `LogicException`.
 */
final class SourceArchiveRules
{
    /** Skupina pohledů sady stavů, do které Převést záznam přesouvá. */
    public const VIEW_GROUP = 'archive';

    /**
     * Má cílová tabulka stav archivu?
     *
     * @param ConfigRuntime|null $config konfigurace zdroje dat; bez ní jde
     *        říct jen to, že tabulka stavy vůbec má — zbytek ohlídá Převést
     */
    public static function tableHasArchive(?TableDefinition $definition, ?ConfigRuntime $config): bool
    {
        if ($definition?->docStates === null) {
            return false;
        }
        $cfg = $config?->cfgItem($definition->docStates->cfgItem);
        if (!is_array($cfg)) {
            return $config === null;
        }
        return DocStateConfig::fromCfgItem($cfg)->getViewGroupStates(self::VIEW_GROUP) !== [];
    }

    /**
     * @param string $table cílová tabulka mapy
     * @param bool $hasArchive výsledek {@see tableHasArchive()}
     * @return list<string> porušení, prázdné = v pořádku
     */
    public static function violations(SourceValue $value, string $table, bool $hasArchive): array
    {
        if (!$value->createArchived || $hasArchive) {
            return [];
        }
        return ["Source value '{$value->key}': createArchived needs an archive state, the table '{$table}' has none"];
    }
}
