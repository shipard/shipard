<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Pos;

use Shipard\Api\AuthContext;
use Shipard\Api\Controller\PrintsController;
use Shipard\Api\DocumentLoader;
use Shipard\Api\JournalContributorLoader;
use Shipard\Api\OpenItemLookupLoader;
use Shipard\Api\PrintDefinitionLoader;
use Shipard\Core\Auth\CurrentUser;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\MiniApp\MiniAppContext;
use Shipard\Core\MiniApp\MiniAppOutcome;
use Shipard\Core\MiniApp\MiniAppRegistry;
use Shipard\Core\MiniApp\MiniAppRunner;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Prints\PrintRunnerFactory;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Core\Attachments\AttachmentService;
use Shipard\Module\Core\Exchange\Common\ApplyResult;
use Shipard\Module\Core\Exchange\Dataset\DatasetManifest;
use Shipard\Module\Core\Exchange\Dataset\DatasetPreflight;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;
use Shipard\Module\Core\Exchange\Dataset\DatasetSections;
use Shipard\Module\Core\Exchange\Dataset\DatasetSeeder;
use Shipard\Module\Core\Exchange\Dataset\DatasetWriter;
use Shipard\Module\Core\Exchange\Dataset\SeedContext;
use Shipard\Module\Core\Exchange\Document\DocumentApplier;
use Shipard\Module\Docs\Core\BoundNumberSeriesProvisioner;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\PosApi;
use Shipard\Module\Economy\Pos\Sale\Registers;
use Shipard\Module\Economy\Pos\Sale\ApplierSaleDocuments;
use Shipard\Module\Economy\Pos\Sale\Payables;
use Shipard\Module\Economy\Pos\Sale\SaleDocuments;
use Shipard\Module\Economy\Pos\Sale\SalePayment;
use Shipard\Module\Economy\Pos\Sale\SaleStore;
use Shipard\Module\Economy\Pos\Texts;
use Shipard\Module\Economy\SalesRegistration\Sales\DocsHeadsSalesHandler;
use Shipard\Tests\Integration\IntegrationTestCase;
use Shipard\Tests\Integration\SalesRegistration\NoSendSalesHandler;

/**
 * Úhrada na kase nad skutečným zdrojem dat (#222 D7, U33–U38): operace `pay`
 * přes runner jádra se skutečným applierem a handlery dokladů — prodejka
 * V pořádku a zaúčtovaná, částka shodná s viděnou, opakovaná i souběžná
 * úhrada jedna prodejka a jedno číslo řady, selhání mezi dokladem
 * a dokončením nezanechá nic, odmítnutá prodejka nechá prodej rozpracovaný.
 *
 * Zakládá vlastní pokladnu s řadami a terminálem, aby neposouvala čísla
 * prodejek zdroje dat. Ven nic neposílá: handler evidence tržeb běží bez
 * okamžitého odeslání.
 */
class PaymentTest extends IntegrationTestCase
{
    private const PREFIX = 'IT-POSP';
    private const REGISTERS = 'economy_pos_registers';
    private const GROUPS = 'economy_pos_groups';
    private const BUTTONS = 'economy_pos_buttons';
    private const UUID = 'bbbbbbbb-0000-4000-8000-00000000000';

    private ConfigRuntime $config;
    private DocumentRegistry $documents;
    private DocumentEventDispatcher $dispatcher;
    private ?DataSourceConnection $second = null;
    private int $userId = 0;
    private int $cashDesk = 0;
    private int $receiptSeries = 0;
    private int $itemId = 0;
    private int $register = 0;
    private int $button = 0;
    private bool $vatPayer = false;
    private bool $salesRegistration = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (!isset($this->tables[SaleStore::TABLE])) {
            $this->markTestSkipped('Zdroj dat nemá zapnutý doplněk economy.pos s tabulkou prodejů.');
        }
        if (!$this->dsConfig->isFree()) {
            $this->markTestSkipped('Test zakládá a maže kasy, pokladnu a prodejky — jen nad zdrojem dat s třídou `free`.');
        }
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');

        $homeCurrency = strtolower((string) ((new SettingsStore($this->db))->get('economy.homeCurrency') ?? 'czk'));
        $template = $this->db->fetchRow('SELECT [item_kind], [unit] FROM [economy_items] WHERE [docState] = 40 ORDER BY [id] LIMIT 1');
        $group = $this->db->fetchSingle('SELECT [id] FROM [economy_items_vat_groups] WHERE [system_code] = %s', 'standard');
        $account = $this->db->fetchSingle(
            'SELECT [id] FROM [economy_accounting_accounts] WHERE [number] LIKE %like~ AND [account_level] = 4 AND [docState] IN (10, 40, 80) ORDER BY [number] LIMIT 1',
            '211',
        );
        $person = $this->db->fetchSingle('SELECT [id] FROM [base_persons_persons] WHERE [docState] = 40 ORDER BY [id] LIMIT 1');
        $user = $this->db->fetchSingle('SELECT [id] FROM [core_system_users] WHERE [is_system] = 0 ORDER BY [id] LIMIT 1');
        if ($template === null || $group === null || $account === null || $person === null || $user === null) {
            $this->markTestSkipped('Zdroj dat nemá položku V pořádku, základní daňovou skupinu, analytiku 211, osobu a uživatele.');
        }
        $this->userId = (int) $user;
        CurrentUser::set($this->userId);

        $this->purge();

        $this->documents = DocumentLoader::load($this->dsConfig, self::modulePaths());
        $this->dispatcher = $this->dispatcherWithoutSending($this->db);

        // Vlastní pokladna s řadami a výchozím terminálem.
        $dibi = $this->db->getDibiConnection();
        $this->cashDesk = $this->db->insertRow('economy_codebooks_cash_desks', [
            'code' => self::PREFIX, 'name' => self::PREFIX . ' pokladna', 'currency' => $homeCurrency,
            'accounting_account' => (int) $account, 'docState' => 40, 'docStateMain' => 3,
        ]);
        (new BoundNumberSeriesProvisioner($this->db, $this->config))->provisionForCashDesk($this->cashDesk);
        $this->receiptSeries = (int) $this->db->fetchSingle(
            'SELECT [id] FROM [docs_core_number_series] WHERE [cash_desk] = %i AND [doc_type] = %s',
            $this->cashDesk,
            'cashreg',
        );
        $dibi->query('INSERT INTO [economy_codebooks_payment_terminals] %v', [
            'code' => self::PREFIX, 'name' => self::PREFIX . ' terminál', 'kind' => 0, 'cash_desk' => $this->cashDesk,
            'partner' => (int) $person, 'is_default' => 1, 'docState' => 40, 'docStateMain' => 3,
        ]);

        $this->itemId = $this->db->insertRow('economy_items', [
            'code' => self::PREFIX . '-káva', 'name' => self::PREFIX . ' káva', 'item_kind' => (int) $template['item_kind'],
            'item_type' => 0, 'unit' => (int) $template['unit'], 'vat_group' => (int) $group,
            'sales_price_with_vat' => 45.5, 'docState' => 40, 'docStateMain' => 3,
        ]);
        $this->register = $this->db->insertRow(self::REGISTERS, [
            'name' => self::PREFIX . ' bar', 'cash_desk' => $this->cashDesk, 'pay_cash' => 1, 'pay_card' => 1,
            'docState' => 40, 'docStateMain' => 3,
        ]);
        $groupId = $this->db->insertRow(self::GROUPS, ['register' => $this->register, 'name' => 'Nápoje', 'order_pos' => 1]);
        $this->button = $this->db->insertRow(self::BUTTONS, [
            'button_group' => $groupId, 'item' => $this->itemId, 'label' => 'Espresso', 'color' => 'gray', 'ask' => 'none', 'order_pos' => 1,
        ]);

        $opened = $this->ok('open', 'GET', ['register' => (string) $this->register]);
        if (($opened['groups'][0]['buttons'][0]['item'] ?? null) !== $this->itemId) {
            $this->markTestSkipped('Položku testu tu prodat nejde (zdroj dat bez sazby DPH k dnešku).');
        }
        if ($opened['register']['cardRefusal'] !== null) {
            $this->markTestSkipped('Kartou tu platit nejde: ' . $opened['register']['cardRefusal']);
        }
        $this->vatPayer = (bool) $opened['vatPayer'];
    }

    protected function onTearDown(): void
    {
        CurrentUser::reset();
        $this->second?->disconnect();
        $this->purge();
    }

    // ── Zaplaceno ───────────────────────────────────────────────────────────

    public function testCashPaymentCreatesAConfirmedAndPostedReceipt(): void
    {
        $uuid = self::UUID . '1';
        $payables = $this->sale($uuid, 3);
        // 3 × 45,50 = 136,50; hotovost se zaokrouhluje podle měny a země.
        $this->assertSame(136.5, $payables['card']['amount']);
        $cash = $payables['cash']['amount'];
        if ($this->homeIsCzechCrown()) {
            $this->assertSame(137.0, $cash, 'hotově v korunách na celé koruny');
        }

        $paid = $this->ok('pay', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $cash]);

        $this->assertSame('paid', $paid['status']);
        $this->assertSame(['uuid', 'state', 'paid'], array_keys($paid['sale']));
        $result = $paid['sale']['paid'];
        $this->assertSame(['cash', $cash], [$result['method'], $result['amount']]);
        $this->assertNotSame('', (string) $result['docNumber']);

        $head = $this->head($uuid);
        $this->assertSame((int) $head['id'], $result['docId']);
        $this->assertSame($result['docNumber'], (string) $head['doc_number']);
        $this->assertSame('cashreg', (string) $head['doc_type']);
        $this->assertSame(40, (int) $head['docState'], 'prodejka je rovnou V pořádku');
        $this->assertSame($this->cashDesk, (int) $head['cash_desk']);
        $this->assertSame($this->receiptSeries, (int) $head['number_series'], 'číslo z řady prodejek pokladny');
        $this->assertSame(0, (int) $head['payment_method']);
        $this->assertSame(date('Y-m-d'), substr((string) $head['issue_date'], 0, 10));
        $this->assertSame($cash, (float) $head['total_amount'], 'částka prodejky je částka, kterou obsluha viděla');
        $this->assertSame($this->userId, (int) $head['author'], 'prodejku vystavil přihlášený uživatel');
        $this->assertSame(0, (int) $head['imported']);
        $this->assertSame($this->vatPayer ? 1 : 0, (int) ($head['vat_registration'] !== null));

        $rows = $this->db->fetchAll('SELECT * FROM [docs_core_rows] WHERE [doc_head] = %i ORDER BY [order_pos]', (int) $head['id']);
        $itemRows = array_values(array_filter($rows, fn (array $r): bool => (int) ($r['item'] ?? 0) === $this->itemId));
        $this->assertCount(1, $itemRows);
        $this->assertSame(3.0, (float) $itemRows[0]['quantity']);
        $this->assertSame('Espresso', (string) $itemRows[0]['description'], 'text řádku z prodeje');
        if ($this->vatPayer) {
            $this->assertNotEmpty($itemRows[0]['vat_code'], 'kód DPH z daňové skupiny položky');
        }
        if (isset($this->tables['economy_accounting_journal'])) {
            $this->assertGreaterThan(0, (int) $this->db->fetchSingle(
                'SELECT COUNT(*) FROM [economy_accounting_journal] WHERE [doc_head] = %i',
                (int) $head['id'],
            ), 'prodejka je zaúčtovaná');
        }

        $sale = $this->saleRow($uuid);
        $this->assertSame(['done', (int) $head['id'], 'cash', $cash], [
            (string) $sale['state'], (int) $sale['doc'], (string) $sale['payment_method'], (float) $sale['paid_amount'],
        ]);
        $this->assertNotNull($sale['completed_at']);

        // Obnovená stránka: prodej se otevře s výsledkem (U34); uložit ani zrušit už nejde.
        $opened = $this->ok('open', 'GET', ['register' => (string) $this->register, 'sale' => $uuid]);
        $this->assertSame($paid['sale'], $opened['sale']);
        $this->assertSame(['status' => 'done'], $this->ok('cancel', 'POST', ['sale' => $uuid, 'register' => $this->register]));
    }

    public function testCardPaymentIsNotRoundedAndGoesThroughTheTerminal(): void
    {
        $uuid = self::UUID . '2';
        $payables = $this->sale($uuid, 1);
        $this->assertTrue($payables['card']['enabled']);
        $this->assertSame(45.5, $payables['card']['amount']);

        $paid = $this->ok('pay', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'card', 'amount' => 45.5]);

        $this->assertSame('paid', $paid['status']);
        $head = $this->head($uuid);
        $this->assertSame(40, (int) $head['docState']);
        $this->assertSame(Payables::METHOD_CODES[Payables::CARD], (int) $head['payment_method']);
        $this->assertSame(45.5, (float) $head['total_amount']);
        $this->assertNotNull($head['payment_terminal'], 'výchozí terminál pokladny');
    }

    /**
     * Kasa z datové sady (#224 U6, U7) je kasa jako každá jiná: nahraný
     * soubor sekce `posRegisters/` dá kasu V pořádku s kartou, obrazovka ji
     * otevře s tlačítky a prodej hotově i kartou skončí prodejkou.
     */
    public function testRegisterSeededFromADatasetOpensAndSellsForCashAndCard(): void
    {
        $dir = $this->dsPath . '/set-pos';
        $writer = DatasetWriter::create($dir);
        $writer->writeJsonc('posRegisters/0001-it-posp-sada.jsonc', [
            'format' => 'shpd.dataset.posRegister.v1',
            'register' => [
                'code' => 'it-posp-sada', 'name' => self::PREFIX . ' sada', 'cashDesk' => self::PREFIX,
                'state' => 'confirmed', 'payCash' => true, 'payCard' => true,
            ],
            'groups' => [
                ['name' => 'Nápoje', 'buttons' => [['item' => self::PREFIX . '-káva', 'label' => 'Lungo', 'color' => 'blue']]],
            ],
        ]);
        $writer->writeManifest(new DatasetManifest(
            'it-posp', 'Integration — seeded register', null, 'fixed', '2026-12-26T10:00:00Z', ['posRegisters' => 1],
            addons: ['economy.pos'],
        ));
        $dibi = $this->db->getDibiConnection();
        $ctx = new SeedContext(
            reader: DatasetReader::open($dir),
            db: $dibi,
            dsConnection: $this->db,
            config: $this->config,
            dsConfig: $this->dsConfig,
            registry: $this->documents,
            tables: $this->tables,
            dsDir: $this->dsPath,
            attachments: new AttachmentService($this->db, $this->dsPath, $this->tables),
            dispatcher: $this->dispatcher,
            merge: true,
        );
        $sections = DatasetSections::forDataSource($this->dsConfig, self::modulePaths());
        $this->assertSame([], (new DatasetPreflight())->check($ctx->reader, null, $sections)['errors']);

        $report = (new DatasetSeeder())->seed($ctx, [$sections->seeder('posRegisters', $ctx)]);
        $this->assertSame([], $report->errors(), implode("\n", $report->errors()));
        $this->assertSame([], $report->warnings(), implode("\n", $report->warnings()));

        $seeded = $this->db->fetchRow('SELECT [id], [docState] FROM %n WHERE [code] = %s', self::REGISTERS, 'it-posp-sada');
        $this->assertNotNull($seeded);
        $this->assertSame(40, (int) $seeded['docState'], 'kasa s kartou jde do V pořádku — pokladna má výchozí terminál');

        // Obrazovka kasu nabídne a otevře s tlačítkem ze sady.
        $this->register = (int) $seeded['id'];
        $this->assertContains($this->register, array_column($this->ok('registers', 'GET', [])['registers'], 'id'));
        $opened = $this->ok('open', 'GET', ['register' => (string) $this->register]);
        $this->assertNull($opened['register']['cardRefusal']);
        $this->assertSame(['Nápoje'], array_column($opened['groups'], 'name'));
        $button = $opened['groups'][0]['buttons'][0];
        $this->assertSame([$this->itemId, 'Lungo', 'blue'], [$button['item'], $button['text'], $button['color']]);
        $this->button = (int) $button['id'];

        // Hotově i kartou vznikne prodejka V pořádku.
        $cash = $this->sale(self::UUID . '7', 2);
        $paid = $this->ok('pay', 'POST', [
            'sale' => self::UUID . '7', 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $cash['cash']['amount'],
        ]);
        $this->assertSame('paid', $paid['status']);
        $this->assertSame([40, 'cashreg', $this->cashDesk], [
            (int) $this->head(self::UUID . '7')['docState'], (string) $this->head(self::UUID . '7')['doc_type'], (int) $this->head(self::UUID . '7')['cash_desk'],
        ]);

        $card = $this->sale(self::UUID . '8', 1);
        $this->assertTrue($card['card']['enabled']);
        $paidByCard = $this->ok('pay', 'POST', [
            'sale' => self::UUID . '8', 'register' => $this->register, 'revision' => 1, 'method' => 'card', 'amount' => $card['card']['amount'],
        ]);
        $this->assertSame('paid', $paidByCard['status']);
        $head = $this->head(self::UUID . '8');
        $this->assertSame(40, (int) $head['docState']);
        $this->assertNotNull($head['payment_terminal'], 'výchozí terminál pokladny');
        $this->assertSame('Lungo', (string) $this->db->fetchSingle(
            'SELECT [description] FROM [docs_core_rows] WHERE [doc_head] = %i AND [item] = %i',
            (int) $head['id'],
            $this->itemId,
        ));
    }

    public function testSaleIsQueuedForSalesRegistrationWhenItIsOn(): void
    {
        if (!$this->salesRegistration) {
            $this->markTestSkipped('Zdroj dat nemá zapnutou evidenci tržeb.');
        }
        $uuid = self::UUID . '3';
        $payables = $this->sale($uuid, 1);
        $this->ok('pay', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $payables['cash']['amount']]);

        $head = $this->head($uuid);
        $sales = $this->db->fetchAll('SELECT [state] FROM [economy_sales_registration_sales] WHERE [doc_head] = %i', (int) $head['id']);
        if ($sales === []) {
            $this->markTestSkipped('Prodejka do evidence tržeb nespadá (zdroj dat bez platné registrace).');
        }
        // Tržba čeká na frontu — úhrada na odeslání nečeká (D8).
        $this->assertCount(1, $sales);
    }

    // ── Opakování a souběh ──────────────────────────────────────────────────

    public function testRepeatedPaymentCreatesOneReceiptAndTakesOneNumber(): void
    {
        $uuid = self::UUID . '4';
        $payables = $this->sale($uuid, 2);
        $input = ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $payables['cash']['amount']];
        $before = $this->lastNumber();

        $first = $this->ok('pay', 'POST', $input);
        // Odpověď se ztratila — obrazovka pošle totéž znovu.
        $again = $this->ok('pay', 'POST', $input);

        $this->assertSame('paid', $again['status']);
        $this->assertSame($first, $again, 'tatáž prodejka, nic druhého nevzniklo');
        $this->assertSame(1, $this->headCount($uuid));
        $this->assertSame($before + 1, $this->lastNumber(), 'řada vydala jedno číslo');
    }

    public function testRepeatedPaymentReturnsTheReceiptEvenWhenTheRegisterNoLongerSells(): void
    {
        $uuid = self::UUID . 'e';
        $payables = $this->sale($uuid, 2);
        $input = ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $payables['cash']['amount']];
        // Druhý prodej téže kasy zůstane rozpracovaný.
        $open = self::UUID . 'f';
        $this->sale($open, 2);
        $before = $this->lastNumber();

        $first = $this->ok('pay', 'POST', $input);

        // U44: odpověď se ztratila a kasu mezitím někdo dal do archivu, pak
        // do koše — opakování vrací tutéž prodejku, ne chybu kasy.
        foreach ([[70, 4], [90, 5]] as [$state, $main]) {
            $this->db->execute('UPDATE %n SET [docState] = %i, [docStateMain] = %i WHERE [id] = %i', self::REGISTERS, $state, $main, $this->register);

            $again = $this->ok('pay', 'POST', $input);

            $this->assertSame('paid', $again['status'], 'stav kasy ' . $state);
            $this->assertSame($first, $again, 'stav kasy ' . $state);

            // Rozpracovaný prodej na téže kase zaplatit dál nejde.
            $refused = $this->call('pay', 'POST', ['sale' => $open] + $input);
            $this->assertSame(MiniAppOutcome::INVALID, $refused->status, 'stav kasy ' . $state);
            $this->assertSame('register_unavailable', $refused->details[0]['code']);
        }
        $this->assertSame(1, $this->headCount($uuid));
        $this->assertSame(0, $this->headCount($open));
        $this->assertSame($before + 1, $this->lastNumber(), 'řada vydala jedno číslo');
    }

    public function testReceiptOfThePaidSaleIsServedAsAStructure(): void
    {
        $uuid = self::UUID . 'a';
        $payables = $this->sale($uuid, 2);
        $paid = $this->ok('pay', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $payables['cash']['amount']])['sale']['paid'];

        $modules    = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $registry   = PrintDefinitionLoader::load($this->dsConfig, $modules, 'cs');
        $controller = new PrintsController($registry, PrintRunnerFactory::create($registry, $this->dsConfig, $this->db, $modules));
        // Účtenku čte běžný uživatel — ne jen správce (#222 U45).
        $user   = new AuthContext(true, 2, 'session', 'shpd_st_test');
        $params = ['format' => 'receipt', 'language' => 'cs'];
        $print  = 'docs.cashRegister.receiptPos';

        $response = $controller->run($print, (int) $paid['docId'], $params, $user, $this->tables);
        $this->assertSame(200, $response->getStatus(), json_encode($response->getPayload()) ?: '');
        $data = $response->getPayload()['data'];

        $this->assertSame([$print, (int) $paid['docId'], 'cs'], [$data['printId'], $data['recordId'], $data['language']]);
        $types = array_column($data['elements'], 'type');
        $this->assertSame('cut', end($types));
        $this->assertContains((string) $paid['docNumber'], array_column($data['elements'], 'right'), 'číslo prodejky na účtence');
        $json = (string) json_encode($data['elements'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Číslo dokladu', $json, 'text bez náhrad kódové stránky');

        // Stornovaná prodejka účtenku má, prodejka v koši ne (stavy deklarace tisku).
        $this->db->execute('UPDATE [docs_core_heads] SET [docState] = 30 WHERE [id] = %i', (int) $paid['docId']);
        $cancelled = $controller->run($print, (int) $paid['docId'], $params, $user, $this->tables);
        $this->assertSame(200, $cancelled->getStatus());
        $this->assertSame('STORNO', $cancelled->getPayload()['data']['elements'][0]['text']);

        $this->db->execute('UPDATE [docs_core_heads] SET [docState] = 90 WHERE [id] = %i', (int) $paid['docId']);
        $trashed = $controller->run($print, (int) $paid['docId'], $params, $user, $this->tables);
        $this->assertSame(409, $trashed->getStatus());
        $this->assertSame('PRINT_NOT_AVAILABLE', $trashed->getPayload()['error']['code']);

        $missing = $controller->run($print, 2000000000, $params, $user, $this->tables);
        $this->assertSame(404, $missing->getStatus());
    }

    public function testPaymentThatWaitedForAnotherOneReturnsItsReceipt(): void
    {
        $uuid = self::UUID . '5';
        $payables = $this->sale($uuid, 2);
        $input = ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $payables['cash']['amount']];
        $before = $this->lastNumber();

        // Druhé okno (vlastní spojení) zaplatí ve chvíli, kdy první čeká na zámek prodeje.
        $this->second = new DataSourceConnection($this->dsConfig);
        $other = fn (): array => $this->payment($this->second)->pay($uuid, $this->register, 1, 'cash', $input['amount'], new \DateTimeImmutable());
        $winner = null;
        $documents = new class ($this->documentsOf($this->db), function () use ($other, &$winner): void {
            $winner = $other();
        }) implements SaleDocuments {
            public function __construct(private readonly SaleDocuments $inner, private ?\Closure $whileWaiting) {}

            public function lock(array $instruction): bool
            {
                $hook = $this->whileWaiting;
                $this->whileWaiting = null;
                if ($hook !== null) {
                    $hook();
                }
                return $this->inner->lock($instruction);
            }

            public function unlock(array $instruction): void
            {
                $this->inner->unlock($instruction);
            }

            public function transaction(\Closure $work): mixed
            {
                return $this->inner->transaction($work);
            }

            public function apply(array $instruction): ApplyResult
            {
                return $this->inner->apply($instruction);
            }

            public function head(int $docId): ?array
            {
                return $this->inner->head($docId);
            }
        };

        $loser = $this->payment($this->db, $documents)->pay($uuid, $this->register, 1, 'cash', $input['amount'], new \DateTimeImmutable());

        $this->assertSame('paid', $winner['status'] ?? null);
        $this->assertSame('paid', $loser['status']);
        $this->assertSame($winner['sale'], $loser['sale'], 'obě úhrady vrátily tutéž prodejku');
        $this->assertSame(1, $this->headCount($uuid));
        $this->assertSame($before + 1, $this->lastNumber());
    }

    public function testPaymentOfASaleLockedByAnotherConnectionIsBusy(): void
    {
        $uuid = self::UUID . '6';
        $payables = $this->sale($uuid, 1);

        // Jiné spojení právě tentýž prodej platí (drží zámek původu prodejky):
        // úhrada na něj počká a pak řekne `busy` — nic nezaloží. Čekání zámku
        // applieru je 10 s, proto je test pomalý.
        $this->second = new DataSourceConnection($this->dsConfig);
        $holder = $this->documentsOf($this->second);
        $instruction = ['source' => ['kind' => 'pos', 'ref' => $uuid]];
        $this->assertTrue($holder->lock($instruction));
        try {
            $busy = $this->ok('pay', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $payables['cash']['amount']]);
        } finally {
            $holder->unlock($instruction);
        }

        $this->assertSame(['status' => 'busy'], $busy);
        $this->assertSame(0, $this->headCount($uuid));
        $this->assertSame('open', (string) $this->saleRow($uuid)['state']);

        // Po uvolnění zámku jde zaplatit.
        $paid = $this->ok('pay', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $payables['cash']['amount']]);
        $this->assertSame('paid', $paid['status']);
    }

    // ── Nic nevznikne ───────────────────────────────────────────────────────

    public function testFailureBetweenTheReceiptAndTheCompletionLeavesNothing(): void
    {
        $uuid = self::UUID . '7';
        $payables = $this->sale($uuid, 1);
        $before = $this->lastNumber();

        $documents = new class ($this->documentsOf($this->db)) implements SaleDocuments {
            public int $applied = 0;

            public function __construct(private readonly SaleDocuments $inner) {}

            public function lock(array $instruction): bool
            {
                return $this->inner->lock($instruction);
            }

            public function unlock(array $instruction): void
            {
                $this->inner->unlock($instruction);
            }

            public function transaction(\Closure $work): mixed
            {
                return $this->inner->transaction($work);
            }

            public function apply(array $instruction): ApplyResult
            {
                $result = $this->inner->apply($instruction);
                $this->applied += $result->success ? 1 : 0;
                return $result;
            }

            public function head(int $docId): ?array
            {
                throw new \RuntimeException('spojení spadlo po uložení prodejky');
            }
        };

        try {
            $this->payment($this->db, $documents)->pay($uuid, $this->register, 1, 'cash', $payables['cash']['amount'], new \DateTimeImmutable());
            $this->fail('selhání po uložení prodejky má skončit výjimkou');
        } catch (\RuntimeException $e) {
            $this->assertSame('spojení spadlo po uložení prodejky', $e->getMessage());
        }

        $this->assertSame(1, $documents->applied, 'prodejka se v transakci uložila');
        $this->assertSame(0, $this->headCount($uuid), 'a transakce ji vrátila');
        $this->assertSame($before, $this->lastNumber(), 'číslo z řady se vrátilo s ní');
        $this->assertSame(['open', null], [(string) $this->saleRow($uuid)['state'], $this->saleRow($uuid)['doc']]);

        // Tentýž prodej jde potom zaplatit.
        $paid = $this->ok('pay', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $payables['cash']['amount']]);
        $this->assertSame('paid', $paid['status']);
        $this->assertSame(1, $this->headCount($uuid));
    }

    public function testChangedSaleAndAnotherAmountCreateNothing(): void
    {
        $uuid = self::UUID . '8';
        $payables = $this->sale($uuid, 1);
        $cash = $payables['cash']['amount'];

        // Jiné okno přidalo kus — revize, kterou obsluha platí, už neplatí.
        $this->ok('save', 'POST', [
            'sale' => $uuid, 'register' => $this->register, 'revision' => 1,
            'rows' => [['key' => 'a', 'item' => $this->itemId, 'button' => $this->button, 'quantity' => 2]],
        ]);
        $stale = $this->ok('pay', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $cash]);
        $this->assertSame('conflict', $stale['status']);
        $this->assertSame(2, $stale['sale']['revision']);
        $this->assertSame(91.0, $stale['sale']['payables']['card']['amount']);

        // Správná revize, ale částka, kterou server nepočítá.
        $other = $this->ok('pay', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 2, 'method' => 'card', 'amount' => 90.99]);
        $this->assertSame('conflict', $other['status']);

        $this->assertSame(0, $this->headCount($uuid));
        $this->assertSame('open', (string) $this->saleRow($uuid)['state']);

        $missing = $this->ok('pay', 'POST', ['sale' => self::UUID . 'f', 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => 1]);
        $this->assertSame(['status' => 'missing'], $missing);
    }

    public function testRefusedReceiptLeavesTheSaleInProgress(): void
    {
        $uuid = self::UUID . '9';
        $payables = $this->sale($uuid, 1);
        $input = ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $payables['cash']['amount']];
        $before = $this->lastNumber();

        // Položka mezitím skončila v koši — prodejku s ní vystavit nejde.
        $this->db->execute('UPDATE [economy_items] SET [docState] = 90, [docStateMain] = 5 WHERE [id] = %i', $this->itemId);
        $refused = $this->ok('pay', 'POST', $input);

        $this->assertSame('refused', $refused['status']);
        $this->assertNotSame([], $refused['details']);
        $this->assertSame('rows.0', $refused['details'][0]['field'], 'důvod u řádku prodeje');
        $this->assertNotSame('', $refused['details'][0]['message']);
        $this->assertSame(0, $this->headCount($uuid));
        $this->assertSame($before, $this->lastNumber());
        $this->assertSame('open', (string) $this->saleRow($uuid)['state']);

        if ($this->vatPayer) {
            // Položka bez daňové skupiny by se tiše prodala se základní sazbou (U37).
            $this->db->execute('UPDATE [economy_items] SET [docState] = 40, [docStateMain] = 3, [vat_group] = NULL WHERE [id] = %i', $this->itemId);
            $lost = $this->ok('pay', 'POST', $input);
            $this->assertSame('refused', $lost['status']);
            $this->assertSame(['rows.0', 'item_noVatGroup'], [$lost['details'][0]['field'], $lost['details'][0]['code']]);
            $this->assertSame(0, $this->headCount($uuid));
        }
    }

    public function testTodaySalesListDoneSalesOfTheRegisterWithTheStateOfTheReceipt(): void
    {
        $today = new \DateTimeImmutable('today');
        $noon = $today->setTime(12, 0);
        $list = fn (?\DateTimeImmutable $now = null): array => $this->ok('sales', 'GET', ['register' => (string) $this->register], $now ?? $noon);

        // Tři zaplacené prodeje v daný čas dne; čtvrtý jen rozpracovaný.
        $paid = [];
        foreach (['a' => ['cash', '08:00:00'], 'b' => ['card', '09:30:00'], 'c' => ['cash', '11:15:00']] as $suffix => [$method, $time]) {
            $uuid = self::UUID . $suffix;
            $amount = $this->sale($uuid, 1)[$method]['amount'];
            $at = new \DateTimeImmutable($today->format('Y-m-d') . ' ' . $time);
            $result = $this->ok('pay', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => $method, 'amount' => $amount], $at);
            $this->assertSame('paid', $result['status']);
            $paid[$suffix] = $result['sale']['paid'];
        }
        $this->sale(self::UUID . 'd', 2);

        // Dokončený prodej jiné kasy do seznamu nepatří.
        $other = $this->db->insertRow(self::REGISTERS, [
            'name' => self::PREFIX . ' terasa', 'cash_desk' => $this->cashDesk, 'pay_cash' => 1, 'pay_card' => 0, 'docState' => 40, 'docStateMain' => 3,
        ]);
        $this->db->execute('UPDATE %n SET [register] = %i WHERE [sale_uuid] = %s', SaleStore::TABLE, $other, self::UUID . 'c');

        $data = $list();
        $this->assertSame($today->format('Y-m-d'), $data['date']);
        $this->assertFalse($data['more']);
        $this->assertSame([self::UUID . 'b', self::UUID . 'a'], array_column($data['sales'], 'uuid'), 'nejnovější první, jen tahle kasa a jen dokončené');
        $this->assertSame(['ok', 'ok'], array_column($data['sales'], 'receipt'));
        $this->assertSame(
            [
                'uuid' => self::UUID . 'b', 'completedAt' => $today->format('Y-m-d') . ' 09:30:00', 'docId' => $paid['b']['docId'],
                'docNumber' => $paid['b']['docNumber'], 'amount' => $paid['b']['amount'], 'method' => 'card', 'receipt' => 'ok',
            ],
            $data['sales'][0],
        );
        $this->assertSame([self::UUID . 'c'], array_column($this->ok('sales', 'GET', ['register' => (string) $other], $noon)['sales'], 'uuid'));

        // Storno a koš prodejky: prodej v seznamu zůstává se stavem dokladu (U42).
        $this->db->execute('UPDATE [docs_core_heads] SET [docState] = 30 WHERE [id] = %i', $paid['a']['docId']);
        $this->db->execute('UPDATE [docs_core_heads] SET [docState] = 90 WHERE [id] = %i', $paid['b']['docId']);
        $states = array_column($list()['sales'], 'receipt', 'uuid');
        $this->assertSame([self::UUID . 'b' => 'deleted', self::UUID . 'a' => 'cancelled'], $states);

        // Hranice dne: půlnoc dneška patří dnešku, poslední vteřina včerejška ne.
        $this->db->execute('UPDATE %n SET [completed_at] = %s WHERE [sale_uuid] = %s', SaleStore::TABLE, $today->format('Y-m-d') . ' 00:00:00', self::UUID . 'a');
        $this->db->execute('UPDATE %n SET [completed_at] = %s WHERE [sale_uuid] = %s', SaleStore::TABLE, $today->modify('-1 second')->format('Y-m-d H:i:s'), self::UUID . 'b');
        $this->assertSame([self::UUID . 'a'], array_column($list()['sales'], 'uuid'));
        $this->assertSame([self::UUID . 'a'], array_column($list($today->setTime(23, 59, 59))['sales'], 'uuid'));
        $this->assertSame([self::UUID . 'b'], array_column($list($today->modify('-1 day')->setTime(23, 0))['sales'], 'uuid'), 'včera večer vidí včerejší');
        $this->assertSame([], $list($today->modify('+1 day'))['sales'], 'zítra začíná prázdný den');

        // Čtení — neznámá kasa je 422.
        $refused = $this->call('sales', 'GET', ['register' => '999999999'], $noon);
        $this->assertSame(MiniAppOutcome::INVALID, $refused->status);
        $this->assertSame('register_unavailable', $refused->details[0]['code']);
    }

    public function testPaymentIsAWriteAndChecksItsInput(): void
    {
        $uuid = self::UUID . 'a';
        $payables = $this->sale($uuid, 1);

        $empty = self::UUID . 'b';
        $this->ok('save', 'POST', ['sale' => $empty, 'register' => $this->register, 'revision' => 0, 'rows' => []]);
        $refused = $this->call('pay', 'POST', ['sale' => $empty, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => 0]);
        $this->assertSame(MiniAppOutcome::INVALID, $refused->status);
        $this->assertSame('sale_empty', $refused->details[0]['code']);

        // Kasa kartu přestala přijímat.
        $this->db->execute('UPDATE %n SET [pay_card] = 0 WHERE [id] = %i', self::REGISTERS, $this->register);
        $card = $this->call('pay', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'card', 'amount' => $payables['card']['amount']]);
        $this->assertSame(MiniAppOutcome::INVALID, $card->status);
        $this->assertSame(['method', 'method_unavailable'], [$card->details[0]['field'], $card->details[0]['code']]);

        // Kasa v archivu neprodává.
        $this->db->execute('UPDATE %n SET [docState] = 70, [docStateMain] = 4 WHERE [id] = %i', self::REGISTERS, $this->register);
        $archived = $this->call('pay', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'method' => 'cash', 'amount' => $payables['cash']['amount']]);
        $this->assertSame(MiniAppOutcome::INVALID, $archived->status);
        $this->assertSame('register_unavailable', $archived->details[0]['code']);

        $this->assertSame(0, $this->headCount($uuid));
    }

    // ── Pomocníci ───────────────────────────────────────────────────────────

    /**
     * Prodej s jedním řádkem; vrací částky k úhradě, jak je řekl server.
     *
     * @return array{cash: array<string, mixed>, card: array<string, mixed>}
     */
    private function sale(string $uuid, int $quantity): array
    {
        $saved = $this->ok('save', 'POST', [
            'sale' => $uuid, 'register' => $this->register, 'revision' => 0,
            'rows' => [['key' => 'a', 'item' => $this->itemId, 'button' => $this->button, 'quantity' => $quantity]],
        ]);
        $this->assertSame('saved', $saved['status']);
        return $saved['sale']['payables'];
    }

    private function homeIsCzechCrown(): bool
    {
        return strtolower((string) ((new SettingsStore($this->db))->get('economy.homeCurrency') ?? '')) === 'czk'
            && strtolower((string) $this->dsConfig->getCountry()) === 'cz';
    }

    /** @return array<string, mixed> */
    private function head(string $uuid): array
    {
        $head = $this->db->fetchRow('SELECT * FROM [docs_core_heads] WHERE [source_kind] = %s AND [source_ref] = %s', 'pos', $uuid);
        $this->assertNotNull($head, 'prodejka s původem prodeje');
        return $head;
    }

    private function headCount(string $uuid): int
    {
        return (int) $this->db->fetchSingle('SELECT COUNT(*) FROM [docs_core_heads] WHERE [source_kind] = %s AND [source_ref] = %s', 'pos', $uuid);
    }

    /** Poslední číslo vydané řadou prodejek pokladny testu. */
    private function lastNumber(): int
    {
        return (int) $this->db->fetchSingle('SELECT COALESCE(MAX([last_assigned]), 0) FROM [docs_core_number_counters] WHERE [number_series] = %i', $this->receiptSeries);
    }

    /** @return array<string, mixed> */
    private function saleRow(string $uuid): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [sale_uuid] = %s', SaleStore::TABLE, $uuid);
        $this->assertNotNull($row);
        return $row;
    }

    /**
     * Doklady úhrady nad daným spojením. Druhé spojení má vlastní handlery
     * dokladů — jako druhý požadavek; s handlery prvního spojení by jeho
     * transakce čekala na zámky řádků, které sama drží.
     */
    private function documentsOf(DataSourceConnection $db): ApplierSaleDocuments
    {
        $dibi = $db->getDibiConnection();
        $dispatcher = $db === $this->db ? $this->dispatcher : $this->dispatcherWithoutSending($db);
        return new ApplierSaleDocuments(
            $dibi,
            DocumentApplier::create($dibi, $this->config, $this->dsConfig, $this->documents, $this->tables, $dispatcher),
        );
    }

    private static function modulePaths(): ModulePathResolver
    {
        return new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
    }

    /** Úhrada složená jako v `PosApi`, nad daným spojením a doklady. */
    private function payment(DataSourceConnection $db, ?SaleDocuments $documents = null): SalePayment
    {
        $texts = Texts::of($this->config);
        $currency = (string) ((new SettingsStore($db))->get('economy.homeCurrency') ?? 'czk');
        return new SalePayment(
            new SaleStore($db),
            new Registers($db),
            ButtonAvailability::create($db, $this->config, $this->dsConfig, new SettingsStore($db), date('Y-m-d')),
            Payables::create($db, $this->config, $this->dsConfig, $currency, $texts),
            $documents ?? $this->documentsOf($db),
            $texts,
        );
    }

    /** @param array<string, mixed> $input */
    private function call(string $operation, string $method, array $input, ?\DateTimeImmutable $now = null): MiniAppOutcome
    {
        $registry = MiniAppRegistry::fromConfig($this->config);
        $declaration = $registry->get('pos');
        $this->assertNotNull($declaration, 'miniaplikace pos musí být v kompilované konfiguraci');
        $this->assertSame(PosApi::class, $declaration->api);

        $ctx = new MiniAppContext(
            'pos',
            $this->db,
            $now ?? new \DateTimeImmutable(),
            $this->config,
            $this->dsConfig,
            'cs',
            $this->userId,
            false,
            strlen((string) json_encode($input)),
            $this->documents,
            $this->tables,
            $this->dispatcher,
        );
        return (new MiniAppRunner($registry))->run($declaration, $operation, $method, $input, $ctx);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function ok(string $operation, string $method, array $input, ?\DateTimeImmutable $now = null): array
    {
        $outcome = $this->call($operation, $method, $input, $now);
        $this->assertSame(MiniAppOutcome::OK, $outcome->status, $operation . ': ' . json_encode($outcome->details, JSON_UNESCAPED_UNICODE));
        return $outcome->data;
    }

    /**
     * Skutečné handlery aktivních modulů (účtování, období DPH, …); handler
     * evidence tržeb bez okamžitého odeslání — test nic neposílá ven.
     */
    private function dispatcherWithoutSending(DataSourceConnection $db): DocumentEventDispatcher
    {
        $errors = [];
        $modules = ModuleResolver::resolve(ModuleLoader::loadAllModules(self::modulePaths()), $this->dsConfig->getModules(), $errors);
        $registrations = [];
        foreach ($modules as $module) {
            foreach ($module->documentEventHandlers as $registration) {
                if ($registration['class'] === DocsHeadsSalesHandler::class) {
                    $registration['class'] = NoSendSalesHandler::class;
                    $this->salesRegistration = true;
                }
                $registrations[] = $registration;
            }
        }

        $dibi = $db->getDibiConnection();
        return new DocumentEventDispatcher(
            $registrations,
            $dibi,
            $this->config,
            $this->dsConfig,
            null,
            OpenItemLookupLoader::fromModules($modules, $dibi, $this->config, $this->dsConfig),
            JournalContributorLoader::fromModules($modules, $dibi, $this->config, $this->dsConfig),
        );
    }

    private function purge(): void
    {
        $dibi = $this->db->getDibiConnection();

        $heads = $dibi->fetchPairs('SELECT [id], [id] FROM [docs_core_heads] WHERE [source_kind] = %s AND [source_ref] LIKE %like~', 'pos', self::UUID);
        if ($heads !== []) {
            $perHead = ['economy_accbal_ledger', 'economy_accounting_journal', 'docs_core_vat_recap', 'docs_core_rows'];
            if (isset($this->tables['economy_sales_registration_sales'])) {
                $dibi->query(
                    'DELETE FROM [economy_sales_registration_attempts] WHERE [sale] IN (SELECT [id] FROM [economy_sales_registration_sales] WHERE [doc_head] IN %in)',
                    $heads,
                );
                $perHead[] = 'economy_sales_registration_sales';
            }
            foreach ($perHead as $table) {
                if (isset($this->tables[$table])) {
                    $dibi->query('DELETE FROM %n WHERE [doc_head] IN %in', $table, $heads);
                }
            }
            $dibi->query('DELETE FROM [docs_core_heads] WHERE [id] IN %in', $heads);
        }

        $dibi->query('DELETE FROM %n WHERE [sale_uuid] LIKE %like~', SaleStore::TABLE, self::UUID);
        $registers = $dibi->fetchPairs('SELECT [id], [id] FROM %n WHERE [name] LIKE %like~', self::REGISTERS, self::PREFIX . ' ');
        if ($registers !== []) {
            $dibi->query('DELETE FROM %n WHERE [register] IN %in', SaleStore::TABLE, $registers);
            $groups = $dibi->fetchPairs('SELECT [id], [id] FROM %n WHERE [register] IN %in', self::GROUPS, $registers);
            if ($groups !== []) {
                $dibi->query('DELETE FROM %n WHERE [button_group] IN %in', self::BUTTONS, $groups);
                $dibi->query('DELETE FROM %n WHERE [id] IN %in', self::GROUPS, $groups);
            }
            $dibi->query('DELETE FROM %n WHERE [id] IN %in', self::REGISTERS, $registers);
        }
        $dibi->query('DELETE FROM [economy_items] WHERE [code] LIKE %like~', self::PREFIX . '-');

        $desks = $dibi->fetchPairs('SELECT [id], [id] FROM [economy_codebooks_cash_desks] WHERE [code] = %s', self::PREFIX);
        if ($desks !== []) {
            $series = $dibi->fetchPairs('SELECT [id], [id] FROM [docs_core_number_series] WHERE [cash_desk] IN %in', $desks);
            if ($series !== []) {
                $dibi->query('DELETE FROM [docs_core_number_counters] WHERE [number_series] IN %in', $series);
                $dibi->query('DELETE FROM [docs_core_number_series] WHERE [id] IN %in', $series);
            }
            $dibi->query('DELETE FROM [economy_codebooks_payment_terminals] WHERE [cash_desk] IN %in', $desks);
            $dibi->query('DELETE FROM [economy_codebooks_cash_desks] WHERE [id] IN %in', $desks);
        }
    }
}
