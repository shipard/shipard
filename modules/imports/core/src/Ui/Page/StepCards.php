<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui\Page;

use Shipard\Core\Feed\FeedTexts;
use Shipard\Core\Page\PageCard;
use Shipard\Core\Page\PageCardBody;
use Shipard\Core\Page\PageItem;
use Shipard\Core\Viewer\Detail\ActionsContent;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Areas\StepStatus;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Overview\AreaAdvice;
use Shipard\Module\Imports\Core\Ui\AreaTelling;

/**
 * Karty kroků a položky oblastí stránky Převod dat (#185 D97, D98) —
 * skládání nad stavem plánu, bez databáze: co karta a položka ukáže, je
 * vlastnost stavu kroku a oblasti; akce jim vybírá {@see PageActions}.
 */
final class StepCards
{
    /** Karta radí pro první nedokončenou oblast kroku. */
    public const string ADVISE_AREA = 'area';
    /** Karta radí zvolit první převáděný rok (krok Úvodní nastavení). */
    public const string ADVISE_YEAR = 'year';
    /** Karta neradí — převod stojí na něčem před plánem (snímek, mapy, běžící úloha). */
    public const string ADVISE_NONE = 'none';

    public function __construct(
        private readonly FeedTexts $texts,
        private readonly AreaTelling $telling,
    ) {
    }

    /**
     * Rada pro krok: rada pro jeho první nedokončenou oblast — stejná jako
     * „Další krok“ pro oblast, na které převod stojí.
     *
     * @param int $takeSetup kolik nerozhodnutých oblastí kroku Úvodní
     *        nastavení umí zdroj dodat; mimo ten krok 0
     */
    public static function advice(StepStatus $step, int $takeSetup = 0): ?AreaAdvice
    {
        $area = $step->firstOpenArea();
        return $area === null ? null : AreaAdvice::ofArea($area, $takeSetup);
    }

    /**
     * Kroky, na které krok čeká: kroky z `requires`, které nejsou hotové.
     *
     * @param list<StepStatus> $steps všechny kroky plánu
     * @return list<string> názvy kroků v pořadí plánu
     */
    public static function waitingFor(StepStatus $step, array $steps): array
    {
        $names = [];
        foreach ($steps as $other) {
            if ($other->state !== StepState::Done && in_array($other->step->id, $step->step->requires, true)) {
                $names[] = $other->step->name;
            }
        }
        return $names;
    }

    /**
     * Karta kroku (D97). Tělo je vždy líné — čte cílová data.
     *
     * @param int $position pořadí kroku v plánu od jedné
     * @param list<StepStatus> $steps všechny kroky plánu
     * @param bool $open krok, na kterém převod stojí
     * @param array<int, string> $users id uživatele → jméno
     * @param array<string, mixed>|null $action hlavní akce karty — rada pro první nedokončenou oblast
     * @param string $advise co karta radí ({@see ADVISE_AREA} / {@see ADVISE_YEAR} / {@see ADVISE_NONE})
     */
    public function card(
        StepStatus $step,
        int $position,
        array $steps,
        bool $open,
        int $takeSetup,
        array $users,
        ?array $action,
        string $advise = self::ADVISE_AREA,
    ): PageCard {
        $waiting = $step->state === StepState::Locked;
        $done = $step->state === StepState::Done;

        return new PageCard(
            id: $step->step->id,
            title: $position . ' · ' . $step->step->name,
            subtitle: match (true) {
                $waiting => null,
                $done => $this->finished($step, $users),
                $advise === self::ADVISE_NONE => null,
                $advise === self::ADVISE_YEAR => $this->yearText(),
                default => $this->adviceText($step, $takeSetup),
            },
            badges: [$this->stepBadge($step, $steps)],
            tone: match ($step->state) {
                StepState::Done => PageCard::TONE_SUCCESS,
                StepState::Mismatch => PageCard::TONE_WARNING,
                default => PageCard::TONE_NEUTRAL,
            },
            muted: $waiting,
            open: $open,
            // Čekající krok akce nemá; hotovému není co radit.
            action: $waiting || $done ? null : $action,
            lazy: true,
        );
    }

    /**
     * Karta **Mimo rozsah** (#225 D2): oblasti, které se podle vybraného
     * rozsahu nepřevádějí — sbalená a tlumená, se jmenným seznamem
     * a akcí, která otevře průvodce rozsahem. Není to krok plánu.
     *
     * @param list<AreaStatus> $areas vynechané oblasti v pořadí plánu
     * @param array<string, mixed>|null $scopeAction akce záznamu zdroje, která rozsah mění; `null` = uživatel ji nemá
     */
    public function outOfScope(string $id, array $areas, ?array $scopeAction): PageCard
    {
        $blocks = [[
            'type' => 'text',
            'text' => $this->texts->t('card.outOfScopeText', 'Not converted: {areas}.', [
                'areas' => implode(', ', array_map(static fn (AreaStatus $area): string => $area->area->name, $areas)),
            ]),
        ]];
        if ($scopeAction !== null) {
            // Tlumená karta tlačítka v hlavičce nemá — akce je v jejím těle.
            $blocks[] = ActionsContent::block([[
                'label'   => $this->texts->t('action.addToScope', 'Add to the conversion'),
                'variant' => 'secondary',
            ] + $scopeAction]);
        }
        return new PageCard(
            id: $id,
            title: $this->texts->t('card.outOfScope', 'Out of scope'),
            muted: true,
            body: new PageCardBody(content: ['type' => 'composite', 'blocks' => $blocks]),
        );
    }

    /**
     * Položka oblasti v těle karty (D98).
     *
     * @param array<string, mixed>|null $link odkaz do detailu oblasti
     * @param array<string, mixed>|null $action hlavní akce podle stavu oblasti
     * @param list<array<string, mixed>> $menu ostatní akce oblasti
     * @param list<array<string, mixed>> $preview bloky náhledu oblasti
     * @param Job|null $job běžící úloha převodu záznamů této oblasti — řádek
     *        pod názvem ukáže její průběh (akci oblast po tu dobu nemá)
     * @param array<string, mixed>|null $besides vedlejší tlačítko vedle hlavní akce (#225 D11)
     * @param string|null $changes co Převést změní u oblasti, která už převedená byla ({@see AreaChanges})
     * @param bool $added oblast přibyla změnou výběru a ještě není hotová (`scope_added`) — štítek „Nové“
     * @param string|null $note věta navíc na konec řádku pod názvem
     * @param string|null $findings co v oblasti nejde převést a proč ({@see AreaFindings}, #225 D19)
     */
    public function item(
        AreaStatus $area,
        ?array $link,
        ?array $action,
        array $menu,
        array $preview,
        ?Job $job = null,
        ?array $besides = null,
        ?string $changes = null,
        bool $added = false,
        ?string $note = null,
        ?string $findings = null,
    ): PageItem {
        $badges = [$this->areaBadge($area)];
        if ($added && $area->state !== AreaState::Done) {
            $badges[] = ['label' => $this->texts->t('badge.added', 'New'), 'style' => 'primary'];
        }

        return new PageItem(
            id: $area->area->id,
            title: $this->telling->areaTitle($area),
            link: $link,
            meta: $this->meta($area, $job, $changes, $note, $findings),
            badges: $badges,
            action: $action,
            actions: $menu,
            content: $preview === [] ? null : ['type' => 'composite', 'blocks' => $preview],
            secondary: $besides,
        );
    }

    /**
     * Řádek pod názvem oblasti: průběh běžící úlohy převodu záznamů,
     * u hotové oblasti, která potřebuje dorozhodnout, „Bylo hotovo“,
     * způsob, u nerozhodnuté oblasti návrh zdroje, počty, čas posledního
     * Převést a co Převést změní (#225 D16). Věta o změnách zastoupí počty,
     * když kromě zápisů nic nezbývá.
     *
     * @param string|null $changes věta z {@see AreaChanges}
     * @param string|null $note věta navíc na konec
     * @param string|null $findings věta z {@see AreaFindings} — konflikty vedle zápisů a co nejde převést
     */
    public function meta(AreaStatus $area, ?Job $job = null, ?string $changes = null, ?string $note = null, ?string $findings = null): ?string
    {
        $parts = $job === null ? [] : [$this->jobProgress($job)];
        if ($area->hasNewValues()) {
            $parts[] = $this->texts->t('item.wasDone', 'Was done');
        }
        // Nerozhodnutý způsob říká už štítek stavu — řádek ho neopakuje.
        if ($area->mode !== AreaMode::Undecided) {
            $parts[] = $this->telling->enumLabel(AreaTelling::AREA_MODES_CFG_ITEM, $area->mode->value);
        }
        if ($area->mode === AreaMode::Undecided && $area->proposedMode() !== null) {
            $parts[] = $this->texts->t('item.proposed', 'the source proposes: {mode}', [
                'mode' => $this->telling->enumLabel(AreaTelling::AREA_MODES_CFG_ITEM, $area->proposedMode()->value),
            ]);
        }
        // Počty „k zápisu“ říká věta o změnách líp — zůstávají, jen když je i co rozhodnout nebo vyřešit.
        $onlyWrites = $changes !== null && $area->toDecide() + $area->mapPending === 0
            && $area->findings() + count($area->convertFindings()) === 0;
        if (!$onlyWrites) {
            $parts[] = (string) $this->telling->areaCounts($area);
        }
        $parts[] = (string) $this->telling->notWaitedFor($area);
        $converted = $this->telling->dateTime($area->convertedAt());
        if ($converted !== null && $converted !== '') {
            $parts[] = $this->texts->t('item.converted', 'converted {when}', ['when' => $converted]);
        }
        $parts[] = (string) $changes;
        $parts[] = (string) $findings;
        $parts[] = (string) $note;
        $parts = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
        return $parts === [] ? null : implode(' · ', $parts);
    }

    /**
     * Průběh úlohy převodu záznamů: co běží a kolik záznamů je hotovo
     * z celku — běh s filtrem celek nezná, úloha před prvním hlášením ani
     * počet.
     */
    public function jobProgress(Job $job): string
    {
        $label = $job->mode === Job::MODE_CHECK
            ? $this->texts->t('item.jobCheck', 'Checking documents')
            : $this->texts->t('item.jobConvert', 'Converting documents');
        $progress = $job->progress();
        if ($progress !== null && $progress['unit'] === Job::UNIT_COUNT) {
            return $this->texts->t('item.jobProgress', '{job}: {done, number} / {total, number}', [
                'job'   => $label,
                'done'  => $progress['done'],
                'total' => $progress['total'],
            ]);
        }
        // Běh s filtrem celek nezná — `progress()` ho bez celku nevrací.
        return in_array($job->phase, Job::COUNT_PHASES, true) && $job->progressDone !== null
            ? $this->texts->t('item.jobDone', '{job}: {done, number}', ['job' => $label, 'done' => $job->progressDone])
            : $this->texts->t('item.jobStarting', '{job}…', ['job' => $label]);
    }

    /** @return array{label: string, style: string} */
    private function areaBadge(AreaStatus $area): array
    {
        // Hotová oblast, které přibyly hodnoty k rozhodnutí (#225 D16) — místo „Hotovo“.
        if ($area->hasNewValues()) {
            return ['label' => $this->texts->t('badge.needsDeciding', 'Needs more decisions'), 'style' => 'warning'];
        }
        // Konflikty, které Převést nezmění, s počtem (#225 D12).
        if ($area->state === AreaState::Conflict) {
            return [
                'label' => $this->texts->t('badge.conflict', 'Conflict ({count, number})', ['count' => $area->conflictsToResolve()]),
                'style' => $this->telling->enumStyle(AreaTelling::AREA_STATES_CFG_ITEM, $area->state->value),
            ];
        }
        // Nálezy, které převést nejdou, s počtem (#225 D19).
        if ($area->state === AreaState::Findings) {
            return [
                'label' => $this->texts->t('badge.findings', 'Cannot be converted ({count, number})', ['count' => $area->findingsToShow()]),
                'style' => $this->telling->enumStyle(AreaTelling::AREA_STATES_CFG_ITEM, $area->state->value),
            ];
        }
        return [
            'label' => $this->telling->enumLabel(AreaTelling::AREA_STATES_CFG_ITEM, $area->state->value),
            // Hotová oblast k převedení a data z jiného způsobu varují jako v seznamu oblastí.
            'style' => in_array($area->state, [AreaState::LockedToConvert, AreaState::Mismatch], true)
                ? 'warning'
                : $this->telling->enumStyle(AreaTelling::AREA_STATES_CFG_ITEM, $area->state->value),
        ];
    }

    /**
     * @param list<StepStatus> $steps
     * @return array{label: string, style: string}
     */
    private function stepBadge(StepStatus $step, array $steps): array
    {
        $style = $this->telling->enumStyle(AreaTelling::STEP_STATES_CFG_ITEM, $step->state->value);
        $waitingFor = $step->state === StepState::Locked ? self::waitingFor($step, $steps) : [];
        if ($waitingFor !== []) {
            return ['label' => $this->texts->t('card.waitingFor', 'Waiting for: {steps}', ['steps' => implode(', ', $waitingFor)]), 'style' => $style];
        }
        return [
            'label' => $this->telling->enumLabel(AreaTelling::STEP_STATES_CFG_ITEM, $step->state->value),
            'style' => in_array($step->state, [StepState::LockedToConvert, StepState::Mismatch], true) ? 'warning' : $style,
        ];
    }

    /**
     * Kdy a kdo krok dokončil — poslední Hotovo mezi jeho oblastmi.
     *
     * @param array<int, string> $users
     */
    private function finished(StepStatus $step, array $users): string
    {
        $last = null;
        $lastAt = null;
        foreach ($step->areas as $area) {
            $at = self::stamp($area->row['locked_at'] ?? null);
            if ($at !== null && ($lastAt === null || $at > $lastAt)) {
                $lastAt = $at;
                $last = $area;
            }
        }
        $when = $this->telling->dateTime($last?->row['locked_at'] ?? null);
        if ($when === null || $when === '') {
            return $this->texts->t('card.done', 'Finished');
        }
        $who = $users[(int) ($last?->row['locked_by'] ?? 0)] ?? '';
        return $who === ''
            ? $this->texts->t('card.doneAt', 'Finished {when}', ['when' => $when])
            : $this->texts->t('card.doneBy', 'Finished {when} — {who}', ['when' => $when, 'who' => $who]);
    }

    /** Co se v oblasti rozhoduje, jménem z plánu a s počtem — „14 účtů“ (#225 D21). */
    private function entries(AreaStatus $area, int $count): string
    {
        return EntryNouns::of($this->texts, $this->telling, $area->area->entryNoun, $count);
    }

    /** Věta o tom, na čem krok stojí — rada pro jeho první nedokončenou oblast. */
    private function adviceText(StepStatus $step, int $takeSetup): string
    {
        $area = $step->firstOpenArea();
        $advice = self::advice($step, $takeSetup);
        if ($area === null || $advice === null) {
            // Oblasti jsou hotové a krok ne: Úvodní nastavení bez prvního převáděného roku.
            return $this->yearText();
        }
        $name = ['area' => $area->area->name];
        $t = $this->texts;
        return match ($advice) {
            AreaAdvice::TakeSetup => $t->t('advice.takeSetup', '{area}: the source can supply the initial setup — take it from the source', $name),
            AreaAdvice::ChooseMode => $area->proposedMode() === null
                ? $t->t('advice.chooseMode', '{area}: choose the mode', $name)
                : $t->t('advice.chooseModeProposed', '{area}: choose the mode — the source proposes: {mode}', $name + [
                    'mode' => $this->telling->enumLabel(AreaTelling::AREA_MODES_CFG_ITEM, $area->proposedMode()->value),
                ]),
            AreaAdvice::RefreshMaps => $t->t('advice.refreshMaps', '{area}: the map is not current — refresh the maps', $name),
            AreaAdvice::Rebuild => $t->t('advice.rebuild', '{area}: data from another mode — Rebuild from decisions', $name),
            // Co zbývá rozhodnout, jde před Převést i Hotovo (#225 D11); na co převod nečeká, rada řekne.
            AreaAdvice::ApproveProposals => $area->toDecide() + $area->mapPending > 0
                ? $t->t('advice.approveProposals', '{area}: approve the proposals ({count, number})', $name + ['count' => $area->proposalsToApprove()])
                : $t->t(
                    'advice.approveProposalsOptional',
                    '{area}: approve the proposals ({count, number}) — the conversion does not wait for them',
                    $name + ['count' => $area->proposalsToApprove()],
                ),
            AreaAdvice::Choose => $area->toDecide() + $area->mapPending > 0
                ? $t->t('advice.choose', '{area}: {entries} without a proposal — choose the target', $name + ['entries' => $this->entries($area, $area->offeredToChoose())])
                : $t->t(
                    'advice.chooseOptional',
                    '{area}: {entries} without a proposal — the conversion does not wait for them',
                    $name + ['entries' => $this->entries($area, $area->offeredToChoose())],
                ),
            AreaAdvice::Decide => $area->area->isSettings()
                ? $t->t('advice.decideSettings', '{area}: decide the parameters ({count, number})', $name + ['count' => $area->toDecide()])
                : $t->t('advice.decide', '{area}: decide {entries}', $name + ['entries' => $this->entries($area, $area->toDecide() + $area->mapPending)]),
            AreaAdvice::TargetMissing => $t->t('advice.targetMissing', '{area}: the target of {entries} does not exist — decide them again', $name + [
                'entries' => $this->entries($area, $area->targetMissingToDecide()),
            ]),
            AreaAdvice::TargetMissingLocked => $t->t('advice.targetMissingLocked', '{area}: the target of {entries} does not exist — unlock the area and decide them again', $name + [
                'entries' => $this->entries($area, $area->targetMissingToDecide()),
            ]),
            AreaAdvice::ResolveConflicts => $t->t('advice.resolveConflicts', '{area}: conflicts to resolve ({count, number}) — Convert will not change them', $name + [
                'count' => $area->conflictsToResolve(),
            ]),
            AreaAdvice::ResolveConflictsLocked => $t->t('advice.resolveConflictsLocked', '{area}: conflicts to resolve ({count, number}) — unlock the area and resolve them', $name + [
                'count' => $area->conflictsToResolve(),
            ]),
            AreaAdvice::ShowFindings => $t->t('advice.showFindings', '{area}: what cannot be converted ({count, number}) — Convert will not change it, see why', $name + [
                'count' => $area->findingsToShow(),
            ]),
            AreaAdvice::ShowFindingsLocked => $t->t('advice.showFindingsLocked', '{area}: what cannot be converted ({count, number}) — unlock the area and see why', $name + [
                'count' => $area->findingsToShow(),
            ]),
            AreaAdvice::Convert => $t->t('advice.convert', '{area}: the records do not match the decisions — Convert', $name),
            // Hotovo zamkne i položky, na které převod nečeká (#225 D4) — rada je řekne předem.
            AreaAdvice::Lock => $area->optionalToDecide() === 0
                ? $t->t('advice.lock', '{area}: ready — mark as Done', $name)
                : $t->t(
                    'advice.lockOptional',
                    '{area}: ready — mark as Done (left to choose: {count, number}, the conversion does not wait for them)',
                    $name + ['count' => $area->optionalToDecide()],
                ),
            AreaAdvice::CheckRecords => $t->t('advice.checkRecords', '{area}: not checked yet — Check', $name),
            AreaAdvice::ConvertRecords => $t->t('advice.convertRecords', '{area}: to convert {count, number} — Convert', $name + [
                'count' => (int) $area->records?->toConvert(),
            ]),
            AreaAdvice::ResolveRecords => $t->t('advice.resolveRecords', '{area}: findings ({count, number}) — resolve them', $name + [
                'count' => (int) $area->records?->findings(),
            ]),
        };
    }

    private function yearText(): string
    {
        return $this->texts->t('advice.setupYear', 'Nothing is chosen for the conversion yet — What to convert');
    }

    private static function stamp(mixed $value): ?int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        $stamp = is_string($value) && $value !== '' ? strtotime($value) : false;
        return $stamp === false ? null : $stamp;
    }
}
