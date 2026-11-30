<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Status;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Status\StatusItemRegistry;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;
use Shipard\Tests\Fixtures\Core\Status\StaticProvider;

/** Registr poskytovatelů z cfgItemu `core.status.providers`: instance, řazení, tolerance chybějící třídy. */
final class StatusItemRegistryTest extends TestCase
{
    private string $logPath;

    protected function setUp(): void
    {
        $this->logPath = sys_get_temp_dir() . '/shpd_status_registry_' . uniqid('', true) . '.log';
        ErrorLogger::resetForTesting();
        ErrorLogger::setLogPath($this->logPath);
    }

    protected function tearDown(): void
    {
        ErrorLogger::resetForTesting();
        if (is_file($this->logPath)) {
            unlink($this->logPath);
        }
    }

    public function testBuildsProvidersFromConfigSortedByOrderAndId(): void
    {
        $config = ConfigRuntimeFactory::fromItems([StatusItemRegistry::CFG_ITEM => [
            'z.late'  => ['order' => 20, 'class' => StaticProvider::class],
            'b.early' => ['order' => 10, 'class' => StaticProvider::class],
            'a.early' => ['order' => 10, 'class' => StaticProvider::class],
            'm.plain' => ['class' => StaticProvider::class],
        ]]);

        $entries = StatusItemRegistry::fromConfig($config)->entries();

        $this->assertSame(['a.early', 'b.early', 'z.late', 'm.plain'], array_column($entries, 'id'));
        $this->assertSame([10, 10, 20, 1000], array_column($entries, 'order'));
        $this->assertInstanceOf(StaticProvider::class, $entries[0]['provider']);
        $this->assertFileDoesNotExist($this->logPath);
    }

    public function testMissingOrForeignClassIsSkippedWithWarning(): void
    {
        $config = ConfigRuntimeFactory::fromItems([StatusItemRegistry::CFG_ITEM => [
            'gone'    => ['order' => 10, 'class' => 'Shipard\\Nope\\Missing'],
            'foreign' => ['order' => 10, 'class' => \stdClass::class],
            'ok'      => ['order' => 10, 'class' => StaticProvider::class],
        ]]);

        $entries = StatusItemRegistry::fromConfig($config)->entries();

        $this->assertSame(['ok'], array_column($entries, 'id'));
        $log = (string) file_get_contents($this->logPath);
        $this->assertStringContainsString('Status item provider class not found', $log);
        $this->assertStringContainsString('Status item provider does not implement StatusItemProvider', $log);
    }

    public function testWithoutCompiledConfigTheRegistryIsEmpty(): void
    {
        $this->assertSame([], StatusItemRegistry::fromConfig(null)->entries());
        $this->assertSame([], StatusItemRegistry::fromConfig(ConfigRuntimeFactory::fromItems([]))->entries());
        $this->assertFileDoesNotExist($this->logPath);
    }
}
