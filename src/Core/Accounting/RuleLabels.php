<?php

declare(strict_types=1);

namespace Shipard\Core\Accounting;

/**
 * Popisky pro větu pravidla účtování ({@see RuleDescription}) — účty
 * a hodnoty podmínek dohledané pro dávku pravidel.
 */
final class RuleLabels
{
    /**
     * @param array<int, string> $accounts id účtu → „číslo název“
     * @param array<string, array<string, string>> $values id podmínky → hodnota → popisek
     */
    public function __construct(
        public readonly array $accounts = [],
        public readonly array $values = [],
    ) {}
}
