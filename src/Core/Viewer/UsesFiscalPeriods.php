<?php

declare(strict_types=1);

namespace Shipard\Core\Viewer;

use Shipard\Core\Reports\DbFiscalPeriodProvider;
use Shipard\Core\Reports\FiscalPeriodProvider;

/**
 * Přístup vieweru k fiskálním obdobím — stejná cesta jako reporty
 * (`ReportRunner`): provider se líně vytváří nad `$this->db`, testy ho
 * podstrčí přes {@see setFiscalPeriodProvider()}. Viewery ho používají
 * pro filtr období ({@see PeriodFilter}).
 *
 * Používá {@see TableViewer::$db}.
 */
trait UsesFiscalPeriods
{
    private ?FiscalPeriodProvider $fiscalPeriods = null;

    /** Pro testy: fake provider místo DB. */
    public function setFiscalPeriodProvider(FiscalPeriodProvider $periods): void
    {
        $this->fiscalPeriods = $periods;
    }

    protected function fiscalPeriods(): FiscalPeriodProvider
    {
        return $this->fiscalPeriods ??= new DbFiscalPeriodProvider($this->db);
    }

    /**
     * Definice filtru období (typ `period`, vlastní tlačítko lišty).
     *
     * @param list<string> $granularities podmnožina {@see PeriodFilter::GRANULARITIES}
     * @param bool $defaultCurrentYear výchozí hodnota = aktuální fiskální rok (jinak Vše)
     * @return array<string, mixed>
     */
    protected function fiscalPeriodFilter(
        string $id,
        string $label,
        array $granularities,
        bool $defaultCurrentYear = false,
    ): array {
        return PeriodFilter::build(
            $this->fiscalPeriods(),
            $id,
            $label,
            $granularities,
            $defaultCurrentYear ? $this->today()->format('Y-m-d') : null,
        );
    }

    /**
     * Rozložená hodnota filtru období; neplatná nebo prázdná = null.
     *
     * @param list<string> $granularities granularity povolené pro interval
     */
    protected function parsePeriod(mixed $value, array $granularities = PeriodFilter::GRANULARITIES): ?PeriodSelection
    {
        return PeriodFilter::parse($this->fiscalPeriods(), $value, $granularities);
    }

    /** Dnešek — aktuální rok, dny po splatnosti; nic se neukládá. */
    protected function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today');
    }
}
