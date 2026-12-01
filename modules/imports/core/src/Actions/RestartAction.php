<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobConflict;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Akce **Začít znovu** (#185 D72, tasks/import-conversion-mode.md U7): vrátí
 * cílový zdroj dat převodu do čistého stavu — úloha na pozadí
 * `import-restart` smaže data zdroje dat, založí schéma znovu a obnoví mapy.
 * Zůstanou uživatelé, nastavení, AI a evidence převodu se snímky, mapami
 * a rozhodnutími.
 *
 * Nabízí se **jen v režimu převodu** (`conversion` v `main.json`) — a proto
 * i na produkčním serveru: třída dat ani režim serveru o mazání z aplikace
 * nerozhodují, režim převodu ano. Dál jen u otevřeného zdroje, pro který
 * neběží úloha, a tam, kde zdroj dat má evidenci úloh.
 *
 * Dialog říká, co se smaže a co zůstane (počty z plánu resetu), a chce
 * zaškrtnutí. To ověřuje až {@see execute()} — dialog akcí povinný
 * checkbox neumí.
 */
class RestartAction extends ImportActionBase
{
    public const string FIELD_CONFIRM = 'confirm';

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->restartable($record, $context)
            && $this->jobs($context)->runningOf((int) ($record['id'] ?? 0)) === null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $counts = $this->resetCounts($context);
        $delete = match (true) {
            $counts === null => self::text(
                $context,
                'restart.notice.delete',
                'All data of the data source will be deleted. The users, the settings of the data source, AI and the conversion records (snapshots, maps with decisions, jobs) stay.',
            ),
            $counts['rows'] === null => self::text(
                $context,
                'restart.notice.deleteTables',
                'Tables to be deleted: {tables} — all data of the data source. The users, the settings of the data source, AI and the conversion records (snapshots, maps with decisions, jobs) stay.',
                ['tables' => $counts['tables']],
            ),
            default => self::text(
                $context,
                'restart.notice.deleteRows',
                'Tables to be deleted: {tables} (about {rows} rows) — all data of the data source. The users, the settings of the data source, AI and the conversion records (snapshots, maps with decisions, jobs) stay.',
                ['tables' => $counts['tables'], 'rows' => $counts['rows']],
            ),
        };

        return new RecordActionDescriptor(
            self::text($context, 'restart.label', 'Start over'),
            RecordActionDescriptor::DANGER,
            dialog: new RecordActionDialog(
                self::text($context, 'restart.title', 'Start the conversion over'),
                [
                    RecordActionField::notice('delete', $delete),
                    RecordActionField::notice('after', self::text(
                        $context,
                        'restart.notice.after',
                        'The schema is created again without default data and the maps are refreshed. The targets of decided map entries cease to exist and the list of entries shows them in red until the conversion creates them again.',
                    )),
                    RecordActionField::notice('background', self::text(
                        $context,
                        'restart.notice.background',
                        'The action runs in the background and the data source cannot be used for a short while.',
                    )),
                    RecordActionField::checkbox(
                        self::FIELD_CONFIRM,
                        self::text($context, 'restart.confirm', 'I understand that the data of the data source will be deleted'),
                    ),
                ],
                submitLabel: self::text($context, 'restart.submit', 'Start over'),
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $dsConfig = $context->dsConfig ?? throw new \RuntimeException('Import actions need the data source configuration');

        // Podmínky se mohly změnit, co se detail vykreslil.
        if (!$this->restartable($record, $context)) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'restart.notAvailable',
                'Starting over is not possible now: the data source is not in the conversion mode or the source is locked.',
            ));
        }
        if (!$input->bool(self::FIELD_CONFIRM)) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'restart.notConfirmed',
                'Confirm that you understand that the data of the data source will be deleted.',
            ));
        }

        $sourceId = (int) ($record['id'] ?? 0);
        $jobs = $this->jobs($context);
        try {
            $job = $jobs->start(Job::KIND_RESTART, $sourceId, Job::MODE_ALL, Job::ORIGIN_APP, user: $context->userId);
        } catch (JobConflict) {
            throw RecordActionValidationException::form(self::text($context, 'fetch.running', 'A job is already running for this source.'));
        }

        $code = SourceCode::parse((string) ($record['code'] ?? ''));
        if (!$this->spawner($dsConfig->getDataSourceDir())->spawnRestart($code, $job->id)) {
            $jobs->finish($job->id, Job::STATE_FAILED, message: 'The background process could not be started.');
            throw RecordActionValidationException::form(self::text(
                $context,
                'fetch.spawnFailed',
                'The background job could not be started. The detail is in the server log.',
            ));
        }

        return RecordActionResult::success(self::text(
            $context,
            'restart.started',
            'Starting over runs in the background. The progress is in the status bar, the result in the detail of the source.',
        ));
    }

    /**
     * Jde zdroj dat z tohoto zdroje převodu začít znovu? Režim převodu,
     * otevřený zdroj a evidence úloh.
     *
     * @param array<string, mixed> $record
     */
    protected function restartable(array $record, RecordActionContext $context): bool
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
            ErrorLogger::logException($e, 'Reset plan for the dialog of the action Start over');
            return null;
        }
    }

    /** Spuštění úlohy na pozadí (přepsatelné v testech). */
    protected function spawner(string $dataSourceDir): JobSpawner
    {
        return new JobSpawner($dataSourceDir);
    }
}
