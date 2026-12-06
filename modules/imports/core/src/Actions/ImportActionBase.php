<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\Database\TableDefinition;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanShare;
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

    /** @var array<string, TableDefinition>|null definice tabulek zdroje dat načtené z modulů */
    private ?array $loadedTables = null;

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

    /**
     * Cílové tabulky map. Definice tabulek nese kontext jen při provedení;
     * při vykreslení je dá stránka Převod dat ({@see PlanShare}), jinak se
     * načtou z modulů — jednou na instanci akce.
     */
    protected function targets(RecordActionContext $context): TargetTables
    {
        $dsConfig = $context->dsConfig ?? throw new \RuntimeException('Import actions need the data source configuration');
        if ($context->tables !== []) {
            return new TargetTables($context->db, $context->tables);
        }
        return new TargetTables(
            $context->db,
            PlanShare::tablesOf($context->db)
                ?? ($this->loadedTables ??= TargetTables::forDataSource($context->db, $dsConfig)->tables()),
        );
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
        return new EntryDecisions($context->db, $this->targets($context), $context->config, $this->plan($context), $this->connectors($context));
    }

    /** @param array<string, scalar> $params */
    protected static function text(RecordActionContext $context, string $key, string $fallback, array $params = []): string
    {
        return Texts::t($context->config, $key, $fallback, $params);
    }
}
