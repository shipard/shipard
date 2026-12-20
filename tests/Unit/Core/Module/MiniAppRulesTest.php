<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Module;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\MiniAppRules;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;

/**
 * Pravidla miniaplikací z modulů (#184 U2, U3) — na syntetických definicích
 * nad fixturovými třídami (`tests/Fixtures/modules/test/miniApps`) a nad
 * skutečným stromem `modules/`.
 */
final class MiniAppRulesTest extends TestCase
{
    private const NS = 'Shipard\\Module\\Test\\MiniApps\\';

    private static function mainModulesPath(): string
    {
        return dirname(__DIR__, 4) . '/modules';
    }

    protected function setUp(): void
    {
        // Fixturové třídy leží ve vlastním kořeni modulů.
        ModuleClassLoader::register(new ModulePathResolver([
            self::mainModulesPath(),
            dirname(__DIR__, 3) . '/Fixtures/modules',
        ]));
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([self::mainModulesPath()]));
    }

    /** @param list<array<string, mixed>> $apps */
    private static function module(string $id, array $apps, array $extra = []): ModuleDefinition
    {
        return ModuleDefinition::fromArray(['id' => $id, 'name' => $id, 'miniApps' => $apps] + $extra);
    }

    /** @param array<string, mixed> $extra */
    private static function app(string $id, array $extra = []): array
    {
        return ['id' => $id, 'name' => 'App', 'component' => 'demo'] + $extra;
    }

    public function testValidDeclarationsHaveNoViolations(): void
    {
        $this->assertSame([], MiniAppRules::violations([
            self::module('test.miniApps', [
                self::app('clock', ['api' => self::NS . 'DemoApi', 'navSection' => 'system']),
                self::app('till', ['navSection' => '_top']),
                self::app('deviceOnly'),
            ]),
            self::module(
                'facility.core',
                [self::app('rooms', ['navSection' => 'facility'])],
                ['navSections' => [['id' => 'facility', 'name' => 'Facility', 'order' => 37]]],
            ),
        ], ['system']));
    }

    public function testIdShapeIsAViolation(): void
    {
        foreach (['Clock', 'cash-desk', 'cash_desk', 'dev.clock', '2go'] as $id) {
            $this->assertSame(
                ["Module 'test.miniApps': miniApps[0] id '{$id}' must match [a-z][a-zA-Z0-9]*"],
                MiniAppRules::violations([self::module('test.miniApps', [self::app($id)])]),
            );
        }
    }

    public function testReservedIdIsAViolation(): void
    {
        $this->assertSame(
            [
                "Module 'test.miniApps': miniApps[0] id 'assets' is reserved",
                "Module 'test.miniApps': miniApps[1] id 'icons' is reserved",
            ],
            MiniAppRules::violations([self::module('test.miniApps', [self::app('assets'), self::app('icons')])]),
        );
    }

    public function testSameIdInTwoModulesIsAViolation(): void
    {
        $this->assertSame(
            ["Module 'test.other': miniApps[0] id 'clock' is already declared by module 'dev.miniAppDemo'"],
            MiniAppRules::violations([
                self::module('test.other', [self::app('clock')]),
                self::module('dev.miniAppDemo', [self::app('clock')]),
            ]),
        );
    }

    public function testUnknownNavSectionIsAViolation(): void
    {
        $this->assertSame(
            ["Module 'test.miniApps': miniApps[0] navSection 'nowhere' is not a navigation section"],
            MiniAppRules::violations([self::module('test.miniApps', [self::app('clock', ['navSection' => 'nowhere'])])], ['system']),
        );
    }

    public function testApiClassProblemsAreViolations(): void
    {
        $violations = MiniAppRules::violations([self::module('test.miniApps', [
            self::app('missing', ['api' => self::NS . 'MissingApi']),
            self::app('foreign', ['api' => self::NS . 'NotAnApi']),
            self::app('arguments', ['api' => self::NS . 'NeedsArgumentsApi']),
            self::app('elsewhere', ['api' => 'Shipard\\Module\\Test\\Pages\\DemoPage']),
        ])]);

        $this->assertCount(4, $violations);
        $this->assertStringContainsString("miniApps[0] api class '" . self::NS . "MissingApi' does not exist", $violations[0]);
        $this->assertStringContainsString('does not implement Shipard\\Core\\MiniApp\\MiniAppApi', $violations[1]);
        $this->assertStringContainsString('has a constructor with required arguments', $violations[2]);
        $this->assertStringContainsString('is outside the module namespace ' . self::NS, $violations[3]);
    }

    public function testRealModuleTreeHasNoViolations(): void
    {
        $definitions = array_values(ModuleLoader::loadAllModules(new ModulePathResolver([self::mainModulesPath()])));

        $sections = JsoncParser::parseFile(self::mainModulesPath() . '/install/base/config/navSections.jsonc');
        $sectionIds = array_map(static fn (array $section): string => (string) $section['id'], $sections['sections']);
        $this->assertContains('system', $sectionIds);

        $this->assertSame([], MiniAppRules::violations($definitions, $sectionIds));
    }
}
