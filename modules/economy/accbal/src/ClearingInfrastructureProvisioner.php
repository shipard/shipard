<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accbal;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Accounting\AccountProvisioning;

/**
 * Bezpodmínečně zajistí clearing infrastrukturu modulů bank/accbal:
 *   - účty 261200 / 261300 v economy_accounting_accounts
 *   - saldo skupinu `unmatched_payments` (+ 4 řádky) v economy_accbal_*
 *
 * Na rozdíl od AccountChartProvisioner / BalancesProvisioner NEČTE seed file —
 * definice jsou inline konstanty, protože jsou to fakticky enginový kontrakt
 * (maska 261200/261300 v accountingRules, kód `unmatched_payments` natvrdo
 * v ClearingRouter). Drift proti seedům hlídá unit test.
 *
 * Idempotence: účty dle `number`, skupina dle `code` (jakýkoli stav, vč.
 * archivu/koše) — vzor AccountChartProvisioner / BalancesProvisioner; existující
 * skupině se doplní chybějící řádky podle klíče účet | strana | předpis/úhrada
 * | modify_sign (zrcadlové řádky přibyly v #131 fáze 2a — DS vzniklé dřív je
 * dostanou při `ds-upgrade`, pohyby přepočítá `accbal-regenerate --all`).
 * Volá se z DsUpgradeCommand bezpodmínečně (i pod skipProvisioning), protože
 * clearing účty/skupina nemají na migrované staré straně protějšek a bez nich
 * bankovní engine spadne na account_not_found a přeúčtování clearingu
 * (ClearingRouter) najde nula kandidátů.
 *
 * Konstanty jsou public záměrně — jsou součást kontraktu a čte je drift test.
 *
 * Obě části jdou volat i samostatně a ke každé je čtecí `plan…()` nad
 * stejnou logikou (#185 D84) — převod doplňuje účty v oblasti Účty
 * a skupinu v oblasti Saldokonta.
 */
class ClearingInfrastructureProvisioner
{
    /** @var list<array{number: string, name: string, short_name: string, account_kind: int}> */
    public const ACCOUNTS = [
        ['number' => '261200', 'name' => 'Nespárované platby — příjmy', 'short_name' => 'Nespárované příjmy', 'account_kind' => 0],
        ['number' => '261300', 'name' => 'Nespárované platby — výdaje', 'short_name' => 'Nespárované výdaje', 'account_kind' => 0],
    ];

    public const GROUP = [
        'code'       => 'unmatched_payments',
        'name'       => 'Nespárované platby',
        'short_name' => 'Nespárované',
        'sort_order' => 50,
        'accounts'   => [
            ['account_number' => '261200', 'acc_side' => 1, 'amounts_sign' => 1, 'bal_side' => 1, 'modify_sign' => false, 'note' => 'Nespárovaný příjem (clearing)'],
            ['account_number' => '261300', 'acc_side' => 0, 'amounts_sign' => 1, 'bal_side' => 1, 'modify_sign' => false, 'note' => 'Nespárovaný výdaj (clearing)'],
            // Zrcadlové řádky: přeúčtování z clearingu interním dokladem je
            // záporná úhrada v témže případu (docs/accbal.md §4.4).
            ['account_number' => '261200', 'acc_side' => 0, 'amounts_sign' => 1, 'bal_side' => 1, 'modify_sign' => true, 'note' => 'Přeúčtování nespárovaného příjmu (záporná úhrada)'],
            ['account_number' => '261300', 'acc_side' => 1, 'amounts_sign' => 1, 'bal_side' => 1, 'modify_sign' => true, 'note' => 'Přeúčtování nespárovaného výdaje (záporná úhrada)'],
        ],
    ];

    public function __construct(
        private readonly DataSourceConnection $db,
    ) {}

    /**
     * @return array{accounts: array{created: int, existing: int}, group: array{created: int, existing: int, accountsAdded: int}}
     */
    public function provision(): array
    {
        return [
            'accounts' => $this->provisionAccounts(),
            'group'    => $this->provisionGroup(),
        ];
    }

    /**
     * Co by {@see self::provisionAccounts()} založil — jen čte.
     *
     * @return list<string> čísla clearingových účtů, která v rozvrhu chybí
     */
    public function planAccounts(): array
    {
        return AccountProvisioning::missingNumbers($this->db, array_column(self::ACCOUNTS, 'number'));
    }

    /**
     * Účtová část: clearingové účty 261200 / 261300. Samostatně ji volá
     * plnič systémových účtů převodu (#185 D85).
     *
     * @return array{created: int, existing: int}
     */
    public function provisionAccounts(): array
    {
        $missing = array_fill_keys($this->planAccounts(), true);
        $created = 0;
        $existing = 0;

        foreach (self::ACCOUNTS as $entry) {
            if (!isset($missing[$entry['number']])) {
                $existing++;
                continue;
            }
            AccountProvisioning::insert($this->db, $entry['number'], $entry['name'], $entry['short_name'], [
                'account_kind' => $entry['account_kind'],
            ]);
            $created++;
        }

        return ['created' => $created, 'existing' => $existing];
    }

    /**
     * Co by {@see self::provisionGroup()} založil — jen čte.
     *
     * @return array{group: bool, accounts: int} chybí skupina; kolik řádků
     *         by přibylo (u nové skupiny všechny)
     */
    public function planGroup(): array
    {
        $balanceId = $this->groupId();
        return [
            'group'    => $balanceId === null,
            'accounts' => count($this->missingRows($balanceId)['rows']),
        ];
    }

    /**
     * Saldo část: skupina `unmatched_payments` a její řádky. Samostatně ji
     * volá plnič saldokont převodu (#185 D87).
     *
     * @return array{created: int, existing: int, accountsAdded: int}
     */
    public function provisionGroup(): array
    {
        $balanceId = $this->groupId();
        if ($balanceId !== null) {
            return ['created' => 0, 'existing' => 1, 'accountsAdded' => $this->addMissingAccounts($balanceId)];
        }

        $balanceId = $this->db->insertRow('economy_accbal_balances', [
            'code'         => self::GROUP['code'],
            'name'         => self::GROUP['name'],
            'short_name'   => self::GROUP['short_name'],
            'sort_order'   => self::GROUP['sort_order'],
            'docState'     => 40,
            'docStateMain' => 3,
        ]);

        return ['created' => 1, 'existing' => 0, 'accountsAdded' => $this->addMissingAccounts($balanceId)];
    }

    /** Id skupiny `unmatched_payments` v jakémkoli stavu; null = chybí. */
    private function groupId(): ?int
    {
        $row = $this->db->fetchRow(
            'SELECT id FROM economy_accbal_balances WHERE code = %s',
            self::GROUP['code'],
        );
        return $row === null ? null : (int) $row['id'];
    }

    /**
     * Řádky z GROUP, které skupině podle klíče chybí (bez skupiny všechny),
     * a nejvyšší `sort_order` existujících.
     *
     * @return array{rows: list<array<string, mixed>>, maxSort: int}
     */
    private function missingRows(?int $balanceId): array
    {
        $existingKeys = [];
        $maxSort = 0;
        foreach ($balanceId === null ? [] : $this->db->fetchAll(
            'SELECT account_number, acc_side, bal_side, modify_sign, sort_order
             FROM economy_accbal_balance_accounts WHERE balance = %i',
            $balanceId,
        ) as $row) {
            $existingKeys[self::accountKey($row)] = true;
            $maxSort = max($maxSort, (int) ($row['sort_order'] ?? 0));
        }

        $rows = [];
        foreach (self::GROUP['accounts'] as $acc) {
            if (isset($existingKeys[self::accountKey($acc)])) {
                continue;
            }
            $existingKeys[self::accountKey($acc)] = true;
            $rows[] = $acc;
        }
        return ['rows' => $rows, 'maxSort' => $maxSort];
    }

    /**
     * Doplní skupině řádky z GROUP, které v ní podle klíče chybí (nová skupina
     * = všechny), s `sort_order` navazujícím na nejvyšší existující.
     *
     * @return int počet doplněných řádků
     */
    private function addMissingAccounts(int $balanceId): int
    {
        ['rows' => $rows, 'maxSort' => $maxSort] = $this->missingRows($balanceId);
        foreach ($rows as $acc) {
            $maxSort += 10;
            $this->db->insertRow('economy_accbal_balance_accounts', [
                'balance'        => $balanceId,
                'account_number' => $acc['account_number'],
                'acc_side'       => $acc['acc_side'],
                'amounts_sign'   => $acc['amounts_sign'],
                'bal_side'       => $acc['bal_side'],
                'modify_sign'    => $acc['modify_sign'] ? 1 : 0,
                'note'           => $acc['note'],
                'sort_order'     => $maxSort,
                'docState'       => 40,
                'docStateMain'   => 3,
            ]);
        }
        return count($rows);
    }

    /** Klíč řádku skupiny — shodný s BalancesProvisioner::accountKey. */
    private static function accountKey(array|\ArrayAccess $acc): string
    {
        return implode('|', [
            trim((string) ($acc['account_number'] ?? '')),
            (int) ($acc['acc_side'] ?? 0),
            (int) ($acc['bal_side'] ?? 0),
            !empty($acc['modify_sign']) ? 1 : 0,
        ]);
    }
}
