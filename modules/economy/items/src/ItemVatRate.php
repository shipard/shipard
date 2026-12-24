<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Module\World\Vat\VatRateResolver;

/**
 * Sazba, kterou se přepočítávají ceny položky (#223 D4, U8, U9): kód dává
 * daňová skupina přes {@see VatGroupResolver}, položka bez skupiny se počítá
 * základní sazbou země. Skupina bez kódu k datu a kód bez sazby nedají
 * nic — základní sazba se za ně nedosazuje (D12, U13).
 *
 * Kód „Mimo DPH“ znamená sazbu 0: cena s DPH se rovná ceně bez DPH.
 */
class ItemVatRate
{
    /** Systémový kód základní skupiny, jejíž sazbou se počítá položka bez skupiny. */
    public const STANDARD_GROUP = 'standard';

    public function __construct(
        private readonly VatGroupResolver $groups,
        private readonly VatRateResolver $rates,
    ) {}

    public function at(?int $vatGroupId, string $country, string $date): ItemVatRateResult
    {
        $country = strtolower($country);
        $fromGroup = $vatGroupId !== null && $vatGroupId > 0;

        if ($fromGroup) {
            $resolution = $this->groups->resolve($vatGroupId, $country, $date);
            if (!$resolution->hasCode()) {
                $reason = $resolution->reason === VatGroupResolution::UNKNOWN_GROUP
                    ? ItemVatRateResult::UNKNOWN_GROUP
                    : ItemVatRateResult::NO_CODE;
                return new ItemVatRateResult(null, null, $reason, true);
            }
            $code = (string) $resolution->code;
        } else {
            $code = $this->rates->itemVatGroupCode($country, self::STANDARD_GROUP, $date);
            if ($code === null) {
                return new ItemVatRateResult(null, null, ItemVatRateResult::NO_CODE, false);
            }
        }

        $pct = VatRateResolver::isOutOfScopeDefinition($this->codeDefinition($country, $code))
            ? 0.0
            : $this->rates->vatPctAt($country, $code, $date);

        return $pct === null
            ? new ItemVatRateResult(null, $code, ItemVatRateResult::NO_RATE, $fromGroup)
            : new ItemVatRateResult($pct, $code, null, $fromGroup);
    }

    /** @return array<string, mixed>|null */
    private function codeDefinition(string $country, string $code): ?array
    {
        return $this->rates->itemVatCodes($country)[$code] ?? null;
    }
}
