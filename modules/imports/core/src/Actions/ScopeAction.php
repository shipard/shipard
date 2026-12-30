<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\LiveRecordAction;
use Shipard\Core\RecordAction\RecordActionConfirm;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeRefused;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeSetup;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeTexts;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeWizard;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeWizardView;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Connector\SourceFiscalYear;
use Shipard\Module\Imports\Core\Maps\MapKeyCollision;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;
use Shipard\Module\Imports\Core\Ui\AreaTelling;

/**
 * Akce **Co chci převést** na zdroji převodu (#225 D1, D8) — průvodce
 * rozsahem v živém dialogu: vlevo volby (co převést, odkud vzít podklady,
 * období), vpravo „Co se stane“. Co dialog ukáže, počítá
 * {@see ScopeWizard}; odeslání volá {@see ScopeSetup::apply()} — rozsah,
 * období, způsoby oblastí a obnova map v jedné transakci.
 *
 * Popis v detailu je jen zástupný ({@see RecordActionDialog::$deferred}) —
 * skutečný si dialog vyžádá při otevření, takže detail zdroje ani stránka
 * Převod dat při vykreslení nečtou roky zdroje ani nepočítají změnu.
 *
 * Nabízí se zdroji s konektorem a aktivním snímkem. Změnu, která zahodí
 * rozhodnutí, sundá Hotovo nebo nechá převedené záznamy, potvrzuje **okno
 * před odesláním** (#225 D23, {@see RecordActionConfirm}) — říká totéž co
 * hláška ve sloupci „Co se stane“ ({@see changeLines()}). Jméno potvrzení
 * nese otisk změny, takže jiná změna = nové potvrzení; bez platného
 * potvrzení provedení končí chybou dialogu.
 */
class ScopeAction extends ImportActionBase implements LiveRecordAction
{
    /** Předpona jména potvrzení; za ní otisk změny. */
    public const string CONFIRM = 'confirm_';

    /** Podklad, kterému průvodce říká jinak než oblasti plánu: id → [klíč textu, anglicky]. */
    private const array UNDERLAY_LABELS = [
        'accounts' => ['scope.underlay.accounts', 'Chart of accounts'],
    ];

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->connectors($context)->has((string) ($record['source_kind'] ?? ''))
            && (new RawRegistry($context->db))->activeSnapshot((int) ($record['id'] ?? 0)) !== null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return $this->descriptor($record, $context, new RecordActionDialog(
            self::text($context, 'scope.title', 'What do you want to convert?'),
            size: RecordActionDialog::SIZE_WIDE,
            deferred: true,
        ));
    }

    public function describeFor(
        string $table,
        array $record,
        array $values,
        RecordActionContext $context,
    ): RecordActionDescriptor {
        $view = $this->wizard($context)->view($record, $values);

        return $this->descriptor($record, $context, new RecordActionDialog(
            self::text($context, 'scope.title', 'What do you want to convert?'),
            $this->fields($view, $context),
            submitLabel: self::text($context, 'scope.submit', 'Save the selection'),
            size: RecordActionDialog::SIZE_WIDE,
            side: $this->side($view, $context),
            submitDisabled: !$view->canApply(),
            confirm: $this->confirm($view, $context),
        ));
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $view = $this->wizard($context)->view($record, $input->values());
        if ($view->isEmpty()) {
            throw RecordActionValidationException::form(self::text($context, 'scope.nothingChosen', 'Tick at least one thing to convert.'));
        }
        if ($view->refused instanceof AreaRuleException && $view->refused->rule === AreaRuleException::FIRST_YEAR_LOCKED) {
            // Rok rozhoduje o položkách zamčené oblasti roků — chyba patří k jeho poli.
            throw RecordActionValidationException::field(ScopeWizard::DOCUMENTS_YEAR, AreaRuleTexts::ofException($context->config, $view->refused));
        }
        if ($view->input === null || $view->change === null) {
            throw RecordActionValidationException::form($this->problem($view, $context) ?? self::text(
                $context,
                'scope.noYears',
                'The fiscal years of the source could not be read.',
            ));
        }
        // Pravidlo drží server (#225 D23): okno potvrzení je jen cesta, jak ho
        // splnit. Potvrzení jiné změny (starý otisk) se nepočítá — dialog si
        // řekne o nový popis a zeptá se znovu.
        if ($view->isDestructive() && !$input->confirmed(self::confirmName($view))) {
            throw RecordActionValidationException::form(self::confirmRequired($context));
        }

        try {
            $change = $this->setup($context)->apply($record, $view->input, $context->userId, $view->years);
        } catch (ScopeRefused $e) {
            throw RecordActionValidationException::form(ScopeTexts::refused($context->config, $e));
        } catch (AreaRuleException $e) {
            throw RecordActionValidationException::form(AreaRuleTexts::ofException($context->config, $e));
        } catch (RawSnapshotUnavailable) {
            throw RecordActionValidationException::form(self::text($context, 'refresh.noSnapshot', 'The source has no active snapshot.'));
        } catch (MapKeyCollision $e) {
            // Chyba konektoru (D93) — rozsah ani mapy se nezapsaly.
            throw RecordActionValidationException::form($e->describe($context->config));
        } catch (ConnectorMissing) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'refresh.noConnector',
                'The source kind {kind} has no connector in this data source.',
                ['kind' => (string) ($record['source_kind'] ?? '')],
            ));
        }

        $plan = $this->plan($context);
        $message = self::text($context, 'scope.done', 'The scope is set: {choices}. Maps refreshed: {maps}.', [
            'choices' => self::names($plan, $change->scope->choices),
            'maps' => count($change->refresh?->maps ?? []),
        ]);
        // Mapy pro oblast mimo plán zdroje dat (D125) a schválená „stejný kód“
        // vrácená k rozhodnutí (#195 D153) — věty obnovy map.
        return RecordActionResult::success(implode(' ', [
            $message,
            ...($change->refresh?->skippedLines($context->config) ?? []),
            ...($change->refresh?->revertedLines($context->config) ?? []),
        ]));
    }

    /** Služba průvodce (přepsatelné v testech přes {@see connectors()} a {@see jobs()}). */
    protected function wizard(RecordActionContext $context): ScopeWizard
    {
        $dsConfig = $context->dsConfig ?? throw new \RuntimeException('Import actions need the data source configuration');
        return new ScopeWizard($context->db, $dsConfig, $this->connectors($context), $this->plan($context), $this->setup($context));
    }

    protected function setup(RecordActionContext $context): ScopeSetup
    {
        $dsConfig = $context->dsConfig ?? throw new \RuntimeException('Import actions need the data source configuration');
        return new ScopeSetup(
            $context->db,
            $dsConfig,
            $this->connectors($context),
            $this->targets($context),
            $this->plan($context),
            $context->config,
            null,
            $this->jobs($context),
        );
    }

    /** @param array<string, mixed> $record */
    private function descriptor(array $record, RecordActionContext $context, RecordActionDialog $dialog): RecordActionDescriptor
    {
        $set = SourceScope::ofSource($record)->isSet();
        return new RecordActionDescriptor(
            $set
                ? self::text($context, 'scope.labelChange', 'Change the selection')
                : self::text($context, 'scope.label', 'What to convert'),
            // Hlavní tlačítko, dokud je výběr rozsahu dalším krokem.
            $set ? RecordActionDescriptor::SECONDARY : RecordActionDescriptor::PRIMARY,
            dialog: $dialog,
        );
    }

    /** @return list<RecordActionField> */
    private function fields(ScopeWizardView $view, RecordActionContext $context): array
    {
        $plan = $this->plan($context);
        $fields = [];

        $what = self::text($context, 'scope.group.what', 'What to convert');
        foreach ($view->choices as $choice) {
            $area = $choice['area'];
            $field = RecordActionField::checkbox(ScopeWizard::AREA . $area->id, $area->name, $choice['value'], $area->scope->description)
                ->inGroup($what);
            if ($area->scope->isExtra()) {
                $field = $field->indented();
            }
            if ($choice['count'] !== null) {
                $count = ['count' => self::number($choice['count']['count'])];
                $field = $field->withMeta(match ($choice['count']['kind']) {
                    ScopeWizard::COUNT_USED => self::text($context, 'scope.count.used', 'used: {count}', $count),
                    ScopeWizard::COUNT_DOCUMENTS => self::text($context, 'scope.count.documents', 'documents: {count}', $count),
                    default => self::text($context, 'scope.count.total', 'total: {count}', $count),
                });
            }
            if ($choice['forcedBy'] !== []) {
                $field = $field->disabledWith(true, self::text($context, 'scope.neededBy', 'Needed by {areas}', [
                    'areas' => self::names($plan, $choice['forcedBy']),
                ]));
            }
            $fields[] = $field;
        }

        $underlays = self::text($context, 'scope.group.underlays', 'Where to take the basics from');
        foreach ($view->underlays as $underlay) {
            $area = $underlay['area'];
            $label = self::UNDERLAY_LABELS[$area->id] ?? null;
            $fields[] = RecordActionField::select(
                ScopeWizard::UNDERLAY . $area->id,
                $label === null ? $area->name : self::text($context, $label[0], $label[1]),
                array_map(static fn (string $mode): array => ['value' => $mode, 'label' => self::modeLabel($context, $mode)], $underlay['options']),
                required: true,
                default: $underlay['value'],
                // Co volba znamená, říká oblast plánu (`modeHint`).
                hint: $area->modeHint,
            )->inGroup($underlays)->segmented();
        }

        $period = self::text($context, 'scope.group.period', 'Period');
        if ($view->documentsYear !== null) {
            $fields[] = RecordActionField::select(
                ScopeWizard::DOCUMENTS_YEAR,
                self::text($context, 'scope.documentsYear', 'Convert documents from the year'),
                array_map(static fn (SourceFiscalYear $year): array => [
                    'value' => $year->key,
                    'label' => self::text($context, 'scope.yearOption', '{name}, documents: {count}', [
                        'name' => $year->name,
                        'count' => self::number($year->docsCount),
                    ]),
                ], $view->documentsYear['options']),
                required: true,
                default: $view->documentsYear['value'],
            )->inGroup($period);
        }
        if ($view->usageYear !== null) {
            $fields[] = RecordActionField::select(
                ScopeWizard::USAGE_YEAR,
                self::text($context, 'scope.usageYear', 'Persons and items used from the year'),
                [
                    ['value' => ScopeWizard::USAGE_ALL, 'label' => self::text($context, 'scope.usageAll', 'All')],
                    ...array_map(static fn (SourceFiscalYear $year): array => ['value' => $year->key, 'label' => $year->name], $view->usageYear['options']),
                ],
                required: true,
                default: $view->usageYear['value'],
            )->inGroup($period);
        }
        return $fields;
    }

    /** Jméno potvrzení změny, kterou průvodce právě ukazuje. */
    public static function confirmName(ScopeWizardView $view): string
    {
        return self::CONFIRM . $view->destructiveFingerprint();
    }

    /**
     * Okno potvrzení před odesláním (#225 D23) — jen u změny, která něco
     * zahodí; říká totéž co hláška ve sloupci „Co se stane“.
     */
    private function confirm(ScopeWizardView $view, RecordActionContext $context): ?RecordActionConfirm
    {
        if (!$view->isDestructive()) {
            return null;
        }
        $lines = $this->changeLines($view, $context);
        return new RecordActionConfirm(
            self::confirmName($view),
            self::text($context, 'scope.confirm.title', 'The change discards something'),
            $lines === [] ? self::confirmRequired($context) : null,
            $lines,
            self::text($context, 'scope.submit', 'Save the selection'),
        );
    }

    private static function confirmRequired(RecordActionContext $context): string
    {
        return self::text(
            $context,
            'scope.confirmRequired',
            'Confirm the change — it discards decisions or leaves converted records.',
        );
    }

    /**
     * Co změna rozsahu zahodí — věty jedné změny, sdílené hláškou ve sloupci
     * „Co se stane“ a oknem potvrzení. Prázdné = změna nic nezahodí.
     *
     * @return list<string>
     */
    private function changeLines(ScopeWizardView $view, RecordActionContext $context): array
    {
        if ($view->change === null) {
            return [];
        }
        $plan = $this->plan($context);
        $lines = [];
        $redecided = $view->redecided();
        if ($redecided['removed'] !== []) {
            $lines[] = self::text($context, 'scope.change.removed', 'No longer converted: {areas}. Approved creations return to the undecided ones.', [
                'areas' => self::names($plan, $redecided['removed']),
            ]);
        }
        if ($redecided['switched'] !== []) {
            $lines[] = self::text($context, 'scope.change.switched', 'The way changes: {areas}. The areas start again and approved creations return to the undecided ones.', [
                'areas' => self::names($plan, $redecided['switched']),
            ]);
        }
        if ($view->change->unlocked !== []) {
            $lines[] = self::text($context, 'scope.change.unlocked', 'No longer marked as done: {areas}.', [
                'areas' => self::names($plan, $view->change->unlocked),
            ]);
        }
        $left = $view->leftConverted();
        if ($left !== []) {
            $parts = [];
            foreach ($left as $areaId => $count) {
                $parts[] = ($plan->area((string) $areaId)?->name ?? (string) $areaId) . ' (' . self::number($count) . ')';
            }
            $lines[] = self::text($context, 'scope.change.leftConverted', 'Converted records stay in: {areas}. Rebuild from decisions removes them.', [
                'areas' => implode(', ', $parts),
            ]);
        }
        return $lines;
    }

    /**
     * Sloupec „Co se stane“: oblasti po skupinách podle toho, kdo je naplní,
     * s důvodem z rozsahu; pod nimi hlášky.
     *
     * @return list<array<string, mixed>>
     */
    private function side(ScopeWizardView $view, RecordActionContext $context): array
    {
        $plan = $this->plan($context);
        $blocks = [['type' => 'heading', 'text' => self::text($context, 'scope.side.title', 'What happens')]];

        if ($view->isEmpty()) {
            $blocks[] = ['type' => 'hint', 'text' => self::text($context, 'scope.side.nothing', 'Nothing is chosen yet. Tick what you want to convert.')];
            return $blocks;
        }
        $problem = $this->problem($view, $context);
        if ($problem !== null || $view->change === null) {
            $blocks[] = ['type' => 'notice', 'tone' => 'danger', 'text' => $problem ?? self::text(
                $context,
                'scope.noYears',
                'The fiscal years of the source could not be read.',
            )];
            return $blocks;
        }
        $change = $view->change;

        $groups = ['source' => [], 'standard' => [], 'own' => []];
        foreach ($plan->areas() as $area) {
            $inScope = $view->scope->area($area->id);
            if ($inScope === null || !$inScope->inScope) {
                continue;
            }
            $others = array_values(array_diff($inScope->reasons, [$area->id]));
            $reason = match (true) {
                $others !== [] => self::text($context, 'scope.reason.neededBy', 'needed by {areas}', ['areas' => self::names($plan, $others)]),
                $inScope->chosen => self::text($context, 'scope.reason.chosen', 'chosen'),
                default => self::text($context, 'scope.reason.always', 'always'),
            };
            $mode = $change->modes[$area->id] ?? AreaMode::Undecided;
            [$group, $detail] = match ($mode) {
                AreaMode::Source => ['source', null],
                AreaMode::Standard => ['standard', null],
                AreaMode::Manual => ['own', self::text($context, 'scope.reason.manual', 'filled in manually')],
                default => ['own', self::text($context, 'scope.reason.undecided', 'the way is chosen in the step {step}', [
                    'step' => $plan->stepOf($area->id)?->name ?? '',
                ])],
            };
            // Oblast s jediným parametrem (Druh osnovy) říká, o který parametr jde a že
            // hodnotu zjistí převod sám (#225 D16) — důvod „potřebují ho Účty“ tu nic neříká.
            $parameter = $area->isSettings() && count($area->parameters) === 1 ? $area->parameters[0] : null;
            $groups[$group][] = [
                'label' => $parameter === null ? $area->name : (new AreaTelling($context->config, $context->language))->parameterName($parameter),
                'value' => match (true) {
                    $parameter !== null && $mode === AreaMode::Source => self::text($context, 'scope.reason.found', 'found out from the old system'),
                    $detail === null => $reason,
                    default => $reason . ', ' . $detail,
                },
            ];
        }
        $titles = [
            'source' => self::text($context, 'scope.side.source', 'Converted from the old system'),
            'standard' => self::text($context, 'scope.side.standard', 'Filled in by Shipard'),
            'own' => self::text($context, 'scope.side.own', 'You settle during the conversion'),
        ];
        $shown = [];
        foreach ($groups as $id => $items) {
            if ($items !== []) {
                $shown[] = ['title' => $titles[$id], 'wide' => true, 'items' => $items];
            }
        }
        if ($shown !== []) {
            $blocks[] = ['type' => 'properties', 'groups' => $shown];
        }
        $skipped = $view->scope->outOfScope();
        if ($skipped !== []) {
            $blocks[] = ['type' => 'heading', 'text' => self::text($context, 'scope.side.skipped', 'Left out')];
            $blocks[] = ['type' => 'hint', 'text' => self::names($plan, $skipped)];
        }

        // Položka bez účtu (#225 D7): odkaz smí zůstat prázdný, dokud se nepřevádí oblast `unless`.
        $items = $plan->area('items');
        if ($items?->emptyReferences !== null && $view->scope->includes('items') && !$view->scope->includes($items->emptyReferences->unless)) {
            $blocks[] = ['type' => 'notice', 'tone' => 'info', 'text' => self::text(
                $context,
                'scope.note.itemsWithoutAccount',
                'Accounting items are converted even without an account. You add the accounts afterwards from the list.',
            )];
        }

        $lines = $this->changeLines($view, $context);
        if ($lines !== []) {
            $blocks[] = [
                'type' => 'notice',
                'tone' => 'warning',
                'title' => self::text($context, 'scope.change.title', 'The change of the scope'),
                'items' => $lines,
            ];
        }
        return $blocks;
    }

    /** Proč rozsah nastavit nejde — věta, nebo `null`. */
    private function problem(ScopeWizardView $view, RecordActionContext $context): ?string
    {
        return match (true) {
            $view->refused instanceof ScopeRefused => ScopeTexts::refused($context->config, $view->refused),
            $view->refused instanceof AreaRuleException => AreaRuleTexts::ofException($context->config, $view->refused),
            $view->yearsMissing => self::text($context, 'scope.noYears', 'The fiscal years of the source could not be read.'),
            default => null,
        };
    }

    private static function modeLabel(RecordActionContext $context, string $mode): string
    {
        return match ($mode) {
            AreaMode::Source->value => self::text($context, 'scope.mode.source', 'From the old system'),
            AreaMode::Manual->value => self::text($context, 'scope.mode.manual', 'Manually'),
            default => self::text($context, 'scope.mode.standard', 'Shipard defaults'),
        };
    }

    /** @param list<string> $ids */
    private static function names(ConversionPlan $plan, array $ids): string
    {
        return implode(', ', array_map(static fn (string $id): string => $plan->area($id)?->name ?? $id, $ids));
    }

    /** Počet s nezlomitelnou mezerou mezi tisíci. */
    private static function number(int $count): string
    {
        return number_format($count, 0, ',', "\u{a0}");
    }
}
