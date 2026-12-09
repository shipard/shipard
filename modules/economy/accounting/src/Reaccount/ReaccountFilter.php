<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Reaccount;

/**
 * Výběr dokladů hromadného přeúčtování (#197 U23): období účetního data,
 * syntetika, pravidlo, typy dokladů a číselné řady. Aspoň jeden filtr je
 * povinný — přeúčtovat celý zdroj dat jedním příkazem bez výběru nejde.
 *
 * Pravidlo ({@see self::fromRule()}) znamená jeho syntetiku a platnost
 * (průnik s obdobím); stav pravidla nerozhoduje — přeúčtovat jde i po
 * archivaci pravidla, aby doklady z něj odešly.
 */
final readonly class ReaccountFilter
{
    /**
     * @param list<string> $docTypes
     * @param list<int> $series
     */
    public function __construct(
        public ?string $from = null,
        public ?string $to = null,
        public ?string $synthetic = null,
        public ?int $ruleId = null,
        public array $docTypes = [],
        public array $series = [],
    ) {
        foreach (['from' => $from, 'to' => $to] as $name => $date) {
            if ($date !== null && !self::isDate($date)) {
                throw new \InvalidArgumentException("--{$name}: datum ve tvaru YYYY-MM-DD");
            }
        }
        if ($synthetic !== null && preg_match('/^\d{3}$/', $synthetic) !== 1) {
            throw new \InvalidArgumentException('--synthetic: syntetický účet jsou tři číslice');
        }
        if ($ruleId !== null && $ruleId <= 0) {
            throw new \InvalidArgumentException('--rule: id pravidla je kladné číslo');
        }
        foreach ($series as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new \InvalidArgumentException('--series: id číselné řady je kladné číslo');
            }
        }
        foreach ($docTypes as $type) {
            if (!is_string($type) || trim($type) === '') {
                throw new \InvalidArgumentException('--doc-type: typ dokladu nesmí být prázdný');
            }
        }
        if ($from === null && $to === null && $synthetic === null && $ruleId === null && $docTypes === [] && $series === []) {
            throw new \InvalidArgumentException('Zadej aspoň jeden filtr: --from, --to, --synthetic, --rule, --doc-type nebo --series');
        }
    }

    /**
     * Filtr pravidla: syntetika pravidla a průnik jeho platnosti s obdobím.
     *
     * @param array<string, mixed> $rule řádek `economy_accounting_rules`
     * @param list<string> $docTypes
     * @param list<int> $series
     */
    public static function fromRule(
        array $rule,
        ?string $from = null,
        ?string $to = null,
        array $docTypes = [],
        array $series = [],
    ): self {
        $validFrom = self::dateOf($rule['valid_from'] ?? null);
        $validTo = self::dateOf($rule['valid_to'] ?? null);
        return new self(
            self::later($from, $validFrom),
            self::earlier($to, $validTo),
            (string) ($rule['synthetic'] ?? ''),
            (int) ($rule['id'] ?? 0),
            $docTypes,
            $series,
        );
    }

    /** Období je prázdné (od je po do) — žádný doklad do něj nepatří. */
    public function emptyPeriod(): bool
    {
        return $this->from !== null && $this->to !== null && $this->from > $this->to;
    }

    private static function isDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private static function dateOf(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $value = trim((string) $value);
        return $value === '' ? null : substr($value, 0, 10);
    }

    private static function later(?string $a, ?string $b): ?string
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }
        return max($a, $b);
    }

    private static function earlier(?string $a, ?string $b): ?string
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }
        return min($a, $b);
    }
}
