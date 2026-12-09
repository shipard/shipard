<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Actions;

use Shipard\Core\Accounting\RuleDescription;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\I18n\DisplayDate;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountCandidates;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountFilter;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountLock;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountSpawner;
use Shipard\Module\Economy\Accounting\Reaccount\RuleReaccountLog;

/**
 * Přeúčtovat doklady (#197 U24) — akce na pravidle účtování ve všech
 * stavech: potvrzení s počtem dokladů V pořádku, které by přeúčtování
 * vybralo ({@see ReaccountFilter::fromRule()}), a běh
 * `accounting-reaccount --rule=<id>` na pozadí. Výsledek si proces zapíše
 * na pravidlo; detail pravidla ho ukazuje ve skupině Poslední přeúčtování.
 *
 * Dostupná, jen když žádné hromadné přeúčtování neběží. Počet kandidátů se
 * počítá při každém vykreslení detailu — dotaz jde přes indexy deníku.
 */
class ReaccountRuleAction implements RecordAction
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return !$this->lock($context)->isRunning();
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $filter = $this->filter($record);
        $count = $filter !== null ? $this->candidates($context)->count($filter) : 0;
        $params = [
            'count'     => $count,
            'synthetic' => (string) ($record['synthetic'] ?? ''),
            // Období je nepovinná část věty — mezera jen s ním.
            'period'    => $filter !== null && ($period = $this->period($filter, $context)) !== '' ? ' ' . $period : '',
        ];
        $confirm = $count > 0
            ? $this->text($context, 'reaccountConfirm', 'Reaccount {count} confirmed documents with synthetic account {synthetic}{period}? Locked documents are skipped.', $params)
            : $this->text($context, 'reaccountNothing', 'Nothing to reaccount — no confirmed document with synthetic account {synthetic}{period}.', $params);

        return new RecordActionDescriptor(
            $this->text($context, 'reaccountAction', 'Reaccount documents'),
            icon: 'refresh',
            confirm: $confirm,
        );
    }

    public function execute(string $table, array $record, RecordActionInput $input, RecordActionContext $context): RecordActionResult
    {
        $ruleId = (int) ($record['id'] ?? 0);
        $filter = $this->filter($record);
        if ($filter === null || $this->candidates($context)->count($filter) === 0) {
            return RecordActionResult::info($this->text($context, 'reaccountNone', 'Nothing to reaccount.'));
        }
        if ($this->lock($context)->isRunning()) {
            return RecordActionResult::warning($this->text($context, 'reaccountBusy', 'Reaccounting is already running — try again when it finishes.'));
        }

        $log = $this->log($context);
        $log->start($ruleId);
        $spawner = $this->spawner($context);
        if ($spawner === null || !$spawner->spawn($ruleId)) {
            $log->notStarted($ruleId);
            return RecordActionResult::warning($this->text($context, 'reaccountNotStarted', 'Reaccounting could not be started. Try again, or run accounting-reaccount from the console.'));
        }
        return RecordActionResult::info($this->text($context, 'reaccountStarted', 'Reaccounting runs in the background — you will see the result in the rule detail.'));
    }

    // ── Švy (přepsatelné v testech) ─────────────────────────────────────────

    protected function lock(RecordActionContext $context): ReaccountLock
    {
        return new ReaccountLock($context->db);
    }

    protected function candidates(RecordActionContext $context): ReaccountCandidates
    {
        return new ReaccountCandidates($context->db);
    }

    protected function log(RecordActionContext $context): RuleReaccountLog
    {
        return new RuleReaccountLog($context->db);
    }

    protected function spawner(RecordActionContext $context): ?ReaccountSpawner
    {
        $dsPath = $context->dsConfig?->getDataSourceDir();
        return $dsPath !== null && $dsPath !== '' ? new ReaccountSpawner($dsPath) : null;
    }

    // ── Pomocné ─────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $record */
    private function filter(array $record): ?ReaccountFilter
    {
        try {
            return ReaccountFilter::fromRule($record);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function period(ReaccountFilter $filter, ModuleExtensionContext $context): string
    {
        $from = DisplayDate::date($filter->from, $context->language);
        $to = DisplayDate::date($filter->to, $context->language);
        if ($from !== null && $to !== null) {
            return $this->text($context, 'reaccountPeriodFromTo', 'from {from} to {to}', ['from' => $from, 'to' => $to]);
        }
        if ($from !== null) {
            return $this->text($context, 'reaccountPeriodFrom', 'from {from}', ['from' => $from]);
        }
        if ($to !== null) {
            return $this->text($context, 'reaccountPeriodTo', 'until {to}', ['to' => $to]);
        }
        return '';
    }

    /** @param array<string, string|int> $params */
    private function text(ModuleExtensionContext $context, string $key, string $englishFallback, array $params = []): string
    {
        $catalog = $context->config?->cfgItem(RuleDescription::TEXTS_ITEM);
        return CatalogText::resolve(
            is_array($catalog) ? ($catalog['texts'] ?? null) : null,
            $key,
            $englishFallback,
            $params,
        );
    }
}
