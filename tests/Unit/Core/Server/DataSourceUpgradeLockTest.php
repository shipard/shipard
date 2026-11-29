<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Server;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Server\DataSourceUpgradeLock;

/**
 * Zámek zdroje dat pro `ds-upgrade` a `ds-module` (#178 D5, U2): držení,
 * znovu vstupitelnost v procesu, cizí držitel (jiné otevření souboru i jiný
 * proces) a dotaz `isHeld()`, který soubor nezakládá.
 */
class DataSourceUpgradeLockTest extends TestCase
{
    private string $tmpDir;
    private string $runDir;
    private string $dsDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/shpd-upgrade-lock-' . uniqid();
        $this->runDir = $this->tmpDir . '/run';
        $this->dsDir = $this->tmpDir . '/data-sources/abcd-efgh-ijkl-mnop';
        mkdir($this->dsDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->runDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->runDir);
        @rmdir($this->dsDir);
        @rmdir(dirname($this->dsDir));
        @rmdir($this->tmpDir);
    }

    private function lock(): DataSourceUpgradeLock
    {
        return DataSourceUpgradeLock::forDataSource($this->dsDir, $this->runDir);
    }

    public function testPathIsPerDataSourceInTheRunDirectory(): void
    {
        $this->assertSame($this->runDir . '/ds-upgrade-abcd-efgh-ijkl-mnop.lock', $this->lock()->path());
        $this->assertSame(
            $this->runDir . '/ds-upgrade-abcd-efgh-ijkl-mnop.lock',
            DataSourceUpgradeLock::forDataSource($this->dsDir . '/', $this->runDir . '/')->path(),
        );
    }

    public function testAcquireCreatesRunDirectoryAndHoldsUntilRelease(): void
    {
        $lock = $this->lock();
        $this->assertFalse($lock->isHeld());
        $this->assertDirectoryDoesNotExist($this->runDir);

        $this->assertTrue($lock->tryAcquire());
        $this->assertFileExists($lock->path());
        $this->assertTrue($lock->isHeld());
        $this->assertTrue($lock->heldByThisProcess());

        $lock->release();
        $this->assertFalse($lock->isHeld());
        $this->assertFalse($lock->heldByThisProcess());
    }

    public function testIsReentrantWithinTheProcess(): void
    {
        $outer = $this->lock();
        $this->assertTrue($outer->tryAcquire());

        // Druhá instance nad stejným zdrojem dat (ds-module → ds-upgrade ve
        // stejném procesu) se nezablokuje sama na sobě.
        $inner = $this->lock();
        $this->assertTrue($inner->acquire(0));

        $inner->release();
        $this->assertTrue($outer->isHeld(), 'vnitřní uvolnění nesmí pustit zámek vnějšího držitele');
        $this->assertTrue($outer->heldByThisProcess());

        $outer->release();
        $this->assertFalse($outer->isHeld());
    }

    public function testReleaseWithoutAcquireIsHarmless(): void
    {
        $lock = $this->lock();
        $lock->release();
        $this->assertFalse($lock->isHeld());
        $this->assertFileDoesNotExist($lock->path());
    }

    public function testIsHeldDoesNotCreateTheFile(): void
    {
        $lock = $this->lock();
        $this->assertFalse($lock->isHeld());
        $this->assertFileDoesNotExist($lock->path());
        $this->assertDirectoryDoesNotExist($this->runDir);
    }

    public function testForeignHolderBlocksAndTimesOut(): void
    {
        // Jiné otevření téhož souboru = jiný držitel (flock patří otevření).
        mkdir($this->runDir, 0755, true);
        $foreign = fopen($this->lock()->path(), 'c');
        $this->assertNotFalse($foreign);
        $this->assertTrue(flock($foreign, LOCK_EX | LOCK_NB));

        $lock = $this->lock();
        $this->assertTrue($lock->isHeld());
        $this->assertFalse($lock->heldByThisProcess());
        $this->assertFalse($lock->tryAcquire());

        $waited = 0;
        $startedAt = microtime(true);
        $this->assertFalse($lock->acquire(1, static function () use (&$waited): void {
            $waited++;
        }, 0.05));
        $this->assertGreaterThanOrEqual(0.9, microtime(true) - $startedAt);
        $this->assertSame(1, $waited, 'oznámení o čekání jen jednou');

        flock($foreign, LOCK_UN);
        fclose($foreign);

        $this->assertFalse($lock->isHeld());
        $this->assertTrue($lock->tryAcquire());
        $lock->release();
    }

    public function testTwoQuestionsDoNotSeeEachOther(): void
    {
        // Tazatel bere sdílený zámek — souběžný dotaz (cron, čtení stránky)
        // nesmí vypadat jako běžící upgrade.
        mkdir($this->runDir, 0755, true);
        $asking = fopen($this->lock()->path(), 'c');
        $this->assertNotFalse($asking);
        $this->assertTrue(flock($asking, LOCK_SH | LOCK_NB));

        $this->assertFalse($this->lock()->isHeld());

        flock($asking, LOCK_UN);
        fclose($asking);
    }

    public function testLockHeldByAnotherProcess(): void
    {
        mkdir($this->runDir, 0755, true);
        $path = $this->lock()->path();

        $script = '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "locked\n"; fgets(STDIN);';
        $process = proc_open(
            [PHP_BINARY, '-r', $script, $path],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        try {
            $this->assertSame("locked\n", fgets($pipes[1]));

            $lock = $this->lock();
            $this->assertTrue($lock->isHeld());
            $this->assertFalse($lock->tryAcquire());
        } finally {
            fwrite($pipes[0], "\n");
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($process);
        }

        $lock = $this->lock();
        $this->assertFalse($lock->isHeld());
        $this->assertTrue($lock->tryAcquire());
        $lock->release();
    }

    public function testChildProcessDoesNotInheritTheLock(): void
    {
        // Zámek se otevírá close-on-exec: potomek spuštěný z držitele
        // (odpojený ds-module z requestu) ho nesmí držet dál za rodiče.
        // (Uvolnění přes LOCK_UN by zděděný zámek pustilo taky — rozdíl je
        // vidět, když držitel spadne; proto se test dívá přímo na otevřené
        // soubory potomka.)
        if (!is_dir('/proc/self/fd')) {
            $this->markTestSkipped('needs /proc/self/fd');
        }
        $lock = $this->lock();
        $this->assertTrue($lock->tryAcquire());

        $script = 'foreach (glob("/proc/self/fd/*") as $fd) { if (@readlink($fd) === $argv[1]) { echo "inherited"; } }';
        $process = proc_open(
            [PHP_BINARY, '-r', $script, (string) realpath($lock->path())],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        try {
            $this->assertSame('', stream_get_contents($pipes[1]), 'potomek nesmí mít soubor zámku otevřený');
        } finally {
            fclose($pipes[1]);
            proc_close($process);
            $lock->release();
        }
    }

    public function testUnopenableLockFileIsAnError(): void
    {
        // Místo adresáře běhu soubor — zámek nejde založit, bez zámku se neběží.
        file_put_contents($this->tmpDir . '/blocked', '');
        $lock = DataSourceUpgradeLock::forDataSource($this->dsDir, $this->tmpDir . '/blocked');

        try {
            $lock->tryAcquire();
            $this->fail('expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('run directory', $e->getMessage());
        } finally {
            unlink($this->tmpDir . '/blocked');
        }
        $this->assertFalse($lock->isHeld());
    }
}
