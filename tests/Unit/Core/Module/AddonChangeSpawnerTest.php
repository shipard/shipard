<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Module;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\AddonChangeSpawner;

/**
 * Spuštění změny modulů na pozadí (#178 D4): odpojený `shpd-ds ds-module
 * <akce> <id> --change=<id>` v adresáři zdroje dat, výpis do logu. Místo
 * `shpd-ds` test pouští skript, který si argumenty a pracovní adresář zapíše.
 */
class AddonChangeSpawnerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        if (trim((string) shell_exec('command -v setsid')) === '') {
            $this->markTestSkipped('setsid is not available');
        }
        $this->tmpDir = sys_get_temp_dir() . '/shpd-addon-spawner-' . uniqid();
        mkdir($this->tmpDir . '/ds', 0755, true);
        ErrorLogger::resetForTesting();
        ErrorLogger::setLogPath($this->tmpDir . '/shipard.log');
    }

    protected function tearDown(): void
    {
        ErrorLogger::resetForTesting();
        if (!isset($this->tmpDir)) {
            return;
        }
        foreach (glob($this->tmpDir . '/{,ds/}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        @rmdir($this->tmpDir . '/ds');
        @rmdir($this->tmpDir);
    }

    private function waitFor(string $file): string
    {
        for ($i = 0; $i < 100 && !is_file($file); $i++) {
            usleep(20_000);
        }
        $this->assertFileExists($file);
        usleep(20_000);
        return (string) file_get_contents($file);
    }

    public function testSpawnsDsModuleWithTheChangeInTheDataSourceDirectory(): void
    {
        $script = 'printf "%s\n" "$PWD" "$@" > "$0.args"; echo "process output"';
        $spawner = new AddonChangeSpawner(
            $this->tmpDir . '/ds',
            ['sh', '-c', $script, $this->tmpDir . '/call'],
            $this->tmpDir . '/ds-module.log',
        );

        $this->assertTrue($spawner->spawn('disable', 'facility.buildings', 42));

        $this->assertSame(
            [realpath($this->tmpDir . '/ds'), 'ds-module', 'disable', 'facility.buildings', '--change=42', '--no-ansi'],
            explode("\n", trim($this->waitFor($this->tmpDir . '/call.args'))),
        );
        $this->assertSame("process output\n", $this->waitFor($this->tmpDir . '/ds-module.log'));
    }

    public function testFailedSpawnIsReportedAndLogged(): void
    {
        // Neexistující pracovní adresář — proces nejde spustit.
        $spawner = new AddonChangeSpawner($this->tmpDir . '/missing', ['sh', '-c', 'true'], $this->tmpDir . '/ds-module.log');

        $this->assertFalse($spawner->spawn('enable', 'facility.buildings', 7));

        $log = (string) file_get_contents($this->tmpDir . '/shipard.log');
        $this->assertStringContainsString('module change process could not be started', $log);
        $this->assertStringContainsString('"change":7', $log);
    }
}
