<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\SalesRegistration\GoLive;

use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveFinding;
use Shipard\Core\DataSource\GoLiveHandler;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleQueue;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleState;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleStore;
use Shipard\Module\Economy\SalesRegistration\Safety\SalesRegistrationServerConfig;
use Shipard\Module\Economy\SalesRegistration\Sales\ReconcileScanner;
use Shipard\Module\Economy\SalesRegistration\Texts;

/**
 * Fronta tržeb při přechodu do ostrého provozu (`goLiveHandlers`, #56 D13,
 * U12, U14, U15).
 *
 * Zdroj dat v převodu neposílá nic (#191 D34) a z doby převodu nesmí nic
 * odejít ani po jeho konci. Tržba, která by ve frontě změnu režimu přečkala,
 * by ale odešla do ostré evidence — a doklad, kterému tržba zatím chybí, by
 * ji po přechodu dostal od záchranné sítě. Proto {@see finishPrevious()}
 * z převodu, dokud ještě platí:
 *
 *  1. pustí záchrannou síť ({@see ReconcileScanner}) — chybějící tržby
 *     vzniknou teď, v převodu, a po přechodu už je síť nezaloží;
 *  2. vyřídí celou frontu ({@see SaleQueue::settleAll()}) — trasa převodu
 *     každou tržbu zahodí a zahozená tržba je konečná.
 *
 * Co zůstane neuzavřené, je blok — přechod skončí před změnou režimu.
 * Ze zkušebního režimu fronta zůstává a po přechodu se odešle; `check()`
 * řekne kolik. S `--empty` zmizí s daty.
 */
class SalesGoLiveHandler implements GoLiveHandler
{
    public function check(GoLiveContext $context): array
    {
        $count = (int) $context->db->fetchSingle(
            'SELECT COUNT(*) FROM [' . SaleStore::SALES . '] WHERE [state] IN %in',
            SaleState::OPEN,
        );
        if ($count === 0) {
            return [];
        }

        $t = Texts::of($context->config);
        if ($context->empty) {
            return [GoLiveFinding::info($t->t(
                'goLive.emptyQueue',
                'Sales waiting in the queue: {count}. They are deleted with the data.',
                ['count' => $count],
            ), $count)];
        }
        if ($context->fromConversion()) {
            return [GoLiveFinding::info($t->t(
                'goLive.conversionQueue',
                'Sales waiting in the queue: {count}. In the conversion mode nothing is sent — they are closed as dropped before the mode ends.',
                ['count' => $count],
            ), $count)];
        }
        return [GoLiveFinding::warning($t->t(
            'goLive.trialQueue',
            'Sales waiting in the queue: {count}. The trial mode does not hold sales back — they are sent after go-live.',
            ['count' => $count],
        ), $count)];
    }

    public function finishPrevious(GoLiveContext $context): array
    {
        if (!$context->fromConversion()) {
            return [];
        }

        $this->reconcile($context);
        $stats = $this->createQueue($context)->settleAll($context->now);
        if ($stats['left'] === 0) {
            return [];
        }
        return [GoLiveFinding::block(Texts::of($context->config)->t(
            'goLive.unsettled',
            'Sales that could not be closed in the conversion mode: {count}. Open them in the Sales registration agenda — the last attempt says why (typically a registration that is not confirmed) — fix the cause and run the transition again.',
            ['count' => $stats['left']],
        ), $stats['left'])];
    }

    /** Záchranná síť pod starým režimem: co dokladům chybí, vznikne ještě v převodu (šev pro testy). */
    protected function reconcile(GoLiveContext $context): void
    {
        ReconcileScanner::create($context->db->getDibiConnection(), $context->config, $context->dsConfig)
            ->run(now: $context->now);
    }

    /** Fronta se starým režimem zdroje dat — tedy s trasou převodu (šev pro testy). */
    protected function createQueue(GoLiveContext $context): SaleQueue
    {
        return SaleQueue::create(
            $context->db->getDibiConnection(),
            $context->config,
            $context->dsConfig,
            SalesRegistrationServerConfig::forServer($context->serverConfig),
        );
    }
}
