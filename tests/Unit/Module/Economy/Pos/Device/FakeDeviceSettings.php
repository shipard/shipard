<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos\Device;

use Shipard\Module\Economy\Pos\Device\DeviceSettings;

/** Zařízení v paměti: `deviceId` → řádek aktivního zařízení s pokladnou. */
final class FakeDeviceSettings extends DeviceSettings
{
    /** @var list<string> */
    public array $asked = [];

    /** @param array<string, array<string, mixed>> $devices */
    public function __construct(public array $devices = [])
    {
        parent::__construct(null);
    }

    protected function load(string $deviceId): ?array
    {
        $this->asked[] = $deviceId;
        $row = $this->devices[$deviceId] ?? null;
        return $row === null ? null : $row + [
            'pos_register' => null, 'cash_desk' => null, 'cash_desk_name' => null, 'cash_desk_state' => null,
        ];
    }
}
