<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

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
use Shipard\Module\Imports\Core\Raw\AttState;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Akce **Načíst nový snímek** na zdroji převodu (#185 D57, D58, task U5):
 * založí úlohu v evidenci a pustí na pozadí `shpd-ds raw-fetch <kód>
 * --job=<id>` — stejný příkaz jako z konzole ({@see JobSpawner}). V requestu
 * se nic nestahuje; průběh ukazuje stavový řádek, výsledek detail zdroje.
 *
 * Dialog nabízí celý snímek s přílohami, a u zdroje s aktivním snímkem,
 * který má seznam příloh, i jen přílohy. Nabízí se, dokud pro zdroj úloha
 * neběží — na jeden zdroj nejvýš jedna (D59).
 */
class FetchSnapshotAction extends FetchActionBase
{
    public const string FIELD_MODE = 'mode';

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->fetchable($record, $context)
            && $this->jobs($context)->runningOf((int) ($record['id'] ?? 0)) === null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $active = (new RawRegistry($context->db))->activeSnapshot((int) ($record['id'] ?? 0));

        $options = [[
            'value' => Job::MODE_SNAPSHOT,
            'label' => self::text($context, 'fetch.mode.snapshot', 'The whole snapshot with attachments'),
        ]];
        if (self::hasAttachmentList($active)) {
            $options[] = [
                'value' => Job::MODE_ATTACHMENTS,
                'label' => self::text($context, 'fetch.mode.attachments', 'Only the attachments of the active snapshot'),
            ];
        }

        return new RecordActionDescriptor(
            self::text($context, 'fetch.label', 'Fetch a new snapshot'),
            // Hlavní tlačítko, dokud je načtení snímku dalším krokem.
            $active === null ? RecordActionDescriptor::PRIMARY : RecordActionDescriptor::SECONDARY,
            dialog: new RecordActionDialog(
                self::text($context, 'fetch.title', 'Fetch a new snapshot of the source'),
                [
                    RecordActionField::select(
                        self::FIELD_MODE,
                        self::text($context, 'fetch.mode', 'What to fetch'),
                        $options,
                        required: true,
                        default: Job::MODE_SNAPSHOT,
                    ),
                    RecordActionField::notice('background', self::text(
                        $context,
                        'fetch.notice',
                        'The fetch runs in the background and may take tens of minutes. Its progress is in the status bar; the maps are refreshed after the new snapshot.',
                    )),
                ],
                submitLabel: self::text($context, 'fetch.submit', 'Fetch'),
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
        if (!$this->fetchable($record, $context)) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'fetch.notAvailable',
                'The snapshot cannot be fetched now: the source is locked or its pairing cannot be used.',
            ));
        }
        $sourceId = (int) ($record['id'] ?? 0);
        $mode = (string) $input->value(self::FIELD_MODE);
        $attachmentsOnly = $mode === Job::MODE_ATTACHMENTS;
        if ($attachmentsOnly && !self::hasAttachmentList((new RawRegistry($context->db))->activeSnapshot($sourceId))) {
            throw RecordActionValidationException::field(self::FIELD_MODE, self::text(
                $context,
                'fetch.noAttachments',
                'Only attachments can be fetched for a source with an active snapshot that lists attachments.',
            ));
        }

        $jobs = $this->jobs($context);
        try {
            $job = $jobs->start(Job::KIND_FETCH, $sourceId, $mode, Job::ORIGIN_APP, user: $context->userId);
        } catch (JobConflict) {
            throw RecordActionValidationException::form(self::text($context, 'fetch.running', 'A job is already running for this source.'));
        }

        $code = SourceCode::parse((string) ($record['code'] ?? ''));
        if (!$this->spawner($dsConfig->getDataSourceDir())->spawnFetch($code, $job->id, $attachmentsOnly)) {
            $jobs->finish($job->id, Job::STATE_FAILED, message: 'The background process could not be started.');
            throw RecordActionValidationException::form(self::text(
                $context,
                'fetch.spawnFailed',
                'The background job could not be started. The detail is in the server log.',
            ));
        }

        return RecordActionResult::success(self::text(
            $context,
            'fetch.started',
            'The snapshot is being fetched in the background. The progress is in the status bar, the result in the detail of the source.',
        ));
    }

    /** Spuštění úlohy na pozadí (přepsatelné v testech). */
    protected function spawner(string $dataSourceDir): JobSpawner
    {
        return new JobSpawner($dataSourceDir);
    }

    /** @param array<string, mixed>|null $snapshot aktivní snímek zdroje */
    private static function hasAttachmentList(?array $snapshot): bool
    {
        return $snapshot !== null && (string) ($snapshot['att_state'] ?? AttState::None->value) !== AttState::None->value;
    }
}
