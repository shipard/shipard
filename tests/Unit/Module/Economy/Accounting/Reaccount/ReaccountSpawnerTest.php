<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Accounting\Reaccount;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountSpawner;

/**
 * Přeúčtování pravidla na pozadí (#197 U24): odpojený
 * `shpd-ds accounting-reaccount --rule=<id>` v adresáři zdroje dat. Místo
 * `shpd-ds` test pouští skript, který si argumenty zapíše.
 */
class ReaccountSpawnerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        if (trim((string) shell_exec('command -v setsid')) === '') {
            $this->markTestSkipped('setsid is not available');
        }
        $this->tmpDir = sys_get_temp_dir() . '/shpd-reaccount-spawner-' . uniqid();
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

    public function testSpawnsReaccountOfTheRuleInTheDataSourceDirectory(): void
    {
        $script = 'printf "%s\n" "$PWD" "$@" > "$0.args"';
        $spawner = new ReaccountSpawner($this->tmpDir . '/ds', ['sh', '-c', $script, $this->tmpDir . '/call'], $this->tmpDir . '/reaccount.log');

        $this->assertTrue($spawner->spawn(12));

        $file = $this->tmpDir . '/call.args';
        for ($i = 0; $i < 100 && !is_file($file); $i++) {
            usleep(20_000);
        }
        usleep(20_000);
        $this->assertSame(
            [realpath($this->tmpDir . '/ds'), 'accounting-reaccount', '--rule=12', '--no-ansi'],
            explode("\n", trim((string) file_get_contents($file))),
        );
    }

    public function testFailedSpawnIsReportedAndLogged(): void
    {
        $spawner = new ReaccountSpawner($this->tmpDir . '/missing', ['sh', '-c', 'true'], $this->tmpDir . '/reaccount.log');

        $this->assertFalse($spawner->spawn(12));
        $this->assertStringContainsString('accounting reaccount process could not be started', (string) file_get_contents($this->tmpDir . '/shipard.log'));
    }
}
