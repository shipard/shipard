<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Společný základ provisionerů, které doplňují účty do rozvrhu
 * (`AccountChartProvisioner`, `TransitAccountsProvisioner`,
 * `OffBalanceAccountsProvisioner`, účtová část
 * `ClearingInfrastructureProvisioner`): co v rozvrhu chybí a jak se účet
 * zakládá.
 *
 * Existenci rozhoduje `number` v jakémkoli stavu (i archiv a koš) —
 * existující účet se nikdy nepřepisuje. Jeden dotaz na všechna čísla, aby
 * šel výsledek levně jen číst (`plan()` provisionerů, #185 D84).
 */
final class AccountProvisioning
{
    public const TABLE = 'economy_accounting_accounts';

    /**
     * @param list<string> $numbers čísla účtů, která mají v rozvrhu být
     * @return list<string> čísla, která v rozvrhu chybí — v pořadí vstupu, každé jednou
     */
    public static function missingNumbers(DataSourceConnection $db, array $numbers): array
    {
        $numbers = array_values(array_unique(array_map('strval', $numbers)));
        if ($numbers === []) {
            return [];
        }
        $existing = [];
        foreach ($db->fetchAll('SELECT number FROM economy_accounting_accounts WHERE number IN %in', $numbers) as $row) {
            $existing[self::key((string) $row['number'])] = true;
        }
        return array_values(array_filter(
            $numbers,
            static fn (string $number): bool => !isset($existing[self::key($number)]),
        ));
    }

    /**
     * Založí systémový účet ve stavu V pořádku; úroveň a skupiny dopočítá
     * z čísla.
     *
     * @param array<string, mixed> $extra další sloupce (povaha, typ nákladů…)
     */
    public static function insert(DataSourceConnection $db, string $number, string $name, ?string $shortName, array $extra = []): void
    {
        $structure = AccountDocument::deriveStructure($number);
        $db->insertRow(self::TABLE, [
            'number'        => $number,
            'name'          => $name,
            'short_name'    => $shortName,
            'account_level' => $structure['account_level'],
            'g1'            => $structure['g1'],
            'g2'            => $structure['g2'],
            'g3'            => $structure['g3'],
            'is_system'     => 1,
            'docState'      => 40,
            'docStateMain'  => 3,
        ] + $extra);
    }

    /** Sloupec čísla porovnává bez ohledu na velikost písmen — stejně jako původní dotaz na jedno číslo. */
    private static function key(string $number): string
    {
        return strtolower(trim($number));
    }
}
