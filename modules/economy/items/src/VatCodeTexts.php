<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Jak se kód DPH daňové skupiny vypisuje (#223) — jedno místo pro
 * formuláře i viewer číselníku: kód se jménem (`cz-120 · Základní`)
 * a procento sazby v jazyce rozhraní. Slova kolem („bez sazby“) dávají
 * katalogy volajících.
 */
final class VatCodeTexts
{
    public function __construct(
        private readonly VatRateResolver $rates,
        private readonly string $language = 'en',
    ) {}

    /** Kód se jménem z konfigurace země; kód, který země nezná, holý. */
    public function titled(string $country, string $code): string
    {
        try {
            $name = trim((string) ($this->rates->getVatCode($country, $code)['name'] ?? ''));
        } catch (\LogicException) {
            // Země bez konfigurace DPH — kód zůstane holý.
            $name = '';
        }
        return $name === '' ? $code : $code . ' · ' . $name;
    }

    /** Sazba kódu k datu jako text bez jednotky (`21`, `12,5`); `null` = k datu sazbu nemá. */
    public function pct(string $country, string $code, string $date): ?string
    {
        $pct = $this->rates->vatPctAt($country, $code, $date);
        return $pct === null ? null : $this->formatPct($pct);
    }

    /** Procento bez jednotky a bez zbytečných nul (`21`, `12,5`). */
    public function formatPct(float $pct): string
    {
        $text = rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.');
        return $this->language === 'cs' ? str_replace('.', ',', $text) : $text;
    }

    /**
     * Nabídka kódů pro řádek vlastní skupiny ({@see VatRateResolver::itemVatCodes()}).
     * Kód, který řádek už nese a v nabídce není, se přidá na konec, ať ho
     * formulář neztratí.
     *
     * @return list<array{value: string, label: string}>
     */
    public function options(string $country, ?string $current = null): array
    {
        $options = [];
        foreach (array_keys($this->rates->itemVatCodes($country)) as $code) {
            $options[] = ['value' => (string) $code, 'label' => $this->titled($country, (string) $code)];
        }
        $current = trim((string) ($current ?? ''));
        if ($current !== '' && !in_array($current, array_column($options, 'value'), true)) {
            $options[] = ['value' => $current, 'label' => $this->titled($country, $current)];
        }
        return $options;
    }
}
