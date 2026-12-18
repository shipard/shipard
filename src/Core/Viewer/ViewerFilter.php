<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer;

/**
 * Kontrakt definice filtru vieweru (`TableViewer::getFilters()`, #213 U1) —
 * jména hodnot, která sdílí viewery, testy a dokumentace
 * (`docs/frontend.md` § Filtry vieweru).
 *
 * Definice: `id`, `label`, `type`, `placement`, podle typu `options`
 * (`select`), `lookup` (`lookup`), `fiscalYears` + `granularities`
 * (`period`), volitelně `default` a `parentFilter`.
 *
 * Klíčové slovo pro pole hledání (#214): viewer uvede `keyword` (anglický
 * klíč), meta nese `keywords` — rozbalení a pravidla jsou tady
 * ({@see withKeywords()}, {@see keywordProblems()}).
 */
final class ViewerFilter
{
    /** Vlastní tlačítko v liště. */
    public const PLACEMENT_BAR = 'bar';
    /** Pod „+ Filtr“ — výchozí, když definice umístění neuvádí. */
    public const PLACEMENT_MORE = 'more';
    /** Jen z prokliku; aktivní se ukáže jako tlačítko s hodnotou. */
    public const PLACEMENT_HIDDEN = 'hidden';

    public const PLACEMENTS = [self::PLACEMENT_BAR, self::PLACEMENT_MORE, self::PLACEMENT_HIDDEN];

    public const TYPES = ['select', 'text', 'checkbox', 'lookup', PeriodFilter::TYPE];

    /** Nejvýš tolik filtrů smí mít vlastní tlačítko (D191). */
    public const MAX_BAR = 3;

    /** Id filtrů, která nejsou filtry vieweru, ale stav seznamu. */
    public const RESERVED_IDS = ['viewGroup', 'bottomTab'];

    /**
     * Tvar klíče pro pole hledání (#214 U1): ASCII, malá písmena, slova
     * spojená pomlčkou (`period`, `due-within`, `po-splatnosti`).
     */
    public const KEYWORD_PATTERN = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/';

    /** Slova zaškrtávacích filtrů a stavu (`je:archiv`) — klíčem být nesmí (#214 U2). */
    public const RESERVED_KEYWORDS = ['je', 'is'];

    /**
     * Slova skupin stavů za `je:` / `is:` (#214 U3) — česky a anglicky.
     * Texty drží frontend (`viewer.keywords.state.*`, anglické aliasy
     * `utils/viewerKeywords.js`); tady jen pro kontrolu kolize s klíčem
     * zaškrtávacího filtru.
     */
    public const STATE_KEYWORDS = ['aktivni', 'active', 'archiv', 'archived', 'kos', 'trash', 'vse', 'all'];

    /** Katalog klíčů sdílený všemi moduly; modul smí mít vlastní `<modul>.filterKeywords`. */
    public const KEYWORDS_CATALOG = 'core.system.filterKeywords';

    /** Umístění filtru podle definice (chybějící = pod „+ Filtr“). */
    public static function placementOf(array $filter): string
    {
        $placement = $filter['placement'] ?? self::PLACEMENT_MORE;
        return in_array($placement, self::PLACEMENTS, true) ? $placement : self::PLACEMENT_MORE;
    }

    /** Id katalogu klíčů modulu, který viewer deklaruje. */
    public static function moduleKeywordsCatalog(string $moduleId): string
    {
        return $moduleId . '.filterKeywords';
    }

    /**
     * Definice filtrů pro meta vieweru: `keyword` (anglický klíč, #214 U1)
     * rozbalí na `keywords` — první je slovo jazyka rozhraní z katalogu
     * (nejdřív katalog modulu, pak sdílený), další anglický alias; klíč bez
     * překladu má jen anglické slovo. Skrytý filtr klíč nemá — ručně
     * nastavit nejde. `keyword` ve výstupu není.
     *
     * Katalogy jsou cfgItemy lokalizované kompilací konfigurace
     * (`{<klíč>: {name}}`); cokoli jiného než pole = katalog chybí.
     *
     * @param list<array<string, mixed>> $filters `TableViewer::getFilters()`
     * @return list<array<string, mixed>>
     * @throws \InvalidArgumentException klíč v neplatném tvaru (chyba definice vieweru)
     */
    public static function withKeywords(array $filters, mixed $moduleCatalog, mixed $coreCatalog): array
    {
        $out = [];
        foreach ($filters as $filter) {
            $keyword = $filter['keyword'] ?? null;
            unset($filter['keyword']);

            if ($keyword !== null && self::placementOf($filter) !== self::PLACEMENT_HIDDEN) {
                if (!self::isKeyword($keyword)) {
                    throw new \InvalidArgumentException(sprintf(
                        "Filter '%s': keyword must be lowercase ASCII words joined by '-', got %s",
                        is_scalar($filter['id'] ?? null) ? (string) $filter['id'] : '?',
                        is_string($keyword) ? "'{$keyword}'" : get_debug_type($keyword),
                    ));
                }
                $localized = self::localizedKeyword($moduleCatalog, $keyword)
                    ?? self::localizedKeyword($coreCatalog, $keyword);
                $filter['keywords'] = array_values(array_unique(
                    $localized !== null ? [$localized, $keyword] : [$keyword],
                ));
            }
            $out[] = $filter;
        }
        return $out;
    }

    /**
     * Kolize klíčů v jednom vieweru (#214 U1, U3) nad definicemi po
     * {@see withKeywords()}. Klíče mají dva prostory: `klíč:hodnota`
     * (filtry s hodnotou) a hodnoty slova `je` / `is` (zaškrtávací filtry
     * a skupiny stavů) — v každém se slovo ani alias nesmí opakovat,
     * `je` / `is` klíčem být nesmí a zaškrtávací filtr nesmí nést slovo
     * skupiny stavů.
     *
     * @param list<array<string, mixed>> $filters
     * @param list<string> $stateWords slova skupin stavů vieweru
     * @return list<string> popisy problémů; prázdné = v pořádku
     */
    public static function keywordProblems(array $filters, array $stateWords = self::STATE_KEYWORDS): array
    {
        $problems = [];
        $seen = ['key' => [], 'is' => []];
        foreach ($filters as $filter) {
            $id = is_scalar($filter['id'] ?? null) ? (string) $filter['id'] : '?';
            $space = ($filter['type'] ?? null) === 'checkbox' ? 'is' : 'key';
            foreach ($filter['keywords'] ?? [] as $keyword) {
                if (!self::isKeyword($keyword)) {
                    $problems[] = "filter {$id}: malformed keyword";
                    continue;
                }
                if (in_array($keyword, self::RESERVED_KEYWORDS, true)) {
                    $problems[] = "filter {$id}: keyword '{$keyword}' is reserved";
                }
                if ($space === 'is' && in_array($keyword, $stateWords, true)) {
                    $problems[] = "filter {$id}: keyword '{$keyword}' is a view group word";
                }
                if (isset($seen[$space][$keyword])) {
                    $problems[] = "filter {$id}: keyword '{$keyword}' already belongs to filter {$seen[$space][$keyword]}";
                } else {
                    $seen[$space][$keyword] = $id;
                }
            }
        }
        return $problems;
    }

    public static function isKeyword(mixed $keyword): bool
    {
        return is_string($keyword) && preg_match(self::KEYWORD_PATTERN, $keyword) === 1;
    }

    /** Slovo jazyka rozhraní z katalogu; chybí nebo má neplatný tvar = null. */
    private static function localizedKeyword(mixed $catalog, string $keyword): ?string
    {
        $name = is_array($catalog) ? ($catalog[$keyword]['name'] ?? null) : null;
        return self::isKeyword($name) ? $name : null;
    }
}
