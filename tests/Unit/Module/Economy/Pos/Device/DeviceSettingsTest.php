<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Device;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Pos\Device\DeviceSetting;
use Shipard\Module\Economy\Pos\Device\DeviceSettings;

/**
 * Kasa a pokladna zařízení podle `deviceId` z mostu (#222 U22–U24):
 * nápověda, ne oprávnění — co server nezná, není chyba.
 */
class DeviceSettingsTest extends TestCase
{
    private const DEVICE = '0b9f6c1e-52a4-4f0e-9a43-6f2d1c7e8a10';

    public function testReadsRegisterAndCashDeskOfTheDevice(): void
    {
        $settings = new FakeDeviceSettings([self::DEVICE => [
            'pos_register' => 7, 'cash_desk' => 3, 'cash_desk_name' => 'Hlavní', 'cash_desk_state' => 40,
        ]]);

        $this->assertEquals(new DeviceSetting(7, 3, 'Hlavní'), $settings->of(self::DEVICE));
    }

    public function testDeviceWithoutSettingsHasNeither(): void
    {
        $settings = new FakeDeviceSettings([self::DEVICE => []]);

        $this->assertEquals(new DeviceSetting(), $settings->of(self::DEVICE));
    }

    public function testCashDeskThatIsGoneOrInTrashCountsAsEmpty(): void
    {
        $gone = new FakeDeviceSettings([self::DEVICE => ['pos_register' => 7, 'cash_desk' => 3]]);
        $this->assertEquals(new DeviceSetting(7), $gone->of(self::DEVICE), 'pokladna zmizela resetem zdroje dat');

        $trash = new FakeDeviceSettings([self::DEVICE => [
            'cash_desk' => 3, 'cash_desk_name' => 'Stará', 'cash_desk_state' => 90,
        ]]);
        $this->assertEquals(new DeviceSetting(), $trash->of(self::DEVICE));

        $archive = new FakeDeviceSettings([self::DEVICE => [
            'cash_desk' => 3, 'cash_desk_name' => 'Archivní', 'cash_desk_state' => 70,
        ]]);
        $this->assertEquals(new DeviceSetting(0, 3, 'Archivní'), $archive->of(self::DEVICE));
    }

    public function testUnknownDeviceIsNotAnError(): void
    {
        $settings = new FakeDeviceSettings();

        $this->assertNull($settings->of(self::DEVICE));
        $this->assertSame([self::DEVICE], $settings->asked);
    }

    public function testMalformedDeviceIdIsNeverLookedUp(): void
    {
        $settings = new FakeDeviceSettings([self::DEVICE => ['pos_register' => 7]]);

        foreach ([null, '', 'kasa', 12, ['x'], self::DEVICE . ' ', "' OR 1=1 --"] as $value) {
            $this->assertNull($settings->of($value));
        }
        $this->assertSame([], $settings->asked);
    }

    public function testLooksUpOnlyAnActiveDeviceByItsExactId(): void
    {
        $captured = [];
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->once())->method('fetchRow')->willReturnCallback(
            static function (mixed ...$args) use (&$captured): ?array {
                $captured = $args;
                return null;
            },
        );

        $this->assertNull((new DeviceSettings($db))->of(self::DEVICE));
        $this->assertStringContainsString('d.[device_id] = %s AND d.[docState] = %i', $captured[0]);
        $this->assertSame(['pos_register', 'cash_desk', 'core_devices_devices', 'cash_desk', self::DEVICE, 40], array_slice($captured, 1));
    }
}
