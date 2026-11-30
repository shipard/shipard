<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Facility\Buildings;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\NavigationController;
use Shipard\Api\Controller\SettingsController;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Core\Viewer\ViewerRegistry;
use Shipard\Module\Base\Places\PlacesViewer;

/**
 * Místa i v sekci Budovy (#174 D45): se zapnutým doplňkem jsou Místa
 * v hlavní navigaci právě jednou — v sekci Budovy za Smlouvami —
 * a Nastavení → Místa zůstává beze změny; bez doplňku v hlavní navigaci
 * nejsou vůbec. Oba viewery míří na tutéž tabulku a třídu.
 */
class BuildingsNavigationTest extends TestCase
{
    private const MODULES = __DIR__ . '/../../../../../modules';

    private string $dsDir;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd_bldnav_' . uniqid('', true);
        mkdir($this->dsDir . '/config', 0755, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->dsDir . '/config/main.json');
        @rmdir($this->dsDir . '/config');
        @rmdir($this->dsDir);
    }

    /** @param list<string> $modules */
    private function dataSource(array $modules): DataSourceConfig
    {
        file_put_contents($this->dsDir . '/config/main.json', json_encode([
            'id'            => 'test-test-test-test',
            'name'          => 'Testovací firma',
            'database_name' => 'x',
            'database_user' => 'x',
            'created'       => '2026-01-01T00:00:00+00:00',
            'modules'       => $modules,
        ]));
        return new DataSourceConfig($this->dsDir);
    }

    private static function resolver(): ModulePathResolver
    {
        return new ModulePathResolver([self::MODULES]);
    }

    /**
     * Sekce navigace a Nastavení jako v kompilátu: sekce instalačního modulu
     * a k nim připojené sekce doplňku (`navSections` / `settingsSections`
     * v jeho `module.jsonc`), když je zapnutý.
     */
    private function config(bool $withAddon): ConfigRuntime
    {
        $addon = JsoncParser::parseFile(self::MODULES . '/facility/buildings/module.jsonc');
        $items = [];
        foreach (['global.navSections' => 'navSections', 'global.settingsSections' => 'settingsSections'] as $id => $key) {
            $raw = JsoncParser::parseFile(self::MODULES . '/install/base/config/' . $key . '.jsonc');
            if ($withAddon) {
                $raw['sections'] = [...$raw['sections'], ...$addon[$key]];
            }
            $items[$id] = ConfigLocalizer::localize($raw, 'cs');
        }

        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(static fn (string $id): mixed => $items[$id] ?? null);
        return $config;
    }

    private static function admin(): AuthContext
    {
        return new AuthContext(isAuthenticated: true, userId: 1, isAdmin: true);
    }

    /**
     * @param list<string> $modules
     * @return list<array<string, mixed>>
     */
    private function mainTree(array $modules, bool $withAddon): array
    {
        return (new NavigationController())->navigation(
            $this->dataSource($modules),
            self::resolver(),
            'cs',
            $this->config($withAddon),
            null,
            self::admin(),
            [],
        )->getPayload()['data'];
    }

    /**
     * @param list<string> $modules
     * @return list<array<string, mixed>>
     */
    private function settingsTree(array $modules, bool $withAddon): array
    {
        return (new SettingsController())->navigation(
            $this->dataSource($modules),
            self::resolver(),
            'cs',
            $this->config($withAddon),
            'settings',
            self::admin(),
            [],
        )->getPayload()['data'];
    }

    /**
     * @param list<array<string, mixed>> $tree
     * @return array<string, mixed>|null
     */
    private static function section(array $tree, string $id): ?array
    {
        foreach ($tree as $node) {
            if (($node['id'] ?? null) === $id) {
                return $node;
            }
        }
        return null;
    }

    /**
     * @param list<array<string, mixed>> $tree
     * @return list<array<string, mixed>> všechny uzly stromu naplocho
     */
    private static function flat(array $tree): array
    {
        $nodes = [];
        foreach ($tree as $node) {
            $nodes[] = $node;
            if (!empty($node['children'])) {
                $nodes = [...$nodes, ...self::flat($node['children'])];
            }
        }
        return $nodes;
    }

    public function testPlacesAreInTheBuildingsSectionRightAfterContracts(): void
    {
        $tree = $this->mainTree(['install.base', 'facility.buildings'], true);
        $buildings = self::section($tree, 'buildings');

        $this->assertNotNull($buildings, 'sekce Budovy');
        $this->assertSame('Budovy', $buildings['label']);
        $this->assertSame(
            ['facility.buildings.contracts', 'facility.buildings.places'],
            array_column($buildings['children'], 'viewerId'),
        );
        $this->assertSame(['Smlouvy', 'Místa'], array_column($buildings['children'], 'label'));
        $this->assertSame('place-building', $buildings['children'][1]['icon']);
    }

    public function testPlacesAppearInTheMainNavigationExactlyOnce(): void
    {
        $nodes = self::flat($this->mainTree(['install.base', 'facility.buildings'], true));
        $viewerIds = array_column($nodes, 'viewerId');

        $this->assertSame(1, count(array_keys($viewerIds, 'facility.buildings.places', true)));
        $this->assertNotContains('base.places.places', $viewerIds, 'viewer z Nastavení v hlavní navigaci není');
        $this->assertNotContains('facility.buildings.contractKinds', $viewerIds);
        $this->assertNotContains(
            'base_places_places',
            array_column(array_filter($nodes, static fn (array $n): bool => ($n['type'] ?? null) === 'table'), 'table'),
            'tabulka míst se neobjeví ani jako holá tabulka',
        );
    }

    public function testWithoutTheAddonPlacesStayOutOfTheMainNavigation(): void
    {
        $tree = $this->mainTree(['install.base'], false);

        $this->assertNull(self::section($tree, 'buildings'));
        $viewerIds = array_column(self::flat($tree), 'viewerId');
        $this->assertNotContains('facility.buildings.places', $viewerIds);
        $this->assertNotContains('base.places.places', $viewerIds);
    }

    public function testSettingsPlacesSectionIsTheSameWithAndWithoutTheAddon(): void
    {
        $without = self::section($this->settingsTree(['install.base'], false), 'places');
        $with = self::section($this->settingsTree(['install.base', 'facility.buildings'], true), 'places');

        $this->assertNotNull($without);
        $this->assertSame($without, $with, 'Nastavení → Místa se doplňkem nemění');
        $this->assertSame(['base.places.places', 'base.places.kinds'], array_column($with['children'], 'viewerId'));

        $settingsViewers = array_column(self::flat($this->settingsTree(['install.base', 'facility.buildings'], true)), 'viewerId');
        $this->assertNotContains('facility.buildings.places', $settingsViewers, 'Místa z Budov do Nastavení nepatří');
        $this->assertContains('facility.buildings.contractKinds', $settingsViewers);
    }

    public function testBothPlacesViewersRunTheSameClassOverTheSameTable(): void
    {
        $registry = new ViewerRegistry();
        $registry->loadFromModules(
            [
                ModuleLoader::loadModule(self::MODULES . '/base/places'),
                ModuleLoader::loadModule(self::MODULES . '/facility/buildings'),
            ],
            'cs',
        );
        $core = $registry->get('base.places.places');
        $addon = $registry->get('facility.buildings.places');

        $this->assertNotNull($core);
        $this->assertNotNull($addon);
        $this->assertSame($core->table, $addon->table);
        $this->assertSame('Místa', $addon->name);

        $viewer = $registry->createViewer('facility.buildings.places', $this->createMock(DataSourceConnection::class), null, 'cs');
        $this->assertInstanceOf(PlacesViewer::class, $viewer);
        $this->assertSame('tree', $viewer->getDefaultLayout(), 'tentýž strom jako v Nastavení');
    }
}
