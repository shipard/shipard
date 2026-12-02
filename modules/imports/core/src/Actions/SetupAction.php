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
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Connector\MapDefinition;
use Shipard\Module\Imports\Core\Maps\MapPolicy;
use Shipard\Module\Imports\Core\Maps\SourceSetup;
use Shipard\Module\Imports\Core\Maps\SourceYears;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;

/**
 * Akce **Úvodní nastavení** na zdroji převodu (#185 D33, D41, task U6):
 * dialog s prvním převáděným rokem (roky z konektoru s počty dokladů)
 * a zaškrtnutím volitelných map. Provedení uloží rok, vypne nebo zapne
 * volitelné mapy a hned obnoví mapy — {@see SourceSetup}.
 *
 * Nabízí se jen zdroji s konektorem a aktivním snímkem; co chybí, říká
 * „Další krok“ v přehledu. Dialog čte roky ze surové vrstvy při každém
 * vykreslení detailu.
 */
class SetupAction extends ImportActionBase
{
    public const string FIELD_YEAR = 'first_fiscal_year';
    /** Pole volitelné mapy: `map_<id mapy>`. */
    public const string FIELD_MAP_PREFIX = 'map_';

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->connectors($context)->has((string) ($record['source_kind'] ?? ''))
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

        $policies = array_column($this->store($context)->mapsOf((int) ($record['id'] ?? 0)), 'policy', 'map_id');
        foreach ($this->optionalMaps($record, $context) as $map) {
            $fields[] = RecordActionField::checkbox(
                self::FIELD_MAP_PREFIX . $map->id,
                self::text($context, 'setup.convertMap', 'Convert: {map}', ['map' => $map->nameIn($context->language)]),
                // Mapa bez řádku ještě vypnutá být nemůže.
                default: (string) ($policies[$map->id] ?? '') !== MapPolicy::Skip->value,
            );
        }
        $fields[] = RecordActionField::notice('skippedYears', self::text(
            $context,
            'setup.notice',
            'Skipped years lose nothing: the first converted year starts with opening balances including open items.',
        ));

        return new RecordActionDescriptor(
            self::text($context, 'setup.label', 'Initial setup'),
            // Hlavní tlačítko, dokud je úvodní nastavení dalším krokem.
            ($record['convert_from'] ?? null) === null ? RecordActionDescriptor::PRIMARY : RecordActionDescriptor::SECONDARY,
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

        $convert = [];
        $disabled = [];
        foreach ($this->optionalMaps($record, $context) as $map) {
            $convert[$map->id] = $input->bool(self::FIELD_MAP_PREFIX . $map->id);
            if (!$convert[$map->id]) {
                $disabled[] = $map->nameIn($context->language);
            }
        }

        $setup = new SourceSetup($context->db, $dsConfig, $this->connectors($context), $this->targets($context), $this->plan($context));
        try {
            $result = $setup->apply($record, $year, $convert);
        } catch (RawSnapshotUnavailable) {
            throw $noSnapshot();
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
        if ($disabled !== []) {
            $message .= ' ' . self::text($context, 'setup.disabled', 'Not converted: {maps}.', ['maps' => implode(', ', $disabled)]);
        }
        return RecordActionResult::success($message);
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

    /**
     * Mapy volitelných oblastí plánu převodu, v pořadí konektoru.
     *
     * @param array<string, mixed> $record
     * @return list<MapDefinition>
     */
    private function optionalMaps(array $record, RecordActionContext $context): array
    {
        $plan = $this->plan($context);
        $maps = array_values(array_filter(
            $this->connectors($context)->get((string) ($record['source_kind'] ?? ''))?->maps() ?? [],
            static fn (MapDefinition $map): bool => $plan->area($map->areaId())?->optional ?? false,
        ));
        usort($maps, static fn (MapDefinition $a, MapDefinition $b): int => [$a->order, $a->id] <=> [$b->order, $b->id]);
        return $maps;
    }
}
