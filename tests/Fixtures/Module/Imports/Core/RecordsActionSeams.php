<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Imports\Core;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;

/**
 * Švy akcí nad plánem převodu pro integrační testy oblasti záznamů:
 * konektor a plán testu, plniče nad daty testu a spouštěč úlohy na pozadí.
 */
trait RecordsActionSeams
{
    public ImportConnectors $testConnectors;
    public ConversionPlan $testPlan;
    public StandardFills $testFills;
    public JobSpawner $testSpawner;

    protected function connectors(RecordActionContext $context): ImportConnectors
    {
        return $this->testConnectors;
    }

    protected function plan(RecordActionContext $context): ConversionPlan
    {
        return $this->testPlan;
    }

    protected function standardFills(RecordActionContext $context): ?StandardFills
    {
        return $this->testFills;
    }

    protected function spawner(string $dataSourceDir): JobSpawner
    {
        return $this->testSpawner;
    }
}
