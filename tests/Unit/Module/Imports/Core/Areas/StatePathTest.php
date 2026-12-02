<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Areas\StatePath;

/**
 * Cesta mezi stavy po povolených přechodech (#185 task U5) nad skutečnou
 * sadou stavů číselníků `core.system.docStatesArchive`.
 */
class StatePathTest extends TestCase
{
    private static function states(): DocStateConfig
    {
        return DocStateConfig::fromCfgItem(JsoncParser::parseFile(dirname(__DIR__, 6) . '/modules/core/system/config/docStatesArchive.jsonc'));
    }

    public function testArchiveIsOneStepFromEveryLiveState(): void
    {
        $states = self::states();
        $archive = $states->getViewGroupStates('archive')[0];
        $this->assertSame(70, $archive);
        foreach ([10, 40, 80] as $from) {
            $this->assertSame([70], StatePath::find($states, $from, 70), (string) $from);
        }
        $this->assertSame([], StatePath::find($states, 70, 70));
        // Z koše do archivu přes „V opravě“.
        $this->assertSame([80, 70], StatePath::find($states, 90, 70));
    }

    public function testRestoreGoesThroughTheRepairState(): void
    {
        $states = self::states();
        // Z archivu ani z koše přímý přechod do „V pořádku“ není.
        $this->assertFalse($states->isTransitionAllowed(70, 40));
        $this->assertSame([80, 40], StatePath::find($states, 70, 40));
        $this->assertSame([80, 40], StatePath::find($states, 90, 40));
        $this->assertSame([40], StatePath::find($states, 10, 40));
        $this->assertSame([40], StatePath::find($states, 80, 40));
        $this->assertSame([], StatePath::find($states, 40, 40));
    }

    public function testUnknownTargetOrDeadEndHasNoPath(): void
    {
        $states = self::states();
        $this->assertNull(StatePath::find($states, 40, 55));
        // Sada stavů bez přechodů: cesta není.
        $closed = DocStateConfig::fromCfgItem([
            '40' => ['stateName' => 'OK', 'viewGroup' => 'active', 'goto' => []],
            '70' => ['stateName' => 'Archive', 'viewGroup' => 'archive', 'goto' => []],
        ]);
        $this->assertNull(StatePath::find($closed, 40, 70));
    }
}
