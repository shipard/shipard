<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Page;

use Shipard\Core\Feed\FeedTexts;
use Shipard\Module\Imports\Core\Areas\AreaFocus;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Overview\NextStep;
use Shipard\Module\Imports\Core\Ui\AreaTelling;

/**
 * Hláška „Další krok“ stránky Převod dat (#185 D96) — jedna, podle první
 * nesplněné podmínky ({@see NextStep}). Text říká, co se má stát; akci,
 * která to provede, nese hlavní tlačítko stránky a karta kroku.
 */
final class NextStepNotice
{
    private const string JOB_KINDS = 'imports.core.jobKinds';
    private const string JOB_PHASES = 'imports.core.jobPhases';

    public function __construct(
        private readonly FeedTexts $texts,
        private readonly AreaTelling $telling,
    ) {
    }

    /**
     * @param AreaFocus|null $focus oblast plánu, na které převod stojí
     * @param bool $settingsArea ta oblast je oblast `settings` — rozhoduje se v Nastavení (D73)
     * @param bool $canFetch snímek jde načíst akcí z aplikace (zdroj je spárovaný a párování jde použít)
     * @return array<string, mixed> blok `notice`
     */
    public function of(
        NextStep $step,
        ConversionStatus $status,
        ?AreaFocus $focus,
        bool $settingsArea,
        bool $canFetch,
        string $sourceKind,
        int $itemsWithoutAccount = 0,
    ): array {
        $area = ['step' => (string) $focus?->stepName, 'area' => (string) $focus?->areaName];
        $t = $this->texts;

        return ['type' => 'notice', 'tone' => $step->tone()] + match ($step) {
            NextStep::JobRunning => [
                'title' => $t->t('next.jobRunning.title', 'A job is running: {kind}', [
                    'kind' => $this->telling->enumLabel(self::JOB_KINDS, (string) $status->runningJob?->kind),
                ]),
                'text'  => $this->jobText($status->runningJob),
            ],
            NextStep::RebuildFailed => [
                'title' => $t->t('next.rebuildFailed.title', 'Next step: rebuild from the decisions again'),
                'text'  => $t->t('next.rebuildFailed.text', 'Rebuilding from the decisions did not finish — the data source may be incomplete. Run the action Rebuild from decisions again.'),
            ],
            NextStep::StartOverFailed => [
                'title' => $t->t('next.startOverFailed.title', 'Next step: start from the beginning again'),
                'text'  => $t->t('next.startOverFailed.text', 'Starting from the beginning did not finish — the data source may be incomplete. Run the action Start from the beginning again.'),
            ],
            NextStep::FetchFailed => [
                'title' => $t->t('next.fetchFailed.title', 'Next step: fetch the snapshot again'),
                'text'  => $status->lastFetchState === Job::STATE_INTERRUPTED
                    ? $t->t('next.fetchInterrupted.text', 'The last fetch of the snapshot was interrupted — its process ended before it finished. Run the action Fetch a new snapshot again.')
                    : $t->t('next.fetchFailed.text', 'The last fetch of the snapshot failed: {message} Run the action Fetch a new snapshot again.', [
                        'message' => self::sentence($status->lastFetch?->message) ?? $t->t('next.noMessage', 'the reason was not recorded.'),
                    ]),
            ],
            // Spárovaný zdroj si snímek načte akcí; napojení nastavuje jen správce serveru (D54).
            NextStep::LoadSnapshot => [
                'title' => $t->t('next.loadSnapshot.title', 'Next step: load a snapshot'),
                'text'  => $canFetch
                    ? $t->t('next.fetchSnapshot.text', 'The source has no active snapshot. Run the action Fetch a new snapshot.')
                    : $t->t('next.loadSnapshot.text', 'The source has no active snapshot and it cannot be fetched from the application — the source is not paired with a remote source, or its pairing cannot be used (shpd-ds raw-source list says why). The pairing is set by the server administrator (shpd-ds raw-source set); until then a snapshot can be loaded by hand with shpd-ds raw-load.'),
            ],
            NextStep::EnableConnector => [
                'title' => $t->t('next.enableConnector.title', 'Next step: enable the connector'),
                'text'  => $t->t('next.enableConnector.text', 'The source kind {kind} has no connector in this data source. Enable the module that declares the connector.', ['kind' => $sourceKind]),
            ],
            NextStep::ReloadSnapshot => [
                'title' => $t->t('next.reloadSnapshot.title', 'Next step: load a new package'),
                'text'  => $t->t('next.reloadSnapshot.text', 'The snapshot was loaded before the load started to redact secret columns. Load a new package of the source.'),
            ],
            NextStep::Setup => [
                'title' => $t->t('next.setup.title', 'Next step: choose what to convert'),
                'text'  => $t->t('next.setup.text', 'The guide What to convert tells you what is converted, what Shipard fills in and what is left out — before anything is written.'),
            ],
            NextStep::SourceLocked => [
                'title' => $t->t('next.sourceLocked.title', 'The import source is locked'),
                'text'  => $t->t('next.sourceLocked.text', 'The source accepts no further snapshot and nothing is converted from it any more.'),
            ],
            NextStep::RefreshMaps => [
                'title' => $t->t('next.refreshMaps.title', 'Next step: refresh the maps'),
                'text'  => $t->t('next.refreshMaps.text', 'The maps are not refreshed for the active snapshot and the converted period. Run the action Refresh maps.'),
            ],
            NextStep::TakeSetup => [
                'title' => $t->t('next.takeSetup.title', 'Next step: {step} — take it from the source', $area),
                'text'  => $t->t(
                    'next.takeSetup.text',
                    'The source can fill areas of this step that nobody has decided yet ({count, number}). Run the action Take the initial setup from the source — or choose the mode of each area yourself.',
                    ['count' => (int) $focus?->takeSetup],
                ),
            ],
            NextStep::ChooseMode => [
                'title' => $t->t('next.chooseMode.title', 'Next step: {step} — {area}: choose the mode', $area),
                'text'  => $focus?->proposedMode === null
                    ? $t->t('next.chooseMode.text', 'Nobody has decided how the area is filled. Run the action Mode.')
                    : $t->t(
                        'next.chooseMode.proposed',
                        'Nobody has decided how the area is filled. Run the action Mode — the source proposes: {mode}. Reason: {reason}',
                        [
                            'mode'   => $this->telling->enumLabel(AreaTelling::AREA_MODES_CFG_ITEM, $focus->proposedMode->value),
                            'reason' => $focus->proposedReason,
                        ],
                    ),
            ],
            NextStep::RebuildForMode => [
                'title' => $t->t('next.rebuildForMode.title', 'Next step: {step} — {area}: Rebuild from decisions', $area),
                'text'  => $t->t('next.rebuildForMode.text', 'The area holds records converted from the source, but it is filled another way now. The change of the mode reaches the data only with the action Rebuild from decisions — or return the mode of the area to From the source.'),
            ],
            // Nabízené návrhy a položky bez návrhu jdou před Převést i Hotovo (#225 D11).
            NextStep::ApproveProposals => [
                'title' => $t->t('next.approveProposals.title', 'Next step: {step} — {area}: approve the proposals ({count, number})', $area + ['count' => (int) $focus?->proposals]),
                'text'  => $t->t('next.approveProposals.text', 'Shipard has a proposal for {entries}. The button Approve proposals approves them at once and says first what happens; the tab With a proposal lets you change them one by one.', ['entries' => $this->entries($focus, (int) $focus?->proposals)])
                    . $this->notWaitedFor($focus),
            ],
            NextStep::ChooseEntries => [
                'title' => $t->t('next.chooseEntries.title', 'Next step: {step} — {area}: {entries} without a proposal', $area + ['entries' => $this->entries($focus, (int) $focus?->toChoose)]),
                'text'  => $t->t('next.chooseEntries.text', 'Shipard has no proposal for them. The button shows them — choose the target of each, or choose Do not convert.')
                    . $this->notWaitedFor($focus),
            ],
            NextStep::DecideArea => $settingsArea ? [
                'title' => $t->t('next.decideSettings.title', 'Next step: {step} — {area}: decide the parameters ({count, number})', $area + ['count' => (int) $focus?->toDecide]),
                'text'  => $t->t('next.decideSettings.text', 'Parameters of the data source wait for a decision. Set them in Settings → Data source setup.'),
            ] : [
                'title' => $t->t('next.decideArea.title', 'Next step: {step} — {area}: decide {entries}', $area + ['entries' => $this->entries($focus, (int) $focus?->toDecide)]),
                'text'  => $t->t('next.decideArea.text', 'The button shows what waits for a decision — approve the proposals, or choose the target or Do not convert.'),
            ],
            // Schválené „zmapovat“ bez cíle (#195 D152): Převést je nevyřeší.
            NextStep::TargetMissing => [
                'title' => $t->t('next.targetMissing.title', 'Next step: {step} — {area}: the target of {entries} does not exist', $area + ['entries' => $this->entries($focus, (int) $focus?->targetMissing)]),
                'text'  => $t->t('next.targetMissing.text', 'The approved target is a record that is not in the target table — it was deleted, or two records hold its key. The button shows them: approve the new proposal, choose another target, or Do not convert.'),
            ],
            NextStep::TargetMissingLocked => [
                'title' => $t->t('next.targetMissingLocked.title', 'Next step: {step} — {area}: the target of {entries} does not exist', $area + ['entries' => $this->entries($focus, (int) $focus?->targetMissing)]),
                'text'  => $t->t('next.targetMissingLocked.text', 'The area is marked as done, but the approved target is a record that is not in the target table — it was deleted, or two records hold its key. Run the action Unlock (the areas of the later steps first) and decide them again.'),
            ],
            // Zbývají jen konflikty položek mapy (#225 D12): Převést je nevyřeší.
            NextStep::ResolveConflicts => [
                'title' => $t->t('next.resolveConflicts.title', 'Next step: {step} — {area}: resolve the conflicts ({count, number})', $area + ['count' => (int) $focus?->conflicts]),
                'text'  => $t->t('next.resolveConflicts.text', 'Convert has nothing more to write in the area — conflicts are left. The button Resolve the conflict shows them: where the code is held by another record, there is the button Resolve; mapping to an existing record or not converting is always possible.')
                    . ((int) $focus?->otherFindings > 0
                        ? ' ' . $t->t('next.resolveConflicts.findings', 'Others cannot be converted ({count, number}) — the button next to it shows why.', ['count' => (int) $focus?->otherFindings])
                        : ''),
            ],
            NextStep::ResolveConflictsLocked => [
                'title' => $t->t('next.resolveConflictsLocked.title', 'Next step: {step} — {area}: resolve the conflicts ({count, number})', $area + ['count' => (int) $focus?->conflicts]),
                'text'  => $t->t('next.resolveConflictsLocked.text', 'The area is marked as done, but conflicts are left in it and Convert will not change that. Run the action Unlock — it unlocks the areas of the later steps with it — and resolve the conflicts.'),
            ],
            // Bez zápisů zbývají nálezy, které převést nejdou (#225 D19).
            NextStep::ShowFindings => [
                'title' => $t->t('next.showFindings.title', 'Next step: {step} — {area}: see what cannot be converted ({count, number})', $area + ['count' => (int) $focus?->findings]),
                'text'  => $t->t('next.showFindings.text', 'Convert has nothing more to write in the area, and what is left cannot be converted. The button shows the conversion plan: each row with the reason and a link — decide it another way, or settle what it refers to.'),
            ],
            NextStep::ShowFindingsLocked => [
                'title' => $t->t('next.showFindingsLocked.title', 'Next step: {step} — {area}: see what cannot be converted ({count, number})', $area + ['count' => (int) $focus?->findings]),
                'text'  => $t->t('next.showFindingsLocked.text', 'The area is marked as done, but something in it cannot be converted and Convert will not change that. Run the action Unlock — it unlocks the areas of the later steps with it — and see the conversion plan of the area for the reasons.'),
            ],
            NextStep::ConvertArea => [
                'title' => $t->t('next.convertArea.title', 'Next step: {step} — {area}: Convert', $area),
                'text'  => match (true) {
                    $settingsArea => $t->t('next.convertSettings.text', 'The parameters of the data source do not match what the source proposes. Run the action Convert — it sets the undecided parameters. A parameter decided otherwise or one the source does not propose is a finding of the conversion plan.'),
                    $focus?->state === AreaState::LockedToConvert => $t->t('next.convertLocked.text', 'The area is marked as done, but its records do not match its decisions. Run the action Convert. If it reports a conflict, unlock the area and change the decisions.'),
                    default => $t->t('next.convertArea.text', 'The records of the area do not match the decisions of its map. Run the action Convert.'),
                },
            ],
            NextStep::ConvertAll => [
                'title' => $t->t('next.convertAll.title', 'Next step: Convert all (areas: {count, number})', ['count' => (int) $focus?->lockedToConvert]),
                'text'  => $t->t('next.convertAll.text', 'The areas marked as done hold decisions, but their records are missing in the data source or do not match them. Run the action Convert all — it builds the records step by step from the decisions.'),
            ],
            NextStep::LockArea => [
                'title' => $t->t('next.lockArea.title', 'Next step: {step} — {area}: mark as Done', $area),
                'text'  => $t->t('next.lockArea.text', 'The area is ready. Run the action Done — the next step opens when every area of this step is done.'),
            ],
            NextStep::CheckRecords => [
                'title' => $t->t('next.checkRecords.title', 'Next step: {step} — check the documents', $area),
                'text'  => $t->t('next.checkRecords.text', 'Nothing of the area is checked yet. Run the action Check — it goes through every record of the source without writing anything and says what Convert creates and what has a finding.'),
            ],
            NextStep::ConvertRecords => [
                'title' => $t->t('next.convertRecords.title', 'Next step: {step} — convert the documents', $area),
                'text'  => match (true) {
                    $focus?->state === AreaState::LockedToConvert => $t->t('next.convertRecordsLocked.text', 'The area is marked as done, but its records are missing in the data source. Run the action Convert — it runs in the background and builds them from the decisions again.'),
                    (int) $focus?->records?->toConvert() === 0 => $t->t('next.convertRecordsOutdated.text', 'The results of the area are not from a full Convert over the active snapshot. Run the action Convert — it goes through every record of the source; a converted record stays as it is.'),
                    default => $t->t(
                        'next.convertRecords.text',
                        'Records of the source wait for the conversion ({count, number}). Run the action Convert — it runs in the background and saves each record on its own; a record with a finding stays as it is.',
                        ['count' => (int) $focus?->records?->toConvert()],
                    ),
                },
            ],
            NextStep::ResolveRecords => [
                'title' => $t->t('next.resolveRecords.title', 'Next step: {step} — resolve the findings of the documents ({count, number})', $area + ['count' => (int) $focus?->records?->findings()]),
                'text'  => $t->t('next.resolveRecords.text', 'Convert has nothing more to convert, but records with a finding remain — the area cannot be marked as done while they last. The button Findings shows them; each says where it is resolved. Then run Check or Convert again.'),
            ],
            NextStep::Done => [
                'title' => $t->t('next.done.title', 'The conversion is done'),
                // Účty položek jdou doplnit i po dokončení — převod kvůli nim nedokončený není (#225 D9).
                'text'  => $t->t('next.done.text', 'Every area that is converted is marked as done.')
                    . ($itemsWithoutAccount > 0
                        ? ' ' . $t->t(
                            'next.done.itemAccounts',
                            'The account is left to fill in for {count, plural, one {# accounting item} other {# accounting items}}. You can do it any time.',
                            ['count' => $itemsWithoutAccount],
                        )
                        : ''),
            ],
        };
    }

    /** Co se v oblasti rozhoduje, jménem z plánu a s počtem — „14 účtů“ (#225 D21). */
    private function entries(?AreaFocus $focus, int $count): string
    {
        return EntryNouns::of($this->texts, $this->telling, $focus?->entryNoun, $count);
    }

    /** Dovětek rady rozhodovat položky, na které převod nečeká: oblast jde dokončit i bez nich. */
    private function notWaitedFor(?AreaFocus $focus): string
    {
        return match ($focus?->toDecide === 0 ? $focus->state : null) {
            AreaState::ToConvert => ' ' . $this->texts->t('next.notWaitedFor.convert', 'The conversion does not wait for them — the area can be converted without them.'),
            AreaState::Ready => ' ' . $this->texts->t('next.notWaitedFor.lock', 'The conversion does not wait for them — the area can be marked as done without them.'),
            default => '',
        };
    }

    /** Co o běžící úloze říct: fáze a u převodu záznamů počet hotových z celku. */
    private function jobText(?Job $job): string
    {
        $phase = ['phase' => $this->phaseName($job?->phase)];
        $progress = $job?->progress();
        return $progress !== null && $progress['unit'] === Job::UNIT_COUNT
            ? $this->texts->t(
                'next.jobRunning.count',
                'The job runs in the background (phase: {phase}, {done, number} of {total, number}). The page refreshes itself; the result will be here when the job finishes.',
                $phase + ['done' => $progress['done'], 'total' => $progress['total']],
            )
            : $this->texts->t(
                'next.jobRunning.text',
                'The job runs in the background (phase: {phase}). The page refreshes itself; the result will be here when the job finishes.',
                $phase,
            );
    }

    private function phaseName(?string $phase): string
    {
        return $phase === null
            ? $this->texts->t('next.phaseStarting', 'starting')
            : mb_strtolower($this->telling->enumLabel(self::JOB_PHASES, $phase));
    }

    /** Zpráva úlohy na jednom řádku; prázdná = `null`. */
    private static function sentence(?string $message): ?string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', (string) $message));
        return $message === '' ? null : $message;
    }
}
