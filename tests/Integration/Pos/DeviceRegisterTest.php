<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Pos;

use Shipard\Api\AuthContext;
use Shipard\Api\Controller\FormController;
use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Api\FormLoader;
use Shipard\Api\LookupLoader;
use Shipard\Api\Request;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\MiniApp\MiniAppContext;
use Shipard\Core\MiniApp\MiniAppOutcome;
use Shipard\Core\MiniApp\MiniAppRegistry;
use Shipard\Core\MiniApp\MiniAppRunner;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Kasa na zařízení nad skutečným zdrojem dat se zapnutým doplňkem (#222
 * U22–U24): záložka Kasa ve formuláři zařízení a její uložení, kontrola
 * proti pokladně zařízení a nabídka kas operace `registers` podle
 * `deviceId` — pevná kasa, zúžení pokladnou, kasa mimo provoz a zařízení,
 * které server nezná.
 */
class DeviceRegisterTest extends IntegrationTestCase
{
    private const PREFIX = 'IT-POSD';
    private const DEVICES = 'core_devices_devices';
    private const REGISTERS = 'economy_pos_registers';
    private const CASH_DESKS = 'economy_codebooks_cash_desks';
    private const DEVICE_ID = 'aaaaaaaa-0000-4000-8000-0000000000d1';
    private const UNKNOWN_DEVICE = 'aaaaaaaa-0000-4000-8000-0000000000d2';

    private ConfigRuntime $config;
    private ModulePathResolver $resolver;
    private int $cashDesk;
    private int $otherCashDesk;
    private int $device;
    private int $bar;
    private int $terrace;
    private int $archived;

    protected function setUp(): void
    {
        parent::setUp();

        $devices = $this->tables[self::DEVICES] ?? null;
        $hasColumn = $devices !== null
            && array_filter($devices->columns, static fn ($column): bool => $column->id === 'pos_register') !== [];
        if (!isset($this->tables[self::REGISTERS]) || !$hasColumn) {
            $this->markTestSkipped('Zdroj dat nemá zapnutý doplněk economy.pos se sloupcem Kasa na zařízení.');
        }
        if (!$this->dsConfig->isFree()) {
            $this->markTestSkipped('Test zapisuje a maže zařízení, pokladnu a kasy — jen nad zdrojem dat s třídou `free`.');
        }
        $this->resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');

        $homeCurrency = strtolower((string) ((new SettingsStore($this->db))->get('economy.homeCurrency') ?? 'czk'));
        $cashDesk = $this->db->fetchRow(
            'SELECT [id], [docStateMain] FROM %n WHERE [docState] = 40 AND LOWER([currency]) = %s ORDER BY [id] LIMIT 1',
            self::CASH_DESKS,
            $homeCurrency,
        );
        if ($cashDesk === null) {
            $this->markTestSkipped('Zdroj dat nemá pokladnu V pořádku v domácí měně.');
        }
        $this->cashDesk = (int) $cashDesk['id'];

        $this->purge();

        // Druhá pokladna jen pro test — vložená mimo dokument, bez řad.
        $this->otherCashDesk = $this->db->insertRow(self::CASH_DESKS, [
            'code' => 'ITPOSD', 'name' => self::PREFIX . ' letní', 'currency' => $homeCurrency,
            'docState' => 40, 'docStateMain' => (int) $cashDesk['docStateMain'],
        ]);
        $this->bar = $this->registerRow('bar', $this->cashDesk, 40);
        $this->terrace = $this->registerRow('terasa', $this->otherCashDesk, 80);
        $this->archived = $this->registerRow('stará', $this->cashDesk, 70);

        $this->device = $this->db->insertRow(self::DEVICES, [
            'name' => self::PREFIX . ' zařízení', 'mode' => 'shared', 'device_id' => self::DEVICE_ID, 'platform' => 'macos',
            'public_key' => 'test', 'key_algorithm' => 'p256', 'registered_at' => date('Y-m-d H:i:s'),
            'docState' => 40, 'docStateMain' => 1,
        ]);
    }

    protected function onTearDown(): void
    {
        if (isset($this->tables[self::REGISTERS]) && $this->dsConfig->isFree()) {
            $this->purge();
        }
    }

    public function testDeviceFormOffersRegistersOnItsOwnTab(): void
    {
        $this->setDevice(['pos_register' => $this->archived]);

        $meta = (new FormController())->meta(
            self::DEVICES, $this->device, $this->tables, $this->db, FormLoader::load($this->dsConfig, $this->resolver), $this->config,
            LookupLoader::load($this->dsConfig, $this->resolver), $this->resolver, 'cs', [], $this->admin(),
        )->getPayload();

        $tab = null;
        foreach ($meta['data']['formDefinition']['tabs'] as $candidate) {
            if (($candidate['label'] ?? '') === 'Kasa') {
                $tab = $candidate;
            }
        }
        $this->assertNotNull($tab, 'záložku Kasa přidává doplněk');
        $json = (string) json_encode($tab, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('"column":"pos_register"', $json);

        $labels = [];
        array_walk_recursive($tab, static function (mixed $value, string|int $key) use (&$labels): void {
            if ($key === 'label' && is_string($value) && str_starts_with($value, self::PREFIX)) {
                $labels[] = $value;
            }
        });
        sort($labels);
        $this->assertSame([
            self::PREFIX . ' bar — Pokladna',
            self::PREFIX . ' stará — Pokladna (teď se na ní neprodává)',
            self::PREFIX . ' terasa — ' . self::PREFIX . ' letní',
        ], array_map(fn (string $label): string => str_replace($this->cashDeskName(), 'Pokladna', $label), $labels));
        $this->assertSame($this->archived, (int) $meta['data']['data']['pos_register']);
    }

    public function testFormSavesTheRegisterAndRefusesOneOfAnotherCashDesk(): void
    {
        // Bez pokladny zařízení jde vybrat kterákoli kasa.
        [$status] = $this->save(['pos_register' => $this->terrace]);
        $this->assertSame(200, $status);
        $this->assertSame($this->terrace, $this->deviceColumn('pos_register'));

        // Pokladna zařízení jiná než pokladna kasy: uložení odmítnuté, nic se nezměnilo.
        [$status, $payload] = $this->save(['cash_desk' => $this->cashDesk]);
        $this->assertSame(422, $status, (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('zařízení má ale jinou pokladnu', (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertNull($this->deviceColumn('cash_desk'));

        // Kasa i pokladna najednou, které k sobě patří.
        [$status] = $this->save(['pos_register' => $this->bar, 'cash_desk' => $this->cashDesk]);
        $this->assertSame(200, $status);
        $this->assertSame([$this->bar, $this->cashDesk], [$this->deviceColumn('pos_register'), $this->deviceColumn('cash_desk')]);

        // Kasa jiné pokladny k zařízení s pokladnou.
        [$status, $payload] = $this->save(['pos_register' => $this->terrace]);
        $this->assertSame(422, $status);
        $this->assertStringContainsString(self::PREFIX . ' terasa', (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame($this->bar, $this->deviceColumn('pos_register'));

        // Nově vybraná kasa v archivu.
        [$status, $payload] = $this->save(['pos_register' => $this->archived]);
        $this->assertSame(422, $status);
        $this->assertStringContainsString('neexistuje nebo je v archivu', (string) json_encode($payload, JSON_UNESCAPED_UNICODE));

        // Prázdný výběr kasu odebere.
        [$status] = $this->save(['pos_register' => '']);
        $this->assertSame(200, $status);
        $this->assertNull($this->deviceColumn('pos_register'));
    }

    public function testDeviceWhoseRegisterIsGoneCanStillBeSaved(): void
    {
        $this->setDevice(['pos_register' => 2_000_000_000, 'cash_desk' => $this->cashDesk]);

        [$status, $payload] = $this->save(['name' => self::PREFIX . ' přejmenované']);

        $this->assertSame(200, $status, (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame(self::PREFIX . ' přejmenované', $this->db->fetchSingle('SELECT [name] FROM %n WHERE [id] = %i', self::DEVICES, $this->device));
    }

    public function testRegisterOfTheDeviceIsTheOnlyOneOffered(): void
    {
        $this->setDevice(['pos_register' => $this->terrace, 'cash_desk' => $this->otherCashDesk]);

        $offer = $this->registers(self::DEVICE_ID);

        $this->assertSame([$this->terrace], array_column($offer['registers'], 'id'));
        $this->assertSame($this->terrace, $offer['fixed']);
        $this->assertFalse($offer['fixedUnavailable']);
        $this->assertNull($offer['deviceCashDesk']);
    }

    public function testCashDeskOfTheDeviceNarrowsTheOffer(): void
    {
        $this->setDevice(['cash_desk' => $this->otherCashDesk]);

        $offer = $this->registers(self::DEVICE_ID);

        $this->assertSame([$this->terrace], $this->own($offer));
        $this->assertNull($offer['fixed']);
        $this->assertSame(self::PREFIX . ' letní', $offer['deviceCashDesk']);
    }

    public function testRegisterThatDoesNotSellCountsAsEmpty(): void
    {
        // Kasa v archivu a kasa, která zmizela (reset zdroje dat).
        foreach ([$this->archived, 2_000_000_000] as $register) {
            $this->setDevice(['pos_register' => $register, 'cash_desk' => null]);

            $offer = $this->registers(self::DEVICE_ID);

            $this->assertNull($offer['fixed']);
            $this->assertTrue($offer['fixedUnavailable']);
            $this->assertSame([$this->bar, $this->terrace], $this->own($offer));
        }
    }

    public function testDeviceIsAHintNotAPermission(): void
    {
        $this->setDevice(['pos_register' => $this->terrace]);
        $plain = $this->own($this->registers(null));
        $this->assertSame([$this->bar, $this->terrace], $plain);

        // Neznámé a zneplatněné zařízení nabídku nemění; kasu mimo nabídku
        // zařízení smí otevřít každý přihlášený.
        $this->assertSame($plain, $this->own($this->registers(self::UNKNOWN_DEVICE)));
        $this->db->updateWhere(self::DEVICES, ['docState' => 70, 'docStateMain' => 2], 'id = %i', $this->device);
        $revoked = $this->registers(self::DEVICE_ID);
        $this->assertSame($plain, $this->own($revoked));
        $this->assertNull($revoked['fixed']);

        $opened = $this->call('open', ['register' => (string) $this->bar]);
        $this->assertSame(MiniAppOutcome::OK, $opened->status);
    }

    // ── Pomocníci ───────────────────────────────────────────────────────────

    private function admin(): AuthContext
    {
        return new AuthContext(true, 1, 'session', null, true);
    }

    private function cashDeskName(): string
    {
        return (string) $this->db->fetchSingle('SELECT [name] FROM %n WHERE [id] = %i', self::CASH_DESKS, $this->cashDesk);
    }

    /**
     * Uložení formuláře zařízení — jako dialog v Nastavení → Zařízení.
     *
     * @param array<string, mixed> $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function save(array $body): array
    {
        $dibi = $this->db->getDibiConnection();
        $request = Request::fromArray('POST', '/_ui/form/' . self::DEVICES . '/save/' . $this->device, [],
            (string) json_encode($body), ['Content-Type' => 'application/json']);
        $response = (new FormController())->save(
            self::DEVICES, $this->device, $request, $this->tables, $this->db, $this->config,
            FormLoader::load($this->dsConfig, $this->resolver), $this->resolver,
            LookupLoader::load($this->dsConfig, $this->resolver), 'cs',
            DocumentLoader::load($this->dsConfig, $this->resolver), $this->dsConfig, $this->admin(),
            DocumentEventHandlerLoader::load($this->dsConfig, $this->resolver, $dibi, $this->config),
        );
        return [$response->getStatus(), $response->getPayload()];
    }

    /** @param array<string, mixed> $columns */
    private function setDevice(array $columns): void
    {
        $this->db->updateWhere(self::DEVICES, $columns, 'id = %i', $this->device);
    }

    private function deviceColumn(string $column): ?int
    {
        $value = $this->db->fetchSingle('SELECT %n FROM %n WHERE [id] = %i', $column, self::DEVICES, $this->device);
        return $value === null ? null : (int) $value;
    }

    /** @param array<string, mixed> $input */
    private function call(string $operation, array $input): MiniAppOutcome
    {
        $registry = MiniAppRegistry::fromConfig($this->config);
        $declaration = $registry->get('pos');
        $this->assertNotNull($declaration, 'miniaplikace pos musí být v kompilované konfiguraci');

        $ctx = new MiniAppContext('pos', $this->db, new \DateTimeImmutable(), $this->config, $this->dsConfig, 'cs', 17, false, 0);
        return (new MiniAppRunner($registry))->run($declaration, $operation, 'GET', $input, $ctx);
    }

    /** @return array<string, mixed> */
    private function registers(?string $deviceId): array
    {
        $outcome = $this->call('registers', $deviceId === null ? [] : ['deviceId' => $deviceId]);
        $this->assertSame(MiniAppOutcome::OK, $outcome->status, (string) json_encode($outcome->details, JSON_UNESCAPED_UNICODE));
        return $outcome->data;
    }

    /**
     * Kasy testu v nabídce — zdroj dat může mít i své.
     *
     * @param array<string, mixed> $offer
     * @return list<int>
     */
    private function own(array $offer): array
    {
        $ids = array_column($offer['registers'], 'id');
        return array_values(array_intersect([$this->bar, $this->terrace, $this->archived], $ids));
    }

    private function registerRow(string $name, int $cashDesk, int $docState): int
    {
        return $this->db->insertRow(self::REGISTERS, [
            'name' => self::PREFIX . ' ' . $name, 'cash_desk' => $cashDesk, 'pay_cash' => 1, 'pay_card' => 0,
            'docState' => $docState, 'docStateMain' => [10 => 1, 80 => 2, 40 => 3, 70 => 4][$docState],
        ]);
    }

    /** Smaže vše, co test založil (i zbytky po spadlém běhu). */
    private function purge(): void
    {
        $dibi = $this->db->getDibiConnection();
        $dibi->query('DELETE FROM %n WHERE [device_id] IN %in', self::DEVICES, [self::DEVICE_ID, self::UNKNOWN_DEVICE]);
        $dibi->query('DELETE FROM %n WHERE [name] LIKE %like~', self::REGISTERS, self::PREFIX . ' ');
        $dibi->query('DELETE FROM %n WHERE [code] = %s', self::CASH_DESKS, 'ITPOSD');
    }
}
