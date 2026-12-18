<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Viewer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Core\Viewer\ViewerFilter;

/**
 * Klíčová slova filtrů pro pole hledání (#214 U1, U2): rozbalení `keyword`
 * → `keywords` ({@see ViewerFilter::withKeywords()}), kolize klíčů v jednom
 * vieweru ({@see ViewerFilter::keywordProblems()}) a tvar katalogů
 * `*.filterKeywords`. Klíče skutečných viewerů hlídá
 * {@see ViewerFilterPlacementTest}.
 */
class ViewerFilterKeywordsTest extends TestCase
{
    private const SUFFIX = '.filterKeywords';

    private const CORE = [
        'period' => ['name' => 'obdobi'],
        'type'   => ['name' => 'typ'],
        'partner' => ['name' => 'partner'],
        'overdue' => ['name' => 'po-splatnosti'],
    ];

    public function testKeywordExpandsToLocalizedWordAndEnglishAlias(): void
    {
        $filters = ViewerFilter::withKeywords(
            [['id' => 'fiscal_year', 'type' => 'period', 'keyword' => 'period']],
            null,
            self::CORE,
        );

        $this->assertSame(['obdobi', 'period'], $filters[0]['keywords']);
        $this->assertArrayNotHasKey('keyword', $filters[0], 'meta nese jen `keywords`');
    }

    public function testSameWordInBothLanguagesIsListedOnce(): void
    {
        $filters = ViewerFilter::withKeywords([['id' => 'p', 'type' => 'text', 'keyword' => 'partner']], null, self::CORE);

        $this->assertSame(['partner'], $filters[0]['keywords']);
    }

    public function testKeywordWithoutTranslationKeepsEnglishOnly(): void
    {
        $withoutCatalog = ViewerFilter::withKeywords([['id' => 'x', 'type' => 'text', 'keyword' => 'vs']], null, null);
        $missingEntry = ViewerFilter::withKeywords([['id' => 'x', 'type' => 'text', 'keyword' => 'vs']], [], self::CORE);

        $this->assertSame(['vs'], $withoutCatalog[0]['keywords']);
        $this->assertSame(['vs'], $missingEntry[0]['keywords']);
    }

    public function testModuleCatalogWinsOverSharedOne(): void
    {
        $filters = ViewerFilter::withKeywords(
            [['id' => 't', 'type' => 'select', 'keyword' => 'type']],
            ['type' => ['name' => 'druh']],
            self::CORE,
        );

        $this->assertSame(['druh', 'type'], $filters[0]['keywords']);
    }

    public function testTranslationInInvalidShapeIsIgnored(): void
    {
        $filters = ViewerFilter::withKeywords(
            [['id' => 't', 'type' => 'select', 'keyword' => 'type']],
            ['type' => ['name' => 'Typ osoby']],
            null,
        );

        $this->assertSame(['type'], $filters[0]['keywords']);
    }

    public function testHiddenFilterHasNoKeywords(): void
    {
        $filters = ViewerFilter::withKeywords(
            [['id' => 's', 'type' => 'select', 'placement' => ViewerFilter::PLACEMENT_HIDDEN, 'keyword' => 'type']],
            null,
            self::CORE,
        );

        $this->assertArrayNotHasKey('keywords', $filters[0]);
        $this->assertArrayNotHasKey('keyword', $filters[0]);
    }

    public function testFilterWithoutKeywordPassesUnchanged(): void
    {
        $filter = ['id' => 'a', 'label' => 'A', 'type' => 'text'];

        $this->assertSame([$filter], ViewerFilter::withKeywords([$filter], null, self::CORE));
    }

    public function testCheckboxKeywordIsExpandedLikeAnyOther(): void
    {
        $filters = ViewerFilter::withKeywords([['id' => 'overdue', 'type' => 'checkbox', 'keyword' => 'overdue']], null, self::CORE);

        $this->assertSame(['po-splatnosti', 'overdue'], $filters[0]['keywords']);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidKeywords(): array
    {
        return [
            'velká písmena' => ['Period'],
            'diakritika'    => ['období'],
            'mezera'        => ['due within'],
            'podtržítko'    => ['due_within'],
            'pomlčka na konci' => ['due-'],
            'dvojtečka'     => ['je:x'],
            'prázdný'       => [''],
            'číslo'         => [5],
        ];
    }

    #[DataProvider('invalidKeywords')]
    public function testInvalidKeywordIsADefinitionError(mixed $keyword): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Filter 'account'");

        ViewerFilter::withKeywords([['id' => 'account', 'type' => 'text', 'keyword' => $keyword]], null, null);
    }

    public function testNoProblemsForDistinctKeywords(): void
    {
        $filters = [
            ['id' => 'fiscal_year', 'type' => 'period', 'keywords' => ['obdobi', 'period']],
            ['id' => 'partner', 'type' => 'text', 'keywords' => ['partner']],
            ['id' => 'overdue', 'type' => 'checkbox', 'keywords' => ['po-splatnosti', 'overdue']],
            ['id' => 'source', 'type' => 'select'],
        ];

        $this->assertSame([], ViewerFilter::keywordProblems($filters));
    }

    public function testKeywordSharedByTwoFiltersIsAProblem(): void
    {
        $problems = ViewerFilter::keywordProblems([
            ['id' => 'kind', 'type' => 'select', 'keywords' => ['druh', 'kind']],
            ['id' => 'filing_kind', 'type' => 'select', 'keywords' => ['druh', 'kind']],
        ]);

        $this->assertCount(2, $problems);
        $this->assertStringContainsString("filter filing_kind: keyword 'druh' already belongs to filter kind", $problems[0]);
    }

    public function testAliasCollidingWithAnotherKeyIsAProblem(): void
    {
        $problems = ViewerFilter::keywordProblems([
            ['id' => 'a', 'type' => 'select', 'keywords' => ['stav', 'state']],
            ['id' => 'b', 'type' => 'text', 'keywords' => ['state']],
        ]);

        $this->assertCount(1, $problems);
    }

    public function testCheckboxKeywordsLiveInTheirOwnSpace(): void
    {
        // `otevrene:` jako klíč filtru a `je:otevrene` se nepletou.
        $this->assertSame([], ViewerFilter::keywordProblems([
            ['id' => 'a', 'type' => 'text', 'keywords' => ['open']],
            ['id' => 'b', 'type' => 'checkbox', 'keywords' => ['open']],
        ]));

        $this->assertCount(1, ViewerFilter::keywordProblems([
            ['id' => 'a', 'type' => 'checkbox', 'keywords' => ['open']],
            ['id' => 'b', 'type' => 'checkbox', 'keywords' => ['open']],
        ]));
    }

    public function testReservedWordsAreAProblem(): void
    {
        $problems = ViewerFilter::keywordProblems([
            ['id' => 'a', 'type' => 'text', 'keywords' => ['je']],
            ['id' => 'b', 'type' => 'checkbox', 'keywords' => ['is']],
        ]);

        $this->assertCount(2, $problems);
        $this->assertStringContainsString('is reserved', $problems[0]);
    }

    public function testCheckboxKeywordMustNotBeAStateGroupWord(): void
    {
        $problems = ViewerFilter::keywordProblems([
            ['id' => 'archived', 'type' => 'checkbox', 'keywords' => ['archiv', 'archived']],
            // Filtr s hodnotou smí slovo stavu nést — `archiv:` není `je:archiv`.
            ['id' => 'all', 'type' => 'text', 'keywords' => ['vse']],
        ]);

        $this->assertCount(2, $problems);
        $this->assertStringContainsString('is a view group word', $problems[0]);

        $this->assertSame([], ViewerFilter::keywordProblems(
            [['id' => 'closed', 'type' => 'checkbox', 'keywords' => ['uzavrene']]],
            ['pohledavky', 'zavazky'],
        ));
        $this->assertCount(1, ViewerFilter::keywordProblems(
            [['id' => 'debts', 'type' => 'checkbox', 'keywords' => ['pohledavky']]],
            ['pohledavky', 'zavazky'],
        ));
    }

    // ── Katalogy `*.filterKeywords` ─────────────────────────────────────────

    /** @return array<string, array<string, mixed>> cfgItem id → surový katalog */
    public static function catalogs(): array
    {
        $resolver = new ModulePathResolver([__DIR__ . '/../../../../modules']);
        $out = [];
        foreach (ModuleLoader::loadAllModules($resolver) as $module) {
            foreach ($module->config as $entry) {
                $id = (string) ($entry['id'] ?? '');
                if (str_ends_with($id, self::SUFFIX)) {
                    $out[$id] = JsoncParser::parseFile($resolver->getPath($module->id) . '/' . $entry['file']);
                }
            }
        }
        ksort($out);
        return $out;
    }

    public function testSharedCatalogExists(): void
    {
        $this->assertArrayHasKey(ViewerFilter::KEYWORDS_CATALOG, self::catalogs());
    }

    public function testCatalogEntriesKeepTheShape(): void
    {
        foreach (self::catalogs() as $id => $catalog) {
            $this->assertNotEmpty($catalog, "{$id}: katalog není prázdný");
            foreach ($catalog as $key => $entry) {
                $where = "{$id}.{$key}";
                $this->assertTrue(ViewerFilter::isKeyword($key), "{$where}: klíč položky v neplatném tvaru");
                $this->assertIsArray($entry, "{$where}: položka je objekt");
                $this->assertSame([], array_diff(array_keys($entry), ['name', 'name:cs']), "{$where}: jen `name` a `name:cs`");
                // Anglický klíč je zdroj pravdy — holé `name` je klíč položky.
                $this->assertSame($key, $entry['name'] ?? null, "{$where}: holé `name` je klíč položky");
                foreach ($entry as $field => $word) {
                    $this->assertTrue(ViewerFilter::isKeyword($word), "{$where}.{$field}: slovo v neplatném tvaru");
                    $this->assertNotContains($word, ViewerFilter::RESERVED_KEYWORDS, "{$where}.{$field}: vyhrazené slovo");
                }
            }
        }
    }

    public function testCatalogLocalizesToTheLanguageWord(): void
    {
        $catalog = self::catalogs()[ViewerFilter::KEYWORDS_CATALOG];
        $filter = [['id' => 'fiscal_year', 'type' => 'period', 'keyword' => 'period']];

        $cs = ViewerFilter::withKeywords($filter, null, ConfigLocalizer::localize($catalog, 'cs'));
        $en = ViewerFilter::withKeywords($filter, null, ConfigLocalizer::localize($catalog, 'en'));

        $this->assertSame(['obdobi', 'period'], $cs[0]['keywords']);
        $this->assertSame(['period'], $en[0]['keywords']);
    }
}
