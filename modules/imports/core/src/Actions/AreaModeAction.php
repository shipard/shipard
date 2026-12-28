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
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaModeNames;
use Shipard\Module\Imports\Core\Areas\AreaModeRules;
use Shipard\Module\Imports\Core\Areas\AreaModes;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeResolver;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;

/**
 * Akce **Způsob** na oblasti převodu (#185 D67, task U3): dialog s volbou,
 * jak se oblast plní — ze zdroje, výchozími daty Shipardu (D84), ručně,
 * nebo se nepřevádí. Nabízí jen
 * způsoby, které oblast smí mít ({@see AreaModeRules}); změnu provádí
 * {@see AreaModes} včetně politiky mapy a její obnovy. Způsob, který
 * navrhuje zdroj (D82), je u nerozhodnuté oblasti výchozí hodnotou výběru
 * — zapíše se až uložením dialogu.
 */
class AreaModeAction extends PlanActionBase
{
    public const string FIELD_MODE = 'mode';

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return !AreaStore::isLocked($record) && $this->planArea($record, $context) !== null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $area = $this->planArea($record, $context);
        $current = AreaStore::modeOf($record);
        $options = [];
        foreach ($area === null ? [] : AreaModeRules::available($area, false, $this->hasMap($record, $context), $this->neededBy($record, $context)) as $mode) {
            $options[] = ['value' => $mode->value, 'label' => AreaModeNames::of($context->config, $mode)];
        }
        // Bez plánu se akce nenabízí; pole dialogu ale musí mít aspoň jednu volbu.
        $options = $options !== [] ? $options : [['value' => AreaMode::Manual->value, 'label' => AreaModeNames::of($context->config, AreaMode::Manual)]];
        $offered = array_column($options, 'value');
        // Návrh zdroje (D82): dokud o oblasti nikdo nerozhodl, je výchozí hodnotou;
        // důvod je vidět pod výběrem, dokud se návrh od zvoleného způsobu liší.
        $proposed = AreaStore::proposedModeOf($record);
        $proposed = $proposed !== null && $proposed !== $current && in_array($proposed->value, $offered, true) ? $proposed : null;
        $default = $current === AreaMode::Undecided ? $proposed?->value : $current->value;

        return new RecordActionDescriptor(
            self::text($context, 'mode.label', 'Mode'),
            // Hlavní tlačítko, dokud o oblasti nikdo nerozhodl.
            $current === AreaMode::Undecided ? RecordActionDescriptor::PRIMARY : RecordActionDescriptor::SECONDARY,
            dialog: new RecordActionDialog(
                self::text($context, 'mode.title', 'How the area {area} is filled', ['area' => $this->areaName($record, $context)]),
                [
                    RecordActionField::select(
                        self::FIELD_MODE,
                        self::text($context, 'mode.field', 'Mode'),
                        $options,
                        required: true,
                        default: in_array($default, $offered, true) ? $default : null,
                        hint: self::text(
                            $context,
                            'mode.hint',
                            'From the source: Convert fills the table by the decisions of the map. Manually: people fill the table and the converter does not write to it. Not converted: the area is left out.',
                        ),
                    ),
                    ...$this->standardNotices($area, $offered, $context),
                    ...($proposed === null ? [] : [RecordActionField::notice('proposed', self::text(
                        $context,
                        'mode.proposed',
                        'The source proposes: {mode} — {reason}',
                        ['mode' => AreaModeNames::of($context->config, $proposed), 'reason' => AreaStore::proposedReasonOf($record)],
                    ))]),
                ],
                submitLabel: self::text($context, 'mode.submit', 'Save'),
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
        $mode = AreaMode::tryFrom((string) $input->value(self::FIELD_MODE));
        if ($mode === null || $mode === AreaMode::Undecided) {
            throw RecordActionValidationException::field(self::FIELD_MODE, self::text($context, 'mode.unknown', 'Choose one of the offered modes.'));
        }
        $modes = new AreaModes($context->db, $dsConfig, $this->connectors($context), $this->targets($context), $this->plan($context), $this->standardFills($context));
        try {
            $modes->change((string) ($record['area'] ?? ''), $mode, $context->userId);
        } catch (AreaRuleException $e) {
            throw RecordActionValidationException::field(self::FIELD_MODE, AreaRuleTexts::ofException($context->config, $e));
        }
        return RecordActionResult::success(self::text(
            $context,
            'mode.done',
            'The area {area} is now filled: {mode}.',
            ['area' => $this->areaName($record, $context), 'mode' => AreaModeNames::of($context->config, $mode)],
        ));
    }

    /**
     * Co doplní výchozí data Shipardu (#185 D84): nápověda ke způsobu
     * „výchozí Shipardu“ a k plničům, které běží i ve způsobu „ze zdroje“.
     *
     * @param list<string> $offered nabízené způsoby
     * @return list<RecordActionField>
     */
    private function standardNotices(?PlanArea $area, array $offered, RecordActionContext $context): array
    {
        $notices = [];
        if ($area?->standard !== null && in_array(AreaMode::Standard->value, $offered, true)) {
            $notices[] = RecordActionField::notice('standard', self::text(
                $context,
                'mode.standard',
                'Shipard defaults: Convert adds {defaults}. The entries of the map are then mapped to existing records or not converted — and an entry may be approved to create a record of its own on top of the defaults.',
                ['defaults' => match ($area->standard) {
                    StandardFills::ACCOUNT_CHART => self::text($context, 'mode.standard.accountChart', 'the default chart of accounts of the chosen chart kind'),
                    StandardFills::BALANCES => self::text($context, 'mode.standard.balances', 'the default balance definitions'),
                    default => self::text($context, 'mode.standard.other', 'the default data of Shipard'),
                }],
            ));
        }
        if (in_array(StandardFills::SYSTEM_ACCOUNTS, $area?->ensure ?? [], true)) {
            $notices[] = RecordActionField::notice('ensure', self::text(
                $context,
                'mode.ensure.systemAccounts',
                'From the source as well as with the Shipard defaults, Convert also adds the system accounts Shipard needs.',
            ));
        }
        return $notices;
    }

    /** @param array<string, mixed> $record */
    private function planArea(array $record, RecordActionContext $context): ?PlanArea
    {
        return $this->plan($context)->area((string) ($record['area'] ?? ''));
    }

    /**
     * Má otevřený zdroj převodu pro oblast mapu? Bez zdroje ne.
     *
     * @param array<string, mixed> $record
     */
    private function hasMap(array $record, RecordActionContext $context): bool
    {
        return $this->areaOf($record, $context)['area']->hasDefinition ?? false;
    }

    /**
     * Převáděné oblasti, které oblast potřebují (#225 D2) — s nimi se
     * „nepřevádí se“ nenabízí. Způsoby bere ze stavu plánu, bez otevřeného
     * zdroje převodu z evidence.
     *
     * @param array<string, mixed> $record
     * @return list<string>
     */
    private function neededBy(array $record, RecordActionContext $context): array
    {
        $source = $this->openSource($context);
        $modes = $source !== null
            ? $this->planStatus($source, $context)->modes()
            : AreaStore::modesOf((new AreaStore($context->db))->rows());
        return ScopeResolver::neededBy($this->plan($context), (string) ($record['area'] ?? ''), $modes);
    }
}
