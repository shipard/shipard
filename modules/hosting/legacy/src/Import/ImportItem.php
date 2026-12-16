<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Import;

/**
 * Jedna položka plánu importu: co se stane s řádkem `dataSources.<index>`.
 */
final readonly class ImportItem
{
    public const string CREATE = 'create';
    public const string UPDATE = 'update';
    public const string UNCHANGED = 'unchanged';
    public const string TRASH_SKIPPED = 'trashSkipped';

    /**
     * @param array<string, mixed> $values hodnoty sloupců ze souboru (normalizované)
     * @param list<string> $changedColumns u UPDATE sloupce, které se mění
     */
    public function __construct(
        public int $index,
        public string $sourceId,
        public string $action,
        public ?int $rowId,
        public array $values,
        public array $changedColumns = [],
    ) {
    }

    /**
     * Data pro uložení dokumentem — nový řádek celý v Konceptu, existující
     * jen změny (stav zůstává).
     *
     * @return array<string, mixed>
     */
    public function saveData(string $system): array
    {
        if ($this->action === self::CREATE) {
            return ['system' => $system, 'docState' => 10] + $this->values;
        }
        $data = ['id' => $this->rowId];
        foreach ($this->changedColumns as $column) {
            $data[$column] = $this->values[$column];
        }
        return $data;
    }
}
