<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Device;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Pos\Device\DeviceRegisterHandler;
use Shipard\Tests\Unit\Module\Economy\Pos\PosTestSupport;

/**
 * Kasa zařízení proti pokladně zařízení (#222 U23): pokladna kasu
 * nepřebíjí, proto zařízení s kasou jiné pokladny uložit nejde. Chyba je
 * `\DomainException` (formulář ji ukáže, 422).
 */
class DeviceRegisterHandlerTest extends TestCase
{
    use PosTestSupport;

    private const TABLE = 'core_devices_devices';

    /** Kasy: 1 Bar (pokladna 3), 2 Terasa (pokladna 4), 5 archivní, 6 v koši. */
    private function handler(): DeviceRegisterHandler
    {
        $handler = new class extends DeviceRegisterHandler {
            public int $lookups = 0;

            protected function register(int $id): ?array
            {
                $this->lookups++;
                return [
                    1 => ['name' => 'Bar', 'cash_desk' => 3, 'cash_desk_name' => 'Hlavní', 'docState' => 40],
                    2 => ['name' => 'Terasa', 'cash_desk' => 4, 'cash_desk_name' => 'Letní', 'docState' => 10],
                    5 => ['name' => 'Stará', 'cash_desk' => 3, 'cash_desk_name' => 'Hlavní', 'docState' => 70],
                    6 => ['name' => 'Smazaná', 'cash_desk' => 3, 'cash_desk_name' => 'Hlavní', 'docState' => 90],
                ][$id] ?? null;
            }
        };
        $handler->setConfig($this->posConfig());
        return $handler;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $original
     */
    private function error(DeviceRegisterHandler $handler, array &$data, ?array $original = null, string $table = self::TABLE): ?string
    {
        try {
            $handler->onBeforeSave($table, $data, $original);
        } catch (\DomainException $e) {
            return $e->getMessage();
        }
        return null;
    }

    public function testDeviceWithoutRegisterIsNotChecked(): void
    {
        $handler = $this->handler();
        $data = ['name' => 'Kasa u dveří', 'pos_register' => '', 'cash_desk' => 4];

        $this->assertNull($this->error($handler, $data, ['pos_register' => 1, 'cash_desk' => 3]));
        $this->assertNull($data['pos_register'], 'prázdný výběr = bez kasy');
        $this->assertSame(0, $handler->lookups);
    }

    public function testRegisterOfTheDeviceCashDeskIsAccepted(): void
    {
        $handler = $this->handler();

        $same = ['pos_register' => 1, 'cash_desk' => 3];
        $this->assertNull($this->error($handler, $same, ['pos_register' => null, 'cash_desk' => 3]));

        // Bez pokladny zařízení není co porovnávat — i kasa v Konceptu jde vybrat.
        $noDesk = ['pos_register' => 2, 'cash_desk' => ''];
        $this->assertNull($this->error($handler, $noDesk, ['pos_register' => null, 'cash_desk' => null]));
    }

    public function testRegisterOfAnotherCashDeskIsRefused(): void
    {
        $handler = $this->handler();

        $data = ['pos_register' => 2];
        $message = $this->error($handler, $data, ['pos_register' => null, 'cash_desk' => 3]);

        $this->assertSame(
            'Kasa „Terasa“ patří pokladně „Letní“, zařízení má ale jinou pokladnu. Vyberte kasu pokladny zařízení, nebo pokladnu zařízení změňte či vymažte.',
            $message,
        );
    }

    public function testChangingTheCashDeskOfADeviceWithARegisterIsCheckedToo(): void
    {
        $handler = $this->handler();

        $data = ['cash_desk' => 4];
        $this->assertStringContainsString('patří pokladně „Hlavní“', (string) $this->error($handler, $data, ['pos_register' => 1, 'cash_desk' => 3]));

        // Vymazání pokladny rozpor ruší.
        $cleared = ['cash_desk' => null];
        $this->assertNull($this->error($handler, $cleared, ['pos_register' => 1, 'cash_desk' => 3]));
    }

    public function testNewlyPickedRegisterMustExistOutsideArchiveAndTrash(): void
    {
        $handler = $this->handler();

        foreach ([5, 6, 99] as $register) {
            $data = ['pos_register' => $register];
            $this->assertSame(
                'Vybraná kasa neexistuje nebo je v archivu.',
                $this->error($handler, $data, ['pos_register' => 1, 'cash_desk' => 3]),
                "kasa {$register}",
            );
        }
    }

    public function testUnchangedSettingsAreNotCheckedEvenWhenTheRegisterIsGone(): void
    {
        $handler = $this->handler();

        // Kasa po resetu zdroje dat zmizela (99) nebo je v archivu (5) —
        // zařízení jde dál přejmenovat a kasu odebrat.
        foreach ([99, 5] as $register) {
            $data = ['name' => 'Nový název'];
            $this->assertNull($this->error($handler, $data, ['pos_register' => $register, 'cash_desk' => 3]));
        }
        $this->assertSame(0, $handler->lookups);

        // Změna pokladny u zařízení se zmizelou kasou není rozpor — není s čím.
        $data = ['cash_desk' => 4];
        $this->assertNull($this->error($handler, $data, ['pos_register' => 99, 'cash_desk' => 3]));
    }

    public function testOtherTablesAreLeftAlone(): void
    {
        $handler = $this->handler();
        $data = ['pos_register' => 2, 'cash_desk' => 3];

        $this->assertNull($this->error($handler, $data, null, 'economy_pos_registers'));
        $this->assertSame(0, $handler->lookups);
    }
}
