<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Module;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleDisableCheck;
use Shipard\Core\Module\ModuleDisableCheckRules;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;

/**
 * Pravidla kontrol před vypnutím z modulů (#178 D10, U4) — tvar deklarace
 * (`ModuleDefinition`), syntetické definice nad fixturovými třídami
 * (`tests/Fixtures/modules/test/disableChecks`) a skutečný strom `modules/`.
 */
class ModuleDisableCheckRulesTest extends TestCase
{
    private const WARNING = 'Shipard\\Module\\Test\\DisableChecks\\FixtureWarningCheck';
    private const BLOCKING = 'Shipard\\Module\\Test\\DisableChecks\\FixtureBlockingCheck';
    private const NOT_A_CHECK = 'Shipard\\Module\\Test\\DisableChecks\\NotACheck';
    private const NEEDS_ARGUMENTS = 'Shipard\\Module\\Test\\DisableChecks\\NeedsArgumentsCheck';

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

    /** @param list<string> $classes */
    private function module(string $id, array $classes): ModuleDefinition
    {
        return ModuleDefinition::fromArray([
            'id' => $id,
            'name' => $id,
            'disableChecks' => array_map(static fn (string $class): array => ['class' => $class], $classes),
        ]);
    }

    // ── tvar deklarace ──────────────────────────────────────────────────────

    public function testDeclarationIsParsedWithDefaultOrder(): void
    {
        $module = ModuleDefinition::fromArray([
            'id' => 'test.disableChecks',
            'name' => 'x',
            'disableChecks' => [
                ['class' => '\\' . self::WARNING],
                ['class' => self::BLOCKING, 'order' => 10],
            ],
        ]);

        $this->assertSame([
            ['class' => self::WARNING, 'order' => ModuleDefinition::DISABLE_CHECK_DEFAULT_ORDER],
            ['class' => self::BLOCKING, 'order' => 10],
        ], $module->disableChecks);
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'test.plain', 'name' => 'x'])->disableChecks);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidDeclarations(): array
    {
        return [
            'not a list' => [['class' => self::WARNING], 'disableChecks must be a JSON array'],
            'item not an object' => [[self::WARNING], 'disableChecks[0] must be an object'],
            'unknown key' => [[['class' => self::WARNING, 'severity' => 'block']], "disableChecks[0] has unknown key 'severity'"],
            'missing class' => [[['order' => 1]], 'disableChecks[0].class must be a non-empty class name'],
            'order not an integer' => [[['class' => self::WARNING, 'order' => '10']], 'disableChecks[0].order must be an integer'],
            'duplicate' => [[['class' => self::WARNING], ['class' => '\\' . self::WARNING]], "disableChecks lists '" . self::WARNING . "' twice"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidDeclarations')]
    public function testInvalidDeclarationFailsModuleLoading(mixed $declaration, string $expected): void
    {
        try {
            ModuleDefinition::fromArray(['id' => 'test.disableChecks', 'name' => 'x', 'disableChecks' => $declaration]);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("Module 'test.disableChecks': " . $expected, $e->getMessage());
        }
    }

    // ── pravidla nad třídami ────────────────────────────────────────────────

    public function testValidDeclarationHasNoViolations(): void
    {
        $this->assertSame([], ModuleDisableCheckRules::violations([
            $this->module('test.disableChecks', [self::WARNING, self::BLOCKING]),
            ModuleDefinition::fromArray(['id' => 'test.plain', 'name' => 'test.plain']),
        ]));
    }

    public function testFixtureTreeHasNoViolations(): void
    {
        $definitions = ModuleLoader::loadAllModules(
            new ModulePathResolver([dirname(__DIR__, 3) . '/Fixtures/modules']),
        );

        $this->assertSame([], ModuleDisableCheckRules::violations($definitions));
    }

    public function testMissingClassIsAViolation(): void
    {
        $class = 'Shipard\\Module\\Test\\DisableChecks\\NoSuchCheck';

        $this->assertSame(
            ["Module 'test.disableChecks': disableChecks class '{$class}' does not exist"],
            ModuleDisableCheckRules::violations([$this->module('test.disableChecks', [$class])]),
        );
    }

    public function testClassThatIsNotACheckIsAViolation(): void
    {
        $this->assertSame(
            ["Module 'test.disableChecks': disableChecks class '" . self::NOT_A_CHECK
                . "' does not implement " . ModuleDisableCheck::class],
            ModuleDisableCheckRules::violations([$this->module('test.disableChecks', [self::NOT_A_CHECK])]),
        );
    }

    public function testClassOfAnotherModuleIsAViolation(): void
    {
        // Modul hlídá jen svá data — třída jiného modulu (i závislosti) neprojde.
        $this->assertSame(
            ["Module 'test.other': disableChecks class '" . self::WARNING
                . "' is outside the module namespace Shipard\\Module\\Test\\Other\\"],
            ModuleDisableCheckRules::violations([$this->module('test.other', [self::WARNING])]),
        );
    }

    public function testConstructorWithRequiredArgumentsIsAViolation(): void
    {
        $this->assertSame(
            ["Module 'test.disableChecks': disableChecks class '" . self::NEEDS_ARGUMENTS
                . "' has a constructor with required arguments"],
            ModuleDisableCheckRules::violations([$this->module('test.disableChecks', [self::NEEDS_ARGUMENTS])]),
        );
    }

    public function testRealModuleTreeHasNoViolations(): void
    {
        $definitions = ModuleLoader::loadAllModules(new ModulePathResolver([self::mainModulesPath()]));
        $this->assertNotEmpty($definitions);

        $this->assertSame([], ModuleDisableCheckRules::violations($definitions));
    }

    public function testFirstAddonsDeclareTheirChecks(): void
    {
        // První odběratelé bodu rozšíření (U5) — kdyby deklarace zmizela,
        // doplněk by šel vypnout bez kontroly a nic by to neohlásilo.
        $declared = [];
        foreach (ModuleLoader::loadAllModules(new ModulePathResolver([self::mainModulesPath()])) as $definition) {
            if ($definition->disableChecks !== []) {
                $declared[] = $definition->id;
            }
        }

        $this->assertContains('economy.salesRegistration', $declared);
        $this->assertContains('facility.buildings', $declared);
    }
}
