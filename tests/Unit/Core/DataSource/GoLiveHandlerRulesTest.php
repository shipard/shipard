<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\DataSource;

use PHPUnit\Framework\TestCase;
use Shipard\Core\DataSource\GoLiveHandler;
use Shipard\Core\DataSource\GoLiveHandlerRules;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;

/**
 * Pravidla handlerů přechodu do ostrého provozu z modulů (#56 D13, U12) —
 * tvar deklarace (`ModuleDefinition`), syntetické definice nad fixturovými
 * třídami (`tests/Fixtures/modules/test/goLiveHandlers`) a skutečný strom
 * `modules/`.
 */
class GoLiveHandlerRulesTest extends TestCase
{
    private const INFO = 'Shipard\\Module\\Test\\GoLiveHandlers\\FixtureInfoHandler';
    private const BLOCKING = 'Shipard\\Module\\Test\\GoLiveHandlers\\FixtureBlockingHandler';
    private const NOT_A_HANDLER = 'Shipard\\Module\\Test\\GoLiveHandlers\\NotAHandler';
    private const NEEDS_ARGUMENTS = 'Shipard\\Module\\Test\\GoLiveHandlers\\NeedsArgumentsHandler';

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
            'goLiveHandlers' => array_map(static fn (string $class): array => ['class' => $class], $classes),
        ]);
    }

    // ── tvar deklarace ──────────────────────────────────────────────────────

    public function testDeclarationIsParsedWithDefaultOrder(): void
    {
        $module = ModuleDefinition::fromArray([
            'id' => 'test.goLiveHandlers',
            'name' => 'x',
            'goLiveHandlers' => [
                ['class' => '\\' . self::INFO],
                ['class' => self::BLOCKING, 'order' => 10],
            ],
        ]);

        $this->assertSame([
            ['class' => self::INFO, 'order' => ModuleDefinition::GO_LIVE_HANDLER_DEFAULT_ORDER],
            ['class' => self::BLOCKING, 'order' => 10],
        ], $module->goLiveHandlers);
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'test.plain', 'name' => 'x'])->goLiveHandlers);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidDeclarations(): array
    {
        return [
            'not a list' => [['class' => self::INFO], 'goLiveHandlers must be a JSON array'],
            'item not an object' => [[self::INFO], 'goLiveHandlers[0] must be an object'],
            'unknown key' => [[['class' => self::INFO, 'phase' => 'check']], "goLiveHandlers[0] has unknown key 'phase'"],
            'missing class' => [[['order' => 1]], 'goLiveHandlers[0].class must be a non-empty class name'],
            'order not an integer' => [[['class' => self::INFO, 'order' => '10']], 'goLiveHandlers[0].order must be an integer'],
            'duplicate' => [[['class' => self::INFO], ['class' => '\\' . self::INFO]], "goLiveHandlers lists '" . self::INFO . "' twice"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidDeclarations')]
    public function testInvalidDeclarationFailsModuleLoading(mixed $declaration, string $expected): void
    {
        try {
            ModuleDefinition::fromArray(['id' => 'test.goLiveHandlers', 'name' => 'x', 'goLiveHandlers' => $declaration]);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("Module 'test.goLiveHandlers': " . $expected, $e->getMessage());
        }
    }

    // ── pravidla nad třídami ────────────────────────────────────────────────

    public function testValidDeclarationHasNoViolations(): void
    {
        $this->assertSame([], GoLiveHandlerRules::violations([
            $this->module('test.goLiveHandlers', [self::INFO, self::BLOCKING]),
            ModuleDefinition::fromArray(['id' => 'test.plain', 'name' => 'test.plain']),
        ]));
    }

    public function testFixtureTreeHasNoViolations(): void
    {
        $definitions = ModuleLoader::loadAllModules(
            new ModulePathResolver([dirname(__DIR__, 3) . '/Fixtures/modules']),
        );

        $this->assertSame([], GoLiveHandlerRules::violations($definitions));
    }

    public function testMissingClassIsAViolation(): void
    {
        $class = 'Shipard\\Module\\Test\\GoLiveHandlers\\NoSuchHandler';

        $this->assertSame(
            ["Module 'test.goLiveHandlers': goLiveHandlers class '{$class}' does not exist"],
            GoLiveHandlerRules::violations([$this->module('test.goLiveHandlers', [$class])]),
        );
    }

    public function testClassThatIsNotAHandlerIsAViolation(): void
    {
        $this->assertSame(
            ["Module 'test.goLiveHandlers': goLiveHandlers class '" . self::NOT_A_HANDLER
                . "' does not implement " . GoLiveHandler::class],
            GoLiveHandlerRules::violations([$this->module('test.goLiveHandlers', [self::NOT_A_HANDLER])]),
        );
    }

    public function testClassOfAnotherModuleIsAViolation(): void
    {
        // Modul uzavírá jen svá data — třída jiného modulu (i závislosti) neprojde.
        $this->assertSame(
            ["Module 'test.other': goLiveHandlers class '" . self::INFO
                . "' is outside the module namespace Shipard\\Module\\Test\\Other\\"],
            GoLiveHandlerRules::violations([$this->module('test.other', [self::INFO])]),
        );
    }

    public function testConstructorWithRequiredArgumentsIsAViolation(): void
    {
        $this->assertSame(
            ["Module 'test.goLiveHandlers': goLiveHandlers class '" . self::NEEDS_ARGUMENTS
                . "' has a constructor with required arguments"],
            GoLiveHandlerRules::violations([$this->module('test.goLiveHandlers', [self::NEEDS_ARGUMENTS])]),
        );
    }

    public function testRealModuleTreeHasNoViolations(): void
    {
        $definitions = ModuleLoader::loadAllModules(new ModulePathResolver([self::mainModulesPath()]));
        $this->assertNotEmpty($definitions);

        $this->assertSame([], GoLiveHandlerRules::violations($definitions));
    }

    public function testModulesWithQueuesAndJobsDeclareTheirHandlers(): void
    {
        // První odběratelé bodu rozšíření (tabulka U12) — kdyby deklarace
        // zmizela, fronta z převodu by změnu režimu přečkala a nic by to
        // neohlásilo.
        $declared = [];
        foreach (ModuleLoader::loadAllModules(new ModulePathResolver([self::mainModulesPath()])) as $definition) {
            if ($definition->goLiveHandlers !== []) {
                $declared[] = $definition->id;
            }
        }
        sort($declared);

        $this->assertSame(
            ['core.mailOutbound', 'economy.periodicInvoicing', 'economy.salesRegistration', 'imports.core'],
            $declared,
        );
    }
}
