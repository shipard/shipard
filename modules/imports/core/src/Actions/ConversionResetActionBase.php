<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionDiscard;
use Shipard\Module\Imports\Core\Areas\DiscardPlan;
use Shipard\Module\Imports\Core\Areas\PlanShare;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobConflict;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Společný základ akcí, které v režimu převodu **smažou data zdroje dat**
 * jako úlohu na pozadí (#185 D72, #196 D146): Přestavět z rozhodnutí
 * ({@see RebuildAction}) a Začít od začátku ({@see StartOverAction}).
 *
 * Nabízejí se **jen v režimu převodu** (`conversion` v `main.json`) —
 * a proto i na produkčním serveru: třída dat ani režim serveru o mazání
 * z aplikace nerozhodují, režim převodu ano. Dál jen u otevřeného zdroje,
 * pro který neběží úloha, a tam, kde zdroj dat má evidenci úloh.
 *
 * Dialogy obou akcí čtou totéž: plán zahození ({@see ConversionDiscard::plan()})
 * a plán resetu ({@see DataSourceReset::plan()}) — jen pro počty v poznámkách;
 * když plán sestavit nejde, poznámka se obejde bez čísel. Texty má každá
 * akce vlastní (katalog chce literály).
 */
abstract class ConversionResetActionBase extends ImportActionBase
{
    public const string FIELD_CONFIRM = 'confirm';

    /** Název akce pro záznamy v logu. */
    abstract protected function actionName(): string;

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->resettable($record, $context)
            && $this->jobs($context)->runningOf((int) ($record['id'] ?? 0)) === null;
    }

    /**
     * Jde zdroj dat z tohoto zdroje převodu přestavět nebo začít od začátku?
     * Režim převodu, otevřený zdroj a evidence úloh.
     *
     * @param array<string, mixed> $record
     */
    protected function resettable(array $record, RecordActionContext $context): bool
    {
        if ($context->dsConfig?->isConversion() !== true) {
            return false;
        }
        if ((string) ($record['state'] ?? '') === SourceState::Locked->value) {
            return false;
        }
        return $this->jobs($context)->available();
    }

    /**
     * Co by Začít od začátku zahodilo — pro počty v dialogu (přepsatelné
     * v testech). `null`, když plán nejde sestavit; dialog se pak obejde
     * bez čísel.
     *
     * @param array<string, mixed> $record
     */
    protected function discardPlan(array $record, RecordActionContext $context): ?DiscardPlan
    {
        try {
            return (new ConversionDiscard($context->db, $this->plan($context)))->plan((int) ($record['id'] ?? 0));
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, 'Discard plan for the dialog of the action ' . $this->actionName());
            return null;
        }
    }

    /**
     * Kolik hodnot cíl drží jinak, než říkají rozhodnutí map, a převod je
     * nechává být — ručně doplněné účty položek tam, kde odkaz smí zůstat
     * prázdný (#225 D7). Přestavba z rozhodnutí je nezachová, dialog to má
     * říct. Stránka Převod dat stav plánu sdílí; jinak se čte jen plán
     * oblastí, kde pravidlo právě platí. `0` i tehdy, když počet nejde zjistit.
     *
     * @param array<string, mixed> $record
     */
    protected function keptValues(array $record, RecordActionContext $context): int
    {
        try {
            $shared = PlanShare::statusOf($context->db, $record);
            if ($shared !== null) {
                $kept = 0;
                foreach ($shared->areas() as $area) {
                    $kept += $area->diff?->keptValues() ?? 0;
                }
                return $kept;
            }
            $plan = $this->plan($context);
            $modes = new AreaStore($context->db);
            $reader = null;
            $kept = 0;
            foreach ($this->store($context)->mapsOf((int) ($record['id'] ?? 0)) as $map) {
                $area = $plan->area((string) ($map['area'] ?? ''));
                if ($area === null || $area->emptyReferences === null || $area->softReferences($modes->mode(...)) === []
                    || !$area->allowsCreate($modes->mode($area->id))) {
                    continue;
                }
                $reader ??= new AreaDiffReader($context->db, $this->targets($context)->tables(), $context->config);
                $kept += $reader->read($map, (string) ($record['source_kind'] ?? ''), $area, null, $plan)->keptValues();
            }
            return $kept;
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, 'Kept values for the dialog of the action ' . $this->actionName());
            return 0;
        }
    }

    /**
     * Kolik tabulek a přibližně řádků reset smaže — jen pro dialog
     * (přepsatelné v testech). `null`, když plán nejde sestavit; dialog se
     * pak obejde bez čísel.
     *
     * @return array{tables: int, rows: ?int}|null
     */
    protected function resetCounts(RecordActionContext $context): ?array
    {
        if ($context->dsConfig === null) {
            return null;
        }
        try {
            $reset = DataSourceReset::forDataSource($context->dsConfig, $context->db, serverConfig: $context->serverConfig);
            $plan = $reset->plan();
            return ['tables' => count($plan->drop), 'rows' => $reset->estimateRows($plan)];
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, 'Reset plan for the dialog of the action ' . $this->actionName());
            return null;
        }
    }

    /** Spuštění úlohy na pozadí (přepsatelné v testech). */
    protected function spawner(string $dataSourceDir): JobSpawner
    {
        return new JobSpawner($dataSourceDir);
    }

    /**
     * Založí úlohu daného druhu v režimu `all` a spustí její proces; když
     * se proces nespustí, úlohu uzavře jako selhanou — selhaná úloha další
     * pokus neblokuje.
     *
     * @param array<string, mixed> $record řádek zdroje převodu
     * @param \Closure(JobSpawner, SourceCode, int): bool $spawn spuštění procesu pro úlohu
     * @throws RecordActionValidationException pro zdroj už běží úloha, nebo se proces nespustil
     */
    protected function startJob(RecordActionContext $context, array $record, string $kind, \Closure $spawn): void
    {
        $dsConfig = $context->dsConfig ?? throw new \RuntimeException('Import actions need the data source configuration');
        $sourceId = (int) ($record['id'] ?? 0);
        $jobs = $this->jobs($context);
        try {
            $job = $jobs->start($kind, $sourceId, Job::MODE_ALL, Job::ORIGIN_APP, user: $context->userId);
        } catch (JobConflict) {
            throw RecordActionValidationException::form(self::text($context, 'fetch.running', 'A job is already running for this source.'));
        }

        $code = SourceCode::parse((string) ($record['code'] ?? ''));
        if (!$spawn($this->spawner($dsConfig->getDataSourceDir()), $code, $job->id)) {
            $jobs->finish($job->id, Job::STATE_FAILED, message: 'The background process could not be started.');
            throw RecordActionValidationException::form(self::text(
                $context,
                'fetch.spawnFailed',
                'The background job could not be started. The detail is in the server log.',
            ));
        }
    }
}
