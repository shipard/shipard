<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Areas\Scope;

use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Connector\SourceFiscalYear;
use Shipard\Module\Imports\Core\Maps\SourceYears;

/**
 * Co průvodce „Co chci převést“ ukáže pro rozepsané hodnoty a co by změna
 * udělala ({@see ScopeWizard::view()}, #225 D1). Čistá data — texty skládá
 * akce.
 */
final readonly class ScopeWizardView
{
    /**
     * @param ScopePlan $scope rozsah z rozepsaných voleb
     * @param list<array{area: PlanArea, value: bool, forcedBy: list<string>, count: array{kind: string, count: int}|null}> $choices
     *        volby a viditelné doplňky v pořadí dialogu (doplněk za svou
     *        volbou); `value` je vlastní volba uživatele, `forcedBy` id
     *        voleb, které oblast potřebují (neprázdné = volba je vynucená)
     * @param list<array{area: PlanArea, options: list<string>, value: string}> $underlays
     *        podklady v rozsahu, u kterých je z čeho vybírat; hodnoty {@see AreaMode}
     * @param array{options: list<SourceFiscalYear>, value: string}|null $documentsYear
     *        první převáděný rok — jen s doklady v rozsahu
     * @param array{options: list<SourceFiscalYear>, value: string}|null $usageYear
     *        rok, od kterého se osoby a položky berou jako používané
     *        ({@see ScopeWizard::USAGE_ALL} = celá historie) — jen když
     *        o návrzích některé oblasti v rozsahu rozhoduje použití
     * @param ScopeInput|null $input vstup služby; `null` = není co nastavit
     *        (nic vybraného, nebo chybějí roky zdroje)
     * @param ScopeChange|null $change co by změna udělala
     * @param ScopeRefused|AreaRuleException|null $refused proč rozsah nastavit nejde
     * @param bool $yearsMissing rozsah roky potřebuje a zdroj je nedal
     * @param array<string, AreaMode> $modes dnešní způsoby oblastí
     * @param SourceYears $years přečtené roky zdroje — pro {@see ScopeSetup::apply()}
     */
    public function __construct(
        public ScopePlan $scope,
        public array $choices,
        public array $underlays,
        public ?array $documentsYear,
        public ?array $usageYear,
        public ?ScopeInput $input,
        public ?ScopeChange $change,
        public ScopeRefused|AreaRuleException|null $refused,
        public bool $yearsMissing,
        public array $modes,
        public SourceYears $years,
    ) {
    }

    /** Nic vybraného — není co nastavit. */
    public function isEmpty(): bool
    {
        return $this->scope->choices === [];
    }

    /** Rozsah jde odeslat. */
    public function canApply(): bool
    {
        return $this->change !== null;
    }

    /**
     * Oblasti, kterým změna bere rozhodnutý způsob: přestanou se převádět,
     * nebo dostanou jiný. Schválená založení se u nich vracejí mezi
     * nerozhodnutá.
     *
     * @return array{removed: list<string>, switched: list<string>}
     */
    public function redecided(): array
    {
        $removed = [];
        $switched = [];
        foreach ($this->change?->changed ?? [] as $areaId => [$from, $to]) {
            if (in_array($from, [AreaMode::Undecided, AreaMode::Skip], true)) {
                continue;
            }
            if ($to === AreaMode::Skip) {
                $removed[] = (string) $areaId;
            } else {
                $switched[] = (string) $areaId;
            }
        }
        return ['removed' => $removed, 'switched' => $switched];
    }

    /**
     * Oblasti, ve kterých změna nechá převedené záznamy z jiného způsobu —
     * odstraní je až Přestavět z rozhodnutí.
     *
     * @return array<string, int> id oblasti → počet záznamů
     */
    public function leftConverted(): array
    {
        return array_intersect_key($this->change?->mismatched ?? [], $this->change?->changed ?? []);
    }

    /**
     * Změna zahodí rozhodnutí, sundá Hotovo nebo nechá převedená data —
     * dialog pro ni chce výslovné potvrzení.
     */
    public function isDestructive(): bool
    {
        $redecided = $this->redecided();
        return $redecided['removed'] !== [] || $redecided['switched'] !== []
            || ($this->change?->unlocked ?? []) !== [] || $this->leftConverted() !== [];
    }

    /**
     * Otisk toho, co potvrzení kryje — jiná změna, jiné potvrzení.
     */
    public function destructiveFingerprint(): string
    {
        return substr(sha1((string) json_encode([$this->redecided(), $this->change?->unlocked ?? [], $this->leftConverted()])), 0, 8);
    }
}
