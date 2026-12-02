<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;

/**
 * Akce převodníku s konektorem `testSystem` a celým plánem doplňku —
 * zkompilovaná konfigurace zdroje dat konektor nezná (fixture modul v něm
 * zapnutý není). Použití: `new class ($connectors, $plan) extends XyAction
 * { use TestSystemActionWiring; }`.
 */
trait TestSystemActionWiring
{
    public function __construct(private readonly ImportConnectors $registry, private readonly ConversionPlan $thePlan)
    {
    }

    protected function connectors(RecordActionContext $context): ImportConnectors
    {
        return $this->registry;
    }

    protected function plan(RecordActionContext $context): ConversionPlan
    {
        return $this->thePlan;
    }
}
