<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Bezpodmínečně zajistí podrozvahové účty, na které míří účtovací předpis
 * pevnou maskou (#79 D2, #106 D2):
 *   - 756100 proformas.out — vydané zálohové faktury (předpis proformy)
 *   - 757100 proformas.in — přijaté zálohové faktury (předpis výzvy k platbě)
 *   - 799100 offbalance.contra — evidenční protiúčet podrozvahy (společný
 *     pro budoucí podrozvahové evidence)
 *   - syntetiky 75 / 756 / 757 / 79 / 799, když v rozvrhu chybí
 *
 * Vzor TransitAccountsProvisioner: definice inline (enginový kontrakt —
 * masky 756/757/799 v accountingRules), NEČTE seed osnovy; drift proti seedům
 * hlídá OffBalanceAccountingRulesTest. Volá se z DsUpgradeCommand
 * bezpodmínečně, i pod skipProvisioning — migrovaný rozvrh má zpravidla jen
 * syntetiky 75 a 79 bez analytik a potvrzená proforma by skončila chybovým
 * řádkem 756???.
 *
 * Navíc jednorázová oprava povahy: podrozvahový účet (skupiny 75–79) s
 * account_kind 0 (Aktiva) je vždy chyba — seed osnovy ji měl do #79 také,
 * migrované rozvrhy ji mají ze starého systému. Kind 0 → 6 (Podrozvaha)
 * na všech úrovních (syntetiky i analytiky); jiné hodnoty se nemění.
 *
 * Idempotence dle `number` (jakýkoli stav, vč. archivu/koše) — existující
 * účet, i uživatelsky přejmenovaný, se nepřepisuje; oprava povahy po
 * prvním běhu nenajde žádný řádek.
 */
class OffBalanceAccountsProvisioner
{
    /** Povaha účtu 6 = Podrozvaha (cfgItem economy.accounting.accountKinds). */
    public const KIND_OFF_BALANCE = 6;

    /** Skupiny podrozvahových účtů, kterým se opravuje povaha. */
    private const GROUP_FROM = '75';
    private const GROUP_TO = '79';

    /** @var list<array{number: string, name: string, short_name: string, account_kind: int}> */
    public const ACCOUNTS = [
        ['number' => '75',     'name' => 'Podrozvahové účty',              'short_name' => 'Podrozvahové účty',              'account_kind' => self::KIND_OFF_BALANCE],
        ['number' => '756',    'name' => 'Vydané zálohové faktury',        'short_name' => 'Vydané zálohové faktury',        'account_kind' => self::KIND_OFF_BALANCE],
        ['number' => '756100', 'name' => 'Vydané zálohové faktury',        'short_name' => 'Vydané zálohové faktury',        'account_kind' => self::KIND_OFF_BALANCE],
        ['number' => '757',    'name' => 'Přijaté zálohové faktury',       'short_name' => 'Přijaté zálohové faktury',       'account_kind' => self::KIND_OFF_BALANCE],
        ['number' => '757100', 'name' => 'Přijaté zálohové faktury',       'short_name' => 'Přijaté zálohové faktury',       'account_kind' => self::KIND_OFF_BALANCE],
        ['number' => '79',     'name' => 'Podrozvahové účty',              'short_name' => 'Podrozvahové účty',              'account_kind' => self::KIND_OFF_BALANCE],
        ['number' => '799',    'name' => 'Evidenční protiúčet podrozvahy', 'short_name' => 'Evidenční protiúčet podrozvahy', 'account_kind' => self::KIND_OFF_BALANCE],
        ['number' => '799100', 'name' => 'Evidenční protiúčet podrozvahy', 'short_name' => 'Evidenční protiúčet podrozvahy', 'account_kind' => self::KIND_OFF_BALANCE],
    ];

    public function __construct(
        private readonly DataSourceConnection $db,
    ) {}

    /**
     * Co by {@see self::provision()} udělal — jen čte.
     *
     * @return array{missing: list<string>, kindFix: int} chybějící čísla
     *         a počet účtů skupin 75–79 s povahou Aktiva, kterou běh opraví
     */
    public function plan(): array
    {
        $row = $this->db->fetchRow(
            'SELECT COUNT(*) AS cnt FROM economy_accounting_accounts
             WHERE LEFT(number, 2) BETWEEN %s AND %s AND account_kind = 0',
            self::GROUP_FROM,
            self::GROUP_TO,
        );
        return ['missing' => $this->missing(), 'kindFix' => (int) ($row['cnt'] ?? 0)];
    }

    /**
     * @param bool $fixKinds false = jen doplnit chybějící účty, povahu
     *        existujících neopravovat — plnič převodu existující řádky
     *        nemění (#185 D84), povahu převedeného účtu dává zdroj
     * @return array{created: int, existing: int, kindFixed: int}
     */
    public function provision(bool $fixKinds = true): array
    {
        $missing = array_fill_keys($this->missing(), true);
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

        return ['created' => $created, 'existing' => $existing, 'kindFixed' => $fixKinds ? $this->fixKinds() : 0];
    }

    /** @return list<string> čísla podrozvahových účtů, která v rozvrhu chybí */
    private function missing(): array
    {
        return AccountProvisioning::missingNumbers($this->db, array_column(self::ACCOUNTS, 'number'));
    }

    /**
     * Kind 0 → 6 na účtech skupin 75–79 (LEFT(number, 2); syntetika třídy
     * `7` má jen jeden znak, takže mimo rozsah). Jediný UPDATE, vrací počet
     * opravených řádků; po prvním běhu 0.
     */
    private function fixKinds(): int
    {
        $this->db->execute(
            'UPDATE economy_accounting_accounts SET account_kind = %i
             WHERE LEFT(number, 2) BETWEEN %s AND %s AND account_kind = 0',
            self::KIND_OFF_BALANCE,
            self::GROUP_FROM,
            self::GROUP_TO,
        );
        return $this->db->getAffectedRows();
    }
}
