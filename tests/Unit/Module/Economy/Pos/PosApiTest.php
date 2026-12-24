<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\MiniApp\MiniAppContext;
use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Economy\Pos\PosApi;
use Shipard\Module\Economy\Pos\Sale\ItemSearch;
use Shipard\Module\Economy\Pos\Sale\Payables;
use Shipard\Module\Economy\Pos\Sale\RegisterScreen;
use Shipard\Module\Economy\Pos\Sale\SalePayment;
use Shipard\Module\Economy\Pos\Sale\SaleService;
use Shipard\Module\Economy\Pos\Sale\TodaySales;
use Shipard\Module\Economy\Pos\Texts;
use Shipard\Tests\Unit\Module\Economy\Pos\Device\FakeDeviceSettings;
use Shipard\Tests\Unit\Module\Economy\Pos\Sale\FakeRegisters;
use Shipard\Tests\Unit\Module\Economy\Pos\Sale\FakeSaleDocuments;
use Shipard\Tests\Unit\Module\Economy\Pos\Sale\FakeTodaySales;
use Shipard\Tests\Unit\Module\Economy\Pos\Sale\FoundItemSearch;
use Shipard\Tests\Unit\Module\Economy\Pos\Sale\InMemorySaleStore;

/**
 * Operace miniaplikace `pos` (#222 D6): třída jen rozděluje operace a čte
 * tvar vstupu — id z adresy i z těla, UUID, revize, velikost těla — a čas
 * i uživatele bere z kontextu.
 */
class PosApiTest extends TestCase
{
    use PosTestSupport;

    private const string UUID = '11111111-2222-4333-8444-555555555555';
    public const string DEVICE = '0b9f6c1e-52a4-4f0e-9a43-6f2d1c7e8a10';

    private InMemorySaleStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemorySaleStore();
    }

    private function api(): PosApi
    {
        $store = $this->store;
        $registers = new FakeRegisters(
            registers: [1 => ['name' => 'Bar'], 2 => ['name' => 'Terasa']],
            groups: [['id' => 100, 'register' => 1, 'name' => 'Nápoje']],
            buttons: [['id' => 1, 'button_group' => 100, 'item' => 10, 'label' => '', 'color' => 'gray', 'ask' => 'none']],
        );
        $availability = $this->availability([10 => self::item()]);
        $texts = Texts::of($this->posConfig());

        return new class($store, $registers, $availability, $texts, $this->payables()) extends PosApi {
            public function __construct(
                private readonly InMemorySaleStore $store,
                private readonly FakeRegisters $registers,
                private readonly FakeButtonAvailability $fakeAvailability,
                private readonly Texts $texts,
                private readonly Payables $fakePayables,
                /** @var list<FoundItemSearch> */
                public array $searches = [],
                public ?FakeSaleDocuments $documents = null,
                public ?FakeTodaySales $today = null,
            ) {}

            protected function todaySales(MiniAppContext $ctx): TodaySales
            {
                return $this->today ??= new FakeTodaySales($this->registers, $this->texts);
            }

            protected function screen(MiniAppContext $ctx): RegisterScreen
            {
                return new RegisterScreen(
                    $this->registers,
                    $this->store,
                    $this->fakeAvailability,
                    $this->texts,
                    $this->fakePayables,
                    new FakeDeviceSettings([PosApiTest::DEVICE => ['pos_register' => 2]]),
                );
            }

            protected function sales(MiniAppContext $ctx): SaleService
            {
                return new SaleService($this->store, $this->registers, $this->fakeAvailability, $this->texts, $this->fakePayables);
            }

            protected function payment(MiniAppContext $ctx): SalePayment
            {
                return new SalePayment(
                    $this->store,
                    $this->registers,
                    $this->fakeAvailability,
                    $this->fakePayables,
                    $this->documents ??= new FakeSaleDocuments($this->store),
                    $this->texts,
                );
            }

            protected function search(MiniAppContext $ctx): ItemSearch
            {
                $search = new FoundItemSearch(null, $this->registers, $this->fakeAvailability, $this->texts);
                $search->found = [10];
                $this->searches[] = $search;
                return $search;
            }

            protected function currency(MiniAppContext $ctx): string
            {
                return 'CZK';
            }
        };
    }

    private function context(int $bodyLength = 0, ?int $userId = 7, string $now = '2026-12-24 23:30:00', bool $configured = true): MiniAppContext
    {
        return new MiniAppContext(
            'pos',
            $this->createStub(DataSourceConnection::class),
            new \DateTimeImmutable($now, new \DateTimeZone('Europe/Prague')),
            config: $configured ? $this->posConfig() : null,
            userId: $userId,
            bodyLength: $bodyLength,
        );
    }

    /** @param array<string, mixed> $input */
    private function refused(string $operation, array $input, int $bodyLength = 0): MiniAppInputException
    {
        try {
            $this->api()->run($operation, $input, $this->context($bodyLength));
        } catch (MiniAppInputException $e) {
            return $e;
        }
        $this->fail("operace {$operation} měla vstup odmítnout");
    }

    public function testRegistersListsRegistersToChooseFrom(): void
    {
        $data = $this->api()->run('registers', [], $this->context());

        $this->assertSame(['Bar', 'Terasa'], array_column($data['registers'], 'name'));
        $this->assertNull($data['fixed']);
    }

    public function testRegistersTakesTheDeviceFromTheQueryStringAsAHint(): void
    {
        $fixed = $this->api()->run('registers', ['deviceId' => self::DEVICE], $this->context());
        $this->assertSame(['Terasa'], array_column($fixed['registers'], 'name'));
        $this->assertSame(2, $fixed['fixed']);

        // Špatně zapsané zařízení není chyba vstupu — nabídka je jako bez něj.
        $plain = $this->api()->run('registers', ['deviceId' => 'kasa-1'], $this->context());
        $this->assertSame(['Bar', 'Terasa'], array_column($plain['registers'], 'name'));
        $this->assertNull($plain['fixed']);
    }

    public function testOpenReadsIdsFromTheQueryStringAndTakesTodayFromTheContext(): void
    {
        $this->store->put(self::UUID, 1, [], 3);

        // GET: všechno jsou řetězce; UUID velkými písmeny je totéž UUID.
        $data = $this->api()->run('open', ['register' => '1', 'sale' => strtoupper(self::UUID)], $this->context());

        $this->assertSame('Bar', $data['register']['name']);
        $this->assertSame('2026-12-24', $data['today'], 'dnešek zdroje dat, ne hodiny procesu');
        $this->assertSame('CZK', $data['currency']);
        $this->assertSame(3, $data['sale']['revision']);
        $this->assertSame([100.0, 200.0, 500.0, 1000.0, 2000.0, 5000.0], $data['quickCash'], 'bankovky měny kasy z konfigurace');

        $this->assertNull($this->api()->run('open', ['register' => 1], $this->context())['sale']);
        $this->assertNull($this->api()->run('open', ['register' => 1, 'sale' => ''], $this->context())['sale']);
    }

    public function testSaveAndCancelUseTheUserAndTimeOfTheContext(): void
    {
        $api = $this->api();
        $saved = $api->run('save', [
            'sale' => self::UUID, 'register' => 1, 'revision' => 0,
            'rows' => [['key' => 'a', 'item' => 10, 'button' => 1, 'quantity' => 2]],
        ], $this->context(bodyLength: 120));

        $this->assertSame('saved', $saved['status']);
        $this->assertSame(90.0, $saved['sale']['total']);
        $this->assertSame(90.0, $saved['sale']['payables']['cash']['amount']);
        $this->assertSame(7, $this->store->sales[self::UUID]['user']);
        $this->assertSame('2026-12-24 23:30:00', $this->store->sales[self::UUID]['updated']);

        $this->assertSame(['status' => 'cancelled'], $api->run('cancel', ['sale' => self::UUID, 'register' => 1], $this->context()));
        $this->assertSame([], $this->store->sales);
    }

    public function testInputShapeIsChecked(): void
    {
        $valid = ['sale' => self::UUID, 'register' => 1, 'revision' => 0, 'rows' => []];

        foreach ([
            'register' => [null, 0, -1, 'abc', '1.5', 1.0, true, []],
            'sale'     => [null, '', 'abc', '11111111-2222-4333-8444-55555555555', self::UUID . "\n", 5, []],
            'revision' => [null, -1, '0', 1.5, true],
        ] as $field => $values) {
            foreach ($values as $value) {
                $e = $this->refused('save', [$field => $value] + $valid);
                $this->assertSame($field, $e->details[0]['field'], var_export($value, true));
                $this->assertSame('invalid', $e->details[0]['code']);
            }
        }
        $this->assertSame('rows', $this->refused('save', ['rows' => 'x'] + $valid)->details[0]['field']);
        $this->assertSame('register', $this->refused('open', ['sale' => self::UUID])->details[0]['field']);
        $this->assertSame('sale', $this->refused('open', ['register' => '1', 'sale' => 'x'])->details[0]['field']);
        $this->assertSame('sale', $this->refused('cancel', ['register' => 1])->details[0]['field']);
        $this->assertSame([], $this->store->sales);
    }

    public function testSearchReadsTheRegisterTextAndExactFlagFromTheQueryString(): void
    {
        $api = $this->api();

        $data = $api->run('search', ['register' => '1', 'q' => ' káv '], $this->context());
        $this->assertSame(['Káva'], array_column($data['items'], 'name'));
        $this->assertFalse($data['more']);

        foreach (['1' => true, 'true' => true, '0' => false, 'false' => false, '' => false] as $flag => $exact) {
            $api->run('search', ['register' => '1', 'q' => 'KAVA', 'exact' => (string) $flag], $this->context());
            $this->assertSame($exact, end($api->searches)->asked[0]['exact'], var_export($flag, true));
        }
        $this->assertSame('káv', $api->searches[0]->asked[0]['text']);
        $this->assertFalse($api->searches[0]->asked[0]['exact'], 'bez parametru hledá text');

        $this->assertSame('exact', $this->refused('search', ['register' => '1', 'q' => 'ka', 'exact' => 'yes'])->details[0]['field']);
        $this->assertSame('register', $this->refused('search', ['q' => 'ka'])->details[0]['field']);
        $this->assertSame('q', $this->refused('search', ['register' => '1'])->details[0]['field']);
    }

    public function testSalesListsTodayOfTheContextForTheRegister(): void
    {
        $api = $this->api();

        $data = $api->run('sales', ['register' => '2'], $this->context(now: '2026-12-24 23:30:00'));

        $this->assertSame(['date' => '2026-12-24', 'sales' => [], 'more' => false], $data);
        $this->assertSame(
            ['register' => 2, 'from' => '2026-12-24 00:00:00', 'to' => '2026-12-25 00:00:00'],
            array_diff_key($api->today->asked[0], ['limit' => true]),
        );
        $this->assertSame('GET', $api->operations()['sales'], 'jen čte — jde i ve zdroji dat jen ke čtení');
        $this->assertSame('register', $this->refused('sales', [])->details[0]['field']);
        $this->assertSame('register_unavailable', $this->refused('sales', ['register' => '99'])->details[0]['code']);
    }

    public function testPayTakesTheTimeOfTheContextAndReturnsTheReceipt(): void
    {
        $api = $this->api();
        $api->run('save', [
            'sale' => self::UUID, 'register' => 1, 'revision' => 0,
            'rows' => [['key' => 'a', 'item' => 10, 'button' => 1, 'quantity' => 2]],
        ], $this->context(bodyLength: 120));

        $paid = $api->run(
            'pay',
            ['sale' => strtoupper(self::UUID), 'register' => 1, 'revision' => 1, 'method' => 'cash', 'amount' => 90],
            $this->context(bodyLength: 120),
        );

        $this->assertSame('paid', $paid['status']);
        $this->assertSame('2026-12-24 23:30:00', $paid['sale']['paid']['completedAt']);
        $this->assertSame(['issueDate' => '2026-12-24'], $api->documents->applied[0]['dates'], 'dnešek zdroje dat, ne hodiny procesu');

        // Dokončený prodej už uložit ani zrušit nejde; otevře se s výsledkem.
        $this->assertSame(['status' => 'done'], $api->run('cancel', ['sale' => self::UUID, 'register' => 1], $this->context()));
        $opened = $api->run('open', ['register' => '1', 'sale' => self::UUID], $this->context());
        $this->assertSame($paid['sale'], $opened['sale']);
    }

    public function testPayReadsTheShapeOfThePayment(): void
    {
        $valid = ['sale' => self::UUID, 'register' => 1, 'revision' => 1, 'method' => 'cash', 'amount' => 90];

        foreach ([
            'method'   => [null, '', 'cheque', 'CASH', 0, []],
            'amount'   => [null, '90', -1, 90.005, NAN, INF, true, []],
            'sale'     => [null, 'abc'],
            'register' => [null, 0],
            'revision' => [null, -1, '1'],
        ] as $field => $values) {
            foreach ($values as $value) {
                $e = $this->refused('pay', [$field => $value] + $valid);
                $this->assertSame($field, $e->details[0]['field'], var_export($value, true));
                $this->assertSame('invalid', $e->details[0]['code']);
            }
        }
    }

    public function testPayWithoutDocumentServicesFailsLoudly(): void
    {
        // Bez registru dokumentů a dispečera by prodejka vznikla nezaúčtovaná
        // a mimo evidenci tržeb — runner z výjimky udělá 500, ne tichý zápis.
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('document registry');
        (new PosApi())->run(
            'pay',
            ['sale' => self::UUID, 'register' => 1, 'revision' => 1, 'method' => 'cash', 'amount' => 90],
            $this->context(),
        );
    }

    public function testWriteWithATooLargeBodyIsRefusedBeforeAnythingElse(): void
    {
        foreach (['save', 'cancel', 'pay'] as $operation) {
            $e = $this->refused($operation, [], PosApi::MAX_BODY_BYTES + 1);
            $this->assertSame('_form', $e->details[0]['field']);
            $this->assertSame('too_large', $e->details[0]['code']);
        }

        $ok = $this->api()->run('save', ['sale' => self::UUID, 'register' => 1, 'revision' => 0, 'rows' => []], $this->context(PosApi::MAX_BODY_BYTES));
        $this->assertSame('saved', $ok['status']);
    }

    public function testApiWithoutConfigurationFailsLoudly(): void
    {
        // Skutečná třída bez přepsaných služeb: bez kompilované konfigurace
        // neumí říct, co jde prodat — runner z toho udělá 500, ne tichý prodej.
        $this->expectException(\LogicException::class);
        (new PosApi())->run('open', ['register' => '1'], $this->context(configured: false));
    }
}
