<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Help\Mcp;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Mcp\McpInvocationContext;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Module\Core\Help\HelpLibrary;
use Shipard\Module\Core\Help\HelpModuleScope;
use Shipard\Module\Core\Help\Mcp\HelpGetPageTool;
use Shipard\Module\Core\Help\Mcp\HelpSearchTool;

/**
 * Nástroje nad skutečným help/ v repozitáři — zdrojem pravdy je obsah, který
 * uživatel čte na GitHubu, takže testy záměrně nesahají po fixtures. Tvrzení
 * jsou proto vázaná jen na to, co je konvencí (existence slovníčku, formát
 * obálky), ne na konkrétní text stránek.
 */
class HelpToolsTest extends TestCase
{
    private function ctx(): McpInvocationContext
    {
        // Nástroje nesahají do DB ani na auth, kontext je jen povinný argument
        // rozhraní McpTool — proto stačí stub spojení.
        return new McpInvocationContext(
            new AuthContext(true, 1, 'api_key'),
            $this->createStub(DataSourceConnection::class),
            [],
            null,
        );
    }

    private function library(): HelpLibrary
    {
        return HelpLibrary::default();
    }

    /** Stránka doplňku Evidence tržeb — nese `modules: [economy.salesRegistration]`. */
    private const string ADDON_PAGE = 'evidence-trzeb/registrace-a-certifikat.md';
    private const string ADDON = 'economy.salesRegistration';
    private const string ADDON_QUERY = 'evidence tržeb certifikát';

    /**
     * Moduly zdroje dat nad skutečným stromem modulů — stejné rozvinutí
     * závislostí jako v aplikaci.
     *
     * @param list<string> $direct přímo zapnuté moduly zdroje dat
     */
    private function scope(array $direct): HelpModuleScope
    {
        $definitions = ModuleLoader::loadAllModules(
            new ModulePathResolver([dirname(__DIR__, 6) . '/modules']),
        );
        $errors = [];
        $resolved = ModuleResolver::resolve($definitions, $direct, $errors);
        $this->assertSame([], $errors);

        return HelpModuleScope::fromModules(
            array_map(static fn(ModuleDefinition $m): string => $m->id, $resolved),
            $definitions,
        );
    }

    /** @return list<string> cesty stránek ve výsledku hledání, v pořadí */
    private function refs(array $envelope): array
    {
        return array_map(static fn(array $item): string => $item['ref']['id'], $envelope['items']);
    }

    private function item(array $envelope, string $path): array
    {
        foreach ($envelope['items'] as $item) {
            if ($item['ref']['id'] === $path) {
                return $item;
            }
        }
        $this->fail("Stránka {$path} ve výsledku není.");
    }

    public function testAddonPageDeclaresItsModule(): void
    {
        $page = $this->library()->page(self::ADDON_PAGE);
        $this->assertNotNull($page);
        $this->assertSame([self::ADDON], $page->modules);
    }

    public function testSearchMarksPageOfAddonThatIsNotEnabled(): void
    {
        $env = (new HelpSearchTool($this->library(), $this->scope(['install.base'])))
            ->call(['query' => self::ADDON_QUERY, 'limit' => 20], $this->ctx());

        $item = $this->item($env, self::ADDON_PAGE);
        $this->assertSame(
            [['id' => self::ADDON, 'name' => 'Evidence tržeb', 'kind' => 'addon', 'managed' => false]],
            $item['inactiveModules'],
        );
        $this->assertStringStartsWith('Doplněk **Evidence tržeb** v tomto zdroji dat zapnutý není', $item['text']);
        $this->assertStringContainsString('Nastavení aplikace → Aplikace → Doplňky', $item['text']);
        // Shrnutí stránky zůstává za poznámkou.
        $this->assertStringContainsString($this->library()->page(self::ADDON_PAGE)->summary, $item['text']);
    }

    public function testGetPageMarksPageOfAddonThatIsNotEnabled(): void
    {
        $env = (new HelpGetPageTool($this->library(), $this->scope(['install.base'])))
            ->call(['path' => self::ADDON_PAGE], $this->ctx());

        $item = $env['items'][0];
        $this->assertSame(self::ADDON, $item['inactiveModules'][0]['id']);
        $this->assertStringStartsWith('Doplněk **Evidence tržeb** v tomto zdroji dat zapnutý není', $item['text']);
        // Celá stránka včetně návodu na zapnutí je za poznámkou.
        $this->assertStringContainsString('# Evidence tržeb — registrace a certifikát', $item['text']);
    }

    public function testEnabledAddonLeavesItsPagesUnmarked(): void
    {
        $scope = $this->scope(['install.base', self::ADDON]);
        $plain = (new HelpGetPageTool($this->library()))->call(['path' => self::ADDON_PAGE], $this->ctx());

        $page = (new HelpGetPageTool($this->library(), $scope))->call(['path' => self::ADDON_PAGE], $this->ctx());
        $this->assertSame($plain, $page);

        $search = (new HelpSearchTool($this->library(), $scope))
            ->call(['query' => self::ADDON_QUERY, 'limit' => 20], $this->ctx());
        $this->assertArrayNotHasKey('inactiveModules', $this->item($search, self::ADDON_PAGE));
    }

    public function testPageWithoutModulesHeaderIsNeverMarked(): void
    {
        $scope = $this->scope(['install.base']);
        $plain = (new HelpGetPageTool($this->library()))->call(['path' => 'slovnicek.md'], $this->ctx());

        $this->assertSame(
            $plain,
            (new HelpGetPageTool($this->library(), $scope))->call(['path' => 'slovnicek.md'], $this->ctx()),
        );

        $search = (new HelpSearchTool($this->library(), $scope))->call(['query' => 'slovníček'], $this->ctx());
        $this->assertArrayNotHasKey('inactiveModules', $this->item($search, 'slovnicek.md'));
    }

    public function testSearchOrderIsTheSameWithAndWithoutModules(): void
    {
        $args = ['query' => self::ADDON_QUERY, 'limit' => 20];
        $plain = (new HelpSearchTool($this->library()))->call($args, $this->ctx());
        $marked = (new HelpSearchTool($this->library(), $this->scope(['install.base'])))->call($args, $this->ctx());

        $this->assertGreaterThan(1, count($plain['items']));
        $this->assertSame($this->refs($plain), $this->refs($marked));
        $this->assertSame($plain['summary'], $marked['summary']);
        $this->assertSame($plain['pagination'], $marked['pagination']);
    }

    public function testBothToolsAreReadOnly(): void
    {
        $this->assertTrue((new HelpSearchTool())->isReadOnly());
        $this->assertTrue((new HelpGetPageTool())->isReadOnly());
    }

    public function testToolNames(): void
    {
        $this->assertSame('help_search', (new HelpSearchTool())->name());
        $this->assertSame('help_get_page', (new HelpGetPageTool())->name());
    }

    public function testInputSchemasRequireTheirArgument(): void
    {
        $this->assertSame(['query'], (new HelpSearchTool())->inputSchema()['required']);
        $this->assertSame(['path'], (new HelpGetPageTool())->inputSchema()['required']);
    }

    public function testDefaultLibraryFindsRepositoryHelpPages(): void
    {
        $paths = array_map(static fn($p) => $p->path, $this->library()->pages());
        $this->assertContains('slovnicek.md', $paths);
        $this->assertContains('co-dnes-nejde.md', $paths);
    }

    public function testSearchReturnsEnvelopeWithRefAndSummary(): void
    {
        $env = (new HelpSearchTool($this->library()))->call(['query' => 'slovníček'], $this->ctx());

        $this->assertNotSame([], $env['items']);
        $this->assertSame('help_page', $env['items'][0]['ref']['type']);
        $this->assertSame('slovnicek.md', $env['items'][0]['ref']['id']);
        $this->assertNotSame('', $env['items'][0]['label']);
        $this->assertSame(count($env['items']), $env['pagination']['returned']);
    }

    public function testSearchWithoutMatchTellsModelNotToGuess(): void
    {
        $env = (new HelpSearchTool($this->library()))->call(
            ['query' => 'zzzznesmyslnydotaz'],
            $this->ctx(),
        );

        $this->assertSame([], $env['items']);
        $this->assertStringContainsString('dohadem', $env['summary']);
    }

    public function testSearchMissingQueryThrowsInvalidArgument(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new HelpSearchTool($this->library()))->call([], $this->ctx());
    }

    public function testGetPageReturnsFullBodyInTextField(): void
    {
        $env = (new HelpGetPageTool($this->library()))->call(
            ['path' => 'slovnicek.md'],
            $this->ctx(),
        );

        $this->assertCount(1, $env['items']);
        $this->assertStringContainsString('# Slovníček', $env['items'][0]['text']);
        $this->assertStringNotContainsString('summary:', $env['items'][0]['text']);
    }

    public function testGetPageUnknownPathReturnsGuidanceNotError(): void
    {
        $env = (new HelpGetPageTool($this->library()))->call(
            ['path' => 'neexistuje.md'],
            $this->ctx(),
        );

        $this->assertSame([], $env['items']);
        $this->assertStringContainsString('help_search', $env['summary']);
    }

    public function testGetPageMissingPathThrowsInvalidArgument(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new HelpGetPageTool($this->library()))->call([], $this->ctx());
    }
}
