<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\DataSource;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveFinding;
use Shipard\Core\DataSource\GoLiveHandlers;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Test\GoLiveHandlers\FixtureInfoHandler;

/**
 * Běh handlerů přechodu do ostrého provozu (#56 D13, U12): pořadí modulů
 * a `order`, obě fáze, fail-closed při výjimce i výsledku mimo kontrakt.
 */
class GoLiveHandlersTest extends TestCase
{
    private const NS = 'Shipard\\Module\\Test\\GoLiveHandlers\\';

    private string $logPath;

    protected function setUp(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([
            dirname(__DIR__, 4) . '/modules',
            dirname(__DIR__, 3) . '/Fixtures/modules',
        ]));
        ErrorLogger::resetForTesting();
        $this->logPath = sys_get_temp_dir() . '/shpd-go-live-' . uniqid() . '.log';
        ErrorLogger::setLogPath($this->logPath);
        FixtureInfoHandler::$calls = [];
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 4) . '/modules']));
        ErrorLogger::resetForTesting();
        @unlink($this->logPath);
    }

    /** @param list<array{class: string, order?: int}> $handlers */
    private function module(string $id, array $handlers): ModuleDefinition
    {
        return ModuleDefinition::fromArray([
            'id' => $id,
            'name' => "Name of {$id}",
            'name:cs' => "Jméno {$id}",
            'goLiveHandlers' => array_map(
                static fn (array $handler): array => ['class' => self::NS . $handler['class']] + array_diff_key($handler, ['class' => 1]),
                $handlers,
            ),
        ]);
    }

    private function context(
        OperatingMode $from = OperatingMode::Conversion,
        string $language = 'en',
        ?ConfigRuntime $config = null,
        bool $empty = false,
    ): GoLiveContext {
        $dsConfig = $this->createMock(DataSourceConfig::class);
        $dsConfig->method('operatingMode')->willReturn($from);
        return new GoLiveContext(
            $this->createMock(DataSourceConnection::class),
            $dsConfig,
            $config,
            $language,
            $empty,
            new \DateTimeImmutable('2027-01-04 10:00:00'),
        );
    }

    /** Katalog jádra, jak ho dá kompilace v češtině. */
    private function czechConfig(): ConfigRuntime
    {
        $catalog = ConfigLocalizer::localize(
            JsoncParser::parseFile(dirname(__DIR__, 4) . '/modules/core/system/config/goLiveTexts.jsonc'),
            'cs',
        );
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(
            static fn (string $id): mixed => $id === GoLiveHandlers::TEXTS_CFG_ITEM ? $catalog : null,
        );
        return $config;
    }

    public function testNoModulesOrNoHandlersMeansNoFindings(): void
    {
        $this->assertSame([], GoLiveHandlers::check([], $this->context()));
        $modules = [
            ModuleDefinition::fromArray(['id' => 'test.plain', 'name' => 'x']),
            $this->module('test.clean', [['class' => 'FixtureCleanHandler']]),
        ];
        $this->assertSame([], GoLiveHandlers::check($modules, $this->context()));
        $this->assertSame([], GoLiveHandlers::finishPrevious($modules, $this->context()));
    }

    public function testCheckFindingsFollowModuleOrderThenHandlerOrderAndCarryTheModule(): void
    {
        $findings = GoLiveHandlers::check([
            $this->module('test.dependency', [['class' => 'FixtureInfoHandler']]),
            $this->module('test.addon', [
                ['class' => 'FixtureInfoHandler'],
                ['class' => 'FixtureBlockingHandler', 'order' => 10],
            ]),
        ], $this->context(language: 'cs'));

        $this->assertSame([
            ['severity' => 'info', 'message' => 'Fixture info (cs)', 'count' => 2, 'module' => 'test.dependency'],
            ['severity' => 'warning', 'message' => 'Fixture warning', 'count' => null, 'module' => 'test.dependency'],
            ['severity' => 'block', 'message' => 'Fixture block', 'count' => 5, 'module' => 'test.addon'],
            ['severity' => 'info', 'message' => 'Fixture info (cs)', 'count' => 2, 'module' => 'test.addon'],
            ['severity' => 'warning', 'message' => 'Fixture warning', 'count' => null, 'module' => 'test.addon'],
        ], GoLiveHandlers::toArrays($findings));
        $this->assertTrue(GoLiveHandlers::hasBlock($findings));
    }

    public function testInfoAndWarningAreNotABlock(): void
    {
        $findings = GoLiveHandlers::check([$this->module('test.addon', [['class' => 'FixtureInfoHandler']])], $this->context());

        $this->assertCount(2, $findings);
        $this->assertFalse(GoLiveHandlers::hasBlock($findings));
        $this->assertFalse(GoLiveFinding::info('x')->isBlock());
        $this->assertFalse(GoLiveFinding::warning('x')->isBlock());
        $this->assertTrue(GoLiveFinding::block('x')->isBlock());
    }

    public function testEachPhaseCallsItsOwnMethodWithTheContext(): void
    {
        $modules = [$this->module('test.addon', [['class' => 'FixtureInfoHandler'], ['class' => 'FixtureBlockingHandler', 'order' => 10]])];

        GoLiveHandlers::check($modules, $this->context(OperatingMode::Trial, empty: true));
        $left = GoLiveHandlers::finishPrevious($modules, $this->context(OperatingMode::Conversion));

        $this->assertSame(['check:trial:empty', 'finish:conversion'], FixtureInfoHandler::$calls);
        // Co starému režimu zůstalo, je blok s modulem.
        $this->assertSame(
            [['severity' => 'block', 'message' => 'Fixture leftover', 'count' => 1, 'module' => 'test.addon']],
            GoLiveHandlers::toArrays($left),
        );
    }

    public function testContextSaysWhichModeEnds(): void
    {
        $this->assertTrue($this->context(OperatingMode::Conversion)->fromConversion());
        $this->assertFalse($this->context(OperatingMode::Trial)->fromConversion());
        $this->assertSame(OperatingMode::Trial, $this->context(OperatingMode::Trial)->from());
    }

    /** @return array<string, array{string, string}> */
    public static function brokenHandlers(): array
    {
        return [
            'exception' => ['ThrowingHandler', 'fixture check blew up'],
            'result out of contract' => ['BadResultHandler', 'returned something else than'],
            'not a handler' => ['NotAHandler', 'does not implement'],
            'cannot be created' => ['NeedsArgumentsHandler', 'Too few arguments'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenHandlers')]
    public function testBrokenHandlerIsABlockingFindingAndTheOthersStillRun(string $class, string $logged): void
    {
        $findings = GoLiveHandlers::check([
            $this->module('test.broken', [['class' => $class]]),
            $this->module('test.addon', [['class' => 'FixtureInfoHandler']]),
        ], $this->context());

        $this->assertSame(
            ['severity' => 'block', 'message' => 'The go-live check of module Name of test.broken could not be run.', 'count' => null, 'module' => 'test.broken'],
            $findings[0]->toArray(),
        );
        // Jeden rozbitý modul ostatním nezabrání říct své.
        $this->assertSame('test.addon', $findings[1]->module);
        $this->assertTrue(GoLiveHandlers::hasBlock($findings));

        $log = (string) file_get_contents($this->logPath);
        $this->assertStringContainsString('go-live handler failed', $log);
        $this->assertStringContainsString($logged, $log);
        $this->assertStringContainsString('test.broken', $log);
    }

    public function testFailureWhileFinishingIsABlockAndTheOthersStillFinish(): void
    {
        $findings = GoLiveHandlers::finishPrevious([
            $this->module('test.broken', [['class' => 'ThrowingHandler']]),
            $this->module('test.addon', [['class' => 'FixtureInfoHandler']]),
        ], $this->context());

        $this->assertSame([[
            'severity' => 'block',
            'message' => 'Module Name of test.broken could not close what belongs to the mode that ends.',
            'count' => null,
            'module' => 'test.broken',
        ]], GoLiveHandlers::toArrays($findings));
        // Fronta dalšího modulu se uzavřela, i když první spadl.
        $this->assertSame(['finish:conversion'], FixtureInfoHandler::$calls);
        $this->assertStringContainsString('fixture finish blew up', (string) file_get_contents($this->logPath));
    }

    public function testFailureTextsComeFromTheCoreCatalogInTheContextLanguage(): void
    {
        $modules = [$this->module('test.broken', [['class' => 'ThrowingHandler']])];
        $context = $this->context(language: 'cs', config: $this->czechConfig());

        $this->assertSame(
            'Kontrolu modulu Jméno test.broken před přechodem do ostrého provozu nešlo provést.',
            GoLiveHandlers::check($modules, $context)[0]->message,
        );
        $this->assertSame(
            'Modul Jméno test.broken nedokázal uzavřít, co patří režimu, který končí.',
            GoLiveHandlers::finishPrevious($modules, $context)[0]->message,
        );
    }
}
