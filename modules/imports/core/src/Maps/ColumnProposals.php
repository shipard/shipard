<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\RecordLineage;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * Kandidáti návrhu **podle sloupce** jedné mapy (#225 D18): položce, která
 * nemá cíl „stejný kód“, se navrhne „zmapovat“ na **jediný** živý záznam
 * cílové tabulky se stejnou hodnotou sloupce, jakou konektor poslal
 * v hodnotách založení — u druhů položek jediný systémový druh téhož typu.
 *
 * Pravidlo má oblast v plánu (`proposeByColumn`) a platí jen ve způsobu,
 * kde se „založit“ nenavrhuje (výchozí Shipardu, ručně): ve způsobu „ze
 * zdroje“ má záznam vzniknout, ne splynout s jiným. Kandidáty čte jeden
 * dotaz na mapu ({@see TargetTables::columnCandidates()}); obnova map
 * i zrušení rozhodnutí se ptají téže třídy po položkách.
 */
final class ColumnProposals
{
    /**
     * @param array<string, list<array{key: string, kind: ?string, ref: ?string}>> $byValue
     *        hodnota sloupce → živé záznamy cílové tabulky s ní
     */
    private function __construct(
        private readonly ?string $column,
        private readonly array $byValue,
        private readonly ?string $lineageKind,
    ) {
    }

    /** Mapa bez pravidla — nenavrhuje se nic. */
    public static function none(): self
    {
        return new self(null, [], null);
    }

    /**
     * @param PlanArea|null $area oblast mapy
     * @param AreaMode $mode způsob oblasti
     * @param string|null $sourceKind druh zdroje převodu — řádek s původem
     *        téže položky se mezi kandidáty nepočítá
     * @param ConfigRuntime|null $config konfigurace zdroje dat (sada stavů
     *        cílové tabulky); bez ní výchozí stavy archivu a koše
     */
    public static function load(
        TargetTables $targets,
        ?PlanArea $area,
        AreaMode $mode,
        string $table,
        ?string $sourceKind,
        ?ConfigRuntime $config = null,
    ): self {
        $rule = $area?->proposeByColumn;
        if ($rule === null || $area->proposesCreate($mode)) {
            return self::none();
        }
        return new self(
            $rule->column,
            $targets->columnCandidates($table, $rule->column, $rule->filled, $config),
            $sourceKind === null ? null : RecordLineage::importKind($sourceKind),
        );
    }

    /**
     * Klíč jediného živého záznamu se stejnou hodnotou sloupce; `null`,
     * když žádný není, je jich víc, nebo konektor hodnotu sloupce neposlal.
     *
     * @param array<string, mixed>|null $createValues hodnoty založení položky
     * @param string $sourceKey klíč položky ve zdroji
     */
    public function targetFor(?array $createValues, string $sourceKey): ?string
    {
        $value = $this->column === null ? null : ($createValues[$this->column] ?? null);
        // Odkaz ani prázdná hodnota se nepáruje — jen to, co konektor řekl přímo.
        if (!is_int($value) && !is_string($value) || $value === '') {
            return null;
        }
        $found = null;
        foreach ($this->byValue[(string) $value] ?? [] as $row) {
            // Řádek, který převodník založil z téže položky, kandidát není.
            if ($this->lineageKind !== null && $row['kind'] === $this->lineageKind && $row['ref'] === $sourceKey) {
                continue;
            }
            if ($found !== null) {
                return null;
            }
            $found = $row['key'];
        }
        return $found;
    }
}
