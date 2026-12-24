<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\RecalculateResult;
use Shipard\Core\Form\TableForm;
use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Řádek vlastní daňové skupiny (#223 D1, U5) — dialog sub-tabulky ve
 * formuláři skupiny: země, kód DPH z nabídky země, platnost od–do.
 *
 * Země se nabízí jen z těch, které mají konfiguraci DPH; dokud je jedna,
 * pole je jen ke čtení. Výchozí je země zdroje dat.
 */
class VatGroupRowsForm extends TableForm
{
    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $countries = $this->countryOptions();
        $country = $this->countryOf($data);

        $tab = $this->tab('basic', 'Kód DPH')
            ->section()
                ->col()
                    ->select(
                        'country',
                        options: $countries,
                        triggers: 'reload',
                        required: true,
                        readOnly: count($countries) <= 1,
                    )
                    ->select(
                        'vat_code',
                        options: $this->codeTexts()?->options($country, (string) ($data['vat_code'] ?? '')) ?? [],
                        required: true,
                    )
                    ->date(
                        'valid_from',
                        hint: $this->formText('economy.items.formTexts', 'vatGroupRow.validityHint', 'Both dates are inclusive; empty = no limit.'),
                    )
                    ->date('valid_to')
            ->build();

        return new FormDefinition(
            table: $this->table,
            title: 'Kód DPH skupiny',
            titleNew: 'Nový kód DPH skupiny',
            tabs: [$tab],
        );
    }

    /** Nový řádek dostane zemi zdroje dat (má-li konfiguraci DPH, jinak první zemi nabídky). */
    public function applyNewRecordDefaults(array &$data): void
    {
        if (trim((string) ($data['country'] ?? '')) === '') {
            $data['country'] = $this->countryOf([]);
        }
    }

    /** Po změně země se kód mimo její nabídku vyprázdní. */
    public function recalculate(string $changedColumn, array $data): RecalculateResult
    {
        if ($changedColumn === 'country') {
            $offer = array_keys($this->rates()?->itemVatCodes($this->countryOf($data)) ?? []);
            if (!in_array((string) ($data['vat_code'] ?? ''), array_map('strval', $offer), true)) {
                $data['vat_code'] = null;
            }
        }
        return new RecalculateResult($this->buildFormDefinition($data, empty($data['id'])), $data);
    }

    /** Země řádku; bez ní země zdroje dat, a nemá-li konfiguraci DPH, první z nabídky. */
    private function countryOf(array $data): string
    {
        $country = strtolower(trim((string) ($data['country'] ?? '')));
        if ($country !== '') {
            return $country;
        }
        $own = $this->dsConfig?->getCountry() ?? 'cz';
        $countries = $this->rates()?->countries() ?? [];
        return $countries === [] || in_array($own, $countries, true) ? $own : $countries[0];
    }

    /** @return list<array{value: string, label: string}> země s konfigurací DPH */
    private function countryOptions(): array
    {
        $names = $this->config?->cfgItem('world.base.countries');
        $options = [];
        foreach ($this->rates()?->countries() ?? [] as $code) {
            $options[] = [
                'value' => $code,
                'label' => (string) (is_array($names) ? ($names[$code]['name'] ?? $code) : $code),
            ];
        }
        return $options;
    }

    private function rates(): ?VatRateResolver
    {
        return $this->config !== null ? new VatRateResolver($this->config) : null;
    }

    private function codeTexts(): ?VatCodeTexts
    {
        $rates = $this->rates();
        return $rates !== null ? new VatCodeTexts($rates, $this->language) : null;
    }
}
