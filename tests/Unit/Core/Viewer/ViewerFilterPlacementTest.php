<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Viewer;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\SchemaLoader;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Core\Viewer\PeriodFilter;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Tests\Fixtures\Reports\FakeFiscalPeriodProvider;

/**
 * Kontrakt definic filtrů (#213 U1) nad všemi `viewers[]` v repozitáři:
 * známý typ (`enum` zanikl), platné umístění, nejvýš tři tlačítka v liště
 * (D191) a období jako tlačítko.
 *
 * Viewery se staví bez databáze (prázdné výsledky dotazů) — filtry, které
 * vznikají až z dat (nabídka z číselníku), tak test nevidí; proto druhá,
 * statická kontrola nad zdroji viewerů.
 */
class ViewerFilterPlacementTest extends TestCase
{
    private const MODULES = __DIR__ . '/../../../../modules';

    /** @var array<string, array<string, mixed>> id vieweru → deklarace */
    private static array $viewers = [];

    /** @var array<string, string> id vieweru → id modulu, který ho deklaruje */
    private static array $viewerModules = [];

    /** @var array<string, \Shipard\Core\Database\TableDefinition> */
    private static array $tables = [];

    public static function setUpBeforeClass(): void
    {
        $moduleIds = [];
        foreach (glob(self::MODULES . '/*/*/module.jsonc') ?: [] as $file) {
            $module = JsoncParser::parseFile($file);
            $moduleIds[] = $module['id'];
            foreach ($module['viewers'] ?? [] as $viewer) {
                self::$viewers[$viewer['id']] = $viewer;
                self::$viewerModules[$viewer['id']] = $module['id'];
            }
        }
        ksort(self::$viewers);

        $result = SchemaLoader::loadResolvedTables(new ModulePathResolver([self::MODULES]), $moduleIds);
        self::assertSame([], $result['errors']);
        self::$tables = $result['tables'];
    }

    /**
     * Filtry každého vieweru, který jde postavit bez databáze.
     *
     * @return array<string, list<array<string, mixed>>> id vieweru → definice filtrů
     */
    private function filtersByViewer(): array
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturn([]);
        $db->method('fetchRow')->willReturn(null);
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturn(null);
        $periods = new FakeFiscalPeriodProvider([['id' => 2, 'name' => '2027'], ['id' => 1, 'name' => '2026']]);

        $filters = [];
        foreach (self::$viewers as $id => $def) {
            $class = $def['class'];
            try {
                /** @var TableViewer $viewer */
                $viewer = new $class($db, $def['table'] ?? '');
                $viewer->setConfig($config);
                $viewer->setLanguage('cs');
                $viewer->setTables(self::$tables);
                if (method_exists($viewer, 'setFiscalPeriodProvider')) {
                    $viewer->setFiscalPeriodProvider($periods);
                }
                $filters[$id] = $viewer->getFilters();
            } catch (\Throwable) {
                // Viewer potřebuje víc, než test bez databáze dá — hlídá ho statická kontrola.
            }
        }
        return $filters;
    }

    public function testFilterDefinitionsKeepTheContract(): void
    {
        $withFilters = 0;
        foreach ($this->filtersByViewer() as $viewerId => $filters) {
            if ($filters === []) {
                continue;
            }
            $withFilters++;

            $ids = [];
            $bar = 0;
            foreach ($filters as $filter) {
                $id = $filter['id'] ?? null;
                $this->assertIsString($id, "viewer {$viewerId}: filtr bez id");
                $where = "viewer {$viewerId}, filtr {$id}";

                $this->assertNotContains($id, ViewerFilter::RESERVED_IDS, "{$where}: id je stav seznamu");
                $this->assertNotContains($id, $ids, "{$where}: id dvakrát");
                $ids[] = $id;

                $this->assertIsString($filter['label'] ?? null, "{$where}: chybí label");
                $this->assertContains($filter['type'] ?? null, ViewerFilter::TYPES, "{$where}: neznámý typ");
                if (array_key_exists('placement', $filter)) {
                    $this->assertContains($filter['placement'], ViewerFilter::PLACEMENTS, "{$where}: neznámé umístění");
                }
                if ($filter['type'] === 'select') {
                    $this->assertIsArray($filter['options'] ?? null, "{$where}: select bez options");
                    foreach ($filter['options'] as $option) {
                        $this->assertNotContains(
                            (string) ($option['value'] ?? ''),
                            ['', 'all'],
                            "{$where}: „Vše“ je prázdná hodnota selectu, ne volba",
                        );
                    }
                }
                if ($filter['type'] === PeriodFilter::TYPE) {
                    $this->assertSame(ViewerFilter::PLACEMENT_BAR, ViewerFilter::placementOf($filter), "{$where}: období je tlačítko lišty");
                    $this->assertNotSame([], $filter['granularities'] ?? [], "{$where}: období bez granularit");
                }
                if (array_key_exists('default', $filter)) {
                    $this->assertIsString($filter['default'], "{$where}: default je řetězec");
                }
                if (ViewerFilter::placementOf($filter) === ViewerFilter::PLACEMENT_BAR) {
                    $bar++;
                }
            }
            $this->assertLessThanOrEqual(
                ViewerFilter::MAX_BAR,
                $bar,
                "viewer {$viewerId}: nejvýš " . ViewerFilter::MAX_BAR . ' filtry smí mít vlastní tlačítko (D191)',
            );
        }

        $this->assertGreaterThanOrEqual(15, $withFilters, 'test musí vidět filtry většiny viewerů');
    }

    /**
     * Klíče pro pole hledání (#214 U1, U11): filtr, který jde nastavit
     * ručně, má klíč (pravidlo „filtr s tlačítkem má klíč“), klíč má položku
     * v katalogu modulu vieweru nebo ve sdíleném a v jednom vieweru se
     * klíč ani alias neopakuje a nekoliduje s `je` / `is` ani se slovem
     * skupiny stavů — česky i anglicky.
     */
    public function testFiltersHaveUniqueKeywordsFromTheCatalog(): void
    {
        $catalogs = ViewerFilterKeywordsTest::catalogs();
        $withKeywords = 0;

        foreach ($this->filtersByViewer() as $viewerId => $filters) {
            if ($filters === []) {
                continue;
            }
            $moduleCatalog = $catalogs[ViewerFilter::moduleKeywordsCatalog(self::$viewerModules[$viewerId])] ?? [];
            $coreCatalog = $catalogs[ViewerFilter::KEYWORDS_CATALOG];

            foreach ($filters as $filter) {
                $where = "viewer {$viewerId}, filtr {$filter['id']}";
                if (ViewerFilter::placementOf($filter) === ViewerFilter::PLACEMENT_HIDDEN) {
                    continue;
                }
                $this->assertArrayHasKey('keyword', $filter, "{$where}: filtr, který jde nastavit ručně, má klíč pro pole hledání");
                $this->assertTrue(
                    isset($moduleCatalog[$filter['keyword']]) || isset($coreCatalog[$filter['keyword']]),
                    "{$where}: klíč '{$filter['keyword']}' chybí v katalogu klíčů",
                );
                $withKeywords++;
            }

            foreach (['cs', 'en'] as $language) {
                $expanded = ViewerFilter::withKeywords(
                    $filters,
                    ConfigLocalizer::localize($moduleCatalog, $language),
                    ConfigLocalizer::localize($coreCatalog, $language),
                );
                $this->assertSame([], ViewerFilter::keywordProblems($expanded), "viewer {$viewerId} ({$language}): kolize klíčů");
            }
        }

        $this->assertGreaterThanOrEqual(20, $withKeywords, 'test musí vidět klíče většiny filtrů');
    }

    /**
     * Statická pojistka pro filtry, které vznikají až z dat (prázdná
     * nabídka = filtr se nevrátí): v těle `getFilters()` má každá definice
     * filtru `keyword`, nebo je skrytá. Období nese klíč samo
     * (`PeriodFilter::KEYWORD`).
     */
    public function testViewerSourcesGiveEveryFilterAKeyword(): void
    {
        $checked = 0;
        foreach (self::$viewers as $id => $def) {
            $method = new \ReflectionMethod($def['class'], 'getFilters');
            if ($method->getDeclaringClass()->getName() === TableViewer::class) {
                continue;
            }
            $lines = file((string) $method->getFileName()) ?: [];
            $body = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
            $checked++;

            $definitions = preg_match_all("/'type'\\s*=>\\s*'(?:select|text|checkbox|lookup)'/", $body);
            $keywords = preg_match_all("/'keyword'\\s*=>/", $body);
            $hidden = substr_count($body, 'ViewerFilter::PLACEMENT_HIDDEN');
            $this->assertSame(
                $definitions,
                $keywords + $hidden,
                "viewer {$id}: každý filtr v getFilters() má `keyword`, nebo je skrytý (#214 U11)",
            );
        }
        $this->assertGreaterThanOrEqual(20, $checked);
    }

    /**
     * Statická pojistka pro filtry skládané z dat: žádný zdroj vieweru
     * nedeklaruje typ `enum` a v jednom souboru nejsou víc než tři tlačítka
     * lišty (období se počítá — vzniká voláním filtru období).
     */
    public function testViewerSourcesDeclareNoEnumAndAtMostThreeBarFilters(): void
    {
        $checked = 0;
        foreach (self::$viewers as $id => $def) {
            $file = (new \ReflectionClass($def['class']))->getFileName();
            $source = (string) file_get_contents($file);
            $checked++;

            $this->assertDoesNotMatchRegularExpression(
                "/'type'\\s*=>\\s*'enum'/",
                $source,
                "viewer {$id}: typ filtru `enum` zanikl — použij `select` (#213 U14)",
            );

            $bar = substr_count($source, 'ViewerFilter::PLACEMENT_BAR')
                + preg_match_all('/\\$this->(?:fiscalPeriodFilter|periodFilter)\\(/', $source);
            $this->assertLessThanOrEqual(
                ViewerFilter::MAX_BAR,
                $bar,
                "viewer {$id}: zdroj deklaruje víc než " . ViewerFilter::MAX_BAR . ' tlačítka lišty (D191)',
            );
        }
        $this->assertGreaterThan(50, $checked);
    }
}
