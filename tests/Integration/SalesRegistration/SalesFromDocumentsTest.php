<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\SalesRegistration;

use Dibi\UniqueConstraintViolationException;
use Shipard\Api\DocumentLoader;
use Shipard\Api\JournalContributorLoader;
use Shipard\Api\OpenItemLookupLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Time\DataSourceTimeZone;
use Shipard\Core\Time\LocalDateTime;
use Shipard\Module\Docs\Core\Defaults\DocHeadDefaults;
use Shipard\Module\Economy\SalesRegistration\Engine\SalesMessage;
use Shipard\Module\Economy\SalesRegistration\Evaluation\DocFactsLoader;
use Shipard\Module\Economy\SalesRegistration\Evaluation\DocSaleEvaluator;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleQueue;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleState;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleStore;
use Shipard\Module\Economy\SalesRegistration\Sales\DocsHeadsSalesHandler;
use Shipard\Module\Economy\SalesRegistration\Sales\ReconcileScanner;
use Shipard\Module\Economy\SalesRegistration\Sales\SaleSync;
use Shipard\Module\Economy\SalesRegistration\Sales\SyncResult;
use Shipard\Tests\Integration\IntegrationTestCase;
use Shipard\Tests\Unit\Module\Economy\SalesRegistration\Queue\ScriptedSender;

/**
 * Tržby z dokladů proti skutečné databázi (#171 fáze 2, „Hotovo když“):
 * prodejka přes `TableGateway` se skutečnými handlery → tržba, oprava →
 * rozdíl, storno → záporná tržba, koš odmítnut, souběh handleru a záchranné
 * sítě bez dvojí tržby.
 *
 * Potřebuje zdroj dat se zapnutým doplňkem `economy.salesRegistration`,
 * řadou prodejek a právě jednou registrací `cz.eet2` ve stavu V pořádku
 * s výchozí jednotkou, platnou dnes — jinak se přeskočí. Ven nic neposílá:
 * handler dokladů běží bez okamžitého odeslání ({@see NoSendSalesHandler})
 * a fronta se zkouší s připraveným odesílačem.
 */
class SalesFromDocumentsTest extends IntegrationTestCase
{
    private const SALES = 'economy_sales_registration_sales';
    private const ATTEMPTS = 'economy_sales_registration_attempts';

    private ?TableGateway $gateway = null;
    private ?ConfigRuntime $configRuntime = null;
    private ?int $headId = null;
    private int $seriesId = 0;
    private int $vatRegistration = 0;
    private ?DataSourceConnection $second = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!in_array('economy.salesRegistration', $this->dsConfig->getModules(), true)) {
            $this->markTestSkipped('Zdroj dat nemá zapnutý doplněk economy.salesRegistration');
        }
        $today = date('Y-m-d');
        $registrations = $this->db->fetchAll(
            'SELECT id FROM economy_sales_registration_registrations'
            . ' WHERE docState = 40 AND type = %s AND default_unit IS NOT NULL'
            . ' AND (valid_from IS NULL OR valid_from <= %s) AND (valid_to IS NULL OR valid_to >= %s)',
            'cz.eet2',
            $today,
            $today,
        );
        if (count($registrations) !== 1) {
            $this->markTestSkipped('Zdroj dat nemá právě jednu platnou registraci cz.eet2 s výchozí jednotkou');
        }
        $series = $this->db->fetchRow(
            'SELECT id FROM docs_core_number_series WHERE doc_type = %s AND docState = 40 AND cash_desk IS NOT NULL ORDER BY id LIMIT 1',
            'cashreg',
        );
        $vatRegistration = $this->db->fetchRow(
            'SELECT id FROM economy_codebooks_vat_registrations WHERE country = %s AND docState = 40 ORDER BY id LIMIT 1',
            'cz',
        );
        if ($series === null || $vatRegistration === null) {
            $this->markTestSkipped('Zdroj dat nemá řadu prodejek s pokladnou nebo českou registraci DPH');
        }
        $this->seriesId = (int) $series['id'];
        $this->vatRegistration = (int) $vatRegistration['id'];

        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $this->configRuntime = ConfigRuntime::load($this->realDsPath, 'cs');
        $this->gateway = new TableGateway(
            'docs_core_heads',
            $this->db->getDibiConnection(),
            DocumentLoader::load($this->dsConfig, $resolver),
            $this->tables['docs_core_heads']->childTables,
            $this->configRuntime,
            $this->dsConfig,
            $this->dispatcherWithoutSending($resolver),
        );
    }

    /**
     * Skutečné handlery aktivních modulů (účtování, období DPH, …), jen
     * handler evidence tržeb bez okamžitého odeslání — test nic neposílá ven.
     */
    private function dispatcherWithoutSending(ModulePathResolver $resolver): DocumentEventDispatcher
    {
        $errors = [];
        $modules = ModuleResolver::resolve(ModuleLoader::loadAllModules($resolver), $this->dsConfig->getModules(), $errors);
        $registrations = [];
        $replaced = false;
        foreach ($modules as $module) {
            foreach ($module->documentEventHandlers as $registration) {
                if ($registration['class'] === DocsHeadsSalesHandler::class) {
                    $registration['class'] = NoSendSalesHandler::class;
                    $replaced = true;
                }
                $registrations[] = $registration;
            }
        }
        $this->assertTrue($replaced, 'doplněk registruje handler dokladů na docs_core_heads');

        $dibi = $this->db->getDibiConnection();
        return new DocumentEventDispatcher(
            $registrations,
            $dibi,
            $this->configRuntime,
            $this->dsConfig,
            null,
            OpenItemLookupLoader::fromModules($modules, $dibi, $this->configRuntime, $this->dsConfig),
            JournalContributorLoader::fromModules($modules, $dibi, $this->configRuntime, $this->dsConfig),
        );
    }

    protected function onTearDown(): void
    {
        if ($this->headId !== null) {
            $dibi = $this->db->getDibiConnection();
            $dibi->query(
                'DELETE FROM %n WHERE [sale] IN (SELECT [id] FROM %n WHERE [doc_head] = %i)',
                self::ATTEMPTS,
                self::SALES,
                $this->headId,
            );
            foreach ([self::SALES, 'economy_accounting_journal', 'docs_core_vat_recap', 'docs_core_rows'] as $table) {
                try {
                    $dibi->query('DELETE FROM %n WHERE [doc_head] = %i', $table, $this->headId);
                } catch (\Throwable) {
                    // tabulka ve zdroji dat není (modul vypnutý)
                }
            }
            $dibi->query('DELETE FROM [docs_core_heads] WHERE [id] = %i', $this->headId);
        }
        $this->second?->getDibiConnection()->disconnect();
    }

    private function createReceipt(float $unitPrice): void
    {
        $result = $this->gateway->saveDocument([
            'doc_type'         => 'cashreg',
            'number_series'    => $this->seriesId,
            'payment_method'   => 0,
            'issue_date'       => date('Y-m-d'),
            'accounting_date'  => date('Y-m-d'),
            'vat_registration' => $this->vatRegistration,
            'vat_mode'         => 1,
            'doc_text'         => 'IT evidence tržeb',
            'docState'         => 10,
            'docStateMain'     => 1,
            'rows'             => [
                ['row_kind' => 1, 'operation' => 'sale.goods', 'description' => 'Zboží', 'quantity' => 1,
                 'unit_price' => $unitPrice, 'vat_code' => 'cz-120', 'vat_pct' => 21.0],
            ],
        ]);
        $this->assertTrue($result->isSuccess(), 'Založení prodejky selhalo: ' . $this->failure($result));
        $this->headId = (int) $result->getData()['id'];
    }

    private function failure(\Shipard\Core\Document\DocumentResult $result): string
    {
        return ($result->getErrorMessage() ?? '') . ' ' . json_encode($result->getValidation()?->toArray(), JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string, mixed> $change */
    private function transition(int $state, array $change = []): \Shipard\Core\Document\DocumentResult
    {
        $data = $this->gateway->loadDocument($this->headId);
        $this->assertNotNull($data);
        foreach ($change as $key => $value) {
            if ($key === 'unit_price') {
                $data['rows'][0]['unit_price'] = $value;
            } else {
                $data[$key] = $value;
            }
        }
        $data['docState'] = $state;
        return $this->gateway->saveDocument($data);
    }

    private function transitionTo(int $state, array $change = []): void
    {
        $result = $this->transition($state, $change);
        $this->assertTrue($result->isSuccess(), "Přechod do {$state} selhal: " . $this->failure($result));
    }

    /** @return list<array<string, mixed>> */
    private function sales(): array
    {
        return $this->db->fetchAll('SELECT * FROM %n WHERE [doc_head] = %i ORDER BY [doc_sequence]', self::SALES, $this->headId);
    }

    /** @return array<string, mixed> */
    private function head(): array
    {
        return $this->db->fetchRow('SELECT * FROM docs_core_heads WHERE id = %i', $this->headId);
    }

    private static function stamp(mixed $value): string
    {
        return $value instanceof \DateTimeInterface
            ? $value->format('Y-m-d H:i:s')
            : str_replace('T', ' ', substr((string) $value, 0, 19));
    }

    public function testReceiptLifecycleKeepsTheSumOfSalesEqualToTheAmount(): void
    {
        $this->createReceipt(100.0);
        $this->assertSame([], $this->sales(), 'Koncept tržbu nemá');

        // 1. V pořádku → první tržba celou částkou dokladu, čas = čas přechodu.
        $this->transitionTo(40);
        $head = $this->head();
        $sales = $this->sales();
        $this->assertCount(1, $sales);
        $this->assertEqualsWithDelta((float) $head['total_amount_dom'], (float) $sales[0]['amount'], 0.001);
        $this->assertGreaterThan(0.0, (float) $sales[0]['amount']);
        $this->assertSame((string) $head['doc_number'], (string) $sales[0]['serial_number']);
        $this->assertSame(self::stamp($head['doc_state_changed_at']), self::stamp($sales[0]['sold_at']));
        $this->assertSame(1, (int) $sales[0]['doc_sequence']);
        $this->assertSame('181', (string) $sales[0]['unit_id']);
        $this->assertSame('czk', (string) $sales[0]['currency']);
        $this->assertSame(0, (int) $head['imported']);
        $seriesCode = $this->db->fetchSingle('SELECT code FROM docs_core_number_series WHERE id = %i', $this->seriesId);
        $this->assertSame((string) $seriesCode, (string) $sales[0]['cash_register_id'], 'označení pokladny = kód řady');
        $first = (float) $sales[0]['amount'];

        // 2. Oprava beze změny částky nic nepřidá.
        $this->transitionTo(80);
        $this->assertCount(1, $this->sales(), 'V opravě se nic nepočítá');
        $this->transitionTo(40);
        $this->assertCount(1, $this->sales(), 'oprava beze změny částky');

        // 3. Oprava s jinou částkou → rozdíl s příponou -2.
        $this->transitionTo(80);
        $this->transitionTo(40, ['unit_price' => 150.0]);
        $head = $this->head();
        $sales = $this->sales();
        $this->assertCount(2, $sales);
        $this->assertEqualsWithDelta((float) $head['total_amount_dom'] - $first, (float) $sales[1]['amount'], 0.001);
        $this->assertSame($head['doc_number'] . '-2', (string) $sales[1]['serial_number']);
        $this->assertSame(self::stamp($head['doc_state_changed_at']), self::stamp($sales[1]['sold_at']));

        // 4. Doklad s tržbou nejde do koše (U12) — hláška, ne výjimka.
        $trash = $this->transition(90);
        $this->assertFalse($trash->isSuccess());
        $this->assertStringContainsString('nejde smazat', (string) $trash->getErrorMessage());
        $this->assertSame(40, (int) $this->head()['docState']);

        // 5. Storno → záporná tržba, součet tržeb = 0.
        $this->transitionTo(30);
        $sales = $this->sales();
        $this->assertCount(3, $sales);
        $this->assertLessThan(0.0, (float) $sales[2]['amount']);
        $this->assertSame($head['doc_number'] . '-3', (string) $sales[2]['serial_number']);
        $this->assertEqualsWithDelta(0.0, array_sum(array_map(static fn(array $sale): float => (float) $sale['amount'], $sales)), 0.001);
    }

    /**
     * #179 D1, D9: prodejka vystavená 1. 1. v 0:30 místního času patří do
     * nového roku. Okamžik je 31. 12. 23:30 UTC — proces, který by zůstal
     * v UTC, by doklad vystavil na Silvestra a tržbu evidoval časem starého
     * roku. Zóna procesu je zóna zdroje dat (jako v API a `shpd-ds`), okamžik
     * jde parametrem: výchozím hodnotám hlavičky a gatewayi.
     */
    public function testReceiptHalfAnHourAfterMidnightOnNewYearsDayBelongsToTheNewYear(): void
    {
        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        if (DataSourceTimeZone::resolve($this->dsConfig, $resolver)->zone !== 'Europe/Prague') {
            $this->markTestSkipped('Zdroj dat není v zóně Europe/Prague');
        }
        $registration = $this->db->fetchRow(
            'SELECT id FROM economy_sales_registration_registrations WHERE docState = 40 AND type = %s'
            . ' AND (valid_from IS NULL OR valid_from <= %s) AND (valid_to IS NULL OR valid_to >= %s)',
            'cz.eet2',
            '2027-01-01',
            '2027-01-01',
        );
        $fiscalYear = $this->db->fetchRow('SELECT id FROM economy_codebooks_fiscal_years WHERE name = %s AND docState = 40', '2027');
        if ($registration === null || $fiscalYear === null) {
            $this->markTestSkipped('Zdroj dat nemá fiskální rok 2027 nebo registraci cz.eet2 platnou 1. 1. 2027');
        }

        $instant = new \DateTimeImmutable('2026-12-31T23:30:00Z');
        $this->assertSame('UTC', date_default_timezone_get(), 'testy běží v UTC — zónu zdroje dat nastavuje až test');
        DataSourceTimeZone::apply($this->dsConfig, $resolver);
        try {
            // Výchozí hodnoty nového dokladu jako ve formuláři a v pokynu.
            $head = ['doc_type' => 'cashreg', 'number_series' => $this->seriesId];
            $filled = (new DocHeadDefaults($this->db, $this->configRuntime, $instant))->apply($head);
            $this->assertContains('issue_date', $filled);
            $this->assertSame('2027-01-01', $head['issue_date']);

            $this->gateway->setNow($instant);
            $result = $this->gateway->saveDocument($head + [
                'accounting_date' => $head['issue_date'],
                'doc_text'     => 'IT evidence tržeb — přelom roku',
                'docState'     => 10,
                'docStateMain' => 1,
                'rows'         => [
                    ['row_kind' => 1, 'operation' => 'sale.goods', 'description' => 'Zboží', 'quantity' => 1,
                     'unit_price' => 100.0, 'vat_code' => 'cz-120', 'vat_pct' => 21.0],
                ],
            ]);
            $this->assertTrue($result->isSuccess(), 'Založení prodejky selhalo: ' . $this->failure($result));
            $this->headId = (int) $result->getData()['id'];
            $this->transitionTo(40);

            $head = $this->head();
            $this->assertSame('2027-01-01', substr(self::stamp($head['issue_date']), 0, 10));
            $this->assertSame('2027-01-01 00:30:00', self::stamp($head['doc_state_changed_at']), 'čas přechodu je místní čas zdroje dat');
            $this->assertSame(0, (int) $head['payment_method'], 'prodejka je hotově');

            // Tržba vznikla (registrace platná k místnímu času tržby) a agenda nese místní čas.
            $sales = $this->sales();
            $this->assertCount(1, $sales);
            $this->assertSame((int) $registration['id'], (int) $sales[0]['registration']);
            $this->assertSame('2027-01-01 00:30:00', self::stamp($sales[0]['sold_at']));
            $this->assertEqualsWithDelta((float) $head['total_amount_dom'], (float) $sales[0]['amount'], 0.001);

            // Zpráva pro správce daně nese tentýž okamžik s posunem zóny místa tržby.
            $dibi = $this->db->getDibiConnection();
            $dibi->query(
                'UPDATE %n SET [next_attempt] = %s, [attempt_count] = 0, [claimed_at] = NULL WHERE [id] = %i',
                self::SALES,
                '2027-01-01 00:30:00',
                (int) $sales[0]['id'],
            );
            $sender = new ScriptedSender();
            $sender->script = [ScriptedSender::confirmed('pok-it-ny', 'playground', true)];
            $queue = new SaleQueue(new SaleStore($dibi), $sender, $this->configRuntime);
            $queue->attempt((int) $sales[0]['id'], LocalDateTime::at($instant));
            $this->assertCount(1, $sender->messages);
            $this->assertSame('2027-01-01T00:30:00+01:00', $sender->messages[0]->soldAt->format(\DATE_ATOM));
            $this->assertEquals($instant, $sender->messages[0]->soldAt, 'tentýž okamžik jako 31. 12. 23:30 UTC');
        } finally {
            $this->gateway->setNow(null);
            DataSourceTimeZone::server();
        }
    }

    /** U7: handler a záchranná síť ve stejnou chvíli nevytvoří dvě tržby. */
    public function testConcurrentSyncDoesNotCreateTwoSales(): void
    {
        $this->createReceipt(200.0);
        $this->transitionTo(40);
        $this->assertCount(1, $this->sales());
        $dibi = $this->db->getDibiConnection();

        // Tržbu smažeme a doklad „zpracovává jiný proces“: zámek drží druhé spojení.
        $dibi->query('DELETE FROM %n WHERE [sale] IN (SELECT [id] FROM %n WHERE [doc_head] = %i)', self::ATTEMPTS, self::SALES, $this->headId);
        $dibi->query('DELETE FROM %n WHERE [doc_head] = %i', self::SALES, $this->headId);
        $this->second = new DataSourceConnection($this->dsConfig);
        $other = $this->second->getDibiConnection();
        $this->assertSame(1, (int) $other->fetchSingle('SELECT GET_LOCK(CONCAT(DATABASE(), %s), 0)', SaleSync::lockKey($this->headId)));

        $sync = new SaleSync(
            $dibi,
            new DocFactsLoader($dibi, $this->configRuntime, $this->dsConfig),
            $this->configRuntime,
            new DocSaleEvaluator(),
            lockTimeout: 1,
        );
        $this->assertSame(SyncResult::BUSY, $sync->sync($this->headId)->status, 'doklad pod zámkem jiného procesu');
        $this->assertSame([], $this->sales());

        // Jiný proces tržbu mezitím vytvořil a zámek pustil → nic dalšího nevznikne.
        $other->query('SELECT RELEASE_LOCK(CONCAT(DATABASE(), %s))', SaleSync::lockKey($this->headId));
        $created = $sync->sync($this->headId);
        $this->assertSame(SyncResult::CREATED, $created->status);
        $this->assertSame(SyncResult::NONE, $sync->sync($this->headId)->status);
        $this->assertCount(1, $this->sales());

        // Pojistka pod zámkem: druhá tržba se stejným pořadím neprojde unikátním indexem.
        $duplicate = $this->sales()[0];
        unset($duplicate['id']);
        $this->expectException(UniqueConstraintViolationException::class);
        $other->query('INSERT INTO %n %v', self::SALES, $duplicate);
    }

    /** Fronta nad skutečnými tabulkami: zámek, pokus, stavy, jistič, obnova, Odeslat znovu. */
    public function testQueueWorksAgainstTheRealTables(): void
    {
        $this->createReceipt(400.0);
        $this->transitionTo(40);
        $dibi = $this->db->getDibiConnection();
        $saleId = (int) $this->sales()[0]['id'];
        $registration = (int) $this->sales()[0]['registration'];

        $this->assertSame(SaleState::PENDING, (string) $this->sales()[0]['state'], 'handler testu neposílá');
        $dibi->query(
            'UPDATE %n SET [state] = %s, [attempt_count] = 0, [next_attempt] = %s, [claimed_at] = NULL WHERE [id] = %i',
            self::SALES,
            SaleState::PENDING,
            '2027-02-10 10:00:00',
            $saleId,
        );
        $sender = new ScriptedSender();
        $sender->script = [ScriptedSender::retryLater(), ScriptedSender::confirmed('pok-it-ff', 'playground', true)];
        $queue = new SaleQueue(new SaleStore($dibi), $sender, $this->configRuntime);
        $now = new \DateTimeImmutable('2027-02-10 10:00:00');

        // 1. výpadek → pending s backoffem, jistič sepnutý
        $first = $queue->attempt($saleId, $now);
        $this->assertSame(SaleState::PENDING, $first?->state);
        $sale = $this->sales()[0];
        $this->assertSame('2027-02-10 10:01:00', self::stamp($sale['next_attempt']));
        $this->assertSame(1, (int) $sale['attempt_count']);
        $this->assertNull($sale['claimed_at']);
        $this->assertTrue($queue->circuitOpen($registration, $now->modify('+30 seconds')));
        $this->assertFalse($queue->circuitOpen($registration, $now->modify('+61 seconds')));

        // 2. ještě není splatná → běh ji nechá; po termínu ji pošle
        $this->assertSame(0, $queue->processDue(5, $now->modify('+30 seconds'))['processed']);
        $due = $queue->processDue(50, $now->modify('+2 minutes'));
        $this->assertGreaterThanOrEqual(1, $due['confirmed']);
        $sale = $this->sales()[0];
        $this->assertSame(SaleState::CONFIRMED, (string) $sale['state']);
        $this->assertSame('pok-it-ff', (string) $sale['confirmation_code']);
        $this->assertSame(1, (int) $sale['test']);
        $this->assertSame('playground', (string) $sale['environment']);
        $this->assertNull($sale['next_attempt']);

        $attempts = $this->db->fetchAll('SELECT * FROM %n WHERE [sale] = %i ORDER BY [id]', self::ATTEMPTS, $saleId);
        $this->assertCount(2, $attempts);
        $this->assertSame(['retryLater', 'confirmed'], array_map(static fn(array $a): string => (string) $a['status'], $attempts));
        $this->assertSame([1, 0], array_map(static fn(array $a): int => (int) $a['first_sending'], $attempts), 'po odeslané zprávě už ne první zaslání');
        $this->assertNotSame((string) $attempts[0]['uuid'], (string) $attempts[1]['uuid']);
        $this->assertSame('<req/>', (string) $attempts[1]['request_body']);
        $this->assertSame(1, (int) $attempts[1]['test_identity']);
        $this->assertSame([true, false], array_map(static fn($m): bool => $m->firstSending, $sender->messages));
        $this->assertSame((string) $sale['serial_number'], $sender->messages[1]->serialNumber);

        // 3. potvrzenou tržbu nejde vzít ani poslat znovu
        $this->assertNull($queue->attempt($saleId, $now));
        $this->assertFalse($queue->resend($saleId, $now));

        // 4. zaseknuté sending se vrací na pending, Odeslat znovu vrací failed do fronty
        $dibi->query('UPDATE %n SET [state] = %s, [claimed_at] = %s WHERE [id] = %i', self::SALES, SaleState::SENDING, '2027-02-10 09:00:00', $saleId);
        $this->assertGreaterThanOrEqual(1, $queue->recoverStale($now));
        $this->assertSame(SaleState::PENDING, (string) $this->sales()[0]['state']);
        $dibi->query('UPDATE %n SET [state] = %s, [next_attempt] = NULL WHERE [id] = %i', self::SALES, SaleState::FAILED, $saleId);
        $this->assertTrue($queue->resend($saleId, $now));
        $sale = $this->sales()[0];
        $this->assertSame(SaleState::PENDING, (string) $sale['state']);
        $this->assertSame('2027-02-10 10:00:00', self::stamp($sale['next_attempt']));
    }

    /** D7, D20: záchranná síť dorovná chybějící tržbu s původním časem. */
    /**
     * F2: pád procesu mezi odesláním a zápisem výsledku. Obnova označí osiřelý
     * pokus `interrupted` a další pokus už nejde jako první zaslání — skutečné
     * SQL obnovy (UPDATE pokusů přes JOIN na zaseknuté tržby).
     */
    public function testRecoveryMarksTheOrphanedAttemptAndTheNextOneIsNotTheFirstSending(): void
    {
        $this->createReceipt(400.0);
        $this->transitionTo(40);
        $dibi = $this->db->getDibiConnection();
        $saleId = (int) $this->sales()[0]['id'];
        $sender = new ScriptedSender();
        $store = new SaleStore($dibi);
        $queue = new SaleQueue($store, $sender, $this->configRuntime);
        $now = new \DateTimeImmutable('2027-02-10 10:00:00');

        // Proces si tržbu vzal, zapsal pokus a spadl.
        $dibi->query(
            'UPDATE %n SET [state] = %s, [attempt_count] = 0, [claimed_at] = %s WHERE [id] = %i',
            self::SALES,
            SaleState::SENDING,
            '2027-02-10 09:55:00',
            $saleId,
        );
        $orphan = $store->insertAttempt([
            'sale' => $saleId, 'uuid' => SalesMessage::newUuid(), 'started_at' => '2027-02-10 09:55:00',
            'first_sending' => 1, 'status' => SaleQueue::ATTEMPT_SENDING,
        ]);
        $status = fn(): string => (string) $dibi->fetchSingle('SELECT [status] FROM %n WHERE [id] = %i', self::ATTEMPTS, $orphan);

        // Mladší než 10 minut — proces ještě může běžet, nic se nemění.
        $queue->recoverStale($now);
        $this->assertSame(SaleState::SENDING, (string) $this->sales()[0]['state']);
        $this->assertSame(SaleQueue::ATTEMPT_SENDING, $status());
        $this->assertFalse($store->hasSentAttempt($saleId));

        $later = $now->modify('+6 minutes');
        $this->assertGreaterThanOrEqual(1, $queue->recoverStale($later));
        $this->assertSame(SaleState::PENDING, (string) $this->sales()[0]['state']);
        $this->assertSame(SaleQueue::ATTEMPT_INTERRUPTED, $status());
        $this->assertTrue($store->hasSentAttempt($saleId), 'přerušený pokus se bere jako možná odeslaný');

        $this->assertSame(SaleState::CONFIRMED, $queue->attempt($saleId, $later)?->state);
        $this->assertCount(1, $sender->messages);
        $this->assertFalse($sender->messages[0]->firstSending);
        $attempts = $this->db->fetchAll('SELECT * FROM %n WHERE [sale] = %i ORDER BY [id]', self::ATTEMPTS, $saleId);
        $this->assertSame(['interrupted', 'confirmed'], array_map(static fn(array $a): string => (string) $a['status'], $attempts));
        $this->assertSame([1, 0], array_map(static fn(array $a): int => (int) $a['first_sending'], $attempts));
        $this->assertSame([0, 1], array_map(static fn(array $a): int => (int) $a['sent'], $attempts));
        $this->assertSame(1, (int) $this->sales()[0]['attempt_count']);
    }

    public function testReconcileRestoresAMissingSaleWithTheOriginalTime(): void
    {
        $this->createReceipt(500.0);
        $this->transitionTo(40);
        $dibi = $this->db->getDibiConnection();
        $original = $this->sales()[0];
        $dibi->query('DELETE FROM %n WHERE [sale] = %i', self::ATTEMPTS, (int) $original['id']);
        $dibi->query('DELETE FROM %n WHERE [doc_head] = %i', self::SALES, $this->headId);

        $scanner = ReconcileScanner::create($dibi, $this->configRuntime, $this->dsConfig);
        $mine = fn(array $results): array => array_values(array_filter(
            $results,
            fn(SyncResult $result): bool => $result->docId === $this->headId,
        ));

        $dry = $mine($scanner->run(1, null, true));
        $this->assertCount(1, $dry);
        $this->assertSame(SyncResult::WOULD_CREATE, $dry[0]->status);
        $this->assertSame([], $this->sales(), 'běh nanečisto nic nezapsal');

        // Ostrý běh jen nad naším dokladem — cizí doklady zdroje dat neměníme.
        $sync = SaleSync::create($dibi, $this->configRuntime, $this->dsConfig);
        $this->assertSame(SyncResult::CREATED, $sync->sync($this->headId)->status);
        $restored = $this->sales()[0];
        $this->assertSame(self::stamp($this->head()['doc_state_changed_at']), self::stamp($restored['sold_at']));
        $this->assertSame((string) $original['serial_number'], (string) $restored['serial_number']);
        $this->assertEqualsWithDelta((float) $original['amount'], (float) $restored['amount'], 0.001);
        $this->assertSame(SaleState::PENDING, (string) $restored['state']);

        $this->assertSame([], $mine($scanner->run(1, null, true)), 'hotový doklad záchranná síť nechá být');
    }

    /** D8e, U11: doklad převzatý importem tržbu nedostane ani záchrannou sítí. */
    public function testImportedDocumentGetsNoSale(): void
    {
        $this->createReceipt(300.0);
        $dibi = $this->db->getDibiConnection();
        $dibi->query('UPDATE [docs_core_heads] SET [imported] = 1 WHERE [id] = %i', $this->headId);

        $this->transitionTo(40);

        $this->assertSame([], $this->sales());
        $this->assertSame(1, (int) $this->head()['imported'], 'úprava příznak nemění');
        $sync = SaleSync::create($dibi, $this->configRuntime, $this->dsConfig);
        $this->assertSame(SyncResult::NONE, $sync->sync($this->headId)->status);
    }
}
