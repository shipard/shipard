<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Ui;

use Shipard\Core\Form\FormDefinition;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Maps\SourceYears;

/**
 * Formulář zdroje převodu (#185 D33, task U4, U9): úvodní nastavení —
 * **první převáděný rok** vybraný z roků, které zná konektor zdroje, každý
 * s počtem dokladů. Bez konektoru nebo aktivního snímku je pole jen ke
 * čtení a formulář řekne proč.
 */
class SourceForm extends ImportsFormBase
{
    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $years = $this->db !== null && $this->dsConfig !== null && !$isNew
            ? SourceYears::load($this->db, $this->dsConfig, $this->connectors(), (string) ($data['code'] ?? ''), (string) ($data['source_kind'] ?? ''))
            : null;

        $options = [];
        foreach ($years?->years ?? [] as $year) {
            $options[] = [
                'value' => $year->key,
                'label' => $this->formText('imports.core.formTexts', 'source.yearOption', '{name} ({from} – {to}), documents: {count}', [
                    'name'  => $year->name,
                    'from'  => (string) $this->formatDate($year->dateBegin),
                    'to'    => (string) $this->formatDate($year->dateEnd),
                    'count' => $year->docsCount,
                ]),
            ];
        }
        // Uložený rok, který aktivní snímek nezná, zůstává v nabídce vidět.
        $current = trim((string) ($data['first_fiscal_year'] ?? ''));
        if ($current !== '' && !in_array($current, array_column($options, 'value'), true)) {
            $options[] = ['value' => $current, 'label' => $current];
        }

        $hint = match ($years?->status) {
            SourceYears::OK => $this->formText(
                'imports.core.formTexts',
                'source.yearHint',
                'The converted period starts with this year. Values of the maps unused since then get the proposal not to convert. Saving refreshes the maps.',
            ),
            SourceYears::NO_CONNECTOR => $this->formText(
                'imports.core.formTexts',
                'source.noConnectorHint',
                'The source kind has no connector in this data source, so its fiscal years are not known. Enable the module that declares the connector.',
            ),
            default => $this->formText(
                'imports.core.formTexts',
                'source.noSnapshotHint',
                'The source has no active snapshot, so its fiscal years are not known. Load a snapshot first.',
            ),
        };

        $basic = $this->tab('basic', $this->defaultGeneralTabLabel())
            ->section()
                ->col()
                    ->select(
                        'first_fiscal_year',
                        options: $options,
                        // Bez dokladů v rozsahu převodu zdroj první rok nemá (#225 D6).
                        readOnly: $years === null || !$years->available() || !SourceScope::ofSource($data)->hasDocuments(),
                        placeholder: $this->formText('imports.core.formTexts', 'source.wholeHistory', 'Not chosen — the whole history'),
                    )
                    ->content([['type' => 'hint', 'text' => $hint]])
            ->build();

        return new FormDefinition(
            table: $this->table,
            title: 'Zdroj převodu',
            titleNew: 'Zdroj převodu',
            tabs: [$basic],
        );
    }
}
