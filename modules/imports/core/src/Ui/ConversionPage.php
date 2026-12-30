<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Feed\FeedTexts;
use Shipard\Core\I18n\DisplayDate;
use Shipard\Core\Page\ContentPage;
use Shipard\Core\Page\PageCardBody;
use Shipard\Core\Page\PageContext;
use Shipard\Core\Page\PageResult;
use Shipard\Module\Imports\Core\Actions\ResolveConflictAction;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStatus;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanShare;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Areas\Records\RecordsReader;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Areas\SettingsDiffReader;
use Shipard\Module\Imports\Core\Areas\SetupFromSource;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\Standard\StandardReader;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Areas\StepStatus;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Overview\AreaAdvice;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Overview\NextStep;
use Shipard\Module\Imports\Core\Overview\ScopeAdded;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\SourceState;
use Shipard\Module\Imports\Core\Status\ConversionStatusProvider;
use Shipard\Module\Imports\Core\Ui\Page\AreaChanges;
use Shipard\Module\Imports\Core\Ui\Page\AreaFindings;
use Shipard\Module\Imports\Core\Ui\Page\ItemAccountsCard;
use Shipard\Module\Imports\Core\Ui\Page\NextStepNotice;
use Shipard\Module\Imports\Core\Ui\Page\PageActions;
use Shipard\Module\Imports\Core\Ui\Page\PageScope;
use Shipard\Module\Imports\Core\Ui\Page\StepCards;
use Shipard\Module\Imports\Core\Ui\Preview\AreaPreviews;
use Shipard\Module\Imports\Core\Ui\Preview\PreviewContext;

/**
 * Stránka **Převod dat** (#185 D95–D99) — hlavní vstup do převodu: hlavička
 * zdroje převodu, „Další krok“ s hlavní akcí, akce zdroje a karta na každý
 * krok plánu; po rozbalení karty oblasti kroku se stavem, akcemi a náhledem
 * toho, co převod v cíli postavil.
 *
 * U zdroje s vybraným rozsahem (#225 D2) stránka mezi kroky ukazuje jen
 * to, co se převádí: krok jen z vynechaných oblastí se nekreslí, karty se
 * číslují bez mezer a vynechané oblasti jmenuje poslední karta Mimo rozsah
 * ({@see PageScope}). Zdroj bez rozsahu vypadá jako dřív.
 *
 * Stránka jen čte. Co se má stát, provedou akce záznamu zdroje převodu
 * a oblasti (`recordActions`) a navigace — po akci se stránka načte znovu,
 * při běžící úloze se obnovuje sama. Týká se jediného otevřeného zdroje
 * převodu (D75); bez něj ukáže jen hlášku.
 *
 * Kde se co rozhoduje: další krok {@see ConversionStatus::nextStep()}, rada
 * pro oblast {@see AreaAdvice}, karty a položky {@see StepCards}, výběr
 * akce {@see PageActions}, náhledy {@see AreaPreviews}.
 */
class ConversionPage implements ContentPage
{
    public const string PAGE_ID = ConversionStatusProvider::PAGE;
    public const string TEXTS_ITEM = 'imports.core.pageTexts';
    public const string SOURCES_VIEWER = ConversionStatusProvider::SOURCES_VIEWER;

    /** Karta s oblastmi mimo vybraný rozsah — není krok plánu. */
    public const string CARD_OUT_OF_SCOPE = 'outOfScope';
    /** Oblast, jejíž způsob říká hlavička stránky (účtový rozvrh). */
    private const string AREA_ACCOUNTS = 'accounts';

    /** Za kolik sekund se stránka načte znovu, dokud pro zdroj běží úloha. */
    public const int REFRESH_SECONDS = 5;

    /** Další kroky, které říká plán převodu — oblast, na které převod stojí. */
    private const array PLAN_STEPS = [
        NextStep::TakeSetup,
        NextStep::ChooseMode,
        NextStep::RebuildForMode,
        NextStep::ApproveProposals,
        NextStep::ChooseEntries,
        NextStep::DecideArea,
        NextStep::TargetMissing,
        NextStep::TargetMissingLocked,
        NextStep::ResolveConflicts,
        NextStep::ResolveConflictsLocked,
        NextStep::ShowFindings,
        NextStep::ShowFindingsLocked,
        NextStep::ConvertArea,
        NextStep::ConvertAll,
        NextStep::LockArea,
        NextStep::CheckRecords,
        NextStep::ConvertRecords,
        NextStep::ResolveRecords,
        NextStep::Done,
    ];

    public function build(PageContext $ctx): PageResult
    {
        $texts = $ctx->texts(self::TEXTS_ITEM);
        $title = $texts->t('page.title', 'Data conversion');
        $source = $this->openSource($ctx);
        if ($source === null) {
            return $this->withoutSource($ctx, $texts, $title);
        }

        $status = $this->status($ctx, $source);
        $plan = $this->planStatus($ctx, $source, $status);
        // Akce záznamu, kterých se stránka ptá, čtou stav plánu a definice tabulek odtud — nenačítají si je každá znovu.
        return PlanShare::during(
            $ctx->db,
            $source,
            $plan,
            $ctx->tables,
            fn (): PageResult => $this->page($ctx, $texts, $title, $source, $status, $plan),
        );
    }

    /** @param array<string, mixed> $source */
    private function page(PageContext $ctx, FeedTexts $texts, string $title, array $source, ConversionStatus $status, PlanStatus $plan): PageResult
    {
        $telling = new AreaTelling($ctx->config, $ctx->language);
        $sourceId = (int) $source['id'];
        $actions = new PageActions($ctx->recordActions(RawRegistry::SOURCES, $source, $sourceId), $telling, $texts);
        $cards = new StepCards($texts, $telling);

        $focus = $plan->focus();
        $next = $status->nextStep($focus);
        $current = $plan->currentStep();
        $takeSetup = count(SetupFromSource::candidates($plan));

        $main = $this->mainAction($ctx, $next, $current, $takeSetup, $actions);
        $openSource = [
            'id'      => 'openSource',
            'label'   => $texts->t('action.openSource', 'Import source {code}', ['code' => (string) $source['code']]),
            'kind'    => 'open_viewer',
            'variant' => 'secondary',
            'target'  => ['viewerId' => self::SOURCES_VIEWER, 'recordId' => $sourceId],
        ];
        $menu = $actions->sourceMenu($main);

        $users = $this->userNames($ctx, array_map(static fn (AreaStatus $area): mixed => $area->row['locked_by'] ?? null, $plan->areas()));
        $scope = PageScope::of($source, $this->plan($ctx));
        $stepCards = [];
        $position = 0;
        foreach ($plan->steps as $step) {
            // Krok jen z oblastí mimo rozsah se nekreslí; čísla karet jdou bez mezer.
            if ($scope->shown($step) === []) {
                continue;
            }
            $position++;
            $stepTakeSetup = $step->step->id === ConversionPlan::STEP_SETUP ? $takeSetup : 0;
            $advise = self::advise($next, $step);
            $stepCards[] = $cards->card(
                $step,
                $position,
                $plan->steps,
                $current !== null && $step->step->id === $current->step->id,
                $stepTakeSetup,
                $users,
                match ($advise) {
                    StepCards::ADVISE_AREA => $this->stepAction($ctx, $step, $stepTakeSetup, $actions),
                    StepCards::ADVISE_YEAR => $actions->source(PageActions::SCOPE),
                    default => null,
                },
                $advise,
            );
        }
        // Doplnit účty položek (#225 D9) — není krok plánu: Další krok ani dokončení převodu ji nečtou.
        $itemAccounts = new ItemAccountsCard($ctx, $texts, $telling);
        $withoutAccount = $itemAccounts->remaining($plan);
        $accountsCard = $itemAccounts->card($plan, $withoutAccount);
        if ($accountsCard !== null) {
            $stepCards[] = $accountsCard;
        }
        $outOfScope = $scope->hidden($plan);
        if ($outOfScope !== []) {
            $stepCards[] = $cards->outOfScope(self::CARD_OUT_OF_SCOPE, $outOfScope, PageActions::find($ctx->recordActions(RawRegistry::SOURCES, $source, $sourceId), PageActions::SCOPE));
        }

        return new PageResult(
            title: $title,
            subtitle: $this->subtitle($ctx, $texts, $source, $status, $scope, $plan),
            badges: $ctx->dsConfig?->isConversion() === true
                ? [['label' => $texts->t('badge.conversionMode', 'Conversion mode'), 'style' => 'primary']]
                : [],
            // První akce je hlavní tlačítko: akce dalšího kroku, bez ní odkaz na zdroj převodu.
            actions: $main === null ? [$openSource, ...$menu] : [$main, ...$menu, $openSource],
            notices: [
                (new NextStepNotice($texts, $telling))->of(
                    $next,
                    $status,
                    $focus,
                    $focus !== null && $plan->area($focus->areaId)?->area->isSettings() === true,
                    PageActions::find($menu, PageActions::FETCH) !== null || ($main['id'] ?? null) === PageActions::FETCH,
                    (string) $source['source_kind'],
                    (int) $withoutAccount,
                ),
                ...$this->planNotices($plan, $next, $texts, $source, $telling),
            ],
            cards: $stepCards,
            refreshSeconds: $status->runningJob !== null ? self::REFRESH_SECONDS : null,
        );
    }

    public function cardBody(PageContext $ctx, string $cardId): ?PageCardBody
    {
        $source = $this->openSource($ctx);
        if ($source === null) {
            return null;
        }
        $status = $this->status($ctx, $source);
        $plan = $this->planStatus($ctx, $source, $status);
        if ($cardId === ItemAccountsCard::ID) {
            return (new ItemAccountsCard($ctx, $ctx->texts(self::TEXTS_ITEM), new AreaTelling($ctx->config, $ctx->language)))->body($plan);
        }
        $step = null;
        foreach ($plan->steps as $candidate) {
            if ($candidate->step->id === $cardId) {
                $step = $candidate;
            }
        }
        if ($step === null) {
            return null;
        }
        $scope = PageScope::of($source, $this->plan($ctx));
        return PlanShare::during(
            $ctx->db,
            $source,
            $plan,
            $ctx->tables,
            fn (): PageCardBody => $this->stepBody($ctx, $source, $plan, $step, $status->runningJob, $scope),
        );
    }

    /**
     * @param array<string, mixed> $source
     * @param Job|null $running běžící úloha zdroje převodu
     */
    private function stepBody(PageContext $ctx, array $source, PlanStatus $plan, StepStatus $step, ?Job $running, PageScope $scope): PageCardBody
    {
        $texts = $ctx->texts(self::TEXTS_ITEM);
        $telling = new AreaTelling($ctx->config, $ctx->language);
        $actions = new PageActions($ctx->recordActions(RawRegistry::SOURCES, $source, (int) $source['id']), $telling, $texts);
        $cards = new StepCards($texts, $telling);
        $previews = new AreaPreviews(new PreviewContext(
            $ctx->db,
            $ctx->tables,
            $ctx->config,
            $ctx->language,
            $texts,
            $telling,
            (string) $source['source_kind'],
        ));
        // Čekající krok oblasti jen ukazuje — akce dostane, až se otevře.
        $waiting = $step->state === StepState::Locked;
        // Co Převést změní u oblasti, která už převedená byla (#225 D16).
        $changes = new AreaChanges($texts, $ctx->tables);
        // Co v oblasti nejde převést a proč (#225 D19).
        $findings = new AreaFindings($texts, $ctx->config, $ctx->tables, $this->plan($ctx));
        // Oblasti přibylé změnou výběru (`scope_added`) — štítek „Nové“.
        $added = SourceScope::ofSource($source)->added;
        $itemAccounts = new ItemAccountsCard($ctx, $texts, $telling);

        $items = [];
        // Oblasti mimo rozsah karta kroku neukazuje — jmenuje je karta Mimo rozsah.
        foreach ($scope->shown($step) as $area) {
            $areaActions = $waiting ? [] : $this->areaActions($ctx, $area);
            // Běžící úloha převodu záznamů oblasti: místo akce je vidět její průběh.
            $job = $running?->isRecordsOf($area->area->id) === true ? $running : null;
            // U oblasti se radí akce nad ní samotnou — převzetí celého kroku ze zdroje nabízí karta.
            $advice = $waiting || $job !== null ? null : AreaAdvice::ofArea($area);
            $main = ($advice === AreaAdvice::ResolveConflicts ? $this->singleConflict($ctx, $area, $actions) : null)
                ?? $actions->forAdvice($advice, $area, $areaActions);
            // Hotová oblast, které přibyly hodnoty k rozhodnutí: Odemknout a rozhodnout (#225 D16).
            if ($main === null && !$waiting && $job === null) {
                $main = $actions->reopen($area, $areaActions);
            }
            // Vedle rozhodování položek, na které převod nečeká, jde oblast převést nebo označit Hotovo (#225 D11);
            // vedle „Převést změny“ jde rozdíly ukázat.
            $besides = $main === null ? null : $actions->besides($advice, $area, $areaActions);
            // Jediný konflikt vedle Převést otevírá rovnou své okno (#225 D19).
            if (($besides['id'] ?? null) === PageActions::CONFLICT_ENTRIES) {
                $single = $this->singleConflict($ctx, $area, $actions);
                $besides = $single === null ? $besides : PageActions::plain($single);
            }
            $link = $actions->openArea($area);
            $items[] = $cards->item(
                $area,
                $link === null ? null : ['id' => $link['id'], 'kind' => $link['kind'], 'target' => $link['target']],
                $main,
                $waiting ? [] : $actions->areaMenu($area, $areaActions, $main, $besides),
                $previews->blocks($area),
                $job,
                $besides,
                $waiting ? null : $changes->sentence($area),
                in_array($area->area->id, $added, true),
                $waiting ? null : $itemAccounts->rowNote($area, $plan),
                $waiting ? null : $findings->sentence($area),
            );
        }
        return new PageCardBody(items: $items);
    }

    // ── Co jde v testech nahradit ──────────────────────────────────────────

    /** Konektory zdroje dat. */
    protected function connectors(PageContext $ctx): ImportConnectors
    {
        return ImportConnectors::fromConfig($ctx->config);
    }

    /** Plán převodu s názvy v jazyce požadavku. */
    protected function plan(PageContext $ctx): ConversionPlan
    {
        return $ctx->dsConfig === null
            ? ConversionPlan::fromConfig($ctx->config)
            : ConversionPlan::forDataSource($ctx->config, $ctx->dsConfig);
    }

    /** Evidence úloh se sondou zámku zdroje. */
    protected function jobs(PageContext $ctx): JobLog
    {
        return JobLog::forDataSource($ctx->db, $ctx->dsConfig);
    }

    /** Plniče výchozích dat Shipardu; `null` = výchozí registr. */
    protected function fills(PageContext $ctx): ?StandardFills
    {
        return null;
    }

    // ── Stav ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null jediný otevřený zdroj převodu (D75) */
    private function openSource(PageContext $ctx): ?array
    {
        if (!$ctx->hasTable(RawRegistry::SOURCES) || !$ctx->hasTable(RawRegistry::SNAPSHOTS) || !$ctx->hasTable(AreaStore::TABLE)) {
            return null;
        }
        return (new RawRegistry($ctx->db))->singleOpenSource();
    }

    /** @param array<string, mixed> $source */
    private function status(PageContext $ctx, array $source): ConversionStatus
    {
        $jobs = $this->jobs($ctx);
        // Zdroj dat před `ds-upgrade` tabulku úloh ještě nemá — stránka se bez ní obejde.
        return ConversionStatus::load($ctx->db, $this->connectors($ctx), $source, $this->plan($ctx), $jobs->available() ? $jobs : null);
    }

    /** @param array<string, mixed> $source */
    private function planStatus(PageContext $ctx, array $source, ConversionStatus $status): PlanStatus
    {
        $connectors = $this->connectors($ctx);
        return PlanStatus::load(
            $ctx->db,
            $this->plan($ctx),
            $connectors,
            new AreaDiffReader($ctx->db, $ctx->tables, $ctx->config),
            $source,
            $status,
            $ctx->dsConfig === null ? null : new SettingsDiffReader($ctx->db, $ctx->dsConfig, $connectors, $ctx->config),
            new StandardReader($ctx->db, $ctx->dsConfig, $this->fills($ctx)),
            $ctx->dsConfig === null ? null : new RecordsReader($ctx->db, $ctx->dsConfig, $connectors),
        );
    }

    // ── Bez otevřeného zdroje ──────────────────────────────────────────────

    /**
     * Stránka bez otevřeného zdroje převodu: zdroj ještě není, převod je
     * ukončený (zdroje jsou zamčené), nebo je jich z dřívějška otevřených
     * víc. Karty se neukazují.
     */
    private function withoutSource(PageContext $ctx, FeedTexts $texts, string $title): PageResult
    {
        $sources = $ctx->hasTable(RawRegistry::SOURCES)
            ? $ctx->db->fetchAll('SELECT [id], [code], [state] FROM %n ORDER BY [code]', RawRegistry::SOURCES)
            : [];
        $open = array_values(array_filter($sources, static fn (array $row): bool => (string) $row['state'] === SourceState::Open->value));

        $notice = match (true) {
            $sources === [] => ['tone' => 'info', 'text' => $texts->t(
                'empty.noSource',
                'There is no import source yet. The server administrator pairs the data source with a remote source (shpd-ds raw-source set); a snapshot can also be loaded by hand with shpd-ds raw-load.',
            )],
            $open === [] => ['tone' => 'success', 'text' => $texts->t(
                'empty.finished',
                'The conversion is finished — the import source is locked, accepts no further snapshot and nothing is converted from it any more.',
            )],
            default => ['tone' => 'warning', 'text' => $texts->t(
                'empty.manyOpen',
                'More than one import source is open ({count, number}) — it is not clear which one the conversion runs from. Lock the sources that are finished.',
                ['count' => count($open)],
            )],
        };
        $finished = $sources !== [] && $open === [];

        return new PageResult(
            title: $title,
            subtitle: $finished && count($sources) === 1 ? (string) $sources[0]['code'] : null,
            badges: $finished ? [['label' => $texts->t('badge.sourceLocked', 'Source locked'), 'style' => 'archive']] : [],
            actions: $ctx->hasTable(RawRegistry::SOURCES) ? [[
                'id'      => 'openSources',
                'label'   => $texts->t('action.sources', 'Import sources'),
                'kind'    => 'open_viewer',
                'variant' => 'secondary',
                'target'  => ['viewerId' => self::SOURCES_VIEWER],
            ]] : [],
            notices: [['type' => 'notice'] + $notice],
        );
    }

    // ── Hlavička ───────────────────────────────────────────────────────────

    /**
     * Kód zdroje · čas aktivního snímku · převáděné období — bez snímku
     * nebo prvního roku jen to, co je. U zdroje s vybraným rozsahem navíc,
     * co se převádí, od kdy jsou osoby a položky používané a odkud je
     * účtový rozvrh (#225 D2).
     *
     * @param array<string, mixed> $source
     */
    private function subtitle(PageContext $ctx, FeedTexts $texts, array $source, ConversionStatus $status, PageScope $scope, PlanStatus $plan): string
    {
        $parts = [(string) $source['code']];
        $snapshotAt = $status->snapshot['snapshot_at'] ?? null;
        $taken = DisplayDate::dateTime($snapshotAt, $ctx->language);
        if ($taken !== null && $taken !== '') {
            $parts[] = $texts->t('header.snapshot', 'snapshot {when}', ['when' => $taken]);
        }
        $from = DisplayDate::date($source['convert_from'] ?? null, $ctx->language);
        $to = DisplayDate::date($snapshotAt, $ctx->language);
        if ($from !== null && $from !== '') {
            $parts[] = $to !== null && $to !== ''
                ? $texts->t('header.period', 'period {from} → {to}', ['from' => $from, 'to' => $to])
                : $texts->t('header.periodFrom', 'period from {from}', ['from' => $from]);
        }
        if ($scope->isChosen()) {
            $chosen = $scope->chosenNames($this->plan($ctx));
            if ($chosen !== []) {
                $parts[] = $texts->t('header.scope', 'converting: {areas}', ['areas' => implode(', ', $chosen)]);
            }
            $how = array_values(array_filter([
                $this->usedSince($ctx, $texts, $scope->scope->usageFrom),
                match ($plan->area(self::AREA_ACCOUNTS)?->mode) {
                    AreaMode::Standard => $texts->t('header.chartStandard', 'with the default chart of accounts of Shipard'),
                    AreaMode::Source => $texts->t('header.chartSource', 'with the chart of accounts of the old system'),
                    default => null,
                },
            ]));
            if ($how !== []) {
                $parts[] = implode(', ', $how);
            }
        }
        return implode(' · ', $parts);
    }

    /** Od kdy jsou osoby a položky používané: rok, začíná-li období prvním lednem, jinak datum. */
    private function usedSince(PageContext $ctx, FeedTexts $texts, ?string $usageFrom): ?string
    {
        if ($usageFrom === null) {
            return null;
        }
        return str_ends_with($usageFrom, '-01-01')
            ? $texts->t('header.usedSinceYear', 'used since the year {year}', ['year' => substr($usageFrom, 0, 4)])
            : $texts->t('header.usedSinceDate', 'used since {date}', ['date' => (string) DisplayDate::date($usageFrom, $ctx->language)]);
    }

    // ── Akce ───────────────────────────────────────────────────────────────

    /**
     * Hlavní akce stránky = akce dalšího kroku: akce záznamu zdroje, nebo
     * rada pro oblast, na které převod stojí (s názvem oblasti v popisku —
     * v hlavičce stránky není vidět, které oblasti se týká).
     *
     * @return array<string, mixed>|null `null` = další krok akci nemá, nebo ji uživatel spustit nesmí
     */
    private function mainAction(PageContext $ctx, NextStep $next, ?StepStatus $current, int $takeSetup, PageActions $actions): ?array
    {
        // Kandidáti převzetí ze zdroje jsou jen v kroku Úvodní nastavení.
        $stepTakeSetup = $current?->step->id === ConversionPlan::STEP_SETUP ? $takeSetup : 0;
        return match ($next) {
            NextStep::RebuildFailed => $actions->source(AreaAdvice::ACTION_REBUILD),
            NextStep::StartOverFailed => $actions->source(PageActions::START_OVER),
            NextStep::FetchFailed, NextStep::LoadSnapshot, NextStep::ReloadSnapshot => $actions->source(PageActions::FETCH),
            NextStep::Setup => $actions->source(PageActions::SCOPE),
            NextStep::RefreshMaps => $actions->source(AreaAdvice::ACTION_REFRESH_MAPS),
            NextStep::ConvertAll => $actions->source(PageActions::CONVERT_ALL),
            NextStep::TakeSetup, NextStep::ChooseMode, NextStep::RebuildForMode, NextStep::ApproveProposals, NextStep::ChooseEntries,
            NextStep::DecideArea, NextStep::TargetMissing, NextStep::TargetMissingLocked,
            NextStep::ResolveConflicts, NextStep::ResolveConflictsLocked,
            NextStep::ShowFindings, NextStep::ShowFindingsLocked,
            NextStep::ConvertArea, NextStep::LockArea, NextStep::CheckRecords, NextStep::ConvertRecords, NextStep::ResolveRecords
                => $current === null ? null : $this->named($this->stepAction($ctx, $current, $stepTakeSetup, $actions), $current, $stepTakeSetup),
            default => null,
        };
    }

    /**
     * Co karta kroku radí. Dokud převod stojí na něčem před plánem (běžící
     * úloha, snímek, konektor, mapy), karty neradí — říká to Další krok;
     * bez prvního převáděného roku radí krok Úvodní nastavení rok zvolit.
     */
    private static function advise(NextStep $next, StepStatus $step): string
    {
        return match (true) {
            in_array($next, self::PLAN_STEPS, true) => StepCards::ADVISE_AREA,
            $next === NextStep::Setup && $step->step->id === ConversionPlan::STEP_SETUP => StepCards::ADVISE_YEAR,
            default => StepCards::ADVISE_NONE,
        };
    }

    /**
     * Akce oblasti s názvem oblasti v popisku; akce zdroje převodu popisek
     * nemění.
     *
     * @param array<string, mixed>|null $action
     * @return array<string, mixed>|null
     */
    private function named(?array $action, StepStatus $step, int $takeSetup): ?array
    {
        $area = $step->firstOpenArea();
        $advice = StepCards::advice($step, $takeSetup);
        if ($action === null || $area === null || $advice === null || $advice->onSource()) {
            return $action;
        }
        return ['label' => $area->area->name . ': ' . (string) $action['label']] + $action;
    }

    /**
     * Hlavní akce karty kroku: rada pro jeho první nedokončenou oblast;
     * Úvodní nastavení bez prvního převáděného roku radí Úvodní nastavení.
     *
     * @return array<string, mixed>|null
     */
    private function stepAction(PageContext $ctx, StepStatus $step, int $takeSetup, PageActions $actions): ?array
    {
        if (in_array($step->state, [StepState::Locked, StepState::Done], true)) {
            return null;
        }
        $area = $step->firstOpenArea();
        if ($area === null) {
            return $actions->source(PageActions::SCOPE);
        }
        $advice = StepCards::advice($step, $takeSetup);
        // Akce záznamu oblasti se čtou jen pro radu, která se u oblasti provádí.
        $areaActions = $advice === null || $advice->onSource() || $advice->action() === null ? [] : $this->areaActions($ctx, $area);
        return ($advice === AreaAdvice::ResolveConflicts ? $this->singleConflict($ctx, $area, $actions) : null)
            ?? $actions->forAdvice($advice, $area, $areaActions);
    }

    /**
     * Oblast má **jediný** konflikt kódu (#225 D12, D19): tlačítko — hlavní
     * u oblasti, která na něm stojí, vedlejší vedle Převést — otevře
     * rovnou jeho řešení, akci Vyřešit konflikt té položky mapy, místo
     * seznamu s jedním řádkem. `null` = konfliktů je víc, položku nejde
     * najít, nebo akci uživatel nemá (pak vede tlačítko na seznam).
     *
     * @return array<string, mixed>|null
     */
    private function singleConflict(PageContext $ctx, AreaStatus $area, PageActions $actions): ?array
    {
        if ($area->conflicts() !== 1) {
            return null;
        }
        // Jen konflikt kódu — jiný nález okno Vyřešit konflikt neumí (#225 D19).
        $entryId = ($area->diff?->keyConflictItems()[0] ?? null)?->entryId;
        $entry = $entryId === null ? null : (new MapStore($ctx->db))->entry($entryId);
        if ($entry === null) {
            return null;
        }
        $action = PageActions::find($ctx->recordActions(MapStore::ENTRIES, $entry, $entryId), ResolveConflictAction::ID);
        return $action === null ? null : PageActions::primary(['label' => $actions->resolveConflictsLabel($area)] + $action);
    }

    /** @return list<array<string, mixed>> akce záznamu oblasti dostupné uživateli */
    private function areaActions(PageContext $ctx, AreaStatus $area): array
    {
        return isset($area->row['id'])
            ? $ctx->recordActions(AreaStore::TABLE, $area->row, (int) $area->row['id'])
            : [];
    }

    // ── Hlášky ─────────────────────────────────────────────────────────────

    /**
     * Hlášky za Dalším krokem: hotové oblasti, jejichž cíl neodpovídá
     * rozhodnutím (po přestavbě, D72), oblasti s daty z jiného způsobu
     * (D89) a nové hodnoty v hotových oblastech — ty po změně výběru
     * jednou hláškou s pravým důvodem ({@see ScopeAdded}, #225 D14). Co už
     * říká Další krok, se neopakuje.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     * @return list<array<string, mixed>>
     */
    private function planNotices(PlanStatus $plan, NextStep $next, FeedTexts $texts, array $source, AreaTelling $telling): array
    {
        $names = static fn (array $areas): string => implode(', ', array_map(static fn (AreaStatus $area): string => $area->area->name, $areas));
        $notices = [];

        $toConvert = $plan->lockedToConvert();
        // Jednu takovou oblast řeší Další krok „Převést“ u ní, víc „Převést vše“.
        $said = $next === NextStep::ConvertAll
            || (in_array($next, [NextStep::ConvertArea, NextStep::ConvertRecords, NextStep::ResolveRecords], true) && count($toConvert) === 1);
        if ($toConvert !== [] && !$said) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $texts->t(
                'notice.lockedToConvert',
                'Areas marked as done whose records do not match their decisions: {areas}. Run the action Convert all — the following steps wait until then.',
                ['areas' => $names($toConvert)],
            )];
        }
        $mismatch = array_values(array_filter($plan->areas(), static fn (AreaStatus $area): bool => $area->state === AreaState::Mismatch));
        if ($mismatch !== [] && !($next === NextStep::RebuildForMode && count($mismatch) === 1)) {
            $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $texts->t(
                'notice.mismatch',
                'Areas that hold records converted from the source, but are filled another way now: {areas}. The change of the mode reaches the data only with the action Rebuild from decisions.',
                ['areas' => $names($mismatch)],
            )];
        }
        // Hotové oblasti otevřela změna výběru (#225 D14): jedna hláška s pravým
        // důvodem místo hlášek o snímku — dokud něco přibylého není hotové.
        $added = ScopeAdded::of($source, $plan);
        if ($added !== null) {
            $notices[] = ['type' => 'notice', 'tone' => 'info', 'text' => self::scopeAddedText($added, $texts, $telling)];
            return $notices;
        }
        foreach ($plan->areas() as $area) {
            if ($area->hasNewValues()) {
                $notices[] = ['type' => 'notice', 'tone' => 'warning', 'text' => $texts->t(
                    'notice.newValues',
                    'The snapshot brought new values to the area {area}, which is marked as done ({count, number}) — unlock the area and decide them.',
                    ['area' => $area->area->name, 'count' => $area->toDecide()],
                )];
            }
        }
        return $notices;
    }

    /**
     * Věty hlášky po změně výběru: co přibylo, co převedené zůstává a co
     * je u hotových oblastí potřeba dorozhodnout — část bez obsahu chybí.
     */
    private static function scopeAddedText(ScopeAdded $added, FeedTexts $texts, AreaTelling $telling): string
    {
        $parts = [$texts->t('notice.scopeAdded.added', 'Added: {areas}.', ['areas' => implode(', ', ScopeAdded::names($added->added))])];
        if ($added->kept !== []) {
            // Uprostřed věty malým písmenem a se spojkou: „osoby a položky“.
            $names = array_map(mb_lcfirst(...), ScopeAdded::names($added->kept));
            $last = array_pop($names);
            $parts[] = $texts->t('notice.scopeAdded.kept', 'The converted {areas} stay.', ['areas' => $names === [] ? $last : $texts->t(
                'notice.scopeAdded.and',
                '{head} and {last}',
                ['head' => implode(', ', $names), 'last' => $last],
            )]);
        }
        if ($added->toDecide !== []) {
            $parts[] = $texts->t('notice.scopeAdded.toDecide', 'Areas marked as done need more decisions: {areas}.', ['areas' => implode(', ', array_map(
                static fn (AreaStatus $area): string => $area->area->name . ' (' . $telling->count($area->toDecide()) . ')',
                $added->toDecide,
            ))]);
        }
        return implode(' ', $parts);
    }

    /**
     * Jména uživatelů jedním dotazem.
     *
     * @param list<mixed> $ids
     * @return array<int, string> id uživatele → jméno (bez jména přihlašovací jméno)
     */
    private function userNames(PageContext $ctx, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (mixed $id): int => (int) $id, $ids))));
        if ($ids === [] || !$ctx->hasTable('core_system_users')) {
            return [];
        }
        $names = [];
        foreach ($ctx->db->fetchAll('SELECT [id], [full_name], [login] FROM [core_system_users] WHERE [id] IN %in', $ids) as $user) {
            $name = trim((string) ($user['full_name'] ?? ''));
            $names[(int) $user['id']] = $name !== '' ? $name : (string) ($user['login'] ?? '');
        }
        return array_filter($names, static fn (string $name): bool => $name !== '');
    }
}
