<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Load;

use Shipard\Core\Database\DatabaseManager;
use Shipard\Module\Imports\Core\Raw\SecretLikeColumns;

/**
 * Vymazání sloupců s tajemstvím v čerstvě načtené surové databázi (#185
 * D39, task `raw-redact-columns.md` U3, U4). Běží přes admin spojení po
 * nahrání dumpu a **dřív, než kdokoli dostane čtení** — pořadí drží
 * {@see RawLoader}.
 *
 *  - Sloupec z manifestu, který v databázi není nebo není textového či
 *    binárního typu, je chyba. Nejdřív se zkontrolují všechny, pak se maže.
 *  - Hodnota je `NULL`, když ho sloupec připouští, jinak prázdná. Mění se
 *    jen řádky, které něco nesou — jejich počet jde do evidence.
 *  - Po vymazání musí být počet neprázdných řádků 0.
 *
 * Názvy tabulek a sloupců se berou přesně, jak je manifest uvádí. Vedle
 * toho vrací sloupce, které podle názvu vypadají jako tajemství a vymazané
 * nejsou (rozhodující kontrola — manifest baliče je jen předběžný).
 */
final class ColumnRedactor
{
    /** `DATA_TYPE`, které jde vyprázdnit. */
    public const CLEARABLE_TYPES = [
        'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext',
        'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob',
    ];

    public function __construct(private readonly DatabaseManager $admin)
    {
    }

    /**
     * @param array<string, list<string>> $redactColumns tabulka → sloupce s tajemstvím
     * @throws \RuntimeException sloupec nejde vymazat, nebo po vymazání něco zůstalo
     */
    public function redact(string $dbName, array $redactColumns): RedactionResult
    {
        $loaded = $this->admin->listColumns($dbName);

        $plan = [];
        $problems = [];
        foreach ($redactColumns as $table => $names) {
            $table = (string) $table;
            $byName = array_column($loaded[$table] ?? [], null, 'name');
            foreach ($names as $name) {
                $column = $byName[$name] ?? null;
                if ($column === null) {
                    $problems[] = "{$table}.{$name} is not in the loaded database";
                } elseif (!in_array($column['type'], self::CLEARABLE_TYPES, true)) {
                    $problems[] = "{$table}.{$name} is of type {$column['type']} (only text and binary columns can be redacted)";
                } else {
                    $plan[] = [$table, $name, $column['nullable'], self::emptyValue($column)];
                }
            }
        }
        if ($problems !== []) {
            throw new \RuntimeException('Secret columns of the manifest cannot be redacted — ' . implode('; ', $problems));
        }

        $redacted = [];
        foreach ($plan as [$table, $name, $nullable, $empty]) {
            try {
                $rows = $this->admin->clearColumn($dbName, $table, $name, $nullable, $empty);
            } catch (\Throwable $e) {
                throw new \RuntimeException("Secret column {$table}.{$name} could not be redacted: " . $e->getMessage(), 0, $e);
            }
            $left = $this->admin->countFilled($dbName, $table, $name, $empty);
            if ($left !== 0) {
                throw new \RuntimeException("Secret column {$table}.{$name} still holds a value in {$left} rows after the redaction");
            }
            $redacted[$table][$name] = $rows;
        }

        $names = [];
        foreach ($loaded as $table => $columns) {
            $names[$table] = array_column($columns, 'name');
        }
        return new RedactionResult($redacted, SecretLikeColumns::find($names, $redactColumns));
    }

    /**
     * Prázdná hodnota sloupce: `binary(n)` kratší hodnotu doplní nulami,
     * prázdný je tam tedy sloupec ze samých nulových bajtů.
     *
     * @param array{name: string, type: string, nullable: bool, length: ?int} $column
     */
    private static function emptyValue(array $column): string
    {
        return $column['type'] === 'binary' ? str_repeat("\0", (int) $column['length']) : '';
    }
}
