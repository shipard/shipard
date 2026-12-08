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
use Shipard\Module\Imports\Core\Areas\ConversionDiscard;
use Shipard\Module\Imports\Core\Areas\DiscardPlan;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobConflict;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Akce **Přestavět z rozhodnutí** (#185 D72, #196 D146, D150): postaví
 * cílový zdroj dat převodu znovu z dosavadních rozhodnutí — úloha na pozadí
 * `import-rebuild` smaže data zdroje dat, založí schéma znovu, obnoví mapy
 * a převede oblasti z rozhodnutí, i ty označené Hotovo. Zůstanou uživatelé,
 * nastavení, AI a evidence převodu se snímky, mapami a rozhodnutími. Kdo
 * chce zahodit i rozhodnutí, použije Začít od začátku.
 *
 * Nabízí se **jen v režimu převodu** (`conversion` v `main.json`) — a proto
 * i na produkčním serveru: třída dat ani režim serveru o mazání z aplikace
 * nerozhodují, režim převodu ano. Dál jen u otevřeného zdroje, pro který
 * neběží úloha, a tam, kde zdroj dat má evidenci úloh.
 *
 * Dialog začíná tím, co zůstane (D150) — s počty schválených rozhodnutí
 * a oblastí Hotovo z plánu zahození ({@see ConversionDiscard::plan()},
 * stejné čtení jako Začít od začátku), pak říká, co se smaže (počty
 * z plánu resetu), a chce zaškrtnutí. To ověřuje až {@see execute()} —
 * dialog akcí povinný checkbox neumí.
 */
class RebuildAction extends ImportActionBase
{
    public const string FIELD_CONFIRM = 'confirm';

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->resettable($record, $context)
            && $this->jobs($context)->runningOf((int) ($record['id'] ?? 0)) === null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $discard = $this->discardPlan($record, $context);
        $keeps = $discard === null
            ? self::text(
                $context,
                'rebuild.notice.keepsPlain',
                'The decisions of the conversion stay — the decisions in the maps, the modes of the areas, the areas marked as done and the first converted year. The target is built from them again — also in the areas marked as done.',
            )
            : self::text(
                $context,
                'rebuild.notice.keeps',
                'The decisions of the conversion stay — decisions in the maps: {decisions}, the modes of the areas, areas marked as done: {locked}, and the first converted year. The target is built from them again — also in the areas marked as done.',
                ['decisions' => $discard->approved, 'locked' => $discard->lockedAreas],
            );
        $counts = $this->resetCounts($context);
        $delete = match (true) {
            $counts === null => self::text(
                $context,
                'rebuild.notice.delete',
                'All data of the data source will be deleted. The users, the settings of the data source, AI and the snapshots stay.',
            ),
            $counts['rows'] === null => self::text(
                $context,
                'rebuild.notice.deleteTables',
                'Tables to be deleted: {tables} — all data of the data source. The users, the settings of the data source, AI and the snapshots stay.',
                ['tables' => $counts['tables']],
            ),
            default => self::text(
                $context,
                'rebuild.notice.deleteRows',
                'Tables to be deleted: {tables} (about {rows} rows) — all data of the data source. The users, the settings of the data source, AI and the snapshots stay.',
                ['tables' => $counts['tables'], 'rows' => $counts['rows']],
            ),
        };

        return new RecordActionDescriptor(
            self::text($context, 'rebuild.label', 'Rebuild from decisions'),
            RecordActionDescriptor::DANGER,
            dialog: new RecordActionDialog(
                self::text($context, 'rebuild.title', 'Rebuild the conversion from the decisions'),
                [
                    RecordActionField::notice('keeps', $keeps),
                    RecordActionField::notice('delete', $delete),
                    RecordActionField::notice('startOver', self::text(
                        $context,
                        'rebuild.notice.startOver',
                        'Do you want to discard the decisions too? Use Start from the beginning.',
                    )),
                    RecordActionField::notice('background', self::text(
                        $context,
                        'rebuild.notice.background',
                        'The action runs in the background and the data source cannot be used for a short while.',
                    )),
                    RecordActionField::checkbox(
                        self::FIELD_CONFIRM,
                        self::text($context, 'rebuild.confirm', 'I understand that the data of the data source will be deleted'),
                    ),
                ],
                submitLabel: self::text($context, 'rebuild.submit', 'Rebuild'),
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
        if (!$this->resettable($record, $context)) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'rebuild.notAvailable',
                'Rebuilding from the decisions is not possible now: the data source is not in the conversion mode or the source is locked.',
            ));
        }
        if (!$input->bool(self::FIELD_CONFIRM)) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'rebuild.notConfirmed',
                'Confirm that you understand that the data of the data source will be deleted.',
            ));
        }

        $sourceId = (int) ($record['id'] ?? 0);
        $jobs = $this->jobs($context);
        try {
            $job = $jobs->start(Job::KIND_REBUILD, $sourceId, Job::MODE_ALL, Job::ORIGIN_APP, user: $context->userId);
        } catch (JobConflict) {
            throw RecordActionValidationException::form(self::text($context, 'fetch.running', 'A job is already running for this source.'));
        }

        $code = SourceCode::parse((string) ($record['code'] ?? ''));
        if (!$this->spawner($dsConfig->getDataSourceDir())->spawnRebuild($code, $job->id)) {
            $jobs->finish($job->id, Job::STATE_FAILED, message: 'The background process could not be started.');
            throw RecordActionValidationException::form(self::text(
                $context,
                'fetch.spawnFailed',
                'The background job could not be started. The detail is in the server log.',
            ));
        }

        return RecordActionResult::success(self::text(
            $context,
            'rebuild.started',
            'Rebuilding from the decisions runs in the background. The progress is in the status bar, the result in the detail of the source.',
        ));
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
     * Co by Začít od začátku zahodilo — pro počty v první poznámce dialogu
     * (přepsatelné v testech). `null`, když plán nejde sestavit; dialog se
     * pak obejde bez čísel.
     *
     * @param array<string, mixed> $record
     */
    protected function discardPlan(array $record, RecordActionContext $context): ?DiscardPlan
    {
        try {
            return (new ConversionDiscard($context->db, $this->plan($context)))->plan((int) ($record['id'] ?? 0));
        } catch (\Throwable $e) {
            ErrorLogger::logException($e, 'Discard plan for the dialog of the action Rebuild from decisions');
            return null;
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
            ErrorLogger::logException($e, 'Reset plan for the dialog of the action Rebuild from decisions');
            return null;
        }
    }

    /** Spuštění úlohy na pozadí (přepsatelné v testech). */
    protected function spawner(string $dataSourceDir): JobSpawner
    {
        return new JobSpawner($dataSourceDir);
    }
}
