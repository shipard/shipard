<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\PlanShare;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Areas\Records\RecordsReader;
use Shipard\Module\Imports\Core\Areas\SettingsDiffReader;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\Standard\StandardReader;
use Shipard\Module\Imports\Core\Areas\StepStatus;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Společný základ akcí nad plánem převodu (#185 task U5, U7): stav plánu
 * pro `available()` / `describe()` a konvertor pro `execute()`.
 */
abstract class PlanActionBase extends ImportActionBase
{
    /** @var array<int, PlanStatus> stav plánu podle id zdroje — jedno čtení na vykreslení detailu */
    private array $statusMemo = [];

    /**
     * Otevřený zdroj převodu zdroje dat — po D75 nejvýš jeden. Víc
     * otevřených zdrojů (stav z doby před D75) akce nad oblastí nerozhodne.
     *
     * @return array<string, mixed>|null
     */
    protected function openSource(RecordActionContext $context): ?array
    {
        return (new RawRegistry($context->db))->singleOpenSource();
    }

    /**
     * Stav plánu převodu zdroje. Při vykreslení detailu kontext nenese
     * definice tabulek — načtou se z modulů ({@see ImportActionBase::targets()});
     * uvnitř sdíleného čtení ({@see PlanShare}) se stav nenačítá vůbec.
     *
     * @param array<string, mixed> $source
     */
    protected function planStatus(array $source, RecordActionContext $context): PlanStatus
    {
        // Stránka Převod dat stav plánu už načetla — akce, kterých se ptá, ho sdílejí.
        $shared = PlanShare::statusOf($context->db, $source);
        if ($shared !== null) {
            return $shared;
        }
        $connectors = $this->connectors($context);
        return $this->statusMemo[(int) $source['id']] ??= PlanStatus::load(
            $context->db,
            $this->plan($context),
            $connectors,
            new AreaDiffReader($context->db, $this->targets($context)->tables(), $context->config),
            $source,
            ConversionStatus::load($context->db, $connectors, $source),
            $context->dsConfig === null
                ? null
                : new SettingsDiffReader($context->db, $context->dsConfig, $connectors, $context->config),
            new StandardReader($context->db, $context->dsConfig, $this->standardFills($context)),
            $context->dsConfig === null ? null : new RecordsReader($context->db, $context->dsConfig, $connectors),
        );
    }

    /**
     * Oblast záznamu evidence ve stavu plánu otevřeného zdroje převodu.
     *
     * @param array<string, mixed> $record řádek evidence oblasti
     * @return array{area: AreaStatus, step: StepStatus, source: array<string, mixed>}|null
     *         null = oblast v plánu není, nebo chybí otevřený zdroj převodu
     */
    protected function areaOf(array $record, RecordActionContext $context): ?array
    {
        $areaId = (string) ($record['area'] ?? '');
        $source = $this->openSource($context);
        if ($areaId === '' || $source === null) {
            return null;
        }
        $status = $this->planStatus($source, $context);
        $area = $status->area($areaId);
        $step = $status->stepOf($areaId);
        return $area === null || $step === null ? null : ['area' => $area, 'step' => $step, 'source' => $source];
    }

    /**
     * Název oblasti záznamu evidence — z plánu, jinak její id.
     *
     * @param array<string, mixed> $record
     */
    protected function areaName(array $record, RecordActionContext $context): string
    {
        $areaId = (string) ($record['area'] ?? '');
        return $this->plan($context)->area($areaId)?->name ?? $areaId;
    }

    /**
     * Na zdroji běží úloha (načtení snímku, Začít znovu) — do cíle se
     * mezitím nezapisuje.
     *
     * @param array<string, mixed> $source
     */
    protected function busy(array $source, RecordActionContext $context): bool
    {
        return $this->jobs($context)->runningOf((int) $source['id']) !== null;
    }

    /** Odmítnutí provedení, když na zdroji běží úloha. */
    protected function refuseWhenBusy(array $source, RecordActionContext $context): void
    {
        if ($this->busy($source, $context)) {
            throw RecordActionValidationException::form(self::text($context, 'convert.jobRunning', 'A job of the import source is running — wait until it ends.'));
        }
    }

    /** Konvertor — jen při provedení, kdy kontext nese dokumenty a tabulky. */
    protected function converter(RecordActionContext $context): AreaConverter
    {
        if ($context->documents === null || $context->config === null || $context->dsConfig === null) {
            throw new \RuntimeException('Conversion needs the document registry and the configuration of the data source');
        }
        return new AreaConverter(
            $context->db,
            $context->documents,
            $context->config,
            $context->dsConfig,
            $this->targets($context)->tables(),
            $this->plan($context),
            $this->connectors($context),
            $context->dispatcher,
            $this->standardFills($context),
        );
    }

    /** Plniče výchozích dat Shipardu; `null` = výchozí registr (test dává plniče nad vlastním seedem). */
    protected function standardFills(RecordActionContext $context): ?StandardFills
    {
        return null;
    }
}
