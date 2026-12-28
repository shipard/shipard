<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\I18n\DisplayDate;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeInput;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeRefused;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeSetup;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeTexts;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Maps\MapKeyCollision;
use Shipard\Module\Imports\Core\Maps\SourceSetup;
use Shipard\Module\Imports\Core\Maps\SourceYears;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;

/**
 * Akce **Úvodní nastavení** na zdroji převodu (#185 D33, D41, task U6):
 * dialog s prvním převáděným rokem (roky z konektoru s počty dokladů).
 * Provedení uloží rok a hned obnoví mapy — {@see SourceSetup}; rok tím
 * rozhodne i o položkách oblasti fiskálních roků (etapa 3b), a dokud je ta
 * oblast označená Hotovo, jiný rok zvolit nejde. Co se nepřevádí, říká
 * způsob oblasti (D67), ne tento dialog.
 *
 * Nabízí se jen zdroji s konektorem a aktivním snímkem; co chybí, říká
 * „Další krok“ v přehledu. Dialog čte roky ze surové vrstvy při každém
 * vykreslení detailu.
 */
class SetupAction extends ImportActionBase
{
    public const string FIELD_YEAR = 'first_fiscal_year';

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        // První rok patří dokladům (#225 D6) — zdroj s vybraným rozsahem bez nich ho nevolí.
        return SourceScope::ofSource($record)->hasDocuments()
            && $this->connectors($context)->has((string) ($record['source_kind'] ?? ''))
            && (new RawRegistry($context->db))->activeSnapshot((int) ($record['id'] ?? 0)) !== null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $options = [];
        foreach ($this->years($record, $context)->years as $year) {
            $options[] = [
                'value' => $year->key,
                'label' => self::text($context, 'setup.yearOption', '{name} ({from} – {to}), documents: {count}', [
                    'name'  => $year->name,
                    'from'  => (string) DisplayDate::date($year->dateBegin, $context->language),
                    'to'    => (string) DisplayDate::date($year->dateEnd, $context->language),
                    'count' => number_format($year->docsCount, 0, ',', ' '),
                ]),
            ];
        }
        $current = (string) ($record['first_fiscal_year'] ?? '');

        $fields = [RecordActionField::select(
            self::FIELD_YEAR,
            self::text($context, 'setup.year', 'First converted year'),
            $options,
            required: true,
            default: in_array($current, array_column($options, 'value'), true) ? $current : null,
            hint: self::text($context, 'setup.yearHint', 'The converted period starts with this year. Saving refreshes the maps.'),
        )];

        $fields[] = RecordActionField::notice('skippedYears', self::text(
            $context,
            'setup.notice',
            'Skipped years lose nothing: the first converted year starts with opening balances including open items.',
        ));

        return new RecordActionDescriptor(
            self::text($context, 'setup.label', 'Initial setup'),
            // Hlavní tlačítko, dokud je úvodní nastavení dalším krokem.
            SourceScope::ofSource($record)->isSet() ? RecordActionDescriptor::SECONDARY : RecordActionDescriptor::PRIMARY,
            dialog: new RecordActionDialog(
                self::text($context, 'setup.title', 'Initial setup of the conversion'),
                $fields,
                submitLabel: self::text($context, 'setup.submit', 'Save and refresh maps'),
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
        $noSnapshot = static fn (): RecordActionValidationException => RecordActionValidationException::form(
            self::text($context, 'refresh.noSnapshot', 'The source has no active snapshot.'),
        );

        $years = $this->years($record, $context);
        if (!$years->available()) {
            throw $noSnapshot();
        }
        $year = $years->find((string) $input->value(self::FIELD_YEAR));
        if ($year === null) {
            throw RecordActionValidationException::field(
                self::FIELD_YEAR,
                self::text($context, 'setup.yearUnknown', 'The source does not have this fiscal year.'),
            );
        }

        try {
            if (SourceScope::ofSource($record)->isChosen()) {
                // Zdroj s vybraným rozsahem: rozsah zapisuje jen `ScopeSetup`
                // (#225 D8) — tady se dosavadnímu rozsahu mění první rok.
                $setup = new ScopeSetup($context->db, $dsConfig, $this->connectors($context), $this->targets($context), $this->plan($context), $context->config);
                $result = $setup->apply($record, ScopeInput::ofSource($record)->withDocumentsYear($year->key), $context->userId)->refresh
                    ?? throw new \LogicException('The scope setup did not refresh the maps.');
            } else {
                $setup = new SourceSetup($context->db, $dsConfig, $this->connectors($context), $this->targets($context), $this->plan($context));
                $result = $setup->apply($record, $year);
            }
        } catch (ScopeRefused $e) {
            throw RecordActionValidationException::form(ScopeTexts::refused($context->config, $e));
        } catch (RawSnapshotUnavailable) {
            throw $noSnapshot();
        } catch (MapKeyCollision $e) {
            // Chyba konektoru (D93) — rok ani mapy se nezapsaly.
            throw RecordActionValidationException::form($e->describe($context->config));
        } catch (AreaRuleException $e) {
            // Rok rozhoduje o položkách zamčené oblasti — nejdřív ji odemknout.
            throw RecordActionValidationException::field(self::FIELD_YEAR, AreaRuleTexts::ofException($context->config, $e));
        } catch (ConnectorMissing) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'refresh.noConnector',
                'The source kind {kind} has no connector in this data source.',
                ['kind' => (string) ($record['source_kind'] ?? '')],
            ));
        }

        $message = self::text(
            $context,
            'setup.done',
            'The conversion starts with {year}. Maps refreshed: {maps}. Entries new {created}, updated {updated}, missing in the snapshot {vanished}.',
            [
                'year' => $year->name,
                'maps' => count($result->maps),
                'created' => $result->created(),
                'updated' => $result->updated(),
                'vanished' => $result->vanished(),
            ],
        );
        // Mapy pro oblast mimo plán zdroje dat (D125) — věta na mapu;
        // schválená „stejný kód“ vrácená k rozhodnutí (#195 D153) — jedna věta.
        return RecordActionResult::success(implode(' ', [$message, ...$result->skippedLines($context->config), ...$result->revertedLines($context->config)]));
    }

    /** @param array<string, mixed> $record */
    private function years(array $record, RecordActionContext $context): SourceYears
    {
        $dsConfig = $context->dsConfig ?? throw new \RuntimeException('Import actions need the data source configuration');
        return SourceYears::load(
            $context->db,
            $dsConfig,
            $this->connectors($context),
            (string) ($record['code'] ?? ''),
            (string) ($record['source_kind'] ?? ''),
        );
    }
}
