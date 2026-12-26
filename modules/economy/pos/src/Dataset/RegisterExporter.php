<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Dataset;

use Dibi\Connection;
use Shipard\Core\Database\ColumnDefinition;
use Shipard\Core\Database\TableDefinition;
use Shipard\Module\Core\Exchange\Dataset\ExportedRecord;
use Shipard\Module\Core\Exchange\Dataset\RecordExporter;
use Shipard\Module\Core\Exchange\Export\SetupExporter;
use Shipard\Module\Core\Exchange\Resolve\ReferenceResolver;
use Shipard\Module\Economy\Pos\ButtonDocument;
use Shipard\Module\Economy\Pos\GroupDocument;
use Shipard\Module\Economy\Pos\RegisterDocument;

/**
 * Kasy zdroje dat do sekce `posRegisters/` (#224 U6): kasy mimo koš
 * v pořadí kódu, každá jako jeden soubor se skupinami a tlačítky v pořadí,
 * v jakém je kasa ukazuje. Pokladna a položka kódem.
 *
 * Kasa se píše celá; tlačítko vynechává vlastní text, který nemá, a výchozí
 * barvu a dotaz. Co nejde odkázat, se nepřenáší a export varuje: kasa bez
 * kódu nebo s pokladnou bez kódu celá, tlačítko s položkou bez kódu samo.
 */
final class RegisterExporter implements RecordExporter
{
    /** @var list<string> */
    private array $warnings = [];

    private readonly ReferenceResolver $references;

    /**
     * @param array<string, TableDefinition> $tables aktivní tabulky zdroje dat
     */
    public function __construct(
        private readonly Connection $db,
        private readonly array $tables,
    ) {
        $this->references = new ReferenceResolver($db, $tables);
    }

    public function section(): string
    {
        return PosRegistersSection::ID;
    }

    public function exportAll(): array
    {
        return $this->export(null);
    }

    public function exportByIds(array $ids): array
    {
        return $ids === [] ? [] : $this->export(array_map('intval', $ids));
    }

    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * @param list<int>|null $ids null = všechny kasy mimo koš
     * @return list<ExportedRecord>
     */
    private function export(?array $ids): array
    {
        $registers = $ids === null
            ? $this->db->fetchAll(
                'SELECT * FROM %n WHERE [docState] <> %i ORDER BY [code], [id]',
                RegisterDocument::TABLE,
                RegisterDocument::STATE_TRASH,
            )
            : $this->db->fetchAll(
                'SELECT * FROM %n WHERE [docState] <> %i AND [id] IN %in ORDER BY [code], [id]',
                RegisterDocument::TABLE,
                RegisterDocument::STATE_TRASH,
                $ids,
            );

        $out = [];
        foreach ($registers as $row) {
            $row = self::row($row);
            $id = (int) $row['id'];
            $code = trim((string) ($row['code'] ?? ''));
            if ($code === '') {
                $this->warnings[] = "posRegisters: kasa #{$id} nemá kód — nepřenáší se (kód doplní ds-upgrade)";
                continue;
            }
            $cashDesk = $this->references->keyOf(RegisterEnvelope::CASH_DESKS_TABLE, (int) ($row['cash_desk'] ?? 0));
            if ($cashDesk === null) {
                $this->warnings[] = "posRegisters {$code}: pokladna kasy nemá kód — kasa se nepřenáší";
                continue;
            }
            $out[] = new ExportedRecord($id, $code, [
                'format'   => RegisterEnvelope::FORMAT,
                'register' => $this->register($row, $cashDesk),
                'groups'   => $this->groups($id, $code),
            ]);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function register(array $row, string $cashDesk): array
    {
        $columns = $this->columns(RegisterDocument::TABLE);
        $register = [];
        foreach (RegisterEnvelope::REGISTER_FIELDS as $field => $column) {
            $register[$field] = isset($columns[$column])
                ? SetupExporter::typedValue($columns[$column], $row[$column] ?? null)
                : ($row[$column] ?? null);
            // Pokladna a stav hned za kódem a názvem — soubor se čte od identity.
            if ($field === 'notice') {
                $register['cashDesk'] = $cashDesk;
                $register['state'] = RegisterEnvelope::stateName((int) ($row['docState'] ?? 0));
            }
        }
        return $register;
    }

    /**
     * @return list<array{name: string, buttons: list<array<string, mixed>>}>
     */
    private function groups(int $registerId, string $registerCode): array
    {
        $groups = [];
        $index = [];
        foreach ($this->db->fetchAll(
            'SELECT [id], [name] FROM %n WHERE %n = %i ORDER BY [order_pos], [id]',
            GroupDocument::TABLE,
            GroupDocument::REGISTER_COLUMN,
            $registerId,
        ) as $group) {
            $group = self::row($group);
            $index[(int) $group['id']] = count($groups);
            $groups[] = ['name' => (string) $group['name'], 'buttons' => []];
        }
        if ($index === []) {
            return [];
        }

        foreach ($this->db->fetchAll(
            'SELECT * FROM %n WHERE %n IN %in ORDER BY [order_pos], [id]',
            ButtonDocument::TABLE,
            ButtonDocument::GROUP_COLUMN,
            array_keys($index),
        ) as $button) {
            $button = self::row($button);
            $position = $index[(int) $button[ButtonDocument::GROUP_COLUMN]];
            $item = $this->references->keyOf(RegisterEnvelope::ITEMS_TABLE, (int) ($button['item'] ?? 0));
            if ($item === null) {
                $this->warnings[] = "posRegisters {$registerCode}: tlačítko ve skupině „{$groups[$position]['name']}“"
                    . ' míří na položku #' . (int) ($button['item'] ?? 0) . ' bez kódu — nepřenáší se';
                continue;
            }
            $groups[$position]['buttons'][] = self::button($button, $item);
        }
        return $groups;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function button(array $row, string $item): array
    {
        $button = ['item' => $item];
        $label = trim((string) ($row['label'] ?? ''));
        if ($label !== '') {
            $button['label'] = $label;
        }
        $color = (string) ($row['color'] ?? '');
        if ($color !== '' && $color !== ButtonDocument::COLOR_DEFAULT) {
            $button['color'] = $color;
        }
        $ask = (string) ($row['ask'] ?? '');
        if ($ask !== '' && $ask !== ButtonDocument::ASK_NONE) {
            $button['ask'] = $ask;
        }
        return $button;
    }

    /** @return array<string, ColumnDefinition> */
    private function columns(string $table): array
    {
        $columns = [];
        foreach (($this->tables[$table] ?? null)?->columns ?? [] as $column) {
            $columns[$column->id] = $column;
        }
        return $columns;
    }

    /** @return array<string, mixed> */
    private static function row(mixed $row): array
    {
        return is_array($row) ? $row : $row->toArray();
    }
}
