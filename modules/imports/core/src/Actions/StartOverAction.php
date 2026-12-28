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
use Shipard\Module\Imports\Core\Areas\ConversionDiscard;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobSpawner;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Akce **Začít od začátku** (#196 D146, D147, D149, D150): vrátí zdroj
 * převodu do stavu hned po načtení snímku — úloha na pozadí
 * `import-start-over` zahodí rozhodnutí převodu ({@see ConversionDiscard}:
 * mapy s položkami a návrhy včetně AI, způsoby a Hotovo oblastí, první
 * převáděný rok, parametry Nastavení z plánu), smaže data zdroje dat
 * a založí schéma znovu. Zůstanou snímky a přílohy, párování zdroje,
 * historie úloh, uživatelé, ostatní nastavení a AI; převod pak začíná
 * Úvodním nastavením.
 *
 * Kdy se nabízí, říká základ ({@see ConversionResetActionBase}) — stejně
 * jako Přestavět z rozhodnutí; na stránce Převod dat je jen akcí zdroje,
 * žádná rada na ni nevede. Dialog říká, co se zahodí (s počty z plánu
 * zahození — návrhy AI mají vlastní větu, když nějaké jsou: jejich
 * vytvoření stálo peníze), co se smaže, co zůstane a co bude pak, a chce
 * zaškrtnutí; to ověřuje až {@see execute()}.
 */
class StartOverAction extends ConversionResetActionBase
{
    protected function actionName(): string
    {
        return 'Start from the beginning';
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $discard = $this->discardPlan($record, $context);
        $fields = [
            RecordActionField::notice('discard', $discard === null
                ? self::text(
                    $context,
                    'startOver.notice.discardPlain',
                    'All decisions of the conversion will be discarded: the approved entries of the maps, the AI proposals, the modes of the areas, the Done marks, the scope of the conversion with the first converted year and the parameters of Settings from the settings areas.',
                )
                : self::text(
                    $context,
                    'startOver.notice.discard',
                    'All decisions of the conversion will be discarded: approved entries of the maps: {approved}, AI proposals: {aiProposals}, modes of areas: {decidedAreas}, Done marks: {lockedAreas}, the scope of the conversion with the first converted year and parameters of Settings from the settings areas: {settings}.',
                    [
                        'approved' => $discard->approved,
                        'aiProposals' => $discard->aiProposals,
                        'decidedAreas' => $discard->decidedAreas,
                        'lockedAreas' => $discard->lockedAreas,
                        'settings' => count($discard->settings),
                    ],
                )),
        ];
        if ($discard !== null && $discard->aiProposals > 0) {
            $fields[] = RecordActionField::notice('ai', self::text(
                $context,
                'startOver.notice.ai',
                'The AI proposals are discarded too — creating them cost money.',
            ));
        }

        $counts = $this->resetCounts($context);
        $fields[] = RecordActionField::notice('delete', match (true) {
            $counts === null => self::text(
                $context,
                'startOver.notice.delete',
                'All data of the data source will be deleted.',
            ),
            $counts['rows'] === null => self::text(
                $context,
                'startOver.notice.deleteTables',
                'Tables to be deleted: {tables} — all data of the data source.',
                ['tables' => $counts['tables']],
            ),
            default => self::text(
                $context,
                'startOver.notice.deleteRows',
                'Tables to be deleted: {tables} (about {rows} rows) — all data of the data source.',
                ['tables' => $counts['tables'], 'rows' => $counts['rows']],
            ),
        });
        $fields[] = RecordActionField::notice('keeps', self::text(
            $context,
            'startOver.notice.keeps',
            'The snapshots and the attachments stay (nothing is fetched again), as well as the pairing of the source, the job history, the users, the other settings of the data source and AI.',
        ));
        $fields[] = RecordActionField::notice('after', self::text(
            $context,
            'startOver.notice.after',
            'The conversion then starts with the choice of what to convert. The action runs in the background and the data source cannot be used for a short while.',
        ));
        $fields[] = RecordActionField::checkbox(
            self::FIELD_CONFIRM,
            self::text($context, 'startOver.confirm', 'I understand that the data of the data source and the decisions of the conversion will be deleted'),
        );

        return new RecordActionDescriptor(
            self::text($context, 'startOver.label', 'Start from the beginning'),
            RecordActionDescriptor::DANGER,
            dialog: new RecordActionDialog(
                self::text($context, 'startOver.title', 'Start the conversion from the beginning'),
                $fields,
                submitLabel: self::text($context, 'startOver.submit', 'Start from the beginning'),
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        // Podmínky se mohly změnit, co se detail vykreslil.
        if (!$this->resettable($record, $context)) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'startOver.notAvailable',
                'Starting from the beginning is not possible now: the data source is not in the conversion mode or the source is locked.',
            ));
        }
        if (!$input->bool(self::FIELD_CONFIRM)) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'startOver.notConfirmed',
                'Confirm that you understand that the data of the data source and the decisions of the conversion will be deleted.',
            ));
        }

        $this->startJob(
            $context,
            $record,
            Job::KIND_START_OVER,
            static fn (JobSpawner $spawner, SourceCode $code, int $jobId): bool => $spawner->spawnStartOver($code, $jobId),
        );

        return RecordActionResult::success(self::text(
            $context,
            'startOver.started',
            'Starting from the beginning runs in the background. The progress is in the status bar, the result in the detail of the source.',
        ));
    }
}
