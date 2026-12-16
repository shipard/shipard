<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Server;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Server\HostingIdentitiesMarker;
use Shipard\Tests\Fixtures\Core\Server\RecordingFileOwnership;

/**
 * Značka změny identit pro agenta hostingu (#44 D12).
 */
class HostingIdentitiesMarkerTest extends TestCase
{
    private string $dsDir;

    protected function setUp(): void
    {
        $this->dsDir = sys_get_temp_dir() . '/shpd_marker_test_' . uniqid();
        mkdir($this->dsDir . '/config', 0755, true);
        file_put_contents($this->dsDir . '/config/main.json', '{}');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dsDir));
    }

    public function testPathLivesInThePrivateTmpDirectory(): void
    {
        $this->assertSame(
            $this->dsDir . '/tmp/hosting-identities.changed',
            (new HostingIdentitiesMarker($this->dsDir . '/'))->path(),
        );
    }

    public function testTouchCreatesDirectoryAndEmptyFile(): void
    {
        $marker = new HostingIdentitiesMarker($this->dsDir);
        $this->assertFalse($marker->exists());
        $this->assertNull($marker->modifiedAt());

        $marker->touch();

        $this->assertTrue($marker->exists());
        $this->assertSame(0, filesize($marker->path()));
        $this->assertSame(0700, fileperms($this->dsDir . '/tmp') & 0777);
        $this->assertSame(0600, fileperms($marker->path()) & 0777);
    }

    public function testNewDirectoryAndFileTakeTheOwnerOfTheDataSource(): void
    {
        // Běh pod rootem: značka musí patřit zdroji dat, jinak ji PHP-FPM
        // příště neposune.
        $ownership = new RecordingFileOwnership();
        $ownership->owners[$this->dsDir . '/config/main.json'] = ['uid' => 4321, 'gid' => 8765];
        $marker = new HostingIdentitiesMarker($this->dsDir, $ownership);

        $marker->touch();

        $this->assertSame([
            ['chown', $this->dsDir . '/tmp', 4321],
            ['chgrp', $this->dsDir . '/tmp', 8765],
            ['chown', $marker->path(), 4321],
            ['chgrp', $marker->path(), 8765],
        ], $ownership->calls);

        // Existující značku další změna jen posune — vlastníka už neřeší.
        $ownership->calls = [];
        $marker->touch();
        $this->assertSame([], $ownership->calls);
    }

    public function testOwnerFailureIsAnError(): void
    {
        $ownership = new RecordingFileOwnership();
        $ownership->owners[$this->dsDir . '/config/main.json'] = ['uid' => 4321, 'gid' => 8765];
        $ownership->chownResult = false;

        $this->expectException(\RuntimeException::class);
        (new HostingIdentitiesMarker($this->dsDir, $ownership))->touch();
    }

    public function testClearIfUnchangedRemovesOnlyTheMarkerItSaw(): void
    {
        $marker = new HostingIdentitiesMarker($this->dsDir);
        $marker->touch();
        touch($marker->path(), 1_000_000);
        $seen = $marker->modifiedAt();
        $this->assertSame(1_000_000, $seen);

        // Mezi sběrem snímku a odpovědí hostingu přišla další změna.
        touch($marker->path(), 1_000_050);
        $this->assertFalse($marker->clearIfUnchanged($seen));
        $this->assertTrue($marker->exists());

        $this->assertTrue($marker->clearIfUnchanged($marker->modifiedAt()));
        $this->assertFalse($marker->exists());
    }

    public function testClearWithoutMarkerIsFine(): void
    {
        $marker = new HostingIdentitiesMarker($this->dsDir);

        $this->assertTrue($marker->clearIfUnchanged(null));
    }

    public function testMarkerThatAppearedDuringTheRunStays(): void
    {
        // Agent značku na začátku neviděl (plný snímek podle kadence) —
        // značku vzniklou během běhu nesmí smazat.
        $marker = new HostingIdentitiesMarker($this->dsDir);
        $marker->touch();

        $this->assertFalse($marker->clearIfUnchanged(null));
        $this->assertTrue($marker->exists());
    }
}
