<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Pos;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\MiniApp\MiniAppContext;
use Shipard\Core\MiniApp\MiniAppOutcome;
use Shipard\Core\MiniApp\MiniAppRegistry;
use Shipard\Core\MiniApp\MiniAppRunner;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Economy\Pos\Command\PosSalesPruneCommand;
use Shipard\Module\Economy\Pos\Sale\SaleStore;
use Shipard\Tests\Integration\IntegrationTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Prodej kasy nad skutečným zdrojem dat se zapnutým doplňkem (#222 D6,
 * U13–U18): operace miniaplikace `pos` přes runner jádra — otevření kasy,
 * uložení s revizí, souběh dvou oken nad jedním prodejem, cizí kasa,
 * zrušení, hledání položek textem i přesnou shodou (U25, U26) a denní
 * úklid.
 */
class SalesTest extends IntegrationTestCase
{
    private const PREFIX = 'IT-POSS';
    private const REGISTERS = 'economy_pos_registers';
    private const GROUPS = 'economy_pos_groups';
    private const BUTTONS = 'economy_pos_buttons';
    private const UUID = 'aaaaaaaa-0000-4000-8000-00000000000';

    private ConfigRuntime $config;
    private int $cashDesk;
    private int $itemId;
    private int $freeItemId;
    private int $archivedItemId;
    private int $register;
    private int $otherRegister;
    private int $button;
    private float $price;

    protected function setUp(): void
    {
        parent::setUp();

        if (!isset($this->tables[SaleStore::TABLE])) {
            $this->markTestSkipped('Zdroj dat nemá zapnutý doplněk economy.pos s tabulkou prodejů.');
        }
        if (!$this->dsConfig->isFree()) {
            $this->markTestSkipped('Test zapisuje a maže kasy a prodeje — jen nad zdrojem dat s třídou `free`.');
        }
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');

        $homeCurrency = (string) ((new SettingsStore($this->db))->get('economy.homeCurrency') ?? 'czk');
        $cashDesk = $this->db->fetchSingle(
            'SELECT [id] FROM [economy_codebooks_cash_desks] WHERE [docState] = 40 AND LOWER([currency]) = %s ORDER BY [id] LIMIT 1',
            strtolower($homeCurrency),
        );
        $template = $this->db->fetchRow('SELECT [item_kind], [unit] FROM [economy_items] WHERE [docState] = 40 ORDER BY [id] LIMIT 1');
        $group = $this->db->fetchSingle('SELECT [id] FROM [economy_items_vat_groups] WHERE [system_code] = %s', 'standard');
        if ($cashDesk === null || $template === null || $group === null) {
            $this->markTestSkipped('Zdroj dat nemá pokladnu v domácí měně, položku V pořádku a základní daňovou skupinu.');
        }
        $this->cashDesk = (int) $cashDesk;

        $this->purge();

        $item = fn (string $code, ?int $price, int $docState, int $main): int => $this->db->insertRow('economy_items', [
            'code' => self::PREFIX . '-' . $code, 'name' => self::PREFIX . ' ' . $code, 'item_kind' => (int) $template['item_kind'],
            'item_type' => 0, 'unit' => (int) $template['unit'], 'vat_group' => (int) $group,
            'sales_price_with_vat' => $price, 'docState' => $docState, 'docStateMain' => $main,
        ]);
        $this->itemId = $item('káva', 45, 40, 3);
        $this->freeItemId = $item('různé', null, 40, 3);
        $this->archivedItemId = $item('staré', 10, 70, 4);

        $this->register = $this->registerRow('bar', 40);
        $this->otherRegister = $this->registerRow('terasa', 80);
        $groupId = $this->db->insertRow(self::GROUPS, ['register' => $this->register, 'name' => 'Nápoje', 'order_pos' => 1]);
        $this->button = $this->buttonRow($groupId, $this->itemId, 'Espresso', 'none', 1);
        $this->buttonRow($groupId, $this->freeItemId, '', 'price', 2);
        $this->buttonRow($groupId, $this->archivedItemId, '', 'none', 3);

        $opened = $this->ok('open', 'GET', ['register' => (string) $this->register]);
        $buttons = $opened['groups'][0]['buttons'] ?? [];
        if (($buttons[0]['item'] ?? null) !== $this->itemId) {
            $this->markTestSkipped('Položku testu tu prodat nejde (zdroj dat bez sazby DPH k dnešku).');
        }
        // Plátce prodává za cenu s DPH, neplátce za jedinou cenu položky — obojí 45.
        $this->price = (float) $buttons[0]['price'];
    }

    protected function onTearDown(): void
    {
        if (isset($this->tables[SaleStore::TABLE]) && $this->dsConfig->isFree()) {
            $this->purge();
        }
    }

    public function testOpenSendsSellableButtonsWithTodayPrices(): void
    {
        $opened = $this->ok('open', 'GET', ['register' => (string) $this->register]);

        $this->assertSame(self::PREFIX . ' bar', $opened['register']['name']);
        $this->assertSame(date('Y-m-d'), $opened['today']);
        $this->assertNull($opened['sale']);
        $this->assertNotSame([], $opened['quickCash'], 'domácí měna zdroje dat má rychlé bankovky');
        $this->assertContains($opened['register']['receiptPrint'], ['always', 'onRequest']);
        $this->assertSame(80, $opened['register']['receiptWidth'], 'nová kasa má účtenku 80 mm');
        $this->assertSame(['Nápoje'], array_column($opened['groups'], 'name'));
        // Tlačítko s položkou v archivu se neposílá (U9); jednotku dává položka.
        $this->assertSame(
            [['Espresso', 'none', 45.0], [self::PREFIX . ' různé', 'price', null]],
            array_map(static fn (array $b): array => [$b['text'], $b['ask'], $b['price']], $opened['groups'][0]['buttons']),
        );
        $this->assertNotSame('', $opened['groups'][0]['buttons'][0]['unit']);

        $registers = $this->ok('registers', 'GET', []);
        $ours = array_values(array_filter(
            $registers['registers'],
            static fn (array $r): bool => str_starts_with($r['name'], self::PREFIX . ' '),
        ));
        $this->assertSame([self::PREFIX . ' bar', self::PREFIX . ' terasa'], array_column($ours, 'name'));
        $this->assertNotSame('', $ours[0]['cashDesk']);
    }

    public function testSaleIsCreatedByTheFirstSaveAndGrowsByRevisions(): void
    {
        $uuid = self::UUID . '1';
        $this->assertNull($this->row($uuid), 'otevření kasy prodej nezakládá');

        $first = $this->ok('save', 'POST', [
            'sale' => $uuid, 'register' => $this->register, 'revision' => 0,
            'rows' => [['key' => 'a', 'item' => $this->itemId, 'button' => $this->button, 'quantity' => 2]],
        ]);
        $this->assertSame('saved', $first['status']);
        $this->assertSame(1, $first['sale']['revision']);
        // Částku k úhradě dává server podle pravidel dokladu (U30): 2 × 45 hotově i kartou.
        $this->assertTrue($first['sale']['payables']['cash']['enabled']);
        $this->assertSame(90.0, $first['sale']['payables']['cash']['amount']);
        $this->assertSame(90.0, $first['sale']['payables']['card']['amount']);
        $this->assertSame(90.0, $first['sale']['total']);
        $this->assertSame('Espresso', $first['sale']['rows'][0]['text']);

        $second = $this->ok('save', 'POST', [
            'sale' => $uuid, 'register' => $this->register, 'revision' => 1,
            'rows' => [
                ['key' => 'a', 'item' => $this->itemId, 'quantity' => 3],
                ['key' => 'b', 'item' => $this->freeItemId, 'quantity' => 0.5, 'price' => 99.9],
            ],
        ]);
        $this->assertSame('saved', $second['status']);
        $this->assertSame(2, $second['sale']['revision']);
        $this->assertSame(184.95, $second['sale']['total']);

        $row = $this->row($uuid);
        $this->assertSame($this->register, (int) $row['register']);
        $this->assertSame('open', $row['state']);
        $this->assertSame(2, (int) $row['revision']);
        $this->assertSame(184.95, (float) $row['total']);
        $this->assertSame(17, (int) $row['created_by']);
        $this->assertSame(1, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [sale_uuid] = %s', SaleStore::TABLE, $uuid));

        // Obnovení stránky: prohlížeč zná jen UUID a dostane potvrzený stav.
        $reopened = $this->ok('open', 'GET', ['register' => (string) $this->register, 'sale' => $uuid]);
        $this->assertSame($second['sale'], $reopened['sale']);
        $this->assertSame('operator', $reopened['sale']['rows'][1]['priceSource']);
    }

    public function testKnownRowKeepsThePriceAfterTheItemChanges(): void
    {
        $uuid = self::UUID . '2';
        $this->ok('save', 'POST', [
            'sale' => $uuid, 'register' => $this->register, 'revision' => 0,
            'rows' => [['key' => 'a', 'item' => $this->itemId, 'button' => $this->button, 'quantity' => 1]],
        ]);
        // Položka zdraží a pak skončí v archivu — rozpracovaný prodej to nezmění (U16, D7).
        $this->db->execute('UPDATE [economy_items] SET [sales_price_with_vat] = 60, [docState] = 70, [docStateMain] = 4 WHERE [id] = %i', $this->itemId);

        $saved = $this->ok('save', 'POST', [
            'sale' => $uuid, 'register' => $this->register, 'revision' => 1,
            'rows' => [['key' => 'a', 'item' => $this->itemId, 'quantity' => 4]],
        ]);
        $this->assertSame('saved', $saved['status']);
        $this->assertSame($this->price, $saved['sale']['rows'][0]['unitPrice']);
        $this->assertSame(180.0, $saved['sale']['total']);

        // Nový řádek s toutéž položkou už ne.
        $refused = $this->call('save', 'POST', [
            'sale' => $uuid, 'register' => $this->register, 'revision' => 2,
            'rows' => [['key' => 'a', 'item' => $this->itemId, 'quantity' => 4], ['key' => 'b', 'item' => $this->itemId, 'quantity' => 1]],
        ]);
        $this->assertSame(MiniAppOutcome::INVALID, $refused->status);
        $this->assertSame('rows.1.item', $refused->details[0]['field']);
        $this->assertSame(2, (int) $this->row($uuid)['revision']);
    }

    public function testSecondWindowWithAStaleRevisionGetsTheServerState(): void
    {
        $uuid = self::UUID . '3';
        $rows = static fn (int $itemId, float $quantity): array => [['key' => 'a', 'item' => $itemId, 'quantity' => $quantity]];
        $this->ok('save', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 0, 'rows' => $rows($this->itemId, 1)]);
        $this->ok('save', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'rows' => $rows($this->itemId, 5)]);

        $stale = $this->ok('save', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'rows' => $rows($this->itemId, 2)]);
        $this->assertSame('conflict', $stale['status']);
        $this->assertSame(2, $stale['sale']['revision']);
        $this->assertSame(5.0, $stale['sale']['rows'][0]['quantity']);
        $this->assertSame(225.0, (float) $this->row($uuid)['total'], 'prohrané uložení nic nepřepsalo');

        // Totéž odeslané podruhé (ztracená odpověď) je uloženo, ne konflikt.
        $repeat = $this->ok('save', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'rows' => $rows($this->itemId, 5)]);
        $this->assertSame('saved', $repeat['status']);
        $this->assertSame(2, $repeat['sale']['revision']);

        // Podmíněný UPDATE: nad starou revizí nezapíše nic, nad platnou jednou.
        $store = new SaleStore($this->db);
        $now = new \DateTimeImmutable();
        $this->assertFalse($store->update($uuid, 1, [], 0.0, $now));
        $this->assertTrue($store->update($uuid, 2, [], 0.0, $now));
        $this->assertFalse($store->update($uuid, 2, [], 0.0, $now));
        // Souběžné první uložení dvou oken: druhý INSERT téhož UUID neprojde.
        $this->assertFalse($store->insert($uuid, $this->register, null, [], 0.0, $now));
        // Sloupec je `utf8mb4_bin` — totéž UUID velkými písmeny je jiný prodej,
        // proto ho API před hledáním převádí na malá.
        $this->assertTrue($store->insert(strtoupper($uuid), $this->register, null, [], 0.0, $now));
        $this->db->execute('DELETE FROM %n WHERE [sale_uuid] = %s', SaleStore::TABLE, strtoupper($uuid));
    }

    public function testSaleBelongsToItsRegisterAndFinishedSaleIsClosed(): void
    {
        $uuid = self::UUID . '4';
        $this->ok('save', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 0, 'rows' => []]);

        foreach (['save' => ['revision' => 1, 'rows' => []], 'cancel' => []] as $operation => $extra) {
            $foreign = $this->call($operation, 'POST', ['sale' => $uuid, 'register' => $this->otherRegister] + $extra);
            $this->assertSame(MiniAppOutcome::INVALID, $foreign->status, $operation);
            $this->assertSame('sale_register_mismatch', $foreign->details[0]['code']);
        }
        $this->assertNull($this->ok('open', 'GET', ['register' => (string) $this->otherRegister, 'sale' => $uuid])['sale']);

        $this->db->execute('UPDATE %n SET [state] = %s WHERE [sale_uuid] = %s', SaleStore::TABLE, 'done', $uuid);
        $this->assertSame(['status' => 'done'], $this->ok('save', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'rows' => []]));
        $this->assertSame(['status' => 'done'], $this->ok('cancel', 'POST', ['sale' => $uuid, 'register' => $this->register]));
        // Dokončený prodej se otevře bez řádků, s výsledkem úhrady (tady bez prodejky — stav nastavil test).
        $this->assertSame(
            ['uuid' => $uuid, 'state' => 'done', 'paid' => ['docId' => null, 'docNumber' => null, 'method' => null, 'amount' => null, 'completedAt' => null]],
            $this->ok('open', 'GET', ['register' => (string) $this->register, 'sale' => $uuid])['sale'],
        );
        $this->assertNotNull($this->row($uuid));
    }

    public function testCancelRemovesTheSaleAndALaterSaveDoesNotBringItBack(): void
    {
        $uuid = self::UUID . '5';
        $this->ok('save', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 0, 'rows' => []]);

        $this->assertSame(['status' => 'cancelled'], $this->ok('cancel', 'POST', ['sale' => $uuid, 'register' => $this->register]));
        $this->assertNull($this->row($uuid));
        $this->assertSame(['status' => 'cancelled'], $this->ok('cancel', 'POST', ['sale' => $uuid, 'register' => $this->register]));

        // Druhé okno, které prodej ještě drží, ho uložením neobnoví.
        $this->assertSame(['status' => 'missing'], $this->ok('save', 'POST', ['sale' => $uuid, 'register' => $this->register, 'revision' => 1, 'rows' => []]));
        $this->assertNull($this->row($uuid));
    }

    public function testRegisterInDraftDoesNotOpenAndWriteNeedsPost(): void
    {
        $draft = $this->registerRow('koncept', 10);

        $refused = $this->call('open', 'GET', ['register' => (string) $draft]);
        $this->assertSame(MiniAppOutcome::INVALID, $refused->status);
        $this->assertSame('register_unavailable', $refused->details[0]['code']);

        // Zápis přes GET router ani runner nepustí — ve zdroji dat jen ke čtení
        // ho tak odmítne už ReadOnlyPolicy.
        $this->assertSame(MiniAppOutcome::METHOD_NOT_ALLOWED, $this->call('save', 'GET', [])->status);
        $this->assertSame(MiniAppOutcome::METHOD_NOT_ALLOWED, $this->call('cancel', 'GET', [])->status);
    }

    public function testSearchFindsItemsByNameCodeSkuAndEanWithoutAccountingOnes(): void
    {
        $ean = '8590000' . random_int(100000, 999999);
        $this->db->execute('UPDATE [economy_items] SET [ean] = %s, [sku] = %s WHERE [id] = %i', $ean, self::PREFIX . '-SKU-1', $this->itemId);
        $template = $this->db->fetchRow('SELECT [item_kind], [unit], [vat_group] FROM [economy_items] WHERE [id] = %i', $this->itemId);
        $extra = fn (string $code, array $columns): int => $this->db->insertRow('economy_items', $columns + [
            'code' => self::PREFIX . '-' . $code, 'name' => self::PREFIX . ' ' . $code, 'item_kind' => (int) $template['item_kind'],
            'item_type' => 0, 'unit' => (int) $template['unit'], 'vat_group' => (int) $template['vat_group'],
            'sales_price_with_vat' => 20, 'docState' => 40, 'docStateMain' => 3,
        ]);
        $accounting = $extra('účetní', ['item_type' => 2, 'ean' => $ean]);
        $trashed = $extra('smazané', ['docState' => 90, 'docStateMain' => 5, 'ean' => $ean]);
        $noGroup = $extra('bez skupiny', ['vat_group' => null]);

        $search = fn (string $q, bool $exact = false): array => $this->ok(
            'search',
            'GET',
            ['register' => (string) $this->register, 'q' => $q] + ($exact ? ['exact' => '1'] : []),
        );
        $ids = static fn (array $result): array => array_column($result['items'], 'id');

        // Text: název bez diakritiky a velikosti písmen, živé položky bez účetních a bez archivu.
        $byName = $search('it-poss KAVA');
        $this->assertSame([$this->itemId], $ids($byName));
        $this->assertSame(
            ['code' => self::PREFIX . '-káva', 'name' => self::PREFIX . ' káva', 'price' => $this->price, 'available' => true, 'reason' => null],
            array_intersect_key($byName['items'][0], array_flip(['code', 'name', 'price', 'available', 'reason'])),
        );
        $this->assertNotSame('', $byName['items'][0]['unit']);

        $all = $ids($search(self::PREFIX));
        $this->assertContains($this->itemId, $all);
        $this->assertContains($this->freeItemId, $all, 'položka bez ceny jde prodat — cenu zadá obsluha');
        $this->assertNotContains($this->archivedItemId, $all, 'text hledá jen mezi živými položkami');
        $this->assertNotContains($accounting, $all);
        $this->assertNotContains($trashed, $all);

        $this->assertSame([$this->itemId], $ids($search('poss-sku')), 'část SKU');
        $this->assertSame([$this->itemId], $ids($search(substr($ean, 3))), 'část EAN');
        $this->assertSame([], $search(self::PREFIX . ' neexistuje')['items']);

        // Přesná shoda čtečky: EAN, kód i SKU; účetní položka a koš se nenajdou nikdy.
        foreach ([$ean, self::PREFIX . '-káva', strtolower(self::PREFIX) . '-sku-1'] as $code) {
            $this->assertSame([$this->itemId], $ids($search($code, true)), $code);
        }
        $this->assertSame([], $search(substr($ean, 0, 8), true)['items'], 'přesná shoda nehledá část kódu');

        // Položka v archivu se čtečkou najde — s důvodem, proč ji prodat nejde.
        $archived = $search(self::PREFIX . '-staré', true)['items'];
        $this->assertSame([[$this->archivedItemId, false, 'položka je v archivu']], array_map(
            static fn (array $i): array => [$i['id'], $i['available'], $i['reason']],
            $archived,
        ));

        // Víc položek se stejným EAN: všechny, živé před archivem.
        $this->db->execute('UPDATE [economy_items] SET [ean] = %s WHERE [id] IN %in', $ean, [$this->freeItemId, $this->archivedItemId]);
        $same = $search($ean, true)['items'];
        $this->assertEqualsCanonicalizing([$this->itemId, $this->freeItemId, $this->archivedItemId], array_column($same, 'id'));
        $this->assertSame($this->archivedItemId, end($same)['id']);

        // Neprodejná živá položka: v textu je, ale s důvodem (jen plátce řeší skupinu).
        $found = $search(self::PREFIX . ' bez skupiny')['items'];
        $this->assertSame([$noGroup], array_column($found, 'id'));
        if ($this->ok('open', 'GET', ['register' => (string) $this->register])['vatPayer']) {
            $this->assertFalse($found[0]['available']);
            $this->assertSame('bez daňové skupiny', $found[0]['reason']);
        }
    }

    public function testRegisterWithoutSearchNeitherSearchesNorTakesRowsWithoutAButton(): void
    {
        $this->db->execute('UPDATE %n SET [allow_item_search] = 0 WHERE [id] = %i', self::REGISTERS, $this->register);

        $refused = $this->call('search', 'GET', ['register' => (string) $this->register, 'q' => self::PREFIX]);
        $this->assertSame(MiniAppOutcome::INVALID, $refused->status);
        $this->assertSame('search_disabled', $refused->details[0]['code']);
        $this->assertFalse($this->ok('open', 'GET', ['register' => (string) $this->register])['register']['allowItemSearch']);

        $uuid = self::UUID . '9';
        $saved = $this->ok('save', 'POST', [
            'sale' => $uuid, 'register' => $this->register, 'revision' => 0,
            'rows' => [['key' => 'a', 'item' => $this->itemId, 'button' => $this->button, 'quantity' => 1]],
        ]);
        $this->assertSame('saved', $saved['status']);

        $withoutButton = $this->call('save', 'POST', [
            'sale' => $uuid, 'register' => $this->register, 'revision' => 1,
            'rows' => [['key' => 'a', 'item' => $this->itemId, 'quantity' => 1], ['key' => 'b', 'item' => $this->itemId, 'quantity' => 1]],
        ]);
        $this->assertSame(MiniAppOutcome::INVALID, $withoutButton->status);
        $this->assertSame(['rows.1.button', 'button_required'], [$withoutButton->details[0]['field'], $withoutButton->details[0]['code']]);
    }

    public function testPruneRemovesOnlyOldSalesInProgress(): void
    {
        $now = new \DateTimeImmutable();
        $store = new SaleStore($this->db);
        foreach (['6' => ['-8 days', 'open'], '7' => ['-6 days', 'open'], '8' => ['-30 days', 'done']] as $suffix => [$age, $state]) {
            $this->assertTrue($store->insert(self::UUID . $suffix, $this->register, null, [], 0.0, $now->modify($age)));
            $this->db->execute('UPDATE %n SET [state] = %s WHERE [sale_uuid] = %s', SaleStore::TABLE, $state, self::UUID . $suffix);
        }

        $tester = new CommandTester(new PosSalesPruneCommand(dsConnection: $this->db));
        $this->assertSame(0, $tester->execute([]));
        $this->assertMatchesRegularExpression('/^Removed [1-9][0-9]* sales in progress unchanged for 7 days\./', $tester->getDisplay());

        $this->assertNull($this->row(self::UUID . '6'), 'opuštěný rozpracovaný prodej');
        $this->assertNotNull($this->row(self::UUID . '7'), 'prodej mladší než 7 dní');
        $this->assertNotNull($this->row(self::UUID . '8'), 'dokončený prodej úklid nemaže');
    }

    // ── Pomocníci ───────────────────────────────────────────────────────────

    /** @param array<string, mixed> $input */
    private function call(string $operation, string $method, array $input): MiniAppOutcome
    {
        $registry = MiniAppRegistry::fromConfig($this->config);
        $declaration = $registry->get('pos');
        $this->assertNotNull($declaration, 'miniaplikace pos musí být v kompilované konfiguraci');

        $ctx = new MiniAppContext(
            'pos',
            $this->db,
            new \DateTimeImmutable(),
            $this->config,
            $this->dsConfig,
            'cs',
            17,
            false,
            strlen((string) json_encode($input)),
        );
        return (new MiniAppRunner($registry))->run($declaration, $operation, $method, $input, $ctx);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function ok(string $operation, string $method, array $input): array
    {
        $outcome = $this->call($operation, $method, $input);
        $this->assertSame(MiniAppOutcome::OK, $outcome->status, $operation . ': ' . json_encode($outcome->details, JSON_UNESCAPED_UNICODE));
        return $outcome->data;
    }

    /** @return array<string, mixed>|null */
    private function row(string $uuid): ?array
    {
        return $this->db->fetchRow('SELECT * FROM %n WHERE [sale_uuid] = %s', SaleStore::TABLE, $uuid);
    }

    private function registerRow(string $name, int $docState): int
    {
        return $this->db->insertRow(self::REGISTERS, [
            'name' => self::PREFIX . ' ' . $name, 'cash_desk' => $this->cashDesk, 'pay_cash' => 1, 'pay_card' => 0,
            'docState' => $docState, 'docStateMain' => [10 => 1, 80 => 2, 40 => 3][$docState],
        ]);
    }

    private function buttonRow(int $group, int $item, string $label, string $ask, int $order): int
    {
        return $this->db->insertRow(self::BUTTONS, [
            'button_group' => $group, 'item' => $item, 'label' => $label, 'color' => 'gray', 'ask' => $ask, 'order_pos' => $order,
        ]);
    }

    private function purge(): void
    {
        $dibi = $this->db->getDibiConnection();
        $dibi->query('DELETE FROM %n WHERE [sale_uuid] LIKE %like~', SaleStore::TABLE, self::UUID);
        $dibi->query('DELETE FROM [economy_items] WHERE [code] LIKE %like~', self::PREFIX . '-');
        $registers = $dibi->fetchPairs('SELECT [id], [id] FROM %n WHERE [name] LIKE %like~', self::REGISTERS, self::PREFIX . ' ');
        if ($registers === []) {
            return;
        }
        $dibi->query('DELETE FROM %n WHERE [register] IN %in', SaleStore::TABLE, $registers);
        $groups = $dibi->fetchPairs('SELECT [id], [id] FROM %n WHERE [register] IN %in', self::GROUPS, $registers);
        if ($groups !== []) {
            $dibi->query('DELETE FROM %n WHERE [button_group] IN %in', self::BUTTONS, $groups);
            $dibi->query('DELETE FROM %n WHERE [id] IN %in', self::GROUPS, $groups);
        }
        $dibi->query('DELETE FROM %n WHERE [id] IN %in', self::REGISTERS, $registers);
    }
}
