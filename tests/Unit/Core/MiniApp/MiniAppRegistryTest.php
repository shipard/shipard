<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\MiniApp;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\MiniApp\MiniAppApi;
use Shipard\Core\MiniApp\MiniAppDeclaration;
use Shipard\Core\MiniApp\MiniAppRegistry;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Registr miniaplikací z cfgItemu `core.miniApps` (#184 U3): deklarace pod
 * id miniaplikace, neznámá `null`, nepoužitelná položka se přeskočí,
 * `adminOnly` jen správci a třída vlastních endpointů až na vyžádání.
 */
final class MiniAppRegistryTest extends TestCase
{
    private const DEMO_API = 'Shipard\\Module\\Test\\MiniApps\\DemoApi';
    private const NOT_AN_API = 'Shipard\\Module\\Test\\MiniApps\\NotAnApi';
    private const NEEDS_ARGUMENTS = 'Shipard\\Module\\Test\\MiniApps\\NeedsArgumentsApi';

    private static function mainModulesPath(): string
    {
        return dirname(__DIR__, 4) . '/modules';
    }

    protected function setUp(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([
            self::mainModulesPath(),
            dirname(__DIR__, 3) . '/Fixtures/modules',
        ]));
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([self::mainModulesPath()]));
    }

    /** @param array<string, mixed> $items */
    private static function registry(array $items): MiniAppRegistry
    {
        return MiniAppRegistry::fromConfig(ConfigRuntimeFactory::fromItems([MiniAppRegistry::CFG_ITEM => $items]));
    }

    public function testCfgItemIsTheCompiledOne(): void
    {
        $this->assertSame(ConfigCompiler::MINI_APPS_ITEM, MiniAppRegistry::CFG_ITEM);
        $this->assertSame('core.miniApps', MiniAppRegistry::CFG_ITEM);
    }

    public function testDeclarationsComeFromConfig(): void
    {
        $registry = self::registry([
            'clock' => [
                'name' => 'Hodiny', 'icon' => 'clock', 'component' => 'clock', 'api' => self::DEMO_API,
                'adminOnly' => true, 'navSection' => 'system', 'navOrder' => 5, 'module' => 'dev.miniAppDemo',
            ],
            'till' => ['name' => 'Kasa', 'component' => 'till'],
        ]);

        $this->assertEquals(
            new MiniAppDeclaration(
                id: 'clock',
                name: 'Hodiny',
                component: 'clock',
                module: 'dev.miniAppDemo',
                icon: 'clock',
                api: self::DEMO_API,
                adminOnly: true,
                navSection: 'system',
                navOrder: 5,
            ),
            $registry->get('clock'),
        );
        $till = $registry->get('till');
        $this->assertNotNull($till);
        $this->assertNull($till->icon);
        $this->assertNull($till->api);
        $this->assertNull($till->navSection);
        $this->assertFalse($till->adminOnly);
        $this->assertSame(['clock', 'till'], array_keys($registry->all()));
        $this->assertNull($registry->get('nope'));
    }

    public function testMissingConfigMeansNoMiniApps(): void
    {
        $this->assertSame([], MiniAppRegistry::fromConfig(null)->all());
        $this->assertSame([], MiniAppRegistry::fromConfig(ConfigRuntimeFactory::fromItems([]))->all());
    }

    public function testUnusableDeclarationIsSkipped(): void
    {
        $registry = self::registry([
            'Bad' => ['name' => 'Bad id', 'component' => 'x'],
            'bad.id' => ['name' => 'Dotted id', 'component' => 'x'],
            'assets' => ['name' => 'Reserved', 'component' => 'x'],
            'icons' => ['name' => 'Reserved', 'component' => 'x'],
            'noComponent' => ['name' => 'No component'],
            'broken' => 'not an object',
            'ok' => ['component' => 'x'],
        ]);

        $this->assertSame(['ok'], array_keys($registry->all()));
        $this->assertSame('ok', $registry->get('ok')?->name, 'bez názvu je názvem id');
    }

    public function testIdRules(): void
    {
        foreach (['clock', 'cashDesk2', 'a'] as $id) {
            $this->assertTrue(MiniAppDeclaration::isValidId($id), $id);
        }
        foreach (['', 'Clock', '2go', 'cash-desk', 'cash_desk', 'dev.clock', 'assets', 'icons'] as $id) {
            $this->assertFalse(MiniAppDeclaration::isValidId($id), $id);
        }
    }

    public function testAdminOnlyMiniAppIsAvailableOnlyToAdmin(): void
    {
        $registry = self::registry([
            'zeta' => ['name' => 'Zeta', 'component' => 'x'],
            'admin' => ['name' => 'beta', 'component' => 'x', 'adminOnly' => true],
            'alpha' => ['name' => 'Alpha', 'component' => 'x'],
        ]);

        $ids = static fn (array $apps): array => array_map(static fn (MiniAppDeclaration $app): string => $app->id, $apps);

        $this->assertSame(['alpha', 'zeta'], $ids($registry->availableTo(false)));
        $this->assertSame(['alpha', 'admin', 'zeta'], $ids($registry->availableTo(true)), 'řazeno podle názvu');
        $this->assertSame(
            ['id' => 'alpha', 'name' => 'Alpha', 'icon' => null, 'component' => 'x'],
            $registry->availableTo(false)[0]->toListItem(),
        );
    }

    public function testApiClassIsCreatedOnDemand(): void
    {
        $registry = self::registry([
            'demo' => ['name' => 'Demo', 'component' => 'x', 'api' => self::DEMO_API],
            'plain' => ['name' => 'Plain', 'component' => 'x'],
        ]);

        $this->assertInstanceOf(MiniAppApi::class, $registry->createApi($registry->get('demo')));
        $this->assertNull($registry->createApi($registry->get('plain')));
    }

    public function testMissingForeignOrUnconstructibleApiClassThrows(): void
    {
        $registry = self::registry([
            'missing' => ['name' => 'M', 'component' => 'x', 'api' => 'Shipard\\Module\\Test\\MiniApps\\MissingApi'],
            'foreign' => ['name' => 'F', 'component' => 'x', 'api' => self::NOT_AN_API],
            'arguments' => ['name' => 'A', 'component' => 'x', 'api' => self::NEEDS_ARGUMENTS],
        ]);

        foreach (['missing' => 'not found', 'foreign' => 'does not implement MiniAppApi'] as $id => $message) {
            try {
                $registry->createApi($registry->get($id));
                $this->fail($id);
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->expectException(\ArgumentCountError::class);
        $registry->createApi($registry->get('arguments'));
    }
}
