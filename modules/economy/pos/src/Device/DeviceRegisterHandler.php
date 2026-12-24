<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Device;

use Shipard\Core\Document\AbstractDocumentEventHandler;
use Shipard\Module\Economy\Pos\RegisterDocument;
use Shipard\Module\Economy\Pos\Texts;

/**
 * Kasa zařízení proti pokladně zařízení (#222 U23): pokladna kasu
 * nepřebíjí, takže zařízení s kasou jedné pokladny a s jinou pokladnou
 * by říkalo dvě různé věci — uložení to odmítne.
 *
 * Kontroluje se jen změna (nová kasa, nebo jiná pokladna u zařízení
 * s kasou): zařízení, kterému kasa po resetu zdroje dat zmizela, jde dál
 * ukládat. Nově vybraná kasa musí existovat a nesmí být v archivu ani
 * koši — tam by platila jako nevyplněná.
 *
 * Handler `beforeSave` chybu k poli vrátit neumí; `\DomainException` dá
 * formuláři odpověď 422 s hláškou nad poli.
 */
class DeviceRegisterHandler extends AbstractDocumentEventHandler
{
    public function onBeforeSave(string $tableId, array &$data, ?array $originalData): void
    {
        if ($tableId !== DeviceSettings::TABLE) {
            return;
        }
        $column = DeviceSettings::REGISTER_COLUMN;
        $cashDeskColumn = DeviceSettings::CASH_DESK_COLUMN;
        $effective = static fn (string $key): int
            => (int) ((array_key_exists($key, $data) ? $data[$key] : ($originalData[$key] ?? null)) ?? 0);

        $register = $effective($column);
        if ($register <= 0) {
            // Prázdný výběr = bez kasy (formulář posílá prázdný řetězec).
            if (array_key_exists($column, $data)) {
                $data[$column] = null;
            }
            return;
        }

        $cashDesk = $effective($cashDeskColumn);
        $registerChanged = $originalData === null || (int) ($originalData[$column] ?? 0) !== $register;
        $cashDeskChanged = $originalData === null || (int) ($originalData[$cashDeskColumn] ?? 0) !== $cashDesk;
        if (!$registerChanged && !$cashDeskChanged) {
            return;
        }

        $t = Texts::of($this->config);
        $row = $this->register($register);
        $usable = $row !== null && in_array((int) $row['docState'], RegisterDocument::LIVE_STATES, true);
        if ($registerChanged && !$usable) {
            throw new \DomainException($t->t(
                'device.registerUnknown',
                'The selected register does not exist or is archived.',
            ));
        }
        if ($row !== null && $cashDesk > 0 && (int) $row['cash_desk'] !== $cashDesk) {
            throw new \DomainException($t->t(
                'device.cashDeskMismatch',
                'The register "{register}" belongs to the cash desk "{cashDesk}", but the device has a different cash desk. Pick a register of the device\'s cash desk, or change or clear the cash desk of the device.',
                ['register' => (string) $row['name'], 'cashDesk' => (string) ($row['cash_desk_name'] ?? '')],
            ));
        }
    }

    /**
     * Kasa s pokladnou; `null` = neexistuje (přepsatelné v testech).
     *
     * @return array{name: string, cash_desk: int, cash_desk_name: ?string, docState: int}|null
     */
    protected function register(int $id): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch(
            'SELECT r.[name], r.[cash_desk], r.[docState], d.[name] AS cash_desk_name'
            . ' FROM %n r LEFT JOIN [economy_codebooks_cash_desks] d ON d.[id] = r.[cash_desk] WHERE r.[id] = %i',
            RegisterDocument::TABLE,
            $id,
        );
        if ($row === null) {
            return null;
        }
        return [
            'name' => (string) $row['name'],
            'cash_desk' => (int) $row['cash_desk'],
            'cash_desk_name' => $row['cash_desk_name'] === null ? null : (string) $row['cash_desk_name'],
            'docState' => (int) $row['docState'],
        ];
    }
}
