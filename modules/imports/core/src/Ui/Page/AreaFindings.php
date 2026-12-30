<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Page;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Feed\FeedTexts;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Preview\PreviewKinds;

/**
 * **Co v oblasti nejde převést a proč** (#225 D19) — věty řádku oblasti na
 * stránce Převod dat:
 *
 * | Stav oblasti | Věta |
 * |---|---|
 * | je co zapsat a položky mapy mají konflikt kódu | „Konflikty k vyřešení: 2 — Převést je nezmění.“ |
 * | bez zápisů a jeden nález | „1 položka nejde převést: Kopie A4 — Jednotka: Stránka se podle mapy Jednotky nepřevádí.“ |
 * | bez zápisů a víc nálezů | „3 položky nejdou převést.“ |
 *
 * Důvod dává {@see ConvertTelling} — táž věta jako v plánu převodu oblasti,
 * žádná druhá sada textů. **Osoby se nejmenují**: u oblasti s osobními
 * údaji věta položku nejmenuje a důvod, který by jmenoval hodnotu takové
 * oblasti, se vynechá — zůstane počet. Čte jen plán převodu, který stav
 * oblasti už nese.
 */
final class AreaFindings
{
    /** Náhledy oblastí, jejichž položky jsou osoby. */
    private const array PERSONAL_PREVIEWS = [PreviewKinds::OWN_PERSON, PreviewKinds::PERSONS];

    /** @param array<string, TableDefinition> $tables tabulky zdroje dat v jazyce požadavku */
    public function __construct(
        private readonly FeedTexts $texts,
        private readonly ?ConfigRuntime $config,
        private readonly array $tables,
        private readonly ConversionPlan $plan,
    ) {
    }

    /** Nese oblast osobní údaje — její položky se ve větách nejmenují? */
    public static function isPersonal(?PlanArea $area): bool
    {
        return in_array($area?->preview?->kind, self::PERSONAL_PREVIEWS, true);
    }

    /**
     * Věty řádku oblasti: konflikty vedle zápisů a co nejde převést.
     * `null`, když oblast nic takového nemá.
     */
    public function sentence(AreaStatus $area): ?string
    {
        $parts = array_values(array_filter([$this->conflicts($area), $this->stuck($area)]));
        return $parts === [] ? null : implode(' ', $parts);
    }

    /**
     * Konflikty kódu u oblasti, kde má Převést co zapsat — štítek je tam
     * neříká (ten má jen oblast, která na konfliktu stojí).
     */
    public function conflicts(AreaStatus $area): ?string
    {
        if ($area->locked || $area->operations() === 0 || $area->conflicts() === 0) {
            return null;
        }
        return $this->texts->t(
            'item.conflicts',
            'Conflicts to resolve: {count, number} — Convert will not change them.',
            ['count' => $area->conflicts()],
        );
    }

    /** Nálezy, které nejdou převést: jeden s důvodem, víc počtem. */
    public function stuck(AreaStatus $area): ?string
    {
        // Jen u oblasti, které zbývají nálezy — dokud má Převést co zapsat, říká je počet „nálezy“.
        $count = $area->findingsToShow();
        if ($count === 0 || $area->locked || $area->records !== null) {
            return null;
        }
        $one = $count === 1 ? $this->single($area) : null;
        return $one ?? $this->texts->t(
            'item.findings',
            '{count, plural, one {# entry cannot be converted} other {# entries cannot be converted}}.',
            ['count' => $count],
        );
    }

    /** Jediný nález oblasti s důvodem; `null`, když důvod říct nejde (jmenoval by osobu). */
    private function single(AreaStatus $area): ?string
    {
        $item = $area->diff?->stuckItems()[0] ?? null;
        if ($item === null) {
            $reason = $this->standardReason($area);
            return $reason === null ? null : $this->texts->t('item.findingStandard', 'Cannot be converted: {reason}', ['reason' => self::sentenceOf($reason)]);
        }
        if ($area->area->isSettings()) {
            $row = $area->settings?->diff?->row($item->sourceKey);
            $reason = $row === null ? null : ConvertTelling::setting($this->config, $row);
            return $reason === null ? null : $this->told(null, $reason);
        }
        foreach ($item->unresolved as $reference) {
            // Důvod by jmenoval hodnotu oblasti s osobními údaji.
            if ($reference->area !== null && self::isPersonal($this->plan->area($reference->area))) {
                return null;
            }
        }
        return $this->told(self::isPersonal($area->area) ? null : $item->label, $this->reason($item, (string) $area->area->table));
    }

    /** Důvod položky plánu — týmiž texty jako plán převodu oblasti. */
    private function reason(AreaDiffItem $item, string $table): string
    {
        return match ($item->group) {
            AreaDiffGroup::Blocked => (string) $item->reason,
            AreaDiffGroup::ChildGone => ConvertTelling::childGone(
                $this->config,
                $item,
                (string) (($this->tables[(string) $item->childTable] ?? null)?->name ?? $item->childTable),
            ),
            // Jen důvody — větu „záznam nejde zapsat“ řádek říká sám.
            AreaDiffGroup::Unresolved, AreaDiffGroup::ChildUnresolved => ConvertTelling::unresolvedProblems($this->config, $item, $this->plan, $this->tables, $table),
            default => ConvertTelling::conflict($this->config, $item, $this->tables, $table),
        };
    }

    /** Proč nejdou doplnit výchozí data nebo nastavit parametr způsobu — první nález. */
    private function standardReason(AreaStatus $area): ?string
    {
        foreach ($area->standard?->blocked() ?? [] as $reason) {
            return ConvertTelling::standardBlocked($this->config, $reason);
        }
        foreach ($area->standard?->parameterConflicts() ?? [] as $row) {
            return ConvertTelling::modeParameter($this->config, $row);
        }
        return null;
    }

    /** Důvod jako věta: velké písmeno na začátku a právě jedna tečka na konci. */
    private static function sentenceOf(string $reason): string
    {
        $reason = rtrim(trim($reason), '.');
        return mb_strtoupper(mb_substr($reason, 0, 1)) . mb_substr($reason, 1) . '.';
    }

    private function told(?string $name, string $reason): string
    {
        $reason = self::sentenceOf($reason);
        return $name === null || $name === ''
            ? $this->texts->t('item.findingReason', '1 entry cannot be converted: {reason}', ['reason' => $reason])
            : $this->texts->t('item.findingNamed', '1 entry cannot be converted: {name} — {reason}', ['name' => $name, 'reason' => $reason]);
    }
}
