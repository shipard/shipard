<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Module;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Core\Module\ModuleDisableChecks;
use Shipard\Core\Module\ModuleDisableFinding;
use Shipard\Core\Module\ModulePathResolver;

/**
 * Běh kontrol před vypnutím modulu (#178 D10, U4): pořadí modulů a `order`,
 * víc modulů najednou, fail-closed při výjimce i výsledku mimo kontrakt,
 * otisk nálezů.
 */
class ModuleDisableChecksTest extends TestCase
{
    private const NS = 'Shipard\\Module\\Test\\DisableChecks\\';

    private string $logPath;

    protected function setUp(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([
            dirname(__DIR__, 4) . '/modules',
            dirname(__DIR__, 3) . '/Fixtures/modules',
        ]));
        ErrorLogger::resetForTesting();
        $this->logPath = sys_get_temp_dir() . '/shpd-disable-checks-' . uniqid() . '.log';
        ErrorLogger::setLogPath($this->logPath);
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 4) . '/modules']));
        ErrorLogger::resetForTesting();
        @unlink($this->logPath);
    }

    /** @param list<array{class: string, order?: int}> $checks */
    private function module(string $id, array $checks, array $extra = []): ModuleDefinition
    {
        return ModuleDefinition::fromArray(['id' => $id, 'name' => "Name of {$id}", 'disableChecks' => array_map(
            static fn (array $check): array => ['class' => self::NS . $check['class']] + array_diff_key($check, ['class' => 1]),
            $checks,
        )] + $extra);
    }

    private function context(string $language = 'en', ?ConfigRuntime $config = null): ModuleDisableCheckContext
    {
        return new ModuleDisableCheckContext(
            $this->createMock(DataSourceConnection::class),
            $this->createMock(DataSourceConfig::class),
            $config,
            $language,
        );
    }

    public function testNoModulesOrNoChecksMeansNoFindings(): void
    {
        $this->assertSame([], ModuleDisableChecks::run([], $this->context()));
        $this->assertSame([], ModuleDisableChecks::run(
            [ModuleDefinition::fromArray(['id' => 'test.plain', 'name' => 'x']), $this->module('test.clean', [['class' => 'FixtureCleanCheck']])],
            $this->context(),
        ));
    }

    public function testFindingsFollowModuleOrderThenCheckOrderAndCarryTheModule(): void
    {
        $findings = ModuleDisableChecks::run([
            // Modul, který zhasne jako závislost, je v pořadí resolveru první.
            $this->module('test.dependency', [['class' => 'FixtureWarningCheck']]),
            $this->module('test.addon', [
                ['class' => 'FixtureWarningCheck'],
                ['class' => 'FixtureBlockingCheck', 'order' => 10],
            ]),
        ], $this->context('cs'));

        $this->assertSame([
            ['severity' => 'warning', 'message' => 'Fixture warning (cs)', 'count' => 2, 'module' => 'test.dependency'],
            ['severity' => 'block', 'message' => 'Fixture block', 'count' => 5, 'module' => 'test.addon'],
            ['severity' => 'warning', 'message' => 'Fixture warning (cs)', 'count' => 2, 'module' => 'test.addon'],
        ], ModuleDisableChecks::toArrays($findings));
        $this->assertTrue(ModuleDisableChecks::hasBlock($findings));
        $this->assertFalse(ModuleDisableChecks::hasBlock([$findings[0], $findings[2]]));
        $this->assertFalse(ModuleDisableChecks::hasBlock([]));
    }

    public function testThrowingCheckIsABlockingFindingAndIsLogged(): void
    {
        $findings = ModuleDisableChecks::run([
            $this->module('test.addon', [
                ['class' => 'ThrowingCheck', 'order' => 1],
                ['class' => 'FixtureWarningCheck'],
            ]),
        ], $this->context());

        // Fail-closed: neznámý stav blokuje; ostatní kontroly modulu běží dál.
        $this->assertSame([
            ['severity' => 'block', 'message' => 'The check of add-on Name of test.addon could not be run.', 'count' => null, 'module' => 'test.addon'],
            ['severity' => 'warning', 'message' => 'Fixture warning (en)', 'count' => 2, 'module' => 'test.addon'],
        ], ModuleDisableChecks::toArrays($findings));

        $log = (string) file_get_contents($this->logPath);
        $this->assertStringContainsString('module disable check failed', $log);
        $this->assertStringContainsString('table is missing', $log);
        $this->assertStringContainsString('ThrowingCheck', $log);
    }

    public function testResultOutsideTheContractAndForeignClassAreBlockingFindings(): void
    {
        $findings = ModuleDisableChecks::run([
            $this->module('test.addon', [['class' => 'BadResultCheck'], ['class' => 'NotACheck', 'order' => 600]]),
        ], $this->context());

        $this->assertCount(2, $findings);
        foreach ($findings as $finding) {
            $this->assertTrue($finding->isBlock());
            $this->assertSame('test.addon', $finding->module);
            $this->assertStringContainsString('could not be run', $finding->message);
        }
    }

    public function testFailedCheckTextComesFromTheCatalogInTheContextLanguage(): void
    {
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(
            static fn (string $id): mixed => $id === ModuleDisableChecks::TEXTS_CFG_ITEM
                ? ['texts' => ['disableCheck.failed' => ['name' => 'Kontrolu doplňku {name} nešlo provést.']]]
                : null,
        );

        $findings = ModuleDisableChecks::run(
            [$this->module('test.addon', [['class' => 'ThrowingCheck']], ['name:cs' => 'Testovací doplněk'])],
            $this->context('cs', $config),
        );

        $this->assertSame('Kontrolu doplňku Testovací doplněk nešlo provést.', $findings[0]->message);
    }

    public function testCatalogFallbackMatchesTheCatalogFile(): void
    {
        // Anglický fallback v PHP = holé `name` katalogu, znak po znaku.
        $catalog = \Shipard\Core\Utils\JsoncParser::parseFile(dirname(__DIR__, 4) . '/modules/core/system/config/addonTexts.jsonc');
        $text = $catalog['texts']['disableCheck.failed'];

        $this->assertSame('The check of add-on {name} could not be run.', $text['name']);
        $this->assertSame($text['name'], $text['name:en']);
        $this->assertStringContainsString('{name}', $text['name:cs']);
    }

    public function testFingerprintChangesWithTheFindings(): void
    {
        $warning = ModuleDisableFinding::warning('Contracts: 3', 3)->forModule('test.addon');
        $same = ModuleDisableFinding::warning('Contracts: 3', 3)->forModule('test.addon');
        $otherCount = ModuleDisableFinding::warning('Contracts: 4', 4)->forModule('test.addon');
        $block = ModuleDisableFinding::block('Contracts: 3', 3)->forModule('test.addon');
        $otherModule = ModuleDisableFinding::warning('Contracts: 3', 3)->forModule('test.other');

        $print = ModuleDisableChecks::fingerprint([$warning]);
        $this->assertSame(64, strlen($print));
        $this->assertSame($print, ModuleDisableChecks::fingerprint([$same]));
        $this->assertNotSame($print, ModuleDisableChecks::fingerprint([$otherCount]));
        $this->assertNotSame($print, ModuleDisableChecks::fingerprint([$block]));
        $this->assertNotSame($print, ModuleDisableChecks::fingerprint([$otherModule]));
        $this->assertNotSame($print, ModuleDisableChecks::fingerprint([]));
        $this->assertNotSame($print, ModuleDisableChecks::fingerprint([$warning, $warning]));
        $this->assertSame(ModuleDisableChecks::fingerprint([]), ModuleDisableChecks::fingerprint([]));
    }
}
