<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Device;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Core\Devices\DeviceDocument;
use Shipard\Module\Core\Devices\DeviceId;

/**
 * Čtení kasy a pokladny zařízení podle `deviceId` z mostu (#222 U22–U24).
 *
 * `deviceId` je **nápověda, ne oprávnění**: neznámé, zneplatněné nebo
 * špatně zapsané zařízení není chyba — obrazovka pak vybírá, jako by žádné
 * zařízení nebylo. Kasu smí otevřít každý přihlášený uživatel.
 */
class DeviceSettings
{
    public const string TABLE = DeviceDocument::TABLE;
    public const string REGISTER_COLUMN = 'pos_register';
    public const string CASH_DESK_COLUMN = 'cash_desk';

    private const int STATE_TRASH = 90;

    public function __construct(private readonly ?DataSourceConnection $db = null) {}

    /** Nastavení aktivního zařízení, nebo `null`, když zařízení server nezná. */
    public function of(mixed $deviceId): ?DeviceSetting
    {
        if (!DeviceId::isValid($deviceId)) {
            return null;
        }
        $row = $this->load((string) $deviceId);
        if ($row === null) {
            return null;
        }

        $cashDesk = (int) ($row[self::CASH_DESK_COLUMN] ?? 0);
        $known = $cashDesk > 0
            && $row['cash_desk_state'] !== null
            && (int) $row['cash_desk_state'] !== self::STATE_TRASH;

        return new DeviceSetting(
            register: max(0, (int) ($row[self::REGISTER_COLUMN] ?? 0)),
            cashDesk: $known ? $cashDesk : 0,
            cashDeskName: $known ? (string) ($row['cash_desk_name'] ?? '') : '',
        );
    }

    /**
     * Řádek aktivního zařízení s pokladnou (přepsatelné v testech).
     *
     * @return array<string, mixed>|null
     */
    protected function load(string $deviceId): ?array
    {
        return $this->db?->fetchRow(
            'SELECT d.%n, d.%n, c.[name] AS cash_desk_name, c.[docState] AS cash_desk_state'
            . ' FROM %n d LEFT JOIN [economy_codebooks_cash_desks] c ON c.[id] = d.%n'
            . ' WHERE d.[device_id] = %s AND d.[docState] = %i',
            self::REGISTER_COLUMN,
            self::CASH_DESK_COLUMN,
            self::TABLE,
            self::CASH_DESK_COLUMN,
            $deviceId,
            DeviceDocument::STATE_ACTIVE,
        );
    }
}
