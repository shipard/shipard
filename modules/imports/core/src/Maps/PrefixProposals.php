<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\RecordLineage;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\PlanArea;

/**
 * Kandidáti návrhu **podle předpony klíče** jedné mapy (#225 D5): položce,
 * která nemá cíl „stejný kód“, se navrhne „zmapovat“ na **jediný** živý
 * záznam cílové tabulky, jehož klíč začíná předponou jejího kandidáta —
 * u účtů jediný analytický účet pod syntetikou.
 *
 * Pravidlo má oblast v plánu (`proposeByPrefix`) a platí jen ve způsobu,
 * kde se „založit“ nenavrhuje (výchozí Shipardu, ručně): ve způsobu „ze
 * zdroje“ má záznam vzniknout, ne splynout s jiným. Kandidáty čte jeden
 * dotaz na mapu ({@see TargetTables::prefixCandidates()}); obnova map
 * i zrušení rozhodnutí se ptají téže instance po položkách.
 */
final class PrefixProposals
{
    /**
     * @param array<string, list<array{key: string, kind: ?string, ref: ?string}>> $byPrefix
     *        předpona → živé záznamy cílové tabulky pod ní
     */
    private function __construct(
        private readonly int $length,
        private readonly array $byPrefix,
        private readonly ?string $lineageKind,
    ) {
    }

    /** Mapa bez pravidla — nenavrhuje se nic. */
    public static function none(): self
    {
        return new self(0, [], null);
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
        $rule = $area?->proposeByPrefix;
        if ($rule === null || $area->proposesCreate($mode)) {
            return self::none();
        }
        return new self(
            $rule->length,
            $targets->prefixCandidates($table, $rule->length, $rule->where, $config),
            $sourceKind === null ? null : RecordLineage::importKind($sourceKind),
        );
    }

    /** Délka předpony; 0 = mapa pravidlo nemá. */
    public function length(): int
    {
        return $this->length;
    }

    /**
     * Kolik živých záznamů cílové tabulky leží pod předponou kandidáta
     * (#225 D9) — z kolika se vybírá, když návrh není. 0 = mapa pravidlo
     * nemá, nebo kandidát není delší než předpona.
     *
     * @return array{count: int, prefix: string}
     */
    public function choiceFor(?string $candidate, string $sourceKey): array
    {
        if ($this->length === 0 || $candidate === null || mb_strlen($candidate) <= $this->length) {
            return ['count' => 0, 'prefix' => ''];
        }
        $prefix = mb_substr($candidate, 0, $this->length);
        $count = 0;
        foreach ($this->byPrefix[$prefix] ?? [] as $row) {
            if ($this->lineageKind === null || $row['kind'] !== $this->lineageKind || $row['ref'] !== $sourceKey) {
                $count++;
            }
        }
        return ['count' => $count, 'prefix' => $prefix];
    }

    /**
     * Klíč jediného živého záznamu pod předponou kandidáta; `null`, když
     * žádný není, je jich víc, nebo kandidát není delší než předpona
     * (syntetický účet zdroje se nenavrhuje).
     *
     * @param string|null $candidate kandidát „stejný kód“ položky
     * @param string $sourceKey klíč položky ve zdroji
     */
    public function targetFor(?string $candidate, string $sourceKey): ?string
    {
        if ($this->length === 0 || $candidate === null || mb_strlen($candidate) <= $this->length) {
            return null;
        }
        $found = null;
        foreach ($this->byPrefix[mb_substr($candidate, 0, $this->length)] ?? [] as $row) {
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
