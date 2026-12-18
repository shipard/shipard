<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Help;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Server\DataSourceModules;
use Shipard\Module\Core\Help\HelpModuleScope;
use Shipard\Module\Core\Help\HelpPage;

/**
 * Moduly zdroje dat pro nástroje nápovědy (#178 D13, U10–U12) nad vlastním
 * stromem modulů — pravidla poznámky bez vazby na skutečné doplňky.
 */
class HelpModuleScopeTest extends TestCase
{
    private string $tmpDir;
    private string $logPath;

    protected function setUp(): void
    {
        ErrorLogger::resetForTesting();
        $this->tmpDir = sys_get_temp_dir() . '/shpd-help-scope-' . bin2hex(random_bytes(6));
        $this->logPath = $this->tmpDir . '/shipard.log';
        mkdir($this->tmpDir, 0755, true);
        ErrorLogger::setLogPath($this->logPath);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmpDir));
        ErrorLogger::resetForTesting();
    }

    /** @return list<ModuleDefinition> */
    private function definitions(): array
    {
        return [
            ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System']),
            ModuleDefinition::fromArray(['id' => 'install.x', 'name' => 'Install', 'dependencies' => ['core.system']]),
            ModuleDefinition::fromArray([
                'id' => 'shop.eshop', 'name' => 'E-shop', 'name:cs' => 'Internetový obchod',
                'kind' => 'addon', 'dependencies' => ['core.system'],
            ]),
            ModuleDefinition::fromArray(['id' => 'hosting.portal', 'name' => 'Portal', 'name:cs' => 'Portál']),
        ];
    }

    /** @param list<string> $modules */
    private function page(array $modules): HelpPage
    {
        return new HelpPage('x/stranka.md', 'Stránka', 'Shrnutí.', [], [], 'Tělo.', $modules);
    }

    /** Strom modulů na disku pro {@see DataSourceModules}. */
    private function moduleTree(): ModulePathResolver
    {
        $root = $this->tmpDir . '/modules';
        foreach ($this->definitions() as $definition) {
            $dir = $root . '/' . str_replace('.', '/', $definition->id);
            mkdir($dir, 0755, true);
            file_put_contents($dir . '/module.jsonc', (string) json_encode([
                'id' => $definition->id,
                'name' => $definition->name,
                'name:cs' => $definition->localizedName('cs'),
                'dependencies' => $definition->dependencies,
            ] + ($definition->id === 'shop.eshop' ? ['kind' => 'addon'] : []), JSON_UNESCAPED_UNICODE));
        }
        return new ModulePathResolver([$root]);
    }

    /** @param list<string> $modules */
    private function dataSource(array $modules): string
    {
        $dir = $this->tmpDir . '/abcd-efgh-ijkl-mnop';
        mkdir($dir . '/config', 0755, true);
        file_put_contents($dir . '/config/main.json', (string) json_encode([
            'id' => 'abcd-efgh-ijkl-mnop',
            'name' => 'Test',
            'database_name' => 'db',
            'database_user' => 'user',
            'created' => '2026-11-29T10:00:00+00:00',
            'modules' => $modules,
        ]));
        return $dir;
    }

    public function testPageIsValidOnlyWhenAllItsModulesAreActive(): void
    {
        $scope = HelpModuleScope::fromModules(['core.system', 'install.x', 'shop.eshop'], $this->definitions());

        $this->assertSame([], $scope->inactiveModules($this->page([])));
        $this->assertSame([], $scope->inactiveModules($this->page(['shop.eshop'])));
        $this->assertSame(
            [['id' => 'hosting.portal', 'name' => 'Portál', 'kind' => 'core', 'managed' => false]],
            $scope->inactiveModules($this->page(['shop.eshop', 'hosting.portal'])),
        );
    }

    public function testAddonNoteSaysWhoEnablesItOtherModuleJustStatesAbsence(): void
    {
        $scope = HelpModuleScope::fromModules(['core.system', 'install.x'], $this->definitions());
        $item = $scope->annotate(
            ['label' => 'Stránka', 'text' => 'Shrnutí.'],
            $this->page(['shop.eshop', 'hosting.portal']),
        );

        $this->assertSame(
            "Doplněk **Internetový obchod** v tomto zdroji dat zapnutý není — zapíná ho administrátor "
            . "v Nastavení aplikace → Aplikace → Doplňky.\n"
            . "Modul **Portál** v tomto zdroji dat není.\n\n"
            . 'Shrnutí.',
            $item['text'],
        );
        $this->assertSame(
            [
                ['id' => 'shop.eshop', 'name' => 'Internetový obchod', 'kind' => 'addon', 'managed' => false],
                ['id' => 'hosting.portal', 'name' => 'Portál', 'kind' => 'core', 'managed' => false],
            ],
            $item['inactiveModules'],
        );
    }

    public function testAddonManagedByTheServerOperatorIsNotSentToTheAddonsPage(): void
    {
        $definitions = [...$this->definitions(), ModuleDefinition::fromArray([
            'id' => 'imports.raw', 'name' => 'Imports', 'name:cs' => 'Importy',
            'kind' => 'addon', 'offer' => 'none', 'dependencies' => ['core.system'],
        ])];
        $scope = HelpModuleScope::fromModules(['core.system', 'install.x'], $definitions);
        $inactive = $scope->inactiveModules($this->page(['imports.raw']));

        $this->assertSame(
            [['id' => 'imports.raw', 'name' => 'Importy', 'kind' => 'addon', 'managed' => true]],
            $inactive,
        );
        $this->assertSame(
            'Doplněk **Importy** v tomto zdroji dat zapnutý není — zapíná ho správce serveru, '
            . 'na stránce Doplňky se nenabízí.',
            HelpModuleScope::note($inactive),
        );
    }

    public function testModuleUnknownToTheServerCountsAsInactive(): void
    {
        $scope = HelpModuleScope::fromModules(['core.system'], $this->definitions());

        $this->assertSame(
            [['id' => 'gone.module', 'name' => 'gone.module', 'kind' => null, 'managed' => false]],
            $scope->inactiveModules($this->page(['gone.module'])),
        );
        $this->assertSame(
            'Modul **gone.module** v tomto zdroji dat není.',
            HelpModuleScope::note($scope->inactiveModules($this->page(['gone.module']))),
        );
    }

    public function testAnnotateLeavesItemOfValidPageUntouched(): void
    {
        $scope = HelpModuleScope::fromModules(['core.system', 'shop.eshop'], $this->definitions());
        $item = ['label' => 'Stránka', 'text' => 'Shrnutí.'];

        $this->assertSame($item, $scope->annotate($item, $this->page(['shop.eshop'])));
        $this->assertSame($item, $scope->annotate($item, $this->page([])));
    }

    public function testForDataSourceResolvesTransitiveDependencies(): void
    {
        $scope = HelpModuleScope::forDataSource(
            new DataSourceModules($this->moduleTree()),
            $this->dataSource(['install.x']),
        );

        $this->assertNotNull($scope);
        $this->assertSame([], $scope->inactiveModules($this->page(['core.system'])));
        $this->assertSame(
            [['id' => 'shop.eshop', 'name' => 'Internetový obchod', 'kind' => 'addon', 'managed' => false]],
            $scope->inactiveModules($this->page(['shop.eshop'])),
        );
    }

    public function testForDataSourceWithUnresolvableModulesGivesNoScopeAndLogsWarning(): void
    {
        $scope = HelpModuleScope::forDataSource(
            new DataSourceModules($this->moduleTree()),
            $this->dataSource(['install.x', 'missing.module']),
        );

        $this->assertNull($scope);
        $log = (string) file_get_contents($this->logPath);
        $this->assertStringContainsString('active modules unknown', $log);
        $this->assertStringContainsString('missing.module', $log);
    }

    public function testForDataSourceWithUnreadableMainJsonGivesNoScope(): void
    {
        $dir = $this->tmpDir . '/zzzz-zzzz-zzzz-zzzz';
        mkdir($dir . '/config', 0755, true);
        file_put_contents($dir . '/config/main.json', '{ not json');

        $this->assertNull(HelpModuleScope::forDataSource(new DataSourceModules($this->moduleTree()), $dir));
    }
}
