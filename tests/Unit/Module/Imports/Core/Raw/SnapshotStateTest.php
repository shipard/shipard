<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Raw;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Raw\SnapshotState;

class SnapshotStateTest extends TestCase
{
    public function testLoadingEndsActiveOrFailed(): void
    {
        $this->assertTrue(SnapshotState::Loading->canBecome(SnapshotState::Active));
        $this->assertTrue(SnapshotState::Loading->canBecome(SnapshotState::Failed));
        $this->assertFalse(SnapshotState::Loading->canBecome(SnapshotState::Dropped));
        $this->assertFalse(SnapshotState::Loading->canBecome(SnapshotState::Loading));
    }

    public function testActiveCanOnlyBeDropped(): void
    {
        $this->assertTrue(SnapshotState::Active->canBecome(SnapshotState::Dropped));
        $this->assertFalse(SnapshotState::Active->canBecome(SnapshotState::Failed));
        $this->assertFalse(SnapshotState::Active->canBecome(SnapshotState::Loading));
    }

    public function testFinalStatesDoNotChange(): void
    {
        foreach ([SnapshotState::Failed, SnapshotState::Dropped] as $final) {
            foreach (SnapshotState::cases() as $next) {
                $this->assertFalse($final->canBecome($next), "{$final->value} → {$next->value}");
            }
        }
    }

    public function testOnlyLoadingAndActiveMayHaveADatabase(): void
    {
        $this->assertTrue(SnapshotState::Loading->mayHaveDatabase());
        $this->assertTrue(SnapshotState::Active->mayHaveDatabase());
        $this->assertFalse(SnapshotState::Failed->mayHaveDatabase());
        $this->assertFalse(SnapshotState::Dropped->mayHaveDatabase());
    }
}
