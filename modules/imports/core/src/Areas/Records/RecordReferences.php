<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Records;

use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;
use Shipard\Module\Imports\Core\Areas\ValueReferences;
use Shipard\Module\Imports\Core\Connector\RecordSourceRules;
use Shipard\Module\Imports\Core\Connector\ValueReference;

/**
 * Odkazy převodu v pokynu záznamu (#185 D113, D115, task import-records U3)
 * — projde celý strom pokynu a každý uzel `{"map": …, "key": …}` nahradí
 * id záznamu cíle podle rozhodnutí odkazované mapy.
 *
 * | Odkaz vede na | Výsledek |
 * |---|---|
 * | záznam v cíli (schválené „zmapovat“, převedené „založit“) | id |
 * | položku „nepřevádět“ oblasti ze `skipWhenNotConverted` | záznam se nepřevádí |
 * | položku „nepřevádět“ volitelné oblasti (i celé oblasti, která se nepřevádí) | `null` — pravidlo {@see ValueReferences::emptiesValue()} |
 * | položku „nepřevádět“ volitelné oblasti z `requiredReferences` (D144) | nevyřešený odkaz — záznam nevznikne |
 * | cokoli jiného (nerozhodnuto, nepřevedeno, mimo snímek, mimo mapu) | nevyřešený odkaz — záznam nevznikne |
 *
 * Nativní reference výměnného formátu (`"@klíč"`, `{"ref": "@klíč", …}`)
 * se tu nevyhodnocují — hledá je aplikátor formátu.
 *
 * **S pamětí na běh:** každá odkazovaná mapa se čte jednou a celá
 * ({@see ValueReferences::mapOutcomes()}) — počet dotazů nezávisí na počtu
 * záznamů.
 */
final class RecordReferences
{
    /**
     * @param \Closure(string): array{table: string, area: ?string, keys: array<string, int|array{0: string, 1: ?string}>, labels: array<string, string>} $maps
     *        id mapy → co je s jejími položkami
     * @param ConversionPlan $plan plán převodu — volitelnost odkazovaných oblastí
     * @param PlanArea $area oblast záznamů
     */
    public function __construct(
        private readonly \Closure $maps,
        private readonly ConversionPlan $plan,
        private readonly PlanArea $area,
    ) {
    }

    /** Odkazy proti mapám zdroje převodu v databázi. */
    public static function ofSource(ValueReferences $references, ConversionPlan $plan, PlanArea $area, int $sourceId, string $sourceKind): self
    {
        return new self(
            static fn (string $mapId): array => $references->mapOutcomes($mapId, $sourceId, $sourceKind),
            $plan,
            $area,
        );
    }

    /**
     * @param array<string, mixed> $payload pokyn konektoru
     * @throws \InvalidArgumentException odkaz nemá tvar `ValueReference` (pravidla konektoru se nepustila)
     */
    public function resolve(array $payload): ResolvedReferences
    {
        $unresolved = [];
        $skipped = null;
        $payload = $this->walk($payload, '', $unresolved, $skipped);
        return new ResolvedReferences($payload, $skipped === null ? $unresolved : [], $skipped);
    }

    /**
     * @param array<int|string, mixed> $node
     * @param list<UnresolvedReference> $unresolved
     * @param array{area: string, key: string, label: string}|null $skipped
     * @return array<int|string, mixed>
     */
    private function walk(array $node, string $path, array &$unresolved, ?array &$skipped): array
    {
        foreach ($node as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            $at = $path === '' ? (string) $key : $path . '.' . $key;
            if (!RecordSourceRules::isMapReference($value)) {
                $node[$key] = $this->walk($value, $at, $unresolved, $skipped);
                continue;
            }
            $outcome = $this->outcome($at, $value, $skipped);
            if ($outcome instanceof UnresolvedReference) {
                $unresolved[] = $outcome;
            } else {
                $node[$key] = $outcome;
            }
        }
        return $node;
    }

    /**
     * @param array<string, mixed> $node uzel `{map, key}`
     * @param array{area: string, key: string, label: string}|null $skipped
     */
    private function outcome(string $path, array $node, ?array &$skipped): int|UnresolvedReference|null
    {
        // Tvar odkazu hlídá `RecordSourceRules` dřív, než se pokyn vyhodnocuje.
        $reference = ValueReference::parse($node);
        if ($reference === null || !$reference->isMap()) {
            throw new \InvalidArgumentException("Record reference at '{$path}' is not a map reference.");
        }

        $map = ($this->maps)((string) $reference->map);
        $key = (string) $reference->key;
        $found = $map['keys'][$key] ?? [UnresolvedReference::MISSING, null];
        if (is_int($found)) {
            return $found;
        }
        $areaId = $map['area'];
        if ($found[0] === UnresolvedReference::NOT_CONVERTED && $areaId !== null && in_array($areaId, $this->area->skipWhenNotConverted, true)) {
            $skipped ??= ['area' => $areaId, 'key' => $key, 'label' => (string) ($map['labels'][$key] ?? '')];
            return null;
        }
        $unresolved = new UnresolvedReference($path, $reference, $found[0], $map['table'], target: $found[1], area: $areaId);
        // Volitelná oblast, která se nepřevádí: hodnota zůstane prázdná — jedno
        // pravidlo s oblastmi s tabulkou (D159) —, pokud ji záznam nepotřebuje
        // povinně (pokladna faktury hotově, D144).
        if (ValueReferences::emptiesValue($unresolved, $this->plan) && !in_array((string) $areaId, $this->area->requiredReferences, true)) {
            return null;
        }
        return $unresolved;
    }
}
