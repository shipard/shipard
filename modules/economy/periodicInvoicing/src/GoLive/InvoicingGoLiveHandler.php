<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\PeriodicInvoicing\GoLive;

use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveFinding;
use Shipard\Core\DataSource\GoLiveHandler;
use Shipard\Core\I18n\CatalogText;
use Shipard\Module\Economy\PeriodicInvoicing\InvoicingRunFactory;
use Shipard\Module\Economy\PeriodicInvoicing\InvoicingRunService;
use Shipard\Module\Economy\PeriodicInvoicing\RunOptions;
use Shipard\Module\Economy\PeriodicInvoicing\RunReport;

/**
 * Periodická fakturace při přechodu do ostrého provozu (`goLiveHandlers`,
 * #56 D13, U12): **varování**, kolik dokladů vystaví první denní běh.
 *
 * Přechod zapíná periodické úlohy. Zdroj dat po převodu má předpisy
 * s obdobími, která jsou dávno splatná, a první běh by za ně vystavil
 * doklady — to má správce vědět předem. Počet je stejný výpočet jako
 * `periodic-invoicing-run --dry-run` ({@see RunOptions::$dryRun}), nic se
 * nezapíše. S `--empty` předpisy zmizí s daty a není co hlásit.
 *
 * Starému režimu není co uzavírat.
 */
class InvoicingGoLiveHandler implements GoLiveHandler
{
    public const string TEXTS_CFG_ITEM = 'economy.periodicInvoicing.texts';

    public function check(GoLiveContext $context): array
    {
        if ($context->empty) {
            return [];
        }

        $service = $this->createService($context);
        if ($service->sources()->isEmpty()) {
            return [];
        }

        $report = $service->run(new RunOptions(
            date: $context->now->format('Y-m-d'),
            dryRun: true,
            now: $context->now->format('Y-m-d H:i:s'),
        ));
        $planned = $report->count(RunReport::OUTCOME_PLANNED);
        if ($planned === 0) {
            return [];
        }

        return [GoLiveFinding::warning(CatalogText::resolve(
            $context->config?->cfgItem(self::TEXTS_CFG_ITEM),
            'goLive.firstRun',
            'Periods due for periodic invoicing: {count}. With periodic jobs switched on, the first daily run issues a draft document for each of them (preview: shpd-ds periodic-invoicing-run --dry-run).',
            ['count' => $planned],
        ), $planned)];
    }

    public function finishPrevious(GoLiveContext $context): array
    {
        return [];
    }

    /**
     * Služba běhu ze stejného wiringu jako příkaz a akce záznamu (šev pro
     * testy). Registr dokumentů dává volající v kontextu — bez něj výpočet
     * nejde a kontrola končí výjimkou, tedy blokem.
     */
    protected function createService(GoLiveContext $context): InvoicingRunService
    {
        if ($context->documents === null) {
            throw new \RuntimeException('Periodic invoicing preview needs the document registry in the go-live context.');
        }
        return InvoicingRunFactory::create(
            $context->db->getDibiConnection(),
            $context->config,
            $context->dsConfig,
            $context->documents,
            $context->tables,
            $context->dispatcher,
        );
    }
}
