<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\Document;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Core\Exchange\Resolve\ReferenceException;

/**
 * Společný základ dokumentů map a jejich položek (#185 task U7): řádky
 * zakládá jen obnova map, formulář upravuje existující, a cíl se zadává
 * referencí přirozeným klíčem do cílové tabulky mapy.
 */
abstract class MapsDocument extends Document
{
    private ?TargetTables $targets = null;

    /** Uložený řádek upravovaného záznamu, nebo null (pokus o založení). */
    protected function stored(string $table, array $data): ?array
    {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0 || $this->db === null) {
            return null;
        }
        $row = $this->db->fetch('SELECT * FROM %n WHERE [id] = %i', $table, $id);
        return $row === null ? null : (is_array($row) ? $row : $row->toArray());
    }

    protected function refuseInsert(ValidationResult $result): void
    {
        $result->addError(ValidationError::FIELD_FORM, 'Mapy a jejich položky zakládá jen obnova map.', 'system_managed');
    }

    /** Hodnota z ukládaných dat, jinak z uloženého řádku; prázdný text = null. */
    protected static function effective(array $data, array $stored, string $column): ?string
    {
        $value = array_key_exists($column, $data) ? $data[$column] : ($stored[$column] ?? null);
        $value = $value === null ? '' : trim((string) $value);
        return $value === '' ? null : $value;
    }

    /** Zkontroluje referenci `@klíč` do cílové tabulky a případnou chybu zapíše k poli. */
    protected function checkTarget(ValidationResult $result, string $column, string $table, string $ref): void
    {
        if ($this->db === null || $this->dsConfig === null) {
            $result->addError($column, 'Cíl teď nejde ověřit.', 'target_unverified');
            return;
        }
        $problem = $this->targets()?->refProblem($table, $ref);
        if ($problem === null) {
            return;
        }
        $message = match ($problem) {
            ReferenceException::NOT_FOUND => "Cíl {$ref} v cílové tabulce neexistuje.",
            ReferenceException::AMBIGUOUS => "Cíl {$ref} není jednoznačný — v cílové tabulce je víc takových záznamů.",
            default => 'Cíl se zadává přirozeným klíčem záznamu se zavináčem, například @518100.',
        };
        $result->addError($column, $message, $problem);
    }

    /** Cílové tabulky zdroje dat; `null` bez spojení nebo konfigurace zdroje dat. */
    protected function targets(): ?TargetTables
    {
        if ($this->db === null || $this->dsConfig === null) {
            return null;
        }
        return $this->targets ??= TargetTables::forDataSource(new DataSourceConnection($this->db), $this->dsConfig);
    }

    protected static function now(): string
    {
        return date('Y-m-d H:i:s');
    }
}
