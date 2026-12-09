<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Accounting;

use Shipard\Api\AuthContext;
use Shipard\Api\Controller\FormController;
use Shipard\Api\Controller\ViewerController;
use Shipard\Api\DocumentLoader;
use Shipard\Api\FormLoader;
use Shipard\Api\LookupLoader;
use Shipard\Api\Request;
use Shipard\Api\ViewerLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Economy\Accounting\AccountDocument;
use Shipard\Module\Economy\Accounting\AccountingEngine;
use Shipard\Module\Economy\Accounting\Checks\RulesDefaultMissingCheck;
use Shipard\Module\Economy\Accounting\Checks\RulesInvalidCheck;
use Shipard\Module\Economy\Accbal\Checks\RulesOutsideBalanceCheck;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Pravidla účtování nad reálným zdrojem dat (#197 D5, D6, U12–U16, U26):
 * pravidlo podle druhu položky (zdroj `item.`), pravidlo hlavičky podle
 * osoby, neplatný účet pravidla, výchozí pravidlo jen u holé syntetiky
 * a sloupec `account_rule` v deníku;
 * formulář a seznam v Nastavení, detail pravidla, Zaúčtování a detail
 * řádku deníku s větou pravidla.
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

    /**
     * Faktura vydaná se službou 1000 Kč + 21 %, odpočtem zálohy s DPH
     * (−500 + DPH, maska 3249) a odpočtem zálohy bez DPH (−200, maska 324).
     */
    private function insertAdvanceDeductionInvoice(int $partner): int
    {
        $fy = $this->requireRow('SELECT id FROM economy_codebooks_fiscal_years WHERE date_begin <= %s AND date_end >= %s', self::ACC_DATE, self::ACC_DATE);
        $fm = $this->requireRow('SELECT id FROM economy_codebooks_fiscal_months WHERE date_begin <= %s AND date_end >= %s AND period_type = 1', self::ACC_DATE, self::ACC_DATE);
        $series = $this->requireRow("SELECT id FROM docs_core_number_series WHERE doc_type = 'invno'");
        $dibi = $this->db->getDibiConnection();
        $dibi->insert('docs_core_heads', [
            'doc_type' => 'invno', 'number_series' => (int) $series['id'], 'doc_number' => 'IT-RULE-' . uniqid(),
            'issue_date' => self::ACC_DATE, 'accounting_date' => self::ACC_DATE,
            'fiscal_year' => (int) $fy['id'], 'fiscal_month' => (int) $fm['id'], 'partner' => $partner,
            'doc_currency' => 'czk', 'home_currency' => 'czk', 'exchange_rate' => 1.0, 'doc_text' => 'IT zálohy',
            'total_base' => 300.0, 'total_vat' => 105.0, 'total_amount' => 405.0,
            'total_base_dom' => 300.0, 'total_vat_dom' => 105.0, 'total_amount_dom' => 405.0,
            'docState' => 40, 'docStateMain' => 2,
        ])->execute();
        $headId = (int) $dibi->getInsertId();
        $this->createdHeads[] = $headId;

        foreach ([
            ['sale.services', 'cz-101', 21.0, 1000.0, 210.0],
            ['sale.advanceDeduction', 'cz-101', 21.0, -500.0, -105.0],
            ['sale.advanceDeduction', 'cz-000', 0.0, -200.0, 0.0],
        ] as $pos => [$operation, $vatCode, $pct, $base, $vat]) {
            $dibi->insert('docs_core_rows', [
                'doc_head' => $headId, 'row_kind' => 1, 'operation' => $operation, 'item' => null,
                'description' => 'IT řádek', 'vat_code' => $vatCode, 'vat_pct' => $pct, 'order_pos' => $pos,
                'vat_base' => $base, 'vat_amount' => $vat, 'vat_total' => $base + $vat,
                'vat_base_dom' => $base, 'vat_amount_dom' => $vat, 'vat_total_dom' => $base + $vat,
            ])->execute();
        }
        $dibi->insert('docs_core_vat_recap', [
            'doc_head' => $headId, 'vat_code' => 'cz-101', 'vat_pct' => 21.0,
            'base' => 500.0, 'tax' => 105.0, 'total' => 605.0, 'base_dom' => 500.0, 'tax_dom' => 105.0, 'total_dom' => 605.0,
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

    public function testDefaultRuleOnlyForBareSyntheticMask(): void
    {
        $partner = (int) $this->requireRow('SELECT id FROM base_persons_persons WHERE docState <> 90 ORDER BY id')['id'];
        $withVatAccount = $this->requireRow("SELECT number FROM economy_accounting_accounts WHERE number LIKE '3249%' AND account_level = 4 AND docState IN (10, 40, 80) ORDER BY number");
        $target = $this->requireRow("SELECT id, number FROM economy_accounting_accounts WHERE number LIKE '324%' AND number NOT LIKE '3249%' AND account_level = 4 AND docState IN (10, 40, 80) ORDER BY number");
        $default = $this->insertRule(['synthetic' => '324', 'account' => (int) $target['id']]);

        $headId = $this->insertAdvanceDeductionInvoice($partner);
        $result = $this->engine()->accountDocument($headId);
        $this->assertSame(1, $result['state'], json_encode($result['messages'], JSON_UNESCAPED_UNICODE));
        $journal = $this->journal($headId);

        // Záloha s DPH (maska 3249) zůstává na masce, výchozí pravidlo na ni nepůsobí (U26).
        $withVat = self::lineOf($journal, (string) $withVatAccount['number']);
        $this->assertEqualsWithDelta(500.0, (float) $withVat['money_dr'], 0.001);
        $this->assertNull($withVat['account_rule']);

        // Záloha bez DPH (holá maska 324) jde na cíl výchozího pravidla.
        $withoutVat = self::lineOf($journal, (string) $target['number']);
        $this->assertEqualsWithDelta(200.0, (float) $withoutVat['money_dr'], 0.001);
        $this->assertSame($default, (int) $withoutVat['account_rule']);
    }

    // ── Nastavení a Zaúčtování (U15, U16) ───────────────────────────────────

    /** @return array{0: int, 1: array<string, mixed>} status a `data` / `error` odpovědi */
    private function saveRule(array $body): array
    {
        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $request = Request::fromArray('POST', '/_ui/form/economy_accounting_rules/save', [],
            (string) json_encode($body), ['Content-Type' => 'application/json']);
        $response = (new FormController())->save(
            'economy_accounting_rules', null, $request, $this->tables, $this->db, ConfigRuntime::load($this->realDsPath, 'cs'),
            FormLoader::load($this->dsConfig, $resolver), $resolver, LookupLoader::load($this->dsConfig, $resolver), 'cs',
            DocumentLoader::load($this->dsConfig, $resolver), $this->dsConfig, new AuthContext(true, 1, 'session', null, true),
        );
        $payload = $response->getPayload();
        if (isset($payload['data']['id'])) {
            $this->createdRules[] = (int) $payload['data']['id'];
        }
        return [$response->getStatus(), $payload];
    }

    public function testSettingsFormViewerAndAccountingTab(): void
    {
        $item = $this->requireRow('SELECT i.id, i.item_kind, k.name AS kind_name FROM economy_items i JOIN economy_items_kinds k ON k.id = i.item_kind WHERE i.docState <> 90 ORDER BY i.id');
        $partner = (int) $this->requireRow('SELECT id FROM base_persons_persons WHERE docState <> 90 ORDER BY id')['id'];
        $temp = $this->tempAccount();
        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $config = ConfigRuntime::load($this->realDsPath, 'cs');
        $admin = new AuthContext(true, 1, 'session', null, true);

        // Nový záznam z odkazu: výchozí syntetika, věta ve formuláři.
        $meta = (new FormController())->meta(
            'economy_accounting_rules', null, $this->tables, $this->db, FormLoader::load($this->dsConfig, $resolver), $config,
            LookupLoader::load($this->dsConfig, $resolver), $resolver, 'cs', ['synthetic' => '602'], $admin,
        )->getPayload();
        $this->assertSame('602', $meta['data']['data']['synthetic'] ?? $meta['data']['synthetic'] ?? null, json_encode($meta, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('Výchozí účet pro 602', (string) json_encode($meta, JSON_UNESCAPED_UNICODE));

        // Uložení formulářem; duplicita a cíl jiného druhu účtu odmítnuté.
        $rule = ['synthetic' => '602', 'account' => $temp, 'item_kind' => (int) $item['item_kind'], 'valid_from' => '2026-01-01'];
        [$status, $saved] = $this->saveRule($rule);
        $this->assertContains($status, [200, 201], (string) json_encode($saved, JSON_UNESCAPED_UNICODE));
        $ruleId = (int) $saved['data']['id'];
        [$status, $duplicate] = $this->saveRule($rule + ['note' => 'znovu']);
        $this->assertSame(422, $status);
        $this->assertStringContainsString('duplicate_rule', (string) json_encode($duplicate));
        [$status, $kind] = $this->saveRule(['synthetic' => '311', 'account' => $temp]);
        $this->assertSame(422, $status);
        $this->assertStringContainsString('account_kind_mismatch', (string) json_encode($kind));

        // Seznam: věta pravidla ve spodním tabu Náklady a výnosy, ne v Pohledávkách.
        $registry = ViewerLoader::load($this->dsConfig, $resolver, 'cs');
        $registry->setTables($this->tables);
        $viewer = new ViewerController();
        $rows = fn (string $tab): array => $viewer->rows('economy.accounting.rules',
            Request::fromArray('GET', '/_ui/viewer/economy.accounting.rules/rows', ['filter' => ['bottomTab' => $tab]], '', []),
            $admin, $registry, $this->tables, $this->db, $config, 'cs')->getPayload()['data']['rows'];
        $listed = array_values(array_filter($rows('result'), static fn (array $r): bool => $r['id'] === $ruleId));
        $this->assertCount(1, $listed);
        $sentence = 'Místo 602 → ' . self::TEMP_ACCOUNT . ' IT pravidla účtování, když druh položky = ' . $item['kind_name']
            . ' (platí od 01.01.2026)';
        $this->assertSame($sentence, $listed[0]['t1']);
        $this->assertSame([], array_filter($rows('balance'), static fn (array $r): bool => $r['id'] === $ruleId));

        // Zaúčtování dokladu a detail řádku deníku nesou větu pravidla.
        $headId = $this->insertInvoice((int) $item['id'], $partner);
        $this->engine()->accountDocument($headId);
        $documents = DocumentLoader::load($this->dsConfig, $resolver);
        $docDetail = (string) json_encode($viewer->detail('docs.core.heads', $headId, $admin, $registry, $this->tables, $this->db, $config, 'cs', $documents, $this->dsConfig)->getPayload(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Pravidlo účtování', $docDetail);
        $this->assertStringContainsString($sentence, $docDetail);

        $line = self::lineOf($this->journal($headId), self::TEMP_ACCOUNT);
        $lineDetail = (string) json_encode($viewer->detail('economy.accounting.journal', (int) $line['id'], $admin, $registry, $this->tables, $this->db, $config, 'cs', $documents, $this->dsConfig)->getPayload(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString($sentence, $lineDetail);

        // Detail pravidla: podmínky a použití v deníku.
        $ruleDetail = $viewer->detail('economy.accounting.rules', $ruleId, $admin, $registry, $this->tables, $this->db, $config, 'cs', $documents, $this->dsConfig)->getPayload()['data']['detail'];
        $this->assertSame($sentence, $ruleDetail['header']['title'] ?? $ruleDetail['title'] ?? null, (string) json_encode($ruleDetail, JSON_UNESCAPED_UNICODE));
        $groups = array_column($ruleDetail['tabs'][0]['content']['groups'], 'items', 'title');
        $this->assertSame([['label' => 'Druh položky', 'value' => $item['kind_name']]], $groups['Podmínky']);
        $this->assertSame([['label' => 'Řádky deníku', 'value' => '1'], ['label' => 'Doklady', 'value' => '1']], $groups['Použití']);

        // Záložka Účtování na kartě druhu položky (#197 U20): věta pravidla
        // bez platnosti, platnost zvlášť a Přidat pravidlo s druhem.
        $kindDetail = $viewer->detail('economy.items.kinds', (int) $item['item_kind'], $admin, $registry, $this->tables, $this->db, $config, 'cs', $documents, $this->dsConfig)->getPayload()['data']['detail'];
        $tab = array_values(array_filter($kindDetail['tabs'], static fn (array $t): bool => $t['id'] === 'economy.accounting.accounting'))[0] ?? null;
        $this->assertNotNull($tab, (string) json_encode(array_column($kindDetail['tabs'], 'id')));
        $this->assertSame('Účtování', $tab['label']);
        $tabJson = (string) json_encode($tab, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Místo 602 → ' . self::TEMP_ACCOUNT . ' IT pravidla účtování, když druh položky = ' . $item['kind_name'] . '"', $tabJson);
        $this->assertStringContainsString('platí od 01.01.2026', $tabJson);
        $this->assertStringContainsString('"preset":{"item_kind":' . (int) $item['item_kind'] . '}', $tabJson);
    }

    /**
     * Upozornění na pravidla (#197 D5, D9, U22) nad rozvrhem a saldokonty
     * zdroje dat: výchozí pravidlo nález zruší, archivovaný cíl je Neplatné
     * pravidlo, cíl mimo skupiny saldokonta je Pravidlo mimo saldokonto.
     */
    public function testRuleAlertChecks(): void
    {
        $config = ConfigRuntime::load($this->realDsPath, 'cs');
        $keys = static fn (array $findings): array => array_map(static fn ($f): string => $f->findingKey, $findings);

        // Chybí výchozí pravidlo → po přidání pravidla bez podmínek nález zmizí.
        $missing = $keys((new RulesDefaultMissingCheck($this->db, $config, 'cs'))->run());
        if ($missing === []) {
            $this->markTestSkipped('Zdroj dat nemá syntetiku bez výchozího pravidla');
        }
        $synthetic = $missing[0];
        $analytic = $this->requireRow(
            'SELECT id FROM economy_accounting_accounts WHERE number LIKE %like~ AND account_level = 4 AND docState IN (10, 40, 80) ORDER BY number',
            $synthetic,
        );
        $this->insertRule(['synthetic' => $synthetic, 'account' => (int) $analytic['id']]);
        $this->assertNotContains($synthetic, $keys((new RulesDefaultMissingCheck($this->db, $config, 'cs'))->run()));

        // Archivovaný cíl → Neplatné pravidlo.
        $temp = $this->tempAccount();
        $kind = (int) $this->requireRow('SELECT id FROM economy_items_kinds WHERE docState <> 90 ORDER BY id')['id'];
        $archived = $this->insertRule(['synthetic' => '602', 'account' => $temp, 'item_kind' => $kind]);
        $this->db->getDibiConnection()->update('economy_accounting_accounts', ['docState' => 70, 'docStateMain' => 5])->where('id = %i', $temp)->execute();
        $invalid = array_values(array_filter(
            (new RulesInvalidCheck($this->db, $config, 'cs'))->run(),
            static fn ($f): bool => $f->findingKey === (string) $archived,
        ));
        $this->assertCount(1, $invalid);
        $this->assertSame('account_invalid', $invalid[0]->context['code']);

        // Cíl mimo saldokonto u syntetiky, kterou saldokonto sleduje.
        $covered = $this->requireRow(
            "SELECT a.account_number FROM economy_accbal_balance_accounts a JOIN economy_accbal_balances b ON b.id = a.balance
             WHERE a.docState IN (10, 40, 80) AND b.docState IN (10, 40, 80) AND LENGTH(TRIM(a.account_number)) >= 3 ORDER BY a.id",
        );
        $balanceSynthetic = substr(trim((string) $covered['account_number']), 0, 3);
        $outsideRule = $this->insertRule(['synthetic' => $balanceSynthetic, 'account' => $temp, 'doc_type' => 'invno']);
        $this->assertContains((string) $outsideRule, $keys((new RulesOutsideBalanceCheck($this->db, $config, 'cs'))->run()));
    }
}
