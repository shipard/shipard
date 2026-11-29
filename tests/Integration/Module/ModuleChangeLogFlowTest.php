<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Module;

use Shipard\Core\Module\ModuleChange;
use Shipard\Core\Module\ModuleChangeLog;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Evidence změn modulů nad skutečnou databází (#178 D11): co in-memory
 * databáze neověří — typy sloupců (datum a čas, JSON nálezů, příznaky),
 * sloupec `user` a dotazy služby v MariaDB.
 *
 * Řádky zakládá pro vymyšlený modul a po sobě je maže; cizích změn se
 * nedotkne (uzavírání nedokončených změn proto ověřuje jen nad svými řádky).
 */
class ModuleChangeLogFlowTest extends IntegrationTestCase
{
    private string $module;
    private ModuleChangeLog $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new ModuleChangeLog($this->db);
        if (!$this->log->available()) {
            $this->markTestSkipped('Zdroj dat nemá tabulku ' . ModuleChangeLog::TABLE . ' — spusť ds-upgrade.');
        }
        $this->module = 'test.changes' . bin2hex(random_bytes(4));
    }

    protected function onTearDown(): void
    {
        if (isset($this->module)) {
            $this->db->deleteWhere(ModuleChangeLog::TABLE, 'module = %s', $this->module);
        }
    }

    public function testChangeRoundTripsThroughTheDatabase(): void
    {
        $findings = [['severity' => 'warning', 'message' => 'Příliš žluťoučký nález', 'count' => 3, 'module' => $this->module]];
        $change = $this->log->start($this->module, ModuleChange::ACTION_DISABLE, ModuleChange::SOURCE_CLI, osUser: 'tester', findings: $findings, forced: true);

        $this->assertSame(ModuleChange::STATE_RUNNING, $change->state);
        $this->assertSame('tester', $change->osUser);
        $this->assertNull($change->user);
        $this->assertTrue($change->forced);
        $this->assertFalse($change->configWritten);
        $this->assertSame($findings, $change->findings);
        $this->assertLessThan(5, abs(time() - $change->created->getTimestamp()));

        $this->assertSame($change->id, $this->log->takeOver($change->id, $this->module, ModuleChange::ACTION_DISABLE)->id);
        $this->assertSame($change->id, $this->log->lastOf($this->module)?->id);
        $this->assertNull($this->log->lastOf($this->module, $change->id));

        $this->log->markConfigWritten($change->id);
        $this->log->close($change->id, ModuleChange::STATE_INCOMPLETE, 'ds-upgrade failed', str_repeat('ž', 5000));

        $closed = $this->log->get($change->id);
        $this->assertNotNull($closed);
        $this->assertSame(ModuleChange::STATE_INCOMPLETE, $closed->state);
        $this->assertTrue($closed->configWritten);
        $this->assertSame('ds-upgrade failed', $closed->message);
        $this->assertNotNull($closed->finished);
        $this->assertLessThanOrEqual(ModuleChangeLog::OUTPUT_TAIL_BYTES, strlen((string) $closed->outputTail));
        $this->assertTrue($closed->isOpenIncomplete(false, $this->log->now()));

        $this->assertContains($change->id, array_map(static fn (ModuleChange $c): int => $c->id, $this->log->recent(50)));
    }

    public function testApplicationChangeKeepsTheUser(): void
    {
        $userId = (int) $this->db->fetchSingle('SELECT MIN(id) FROM core_system_users');
        if ($userId < 1) {
            $this->markTestSkipped('Zdroj dat nemá žádného uživatele.');
        }

        $change = $this->log->start($this->module, ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: $userId, osUser: 'ignored');

        $this->assertSame($userId, $change->user);
        $this->assertNull($change->osUser);
        $this->assertSame([], $change->findings);

        $this->log->close($change->id, ModuleChange::STATE_DONE);
        $this->assertSame(ModuleChange::STATE_DONE, $this->log->get($change->id)?->state);
        $this->assertNull($this->log->get($change->id)?->outputTail);
    }
}
