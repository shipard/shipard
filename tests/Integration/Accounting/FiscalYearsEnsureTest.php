<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Accounting;

use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Economy\Codebooks\Command\FiscalYearsEnsureCommand;
use Shipard\Module\Economy\Codebooks\FiscalYearsProvisioning;
use Shipard\Tests\Integration\IntegrationTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Denní úloha `fiscal-years-ensure` proti účtování
 * (tasks/fiscal-years-ensure.md): zdroj dat, kterému chybí další fiskální
 * rok, po běhu úlohy doklad v novém roce zaúčtuje. Doklad uložený dřív,
 * než rok vznikl, se sám nepřeúčtuje (R3) — spraví ho až nové uložení.
 *
 * Roky 2026 / 2027 ze zadání tu být nemohou: integrační zdroj dat je má.
 * Test proto pracuje s rokem za posledním existujícím a po sobě uklízí
 * (rok, měsíce, doklady, čítače řad).
 */
class FiscalYearsEnsureTest extends IntegrationTestCase
{
    private ?TableGateway $gateway = null;
    private ConfigRuntime $configRuntime;

    /** @var list<int> */
    private array $headIds = [];

    /** @var list<int>|null id roků před testem; `null` = test nic nezakládal */
    private ?array $yearIdsBefore = null;

    /** @var list<int> */
    private array $counterIdsBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $this->configRuntime = ConfigRuntime::load($this->realDsPath, 'cs');

        $this->gateway = new TableGateway(
            'docs_core_heads',
            $this->db->getDibiConnection(),
            DocumentLoader::load($this->dsConfig, $resolver),
            $this->tables['docs_core_heads']->childTables,
            $this->configRuntime,
            $this->dsConfig,
            DocumentEventHandlerLoader::load(
                $this->dsConfig,
                $resolver,
                $this->db->getDibiConnection(),
                $this->configRuntime,
            ),
        );
    }

    protected function onTearDown(): void
    {
        $dibi = $this->db->getDibiConnection();
        $tables = $this->db->getAllTableNames();

        foreach ($this->headIds as $headId) {
            // Přes V opravě — obsluhy uklidí deník i to, co z něj vzniklo.
            try {
                $data = $this->gateway?->loadDocument($headId);
                if ($data !== null && (int) $data['docState'] === 40) {
                    $data['docState'] = 80;
                    $this->gateway->saveDocument($data);
                }
            } catch (\Throwable) {
                // úklid pokračuje přímým mazáním
            }
            foreach ([
                'economy_accbal_ledger'      => 'doc_head',
                'economy_accounting_journal' => 'doc_head',
                'docs_core_vat_recap'        => 'doc_head',
                'docs_core_rows'             => 'doc_head',
                'docs_core_heads'            => 'id',
            ] as $table => $column) {
                if (in_array($table, $tables, true)) {
                    $dibi->query("DELETE FROM `{$table}` WHERE `{$column}` = %i", $headId);
                }
            }
        }

        if ($this->yearIdsBefore === null) {
            return;
        }
        $created = array_values(array_diff($this->yearIds(), $this->yearIdsBefore));
        if ($created !== []) {
            $dibi->query('DELETE FROM economy_codebooks_fiscal_months WHERE fiscal_year IN %in', $created);
            $dibi->query('DELETE FROM economy_codebooks_fiscal_years WHERE id IN %in', $created);
        }
        $counters = array_values(array_diff($this->counterIds(), $this->counterIdsBefore));
        if ($counters !== []) {
            $dibi->query('DELETE FROM docs_core_number_counters WHERE id IN %in', $counters);
        }
    }

    /** @return list<int> */
    private function yearIds(): array
    {
        return array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db->fetchAll('SELECT id FROM economy_codebooks_fiscal_years'),
        );
    }

    /** @return list<int> */
    private function counterIds(): array
    {
        return array_map(
            static fn (array $r): int => (int) $r['id'],
            $this->db->fetchAll('SELECT id FROM docs_core_number_counters'),
        );
    }

    private function runEnsure(string $date): string
    {
        $tester = new CommandTester(new FiscalYearsEnsureCommand($this->dsConfig, $this->db, $this->configRuntime));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--date' => $date]));
        return $tester->getDisplay();
    }

    private function createConfirmedInvoice(string $date): int
    {
        $series  = $this->db->fetchRow('SELECT id FROM docs_core_number_series WHERE doc_type = %s LIMIT 1', 'invno');
        $partner = $this->db->fetchRow('SELECT id FROM base_persons_persons WHERE is_own = 0 ORDER BY id LIMIT 1');
        $vatReg  = $this->db->fetchRow('SELECT id FROM economy_codebooks_vat_registrations LIMIT 1');
        $bankAcc = $this->db->fetchRow('SELECT id FROM economy_codebooks_bank_accounts WHERE docState = 40 ORDER BY id LIMIT 1');
        if ($series === null || $partner === null || $vatReg === null || $bankAcc === null) {
            $this->markTestSkipped('Zdroj dat nemá řadu invno / osobu / registraci DPH / vlastní bankovní účet');
        }

        $create = $this->gateway->saveDocument([
            'doc_type'         => 'invno',
            'number_series'    => (int) $series['id'],
            'issue_date'       => $date,
            'accounting_date'  => $date,
            'partner'          => (int) $partner['id'],
            'vat_registration' => (int) $vatReg['id'],
            'bank_account'     => (int) $bankAcc['id'],
            'vat_mode'         => 1,
            'doc_text'         => 'IT fiscal-years-ensure',
            'docState'         => 10,
            'docStateMain'     => 1,
            'rows'             => [
                ['row_kind' => 1, 'operation' => 'sale.services', 'description' => 'Práce',
                 'quantity' => 1, 'unit_price' => 1000.0, 'vat_code' => 'cz-120'],
            ],
        ]);
        $this->assertTrue($create->isSuccess(), 'Insert selhal: ' . ($create->getErrorMessage() ?? 'validace'));
        $headId = (int) $create->getData()['id'];
        $this->headIds[] = $headId;

        $this->transition($headId, 20);
        $this->transition($headId, 40);
        return $headId;
    }

    private function transition(int $headId, int $state): void
    {
        $data = $this->gateway->loadDocument($headId);
        $this->assertNotNull($data);
        $data['docState'] = $state;
        $result = $this->gateway->saveDocument($data);
        $this->assertTrue(
            $result->isSuccess(),
            "Přechod do {$state} selhal: " . ($result->getErrorMessage() ?? 'validace'),
        );
    }

    /** @return array{accounting_state: int, fiscal_year: ?int, journal: int} */
    private function accountingOf(int $headId): array
    {
        $head = $this->db->fetchRow(
            'SELECT accounting_state, fiscal_year FROM docs_core_heads WHERE id = %i',
            $headId,
        );
        $journal = $this->db->fetchRow(
            'SELECT COUNT(*) AS c FROM economy_accounting_journal WHERE doc_head = %i',
            $headId,
        );
        return [
            'accounting_state' => (int) $head['accounting_state'],
            'fiscal_year'      => $head['fiscal_year'] !== null ? (int) $head['fiscal_year'] : null,
            'journal'          => (int) $journal['c'],
        ];
    }

    public function testDocumentInTheNewYearIsAccountedAfterTheJobRuns(): void
    {
        $decision = FiscalYearsProvisioning::decide($this->dsConfig->provisioningMode(), new SettingsStore($this->db));
        if (!$decision->allowed()) {
            $this->markTestSkipped('Zdroj dat fiskální roky nezakládá: ' . $decision->skip);
        }
        if ($this->db->fetchRow('SELECT id FROM base_persons_persons WHERE is_own = 1 AND docState IN (10, 40, 80) LIMIT 1') === null) {
            $this->markTestSkipped('Zdroj dat nemá nastavenou vlastní firmu');
        }

        // Poslední rok zdroje dat hraje „rok 2026“, rok za ním „rok 2027“.
        $last = $this->db->fetchRow(
            'SELECT id, date_begin, date_end FROM economy_codebooks_fiscal_years
             WHERE docState != 90 ORDER BY date_end DESC LIMIT 1',
        );
        if ($last === null) {
            $this->markTestSkipped('Zdroj dat nemá žádný fiskální rok');
        }
        $lastBegin = new \DateTimeImmutable(substr((string) $last['date_begin'], 0, 10));
        $lastEnd   = new \DateTimeImmutable(substr((string) $last['date_end'], 0, 10));
        $nextBegin = $lastEnd->modify('+1 day')->format('Y-m-d');
        if ($this->db->fetchRow('SELECT id FROM economy_codebooks_fiscal_years WHERE date_begin = %d', $nextBegin) !== null) {
            $this->markTestSkipped('Rok za posledním živým rokem už v tabulce je (koš)');
        }
        $docDate = $lastEnd->modify('+2 days')->format('Y-m-d');

        $this->yearIdsBefore = $this->yearIds();
        $this->counterIdsBefore = $this->counterIds();

        // Před úlohou: doklad v novém roce se uloží V pořádku, ale nezaúčtuje.
        $early = $this->createConfirmedInvoice($docDate);
        $this->assertSame(
            ['accounting_state' => 2, 'fiscal_year' => null, 'journal' => 0],
            $this->accountingOf($early),
            'bez roku doklad končí chybou účtování',
        );

        // Úloha běží „dnes“ = v posledním existujícím roce.
        $display = $this->runEnsure($lastBegin->format('Y-m-d'));
        $this->assertStringContainsString('Fiscal years: 1 created, 1 already present', $display);
        $newYear = $this->db->fetchRow('SELECT id, docState, locked FROM economy_codebooks_fiscal_years WHERE date_begin = %d', $nextBegin);
        $this->assertNotNull($newYear);
        $this->assertSame(40, (int) $newYear['docState']);
        $months = $this->db->fetchRow('SELECT COUNT(*) AS c FROM economy_codebooks_fiscal_months WHERE fiscal_year = %i', (int) $newYear['id']);
        $this->assertSame(14, (int) $months['c']);

        // Druhý běh nic nezakládá.
        $this->assertStringContainsString('Fiscal years: 0 created, 2 already present', $this->runEnsure($lastBegin->format('Y-m-d')));

        // Po úloze: nový doklad se stejným datem je zaúčtovaný.
        $late = $this->createConfirmedInvoice($docDate);
        $accounted = $this->accountingOf($late);
        $this->assertSame(1, $accounted['accounting_state']);
        $this->assertSame((int) $newYear['id'], $accounted['fiscal_year']);
        $this->assertGreaterThan(0, $accounted['journal']);

        // R3: doklad uložený před vznikem roku se sám nepřeúčtuje…
        $this->assertSame(
            ['accounting_state' => 2, 'fiscal_year' => null, 'journal' => 0],
            $this->accountingOf($early),
        );

        // …rok mu doplní až nové uložení: V opravě a zpět do V pořádku.
        $this->transition($early, 80);
        $this->transition($early, 40);
        $fixed = $this->accountingOf($early);
        $this->assertSame(1, $fixed['accounting_state']);
        $this->assertSame((int) $newYear['id'], $fixed['fiscal_year']);
        $this->assertGreaterThan(0, $fixed['journal']);
    }
}
