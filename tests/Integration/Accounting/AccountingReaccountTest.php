<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Accounting;

use Shipard\Api\AuthContext;
use Shipard\Api\Controller\ViewerController;
use Shipard\Api\DocumentLoader;
use Shipard\Api\ViewerLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Module\Economy\Accounting\AccountDocument;
use Shipard\Module\Economy\Accounting\AccountingEngine;
use Shipard\Module\Economy\Accounting\AccountingRuleDocument;
use Shipard\Module\Economy\Accounting\Actions\ReaccountRuleAction;
use Shipard\Module\Economy\Accounting\Command\AccountingReaccountCommand;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountCandidates;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountFilter;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountLock;
use Shipard\Tests\Integration\IntegrationTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Hromadné přeúčtování nad reálným zdrojem dat (#197 U23, U24): výběr
 * kandidátů podle syntetiky (i odchod z pravidla), typu, řady, období
 * a pravidla; příkaz s `--rule` přeúčtuje a zapíše výsledek na pravidlo,
 * obsazený zámek běh odmítne; potvrzení akce a detail pravidla.
 * Doklady, pravidla a dočasný účet se vkládají SQL a v úklidu mažou.
 */
class AccountingReaccountTest extends IntegrationTestCase
{
    private const ACC_DATE = '2026-06-10';
    private const TEMP_ACCOUNT = '602IT8';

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

    /** @return array<string, mixed> */
    private function requireRow(string $sql, mixed ...$args): array
    {
        $row = $this->db->fetchRow($sql, ...$args);
        if ($row === null) {
            $this->markTestSkipped('Zdroj dat nemá data pro test: ' . $sql);
        }
        return $row;
    }

    private function engine(): AccountingEngine
    {
        return new AccountingEngine($this->db->getDibiConnection(), ConfigRuntime::load($this->realDsPath, 'cs'));
    }

    private function tempAccount(): int
    {
        $synthetic = $this->requireRow("SELECT account_kind FROM economy_accounting_accounts WHERE number = '602' AND docState IN (10, 40, 80)");
        $dibi = $this->db->getDibiConnection();
        $dibi->insert('economy_accounting_accounts', array_merge(AccountDocument::deriveStructure(self::TEMP_ACCOUNT), [
            'number' => self::TEMP_ACCOUNT, 'name' => 'IT přeúčtování', 'short_name' => self::TEMP_ACCOUNT,
            'account_kind' => (int) $synthetic['account_kind'], 'docState' => 40, 'docStateMain' => 2,
        ]))->execute();
        $id = (int) $dibi->getInsertId();
        $this->createdAccounts[] = $id;
        return $id;
    }

    /** @param array<string, mixed> $values */
    private function insertRule(array $values): int
    {
        $dibi = $this->db->getDibiConnection();
        $dibi->insert(AccountingRuleDocument::TABLE, array_merge(['docState' => 40, 'docStateMain' => 2], $values))->execute();
        $id = (int) $dibi->getInsertId();
        $this->createdRules[] = $id;
        return $id;
    }

    /** Faktura vydaná V pořádku s řádkem služby za 1000 Kč (21 %). */
    private function insertInvoice(int $itemId, int $partner, string $date = self::ACC_DATE): int
    {
        $fy = $this->requireRow('SELECT id FROM economy_codebooks_fiscal_years WHERE date_begin <= %s AND date_end >= %s', $date, $date);
        $fm = $this->requireRow('SELECT id FROM economy_codebooks_fiscal_months WHERE date_begin <= %s AND date_end >= %s AND period_type = 1', $date, $date);
        $series = $this->requireRow("SELECT id FROM docs_core_number_series WHERE doc_type = 'invno' ORDER BY id");
        $dibi = $this->db->getDibiConnection();
        $dibi->insert('docs_core_heads', [
            'doc_type' => 'invno', 'number_series' => (int) $series['id'], 'doc_number' => 'IT-REACC-' . uniqid(),
            'issue_date' => $date, 'accounting_date' => $date,
            'fiscal_year' => (int) $fy['id'], 'fiscal_month' => (int) $fm['id'], 'partner' => $partner,
            'doc_currency' => 'czk', 'home_currency' => 'czk', 'exchange_rate' => 1.0, 'doc_text' => 'IT přeúčtování',
            'total_base' => 1000.0, 'total_vat' => 210.0, 'total_amount' => 1210.0,
            'total_base_dom' => 1000.0, 'total_vat_dom' => 210.0, 'total_amount_dom' => 1210.0,
            'docState' => 40, 'docStateMain' => 2,
        ])->execute();
        $headId = (int) $dibi->getInsertId();
        $this->createdHeads[] = $headId;
        $dibi->insert('docs_core_rows', [
            'doc_head' => $headId, 'row_kind' => 1, 'operation' => 'sale.services', 'item' => $itemId,
            'description' => 'IT řádek', 'vat_code' => 'cz-101', 'vat_pct' => 21.0, 'order_pos' => 0,
            'vat_base' => 1000.0, 'vat_amount' => 210.0, 'vat_total' => 1210.0,
            'vat_base_dom' => 1000.0, 'vat_amount_dom' => 210.0, 'vat_total_dom' => 1210.0,
        ])->execute();
        $dibi->insert('docs_core_vat_recap', [
            'doc_head' => $headId, 'vat_code' => 'cz-101', 'vat_pct' => 21.0,
            'base' => 1000.0, 'tax' => 210.0, 'total' => 1210.0, 'base_dom' => 1000.0, 'tax_dom' => 210.0, 'total_dom' => 1210.0,
            'sum_base' => 1, 'sum_tax' => 1, 'sum_total' => 1, 'is_reverse_pair' => 0, 'order_pos' => 0,
        ])->execute();
        return $headId;
    }

    /** @return array{item: array<string, mixed>, partner: int, receivable: array<string, mixed>} */
    private function fixtures(): array
    {
        return [
            'item'       => $this->requireRow('SELECT id, item_kind FROM economy_items WHERE item_kind IS NOT NULL AND docState <> 90 ORDER BY id'),
            'partner'    => (int) $this->requireRow('SELECT id FROM base_persons_persons WHERE docState <> 90 ORDER BY id')['id'],
            'receivable' => $this->requireRow("SELECT id, number FROM economy_accounting_accounts WHERE number LIKE '315%' AND account_level = 4 AND docState IN (10, 40, 80) ORDER BY number"),
        ];
    }

    /** @return list<int> */
    private function candidateIds(ReaccountFilter $filter): array
    {
        return array_values(array_intersect((new ReaccountCandidates($this->db))->ids($filter), $this->createdHeads));
    }

    public function testCandidatesFollowFiltersAndRuleDeparture(): void
    {
        $f = $this->fixtures();
        $temp = $this->tempAccount();
        $itemRule = $this->insertRule(['synthetic' => '602', 'account' => $temp, 'item_kind' => (int) $f['item']['item_kind']]);
        $partnerRule = $this->insertRule(['synthetic' => '311', 'account' => (int) $f['receivable']['id'], 'partner' => $f['partner']]);

        $doc = $this->insertInvoice((int) $f['item']['id'], $f['partner']);
        $this->assertSame(1, $this->engine()->accountDocument($doc)['state']);
        $later = $this->insertInvoice((int) $f['item']['id'], $f['partner'], '2026-06-20');
        $this->engine()->accountDocument($later);

        $this->assertSame([$doc, $later], $this->candidateIds(new ReaccountFilter(synthetic: '602')));
        $this->assertSame([$doc], $this->candidateIds(new ReaccountFilter(to: '2026-06-15', synthetic: '602')));
        $this->assertSame([$later], $this->candidateIds(new ReaccountFilter(from: '2026-06-15', synthetic: '602')));
        $this->assertSame([], $this->candidateIds(new ReaccountFilter(synthetic: '602', docTypes: ['invni'])));
        $series = (int) $this->db->fetchSingle('SELECT number_series FROM docs_core_heads WHERE id = %i', $doc);
        $this->assertSame([$doc, $later], $this->candidateIds(new ReaccountFilter(synthetic: '602', series: [$series])));
        $this->assertSame([], $this->candidateIds(new ReaccountFilter(synthetic: '602', series: [$series + 100000])));

        // Odchod z pravidla: pohledávka šla na 315… místo 311 — doklad se
        // najde i bez stopy pravidla v deníku, podle cílového účtu pravidla
        // (archivovaného) syntetiky 311.
        $this->db->getDibiConnection()->update(AccountingRuleDocument::TABLE, ['docState' => 70, 'docStateMain' => 5])->where('id = %i', $partnerRule)->execute();
        $this->db->getDibiConnection()->update('economy_accounting_journal', ['account_rule' => null])->where('doc_head IN %in', [$doc, $later])->execute();
        $this->assertSame([$doc, $later], $this->candidateIds(new ReaccountFilter(synthetic: '311')));

        // Pravidlo: jeho syntetika a platnost.
        $this->db->getDibiConnection()->update(AccountingRuleDocument::TABLE, ['valid_from' => '2026-06-15'])->where('id = %i', $itemRule)->execute();
        $rule = $this->db->fetchRow('SELECT * FROM %n WHERE id = %i', AccountingRuleDocument::TABLE, $itemRule);
        $this->assertSame([$later], $this->candidateIds(ReaccountFilter::fromRule($rule)));
        $this->assertSame([], $this->candidateIds(ReaccountFilter::fromRule($rule, to: '2026-06-14')));
    }

    private function command(): CommandTester
    {
        $realDsPath = $this->realDsPath;
        return new CommandTester(new class ($this->dsConfig, $this->db, $realDsPath) extends AccountingReaccountCommand {
            public function __construct(\Shipard\Core\Config\DataSourceConfig $c, DataSourceConnection $db, private readonly string $dir)
            {
                parent::__construct($c, $db);
            }

            protected function getDataSourceDir(): string
            {
                return $this->dir;
            }

            protected function getLogPath(): ?string
            {
                return sys_get_temp_dir() . '/shpd-it-reaccount.log';
            }
        });
    }

    public function testRuleRunReaccountsAndRecordsResult(): void
    {
        $f = $this->fixtures();
        $temp = $this->tempAccount();
        // Doklad zaúčtovaný před vznikem pravidla — tržba je na masce.
        $doc = $this->insertInvoice((int) $f['item']['id'], $f['partner']);
        $this->engine()->accountDocument($doc);
        $this->assertNotContains(self::TEMP_ACCOUNT, array_column(
            $this->db->fetchAll('SELECT account_number FROM economy_accounting_journal WHERE doc_head = %i', $doc),
            'account_number',
        ));
        // Platnost jen na den testovacích dokladů — běh se nedotkne jiných dokladů.
        $rule = $this->insertRule([
            'synthetic' => '602', 'account' => $temp, 'item_kind' => (int) $f['item']['item_kind'],
            'valid_from' => self::ACC_DATE, 'valid_to' => self::ACC_DATE,
        ]);

        $config = ConfigRuntime::load($this->realDsPath, 'cs');
        $ruleRow = $this->db->fetchRow('SELECT * FROM %n WHERE id = %i', AccountingRuleDocument::TABLE, $rule);
        $context = new RecordActionContext(AccountingRuleDocument::TABLE, $this->db, $config, $this->dsConfig, 'cs');
        $action = new ReaccountRuleAction();
        $count = (new ReaccountCandidates($this->db))->count(ReaccountFilter::fromRule($ruleRow));
        $this->assertGreaterThanOrEqual(1, $count);
        $this->assertTrue($action->available(AccountingRuleDocument::TABLE, $ruleRow, $context));
        $this->assertSame(
            "Přeúčtovat doklady V pořádku se syntetikou 602 od 10.06.2026 do 10.06.2026 (dokladů: {$count})? Zamčené doklady se přeskočí.",
            $action->describe(AccountingRuleDocument::TABLE, $ruleRow, $context)->confirm,
        );

        // Druhý běh při obsazeném zámku (jiné spojení) se odmítne a zapíše.
        $other = new DataSourceConnection($this->dsConfig);
        $otherLock = new ReaccountLock($other);
        try {
            $this->assertTrue($otherLock->acquire());
            $this->assertTrue((new ReaccountLock($this->db))->isRunning());
            $this->assertFalse($action->available(AccountingRuleDocument::TABLE, $ruleRow, $context));

            $busy = $this->command();
            $this->assertSame(1, $busy->execute(['--rule' => (string) $rule]));
            $this->assertStringContainsString('Přeúčtování už běží', $busy->getDisplay());
            $this->assertSame('{"error":"busy"}', (string) $this->db->fetchSingle('SELECT reaccount_result FROM %n WHERE id = %i', AccountingRuleDocument::TABLE, $rule));
        } finally {
            $otherLock->release();
            $other->disconnect();
        }
        $this->assertFalse((new ReaccountLock($this->db))->isRunning());

        $tester = $this->command();
        $this->assertSame(0, $tester->execute(['--rule' => (string) $rule]), $tester->getDisplay());
        $this->assertStringContainsString('Kandidátů: ' . $count, $tester->getDisplay());

        $journal = $this->db->fetchAll('SELECT account_number, account_rule FROM economy_accounting_journal WHERE doc_head = %i', $doc);
        $this->assertContains(self::TEMP_ACCOUNT, array_column($journal, 'account_number'), 'deník se přegeneroval podle pravidla');

        $stored = $this->db->fetchRow('SELECT * FROM %n WHERE id = %i', AccountingRuleDocument::TABLE, $rule);
        $this->assertNotNull($stored['reaccount_started_at']);
        $this->assertNotNull($stored['reaccount_finished_at']);
        $result = json_decode((string) $stored['reaccount_result'], true);
        $this->assertSame($count, $result['candidates']);
        $this->assertSame($count, $result['reaccounted']);

        // Detail pravidla: skupina Poslední přeúčtování.
        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $registry = ViewerLoader::load($this->dsConfig, $resolver, 'cs');
        $registry->setTables($this->tables);
        $detail = (new ViewerController())->detail(
            'economy.accounting.rules', $rule, new AuthContext(true, 1, 'session', null, true), $registry, $this->tables,
            $this->db, $config, 'cs', DocumentLoader::load($this->dsConfig, $resolver), $this->dsConfig,
        )->getPayload()['data']['detail'];
        $groups = array_column($detail['tabs'][0]['content']['groups'], 'items', 'title');
        $items = array_column($groups['Poslední přeúčtování'] ?? [], 'value', 'label');
        $this->assertSame('Dokončeno', $items['Stav'] ?? null, (string) json_encode($groups, JSON_UNESCAPED_UNICODE));
        $this->assertSame((string) $count, $items['Přeúčtováno'] ?? null);
        $actions = array_column($detail['actions'] ?? [], 'id');
        $this->assertContains('economy.accounting.reaccount', $actions);
    }
}
