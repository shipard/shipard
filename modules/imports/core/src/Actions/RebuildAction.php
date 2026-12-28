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
 * Akce **Přestavět z rozhodnutí** (#185 D72, #196 D146, D150): postaví
 * cílový zdroj dat převodu znovu z dosavadních rozhodnutí — úloha na pozadí
 * `import-rebuild` smaže data zdroje dat, založí schéma znovu, obnoví mapy
 * a převede oblasti z rozhodnutí, i ty označené Hotovo. Zůstanou uživatelé,
 * nastavení, AI a evidence převodu se snímky, mapami a rozhodnutími. Kdo
 * chce zahodit i rozhodnutí, použije Začít od začátku ({@see StartOverAction}).
 *
 * Kdy se nabízí, říká základ ({@see ConversionResetActionBase}). Dialog
 * začíná tím, co zůstane (D150) — s počty schválených rozhodnutí a oblastí
 * Hotovo z plánu zahození ({@see ConversionDiscard::plan()}, stejné čtení
 * jako Začít od začátku), pak říká, co se smaže (počty z plánu resetu),
 * a chce zaškrtnutí. To ověřuje až {@see execute()} — dialog akcí povinný
 * checkbox neumí.
 */
class RebuildAction extends ConversionResetActionBase
{
    protected function actionName(): string
    {
        return 'Rebuild from decisions';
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
        // Ručně doplněné účty položek přestavba nezachová (#225 D7).
        $kept = $this->keptValues($record, $context);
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
                    ...($kept === 0 ? [] : [RecordActionField::notice('keptValues', self::text(
                        $context,
                        'rebuild.notice.keptValues',
                        'Values filled in by hand that the decisions in the maps do not know: {count} (the account of an item). The rebuild does not keep them — decide the accounts in the map first if you want them.',
                        ['count' => $kept],
                    ))]),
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

        $this->startJob(
            $context,
            $record,
            Job::KIND_REBUILD,
            static fn (JobSpawner $spawner, SourceCode $code, int $jobId): bool => $spawner->spawnRebuild($code, $jobId),
        );

        return RecordActionResult::success(self::text(
            $context,
            'rebuild.started',
            'Rebuilding from the decisions runs in the background. The progress is in the status bar, the result in the detail of the source.',
        ));
    }
}
