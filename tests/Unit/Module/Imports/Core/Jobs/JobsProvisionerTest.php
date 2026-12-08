<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Jobs;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Jobs\JobsProvisioner;
use Shipard\Tests\Fixtures\Module\Imports\Core\InMemoryJobsDb;

/**
 * Provisioner evidence úloh (#196 D146): úlohy starého druhu `restart`
 * (Začít znovu) dostanou druh `rebuild` (Přestavět z rozhodnutí). Běží
 * s každým `ds-upgrade`, proto nic nehlásí, když není co měnit.
 */
class JobsProvisionerTest extends TestCase
{
    private InMemoryJobsDb $db;

    protected function setUp(): void
    {
        $this->db = InMemoryJobsDb::create();
    }

    private function provision(): array
    {
        return new JobsProvisioner()->provision(new ModuleProvisionContext($this->db, $this->createMock(DataSourceConfig::class), null));
    }

    public function testRenamesTheLegacyRestartJobsOnce(): void
    {
        $log = new JobLog($this->db, transaction: static fn (callable $work): mixed => $work());
        $old = $log->start(Job::KIND_REBUILD, 1, Job::MODE_ALL, Job::ORIGIN_CLI, osUser: 'jana', taken: true);
        $log->finish($old->id, Job::STATE_DONE);
        $this->db->patch($old->id, ['kind' => JobsProvisioner::LEGACY_KIND_RESTART]);
        $fetch = $log->start(Job::KIND_FETCH, 1, Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: 7);

        $this->assertSame(['import jobs renamed from restart to rebuild' => ['created' => 1, 'existing' => 0]], $this->provision());
        $this->assertSame(Job::KIND_REBUILD, $this->db->row($old->id)['kind']);
        $this->assertSame(Job::KIND_FETCH, $this->db->row($fetch->id)['kind']);

        // Druhý běh (každý další ds-upgrade) nic nemění a nic nehlásí.
        $this->assertSame([], $this->provision());
    }

    public function testDoesNothingWithoutTheJobsTable(): void
    {
        $this->db->tableExists = false;
        $this->assertSame([], $this->provision());
    }
}
