<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Maps\TargetTables;
use Shipard\Module\Imports\Core\Texts;

/**
 * Společný základ akcí záznamu převodníku (#185 task U7): přístup ke
 * konektorům, cílovým tabulkám a službě rozhodnutí. Všechny akce jsou jen
 * pro správce zdroje dat (`admin` v deklaraci).
 *
 * Při vykreslení detailu kontext nenese definice tabulek ani registr
 * dokumentů — `available()` a `describe()` proto čtou jen záznam a evidenci;
 * služby nad cílem vznikají až v `execute()`.
 */
abstract class ImportActionBase implements RecordAction
{
    /** @var array<int, bool> id mapy → položky jen ke čtení (jedno čtení na vykreslení detailu) */
    private array $lockedMemo = [];

    /** Konektory zdroje dat (přepsatelné v testech). */
    protected function connectors(RecordActionContext $context): ImportConnectors
    {
        return ImportConnectors::fromConfig($context->config);
    }

    /** Evidence úloh se sondou zámku zdroje (přepsatelné v testech). */
    protected function jobs(RecordActionContext $context): JobLog
    {
        return JobLog::forDataSource($context->db, $context->dsConfig);
    }

    /** Plán převodu, jak ho vidí zdroj dat (přepsatelné v testech). */
    protected function plan(RecordActionContext $context): ConversionPlan
    {
        return $context->dsConfig === null
            ? ConversionPlan::fromConfig($context->config)
            : ConversionPlan::forDataSource($context->config, $context->dsConfig);
    }

    protected function store(RecordActionContext $context): MapStore
    {
        return new MapStore($context->db);
    }

    protected function targets(RecordActionContext $context): TargetTables
    {
        $dsConfig = $context->dsConfig ?? throw new \RuntimeException('Import actions need the data source configuration');
        return TargetTables::forDataSource($context->db, $dsConfig, $context->tables);
    }

    /**
     * Jdou položky mapy jen číst — oblast je zamčená (Hotovo, #185 D67),
     * nebo o položkách rozhoduje plán převodu (etapa 3b)? Akce nad nimi se
     * nenabízejí.
     */
    protected function mapLocked(int $mapId, RecordActionContext $context): bool
    {
        return $this->lockedMemo[$mapId] ??= $this->store($context)->readOnlyReason($mapId, $this->plan($context)) !== null;
    }

    protected function decisions(RecordActionContext $context): EntryDecisions
    {
        return new EntryDecisions($context->db, $this->targets($context), $context->config, $this->plan($context));
    }

    /** @param array<string, scalar> $params */
    protected static function text(RecordActionContext $context, string $key, string $fallback, array $params = []): string
    {
        return Texts::t($context->config, $key, $fallback, $params);
    }
}
