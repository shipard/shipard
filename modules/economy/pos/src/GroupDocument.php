<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos;

use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationResult;

/**
 * Skupina tlačítek kasy (economy_pos_groups, #222 D3, U8).
 *
 * Skupina patří jedné kase a nejde přesunout; nová se řadí na konec
 * skupin své kasy. Vlastní stavy nemá — že ji jde měnit jen u kasy
 * v Konceptu a V opravě, drží {@see GroupLockProvider} na všech cestách
 * zápisu (uložení, smazání, přesun). Tlačítka skupiny maže se skupinou
 * gateway v téže transakci (`childTables`).
 */
class GroupDocument extends Document
{
    public const string TABLE = 'economy_pos_groups';
    public const string REGISTER_COLUMN = 'register';

    public function validate(array &$data): ValidationResult
    {
        $result = new ValidationResult();

        $id = !empty($data['id']) ? (int) $data['id'] : null;
        $original = $id !== null ? $this->loadGroupRow($id) : null;
        $effective = static fn(string $column): mixed
            => array_key_exists($column, $data) ? $data[$column] : ($original[$column] ?? null);

        $registerId = (int) ($effective(self::REGISTER_COLUMN) ?? 0);
        if ($registerId <= 0) {
            $result->addError(self::REGISTER_COLUMN, 'Skupina musí patřit kase', 'required');
            return $result;
        }
        if ($original !== null && $registerId !== (int) ($original[self::REGISTER_COLUMN] ?? 0)) {
            $result->addError(self::REGISTER_COLUMN, 'Skupinu nejde přesunout pod jinou kasu', 'invalid');
            return $result;
        }
        if (!$this->registerExists($registerId)) {
            $result->addError(self::REGISTER_COLUMN, 'Kasa skupiny neexistuje', 'invalid');
            return $result;
        }

        if (trim((string) $effective('name')) === '') {
            $result->addError('name', 'Název je povinný', 'required');
        }

        return $result;
    }

    public function beforeSave(array &$data, ?array $originalData = null): void
    {
        if (array_key_exists('name', $data) && $data['name'] !== null) {
            $data['name'] = trim((string) $data['name']);
        }
        $this->assignOrderPosition($data, $originalData, self::TABLE, self::REGISTER_COLUMN);
    }

    // ── DB přístup (přepsatelné v testech) ──────────────────────────────────

    /** @return ?array<string, mixed> uložený řádek skupiny, null = nová */
    protected function loadGroupRow(int $id): ?array
    {
        if ($this->db === null) {
            return null;
        }
        $row = $this->db->fetch('SELECT * FROM %n WHERE [id] = %i', self::TABLE, $id);
        return $row === null || $row === false ? null : $row->toArray();
    }

    protected function registerExists(int $registerId): bool
    {
        if ($this->db === null) {
            return true;
        }
        return (bool) $this->db->fetchSingle('SELECT 1 FROM %n WHERE [id] = %i', RegisterDocument::TABLE, $registerId);
    }
}
