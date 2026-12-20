<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Dev\MiniAppDemo;

use PHPUnit\Framework\TestCase;
use Shipard\Core\MiniApp\MiniAppApi;
use Shipard\Core\MiniApp\MiniAppDeclaration;
use Shipard\Core\Module\AddonOffer;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleKind;
use Shipard\Core\Module\ModuleKindRules;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Dev\MiniAppDemo\ClockApi;

/**
 * Deklarace vývojářského doplňku dev.miniAppDemo nad skutečnými soubory
 * (#184 U7): omezený doplněk jen pro konzoli, miniaplikace Hodiny se svou
 * třídou a komponentou v registru frontendu, a pravidlo „jádro o doplňku
 * neví“.
 */
final class MiniAppDemoModuleTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../../..';
    private const MODULES = self::ROOT . '/modules';
    private const MODULE = self::MODULES . '/dev/miniAppDemo';

    private static function module(): ModuleDefinition
    {
        return ModuleDefinition::fromArray(JsoncParser::parseFile(self::MODULE . '/module.jsonc'));
    }

    public function testModuleIsARestrictedConsoleOnlyAddon(): void
    {
        $module = self::module();

        $this->assertSame('dev.miniAppDemo', $module->id);
        $this->assertSame(ModuleKind::Addon, $module->kind);
        $this->assertTrue($module->restricted, 'bez povolení politiky serveru ho nikdo nezapne (#201)');
        $this->assertSame(AddonOffer::None, $module->offer, 'stránka Doplňky ho nenabízí (#216)');
        $this->assertSame(['core.system'], $module->dependencies);
        $this->assertSame([], $module->tables, 'nic neukládá');
    }

    public function testClockIsDeclaredWithItsClassAndComponent(): void
    {
        $apps = self::module()->miniApps;

        $this->assertCount(1, $apps);
        $clock = $apps[0];
        $this->assertSame('clock', $clock['id']);
        $this->assertTrue(MiniAppDeclaration::isValidId($clock['id']));
        $this->assertSame('Hodiny', $clock['name:cs']);
        $this->assertSame('system', $clock['navSection']);
        $this->assertSame(ClockApi::class, $clock['api']);
        $this->assertInstanceOf(MiniAppApi::class, new ClockApi());
        $this->assertFalse($clock['adminOnly'] ?? false);
    }

    public function testComponentIsInTheFrontendRegistry(): void
    {
        $key = self::module()->miniApps[0]['component'];
        $registry = (string) file_get_contents(self::ROOT . '/frontend/src/miniApps/index.js');

        $this->assertMatchesRegularExpression(
            '/^\s*' . preg_quote($key, '/') . ':\s*\(\)\s*=>\s*import\(\'\.\/' . preg_quote($key, '/') . '\/[A-Za-z]+\.svelte\'\)/m',
            $registry,
            "komponenta '{$key}' musí mít řádek v registru frontendu",
        );
    }

    public function testInstallationsDoNotPullTheAddon(): void
    {
        $all = ModuleLoader::loadAllModules(new ModulePathResolver([self::MODULES]));
        $this->assertSame([], ModuleKindRules::violations($all));

        foreach (['install.base', 'install.hosting'] as $install) {
            $errors = [];
            $ids = array_map(static fn (ModuleDefinition $m): string => $m->id, ModuleResolver::resolve($all, [$install], $errors));
            $this->assertSame([], $errors, $install);
            $this->assertNotContains('dev.miniAppDemo', $ids, $install);

            // Zapnutý doplněk přinese jen sebe.
            $errors = [];
            $withAddon = array_map(static fn (ModuleDefinition $m): string => $m->id, ModuleResolver::resolve($all, [$install, 'dev.miniAppDemo'], $errors));
            $this->assertSame([], $errors, $install);
            $this->assertSame(['dev.miniAppDemo'], array_values(array_diff($withAddon, $ids)), $install);
        }
    }

    public function testCoreDoesNotNameTheAddon(): void
    {
        // Jádro, frontend ani jiné moduly doplněk nejmenují — frontend zná
        // jen klíč komponenty v registru, ne modul, který ji deklaruje.
        $roots = [self::ROOT . '/src', self::ROOT . '/frontend/src', self::ROOT . '/bin', self::ROOT . '/public/index.php', self::ROOT . '/tests/Fixtures'];
        foreach (glob(self::MODULES . '/*/*', GLOB_ONLYDIR) as $moduleDir) {
            if (realpath($moduleDir) !== realpath(self::MODULE)) {
                $roots[] = $moduleDir;
            }
        }

        $offenders = [];
        foreach ($roots as $root) {
            $files = is_file($root)
                ? [new \SplFileInfo($root)]
                : new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'js', 'svelte', 'jsonc', 'json', 'twig', ''], true)) {
                    continue;
                }
                $content = (string) file_get_contents($file->getPathname());
                if (preg_match('/dev[._]miniAppDemo|Dev\\\\+MiniAppDemo/', $content) === 1) {
                    $offenders[] = substr((string) realpath($file->getPathname()), strlen((string) realpath(self::ROOT)) + 1);
                }
            }
        }
        $this->assertSame([], $offenders);
    }

    public function testCoreTestsDoNotDependOnTheAddon(): void
    {
        // Testy jádra stojí na fixtuře tests/Fixtures/modules/test/miniApps.
        $offenders = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/tests/Unit', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = (string) realpath($file->getPathname());
            if (!$file->isFile() || $file->getExtension() !== 'php' || str_contains($path, '/tests/Unit/Module/Dev/')) {
                continue;
            }
            if (preg_match('/dev[._]miniAppDemo|Dev\\\\+MiniAppDemo/', (string) file_get_contents($path)) === 1) {
                $offenders[] = substr($path, strlen((string) realpath(self::ROOT)) + 1);
            }
        }
        $this->assertSame([], $offenders);
    }
}
