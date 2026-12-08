<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Status;

use Shipard\Core\I18n\DisplayDate;
use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItem;
use Shipard\Core\Status\StatusItemProvider;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Raw\ByteSize;

/**
 * Položka stavového řádku s **běžící úlohou převodu** (#185 D60, task U6):
 * dokud na pozadí běží načtení snímku, vidí správce zdroje dat zdroj, fázi,
 * kdo a kdy úlohu spustil a při stahování průběh v bajtech.
 *
 * Položka je jen pro správce (sekce Import dat je jen jeho) a jen po dobu
 * běhu — úloha, kterou žádný proces nedělá (*Přerušeno*), ani výsledek
 * a chyba do stavového řádku nepatří; ty ukazuje detail zdroje (D61).
 * Víc úloh najednou je jedna položka s jejich počtem.
 */
final class ImportJobsStatusProvider implements StatusItemProvider
{
    public const ITEM_ID = 'imports.core.jobs';
    public const TEXTS_ITEM = ConversionStatusProvider::TEXTS_ITEM;
    public const PHASES_ITEM = 'imports.core.jobPhases';

    private const ORDER = 10;

    public function collect(StatusContext $context): array
    {
        if (!$context->isAdmin || !$context->hasTable(JobLog::TABLE)) {
            return [];
        }
        $jobs = JobLog::forDataSource($context->db, $context->dsConfig)->runningAll();
        if ($jobs === []) {
            return [];
        }
        $texts = $context->texts(self::TEXTS_ITEM);

        if (count($jobs) > 1) {
            $codes = array_values(array_unique(array_map(static fn (Job $job): string => (string) $job->sourceCode, $jobs)));
            sort($codes);
            return [new StatusItem(
                self::ITEM_ID,
                StatusItem::GROUP_JOBS,
                StatusItem::TONE_INFO,
                'cloud-download',
                $texts->t('jobs.label.many', 'Import jobs ({count})', ['count' => count($jobs)]),
                $texts->t('jobs.text.many', 'Import jobs running in the background: {count} (sources: {codes}).', [
                    'count' => count($jobs),
                    'codes' => implode(', ', $codes),
                ]),
                self::ORDER,
                [[
                    'id' => 'openSources',
                    'label' => $texts->t('conversion.action.sources', 'Open import sources'),
                    'kind' => 'open_viewer',
                    'target' => ['viewerId' => ConversionStatusProvider::SOURCES_VIEWER],
                ]],
            )];
        }

        $job = $jobs[0];
        $progress = $job->progress();

        $text = $texts->t('jobs.text.one', 'Source {code} — {phase}. Started by {who} at {when}.', [
            'code' => (string) $job->sourceCode,
            'phase' => $this->phase($context, $job),
            'who' => $this->who($context, $job),
            'when' => (string) DisplayDate::dateTime($job->startedAt, $context->language),
        ]);
        if ($progress !== null) {
            $text .= ' ' . ($progress['unit'] === Job::UNIT_BYTES
                ? $texts->t('jobs.text.progress', 'Downloaded {done} of {total}.', [
                    'done' => ByteSize::format($progress['done']),
                    'total' => ByteSize::format($progress['total']),
                ])
                : $texts->t('jobs.text.progressCount', 'Done {done} of {total}.', [
                    'done' => $progress['done'],
                    'total' => $progress['total'],
                ]));
        }

        // Štítek a ikona podle druhu úlohy (a režimu načtení snímku).
        [$icon, $label] = match (true) {
            $job->kind === Job::KIND_REBUILD => ['refresh', $texts->t('jobs.label.rebuild', 'Rebuilding from decisions')],
            $job->kind === Job::KIND_START_OVER => ['refresh', $texts->t('jobs.label.startOver', 'Starting from the beginning')],
            $job->kind === Job::KIND_RECORDS && $job->mode === Job::MODE_CHECK => ['list-check', $texts->t('jobs.label.recordsCheck', 'Checking documents')],
            $job->kind === Job::KIND_RECORDS => ['refresh', $texts->t('jobs.label.records', 'Converting documents')],
            $job->mode === Job::MODE_ATTACHMENTS => ['cloud-download', $texts->t('jobs.label.attachments', 'Fetching attachments')],
            default => ['cloud-download', $texts->t('jobs.label.fetch', 'Fetching a snapshot')],
        };

        return [new StatusItem(
            self::ITEM_ID,
            StatusItem::GROUP_JOBS,
            StatusItem::TONE_INFO,
            $icon,
            $label,
            $text,
            self::ORDER,
            [[
                'id' => 'openSource',
                'label' => $texts->t('jobs.action.source', 'Open the import source'),
                'kind' => 'open_viewer',
                'target' => ['viewerId' => ConversionStatusProvider::SOURCES_VIEWER, 'recordId' => $job->sourceId],
            ]],
            $progress === null ? null : ['done' => $progress['done'], 'total' => $progress['total']],
        )];
    }

    /** Název fáze z číselníku v jazyce uživatele; úloha před první fází teprve startuje. */
    private function phase(StatusContext $context, Job $job): string
    {
        if ($job->phase === null) {
            return $context->texts(self::TEXTS_ITEM)->t('jobs.phase.starting', 'starting');
        }
        $phases = $context->config?->cfgItem(self::PHASES_ITEM);
        $name = is_array($phases) ? ($phases[$job->phase]['name'] ?? null) : null;
        return is_string($name) && $name !== '' ? mb_strtolower($name) : $job->phase;
    }

    /** Kdo úlohu spustil: uživatel aplikace jménem, běh z konzole uživatelem systému. */
    private function who(StatusContext $context, Job $job): string
    {
        $texts = $context->texts(self::TEXTS_ITEM);
        if ($job->origin === Job::ORIGIN_CLI) {
            return $texts->t('jobs.who.console', '{user} (console)', ['user' => $job->osUser ?? '?']);
        }
        if ($job->user !== null) {
            $user = $context->db->fetchRow('SELECT [full_name], [login] FROM [core_system_users] WHERE [id] = %i', $job->user);
            foreach (['full_name', 'login'] as $column) {
                $value = trim((string) ($user[$column] ?? ''));
                if ($value !== '') {
                    return $value;
                }
            }
        }
        return $texts->t('jobs.who.unknown', 'an unknown user');
    }
}
