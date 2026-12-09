<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Accounting;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Module\Economy\Accounting\AccountDocument;
use Shipard\Module\Economy\Accounting\AccountingEngine;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Pravidla účtování nad reálným zdrojem dat (#197 D5, D6, U12–U15):
 * pravidlo podle druhu položky (zdroj `item.`), pravidlo hlavičky podle
 * osoby, neplatný účet pravidla a sloupec `account_rule` v deníku.
 * Doklad, pravidla a dočasný účet se vkládají SQL a v úklidu mažou.
 */
class AccountingRulesEngineTest extends IntegrationTestCase
{
    private const ACC_DATE = '2026-06-10';

    /** Dočasná analytika tržeb pro cíl pravidla (v reálném rozvrhu není). */
    private const TEMP_ACCOUNT = '602IT9';

    /** @var list<int> */
    private array $createdHeads = [];

    /** @var list<int> */
    private array $createdRules = [];

    /** @var list<int> */
    private array $createdAccounts = [];

    protected function onTearDown(): void
    {
        $dibi = $this->db->getDibiConnection();
        foreach ($this->createdHeads as $id) {
            $dibi->delete('economy_accounting_journal')->where('doc_head = %i', $id)->execute();
            $dibi->delete('docs_core_vat_recap')->where('doc_head = %i', $id)->execute();
            $dibi->delete('docs_core_rows')->where('doc_head = %i', $id)->execute();
            $dibi->delete('docs_core_heads')->where('id = %i', $id)->execute();
        }
        foreach ($this->createdRules as $id) {
            $dibi->delete('economy_accounting_rules')->where('id = %i', $id)->execute();
        }
        foreach ($this->createdAccounts as $id) {
            $dibi->delete('economy_accounting_accounts')->where('id = %i', $id)->execute();
        }
    }

    private function engine(): AccountingEngine
    {
        return new AccountingEngine($this->db->getDibiConnection(), ConfigRuntime::load($this->realDsPath, 'cs'));
    }

    /** @return array<string, mixed> */
    private function requireRow(string $sql, mixed ...$args): array
    {
        $row = $this->db->fetchRow($sql, ...$args);
        if ($row === null) {
            $this->markTestSkipped('Zdroj dat nemá data pro test: ' . $sql);
        }
        return is_array($row) ? $row : $row->toArray();
    }

    private function tempAccount(): int
    {
        $synthetic = $this->requireRow(
            "SELECT account_kind FROM economy_accounting_accounts WHERE number = '602' AND docState IN (10, 40, 80)",
        );
        $dibi = $this->db->getDibiConnection();
        $dibi->insert('economy_accounting_accounts', array_merge(
            AccountDocument::deriveStructure(self::TEMP_ACCOUNT),
            [
                'number'       => self::TEMP_ACCOUNT,
                'name'         => 'IT pravidla účtování',
                'short_name'   => self::TEMP_ACCOUNT,
                'account_kind' => (int) $synthetic['account_kind'],
                'docState'     => 40,
                'docStateMain' => 2,
            ],
        ))->execute();
        $id = (int) $dibi->getInsertId();
        $this->createdAccounts[] = $id;
        return $id;
    }

    /** @param array<string, mixed> $values */
    private function insertRule(array $values): int
    {
        $dibi = $this->db->getDibiConnection();
        $dibi->insert('economy_accounting_rules', array_merge(['docState' => 40, 'docStateMain' => 2], $values))->execute();
        $id = (int) $dibi->getInsertId();
        $this->createdRules[] = $id;
        return $id;
    }

    /** Faktura vydaná se dvěma řádky služeb: s položkou a bez ní (1000 + 500 Kč, 21 %). */
    private function insertInvoice(int $itemId, int $partner): int
    {
        $fy = $this->requireRow('SELECT id FROM economy_codebooks_fiscal_years WHERE date_begin <= %s AND date_end >= %s', self::ACC_DATE, self::ACC_DATE);
        $fm = $this->requireRow('SELECT id FROM economy_codebooks_fiscal_months WHERE date_begin <= %s AND date_end >= %s AND period_type = 1', self::ACC_DATE, self::ACC_DATE);
        $series = $this->requireRow("SELECT id FROM docs_core_number_series WHERE doc_type = 'invno'");
        $dibi = $this->db->getDibiConnection();
        $dibi->insert('docs_core_heads', [
            'doc_type' => 'invno', 'number_series' => (int) $series['id'], 'doc_number' => 'IT-RULE-' . uniqid(),
            'issue_date' => self::ACC_DATE, 'accounting_date' => self::ACC_DATE,
            'fiscal_year' => (int) $fy['id'], 'fiscal_month' => (int) $fm['id'], 'partner' => $partner,
            'doc_currency' => 'czk', 'home_currency' => 'czk', 'exchange_rate' => 1.0, 'doc_text' => 'IT pravidla',
            'total_base' => 1500.0, 'total_vat' => 315.0, 'total_amount' => 1815.0,
            'total_base_dom' => 1500.0, 'total_vat_dom' => 315.0, 'total_amount_dom' => 1815.0,
            'docState' => 40, 'docStateMain' => 2,
        ])->execute();
        $headId = (int) $dibi->getInsertId();
        $this->createdHeads[] = $headId;

        foreach ([[$itemId, 1000.0], [null, 500.0]] as $pos => [$item, $base]) {
            $vat = round($base * 0.21, 2);
            $dibi->insert('docs_core_rows', [
                'doc_head' => $headId, 'row_kind' => 1, 'operation' => 'sale.services', 'item' => $item,
                'description' => 'IT řádek', 'vat_code' => 'cz-101', 'vat_pct' => 21.0, 'order_pos' => $pos,
                'vat_base' => $base, 'vat_amount' => $vat, 'vat_total' => $base + $vat,
                'vat_base_dom' => $base, 'vat_amount_dom' => $vat, 'vat_total_dom' => $base + $vat,
            ])->execute();
        }
        $dibi->insert('docs_core_vat_recap', [
            'doc_head' => $headId, 'vat_code' => 'cz-101', 'vat_pct' => 21.0,
            'base' => 1500.0, 'tax' => 315.0, 'total' => 1815.0, 'base_dom' => 1500.0, 'tax_dom' => 315.0, 'total_dom' => 1815.0,
            'sum_base' => 1, 'sum_tax' => 1, 'sum_total' => 1, 'is_reverse_pair' => 0, 'order_pos' => 0,
        ])->execute();
        return $headId;
    }

    /** @return list<array<string, mixed>> */
    private function journal(int $headId): array
    {
        return array_map(
            static fn ($row) => is_array($row) ? $row : $row->toArray(),
            $this->db->fetchAll('SELECT * FROM economy_accounting_journal WHERE doc_head = %i ORDER BY id', $headId),
        );
    }

    /** @return array<string, mixed> */
    private static function lineOf(array $journal, string $number): array
    {
        $lines = array_values(array_filter($journal, static fn ($l) => $l['account_number'] === $number));
        self::assertCount(1, $lines, "řádek deníku {$number}");
        return $lines[0];
    }

    public function testRulesChooseAccountsAndAreRecordedInJournal(): void
    {
        $item = $this->requireRow('SELECT id, item_kind FROM economy_items WHERE item_kind IS NOT NULL AND docState <> 90 ORDER BY id');
        $partner = (int) $this->requireRow('SELECT id FROM base_persons_persons WHERE docState <> 90 ORDER BY id')['id'];
        $receivablesTarget = $this->requireRow("SELECT id, number FROM economy_accounting_accounts WHERE number LIKE '315%' AND account_level = 4 AND docState IN (10, 40, 80) ORDER BY number");
        $maskRevenue = $this->requireRow("SELECT number FROM economy_accounting_accounts WHERE number LIKE '602%' AND account_level = 4 AND docState IN (10, 40, 80) ORDER BY number");

        $temp = $this->tempAccount();
        $itemRule = $this->insertRule(['synthetic' => '602', 'account' => $temp, 'item_kind' => (int) $item['item_kind']]);
        $partnerRule = $this->insertRule(['synthetic' => '311', 'account' => (int) $receivablesTarget['id'], 'partner' => $partner]);
        // Archivní pravidlo by jinak vyhrálo (položka 70 > druh 60) — neplatí.
        $this->insertRule(['synthetic' => '602', 'account' => $temp, 'item' => (int) $item['id'], 'docState' => 70, 'docStateMain' => 5]);

        $headId = $this->insertInvoice((int) $item['id'], $partner);
        $result = $this->engine()->accountDocument($headId);
        $this->assertSame(1, $result['state'], json_encode($result['messages'], JSON_UNESCAPED_UNICODE));

        $journal = $this->journal($headId);
        $byRule = self::lineOf($journal, self::TEMP_ACCOUNT);
        $this->assertEqualsWithDelta(1000.0, (float) $byRule['money_cr'], 0.001);
        $this->assertSame($itemRule, (int) $byRule['account_rule']);

        $byMask = self::lineOf($journal, (string) $maskRevenue['number']);
        $this->assertEqualsWithDelta(500.0, (float) $byMask['money_cr'], 0.001, 'řádek bez položky → maska');
        $this->assertNull($byMask['account_rule']);

        $receivable = self::lineOf($journal, (string) $receivablesTarget['number']);
        $this->assertEqualsWithDelta(1815.0, (float) $receivable['money_dr'], 0.001);
        $this->assertSame($partnerRule, (int) $receivable['account_rule'], 'řádek z hlavičky podle osoby');

        $vat = array_values(array_filter($journal, static fn ($l) => str_starts_with((string) $l['account_number'], '343')));
        $this->assertNotEmpty($vat);
        $this->assertNull($vat[0]['account_rule'], 'DPH pravidla nepoužívá');
    }

    public function testInvalidRuleAccountGivesErrorRow(): void
    {
        $item = $this->requireRow('SELECT id, item_kind FROM economy_items WHERE item_kind IS NOT NULL AND docState <> 90 ORDER BY id');
        $partner = (int) $this->requireRow('SELECT id FROM base_persons_persons WHERE docState <> 90 ORDER BY id')['id'];
        $temp = $this->tempAccount();
        $this->db->getDibiConnection()->update('economy_accounting_accounts', ['valid_to' => '2026-05-31'])->where('id = %i', $temp)->execute();
        $rule = $this->insertRule(['synthetic' => '602', 'account' => $temp, 'item_kind' => (int) $item['item_kind']]);

        $headId = $this->insertInvoice((int) $item['id'], $partner);
        $result = $this->engine()->accountDocument($headId);

        $this->assertNotSame(1, $result['state']);
        $this->assertContains('rule_account_invalid', array_column($result['messages'], 'code'));
        $error = self::lineOf($this->journal($headId), self::TEMP_ACCOUNT);
        $this->assertSame(1, (int) $error['is_error']);
        $this->assertNull($error['account']);
        $this->assertSame($rule, (int) $error['account_rule']);
    }
}
