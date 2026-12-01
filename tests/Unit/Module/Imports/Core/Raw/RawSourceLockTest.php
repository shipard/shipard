<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Raw;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Process\CapturedProcess;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawSourceLock;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Tests\Fixtures\Module\Imports\Core\RawPackageBuilder;

/**
 * Zámek zdroje převodu (#185 task U8): znovu vstupitelný v rámci procesu,
 * výlučný a neblokující vůči jinému procesu.
 */
class RawSourceLockTest extends TestCase
{
    private string $dsDir;
    private string $lockFile;
    private string $reference;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd_rawlock_' . bin2hex(random_bytes(6));
        mkdir($this->dsDir . '/config', 0750, true);
        $this->reference = $this->dsDir . '/config/main.json';
        file_put_contents($this->reference, '{}');

        $paths = new RawPaths($this->dsDir);
        $code = SourceCode::fromParts('testSystem', '11111111111111');
        $paths->ensure($code);
        $this->lockFile = $paths->lockFile($code);
    }

    protected function tearDown(): void
    {
        RawPackageBuilder::removeDir($this->dsDir);
    }

    private function lock(?string $path = null): RawSourceLock
    {
        return new RawSourceLock($path ?? $this->lockFile, $this->reference);
    }

    /** Zkusí zámek vzít z jiného procesu: 0 = vzal ho, 3 = odmítnut. */
    private function tryFromAnotherProcess(): ?int
    {
        $script = 'require ' . var_export(dirname(__DIR__, 6) . '/tests/bootstrap.php', true) . ';'
            . '$lock = new ' . RawSourceLock::class . '($argv[1], $argv[2]);'
            . 'exit($lock->tryAcquire() ? 0 : 3);';
        return CapturedProcess::run([PHP_BINARY, '-r', $script, '--', $this->lockFile, $this->reference], null, 30.0)['exitCode'];
    }

    public function testLockIsReentrantWithinTheProcess(): void
    {
        $outer = $this->lock();
        $inner = $this->lock();

        $this->assertFalse($outer->heldByThisProcess());
        $this->assertTrue($outer->tryAcquire());
        // Druhá instance téhož procesu (načtení uvnitř raw-fetch) projde.
        $this->assertTrue($inner->tryAcquire());
        $this->assertTrue($inner->heldByThisProcess());

        // Vnitřní uvolnění zámek nepustí — drží ho dál vnější držitel.
        $inner->release();
        $this->assertTrue($outer->heldByThisProcess());
        $this->assertSame(3, $this->tryFromAnotherProcess());

        $outer->release();
        $this->assertFalse($outer->heldByThisProcess());
        $this->assertSame(0, $this->tryFromAnotherProcess());
    }

    public function testEveryAcquisitionNeedsItsRelease(): void
    {
        $lock = $this->lock();
        $this->assertTrue($lock->tryAcquire());
        $this->assertTrue($lock->tryAcquire());

        $lock->release();
        $this->assertTrue($lock->heldByThisProcess());
        $lock->release();
        $this->assertFalse($lock->heldByThisProcess());
        // Uvolnění navíc nic nerozbije ani nepustí cizí zámek.
        $lock->release();

        $other = $this->lock();
        $this->assertTrue($other->tryAcquire());
        $lock->release();
        $this->assertTrue($other->heldByThisProcess());
        $other->release();
    }

    public function testAnotherSpellingOfThePathIsTheSameLock(): void
    {
        $first = $this->lock();
        $second = $this->lock(dirname($this->lockFile) . '/../' . basename(dirname($this->lockFile)) . '/.lock');

        $this->assertTrue($first->tryAcquire());
        $this->assertTrue($second->tryAcquire());
        $second->release();
        $this->assertTrue($first->heldByThisProcess());
        $first->release();
        $this->assertFalse($second->heldByThisProcess());
    }

    public function testLockHeldByAnotherOpenFileIsRefusedWithoutWaiting(): void
    {
        // Cizí otevření souboru = jiný držitel (zámek patří otevření, ne procesu).
        $held = fopen($this->lockFile, 'c');
        $this->assertNotFalse($held);
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));

        $lock = $this->lock();
        $started = microtime(true);
        $this->assertFalse($lock->tryAcquire());
        $this->assertLessThan(1.0, microtime(true) - $started);
        $this->assertFalse($lock->heldByThisProcess());

        flock($held, LOCK_UN);
        fclose($held);
        $this->assertTrue($lock->tryAcquire());
        $lock->release();
    }

    public function testProbeTellsWhetherAnyoneHoldsTheLock(): void
    {
        // Soubor zámku ještě není — nikdo ho nevzal a sonda ho nezaloží.
        $this->assertFileDoesNotExist($this->lockFile);
        $this->assertFalse(RawSourceLock::isHeldAt($this->lockFile));
        $this->assertFileDoesNotExist($this->lockFile);

        // Držený tímto procesem — i jiným zápisem téže cesty.
        $lock = $this->lock();
        $this->assertTrue($lock->tryAcquire());
        $this->assertTrue(RawSourceLock::isHeldAt($this->lockFile));
        $this->assertTrue(RawSourceLock::isHeldAt(dirname($this->lockFile) . '/../' . basename(dirname($this->lockFile)) . '/.lock'));
        $lock->release();
        $this->assertFalse(RawSourceLock::isHeldAt($this->lockFile));

        // Držený cizím otevřením souboru (jiný proces).
        $held = fopen($this->lockFile, 'c');
        $this->assertNotFalse($held);
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));
        $this->assertTrue(RawSourceLock::isHeldAt($this->lockFile));
        flock($held, LOCK_UN);
        fclose($held);
        $this->assertFalse(RawSourceLock::isHeldAt($this->lockFile));

        // Sonda zámek nedrží — po ní ho jde vzít.
        $this->assertSame(0, $this->tryFromAnotherProcess());
    }

    public function testDestructorReleasesWhatTheInstanceHolds(): void
    {
        $lock = $this->lock();
        $this->assertTrue($lock->tryAcquire());
        $this->assertTrue($lock->tryAcquire());
        unset($lock);

        $this->assertFalse($this->lock()->heldByThisProcess());
        $this->assertSame(0, $this->tryFromAnotherProcess());
    }

    public function testMissingDirectoryIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot open lock file');
        $this->lock($this->dsDir . '/raw/missing-1/.lock')->tryAcquire();
    }
}
