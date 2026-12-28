<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionField;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Maps\TargetChoices;

/**
 * Akce **Vybrat cíl** na položce mapy (#225 D9): položka se zmapuje na
 * záznam vybraný z cílové tabulky a rozhodnutí je rovnou schválené. Volá ji
 * výběr ve sloupci Cíl seznamu Položky map; z detailu má dialog s týmž
 * lookupem.
 *
 * Lookup vrací id, do mapy se ukládá reference `@klíč` (#185 D29) —
 * rozhodnutí musí přežít přestavbu zdroje dat.
 */
class ChooseTargetAction extends ImportActionBase
{
    public const string ID = 'imports.core.chooseTarget';
    public const string FIELD = 'target';

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->areaOf($record, $context) !== null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $map = $this->store($context)->map((int) ($record['map'] ?? 0));
        $area = $this->areaOf($record, $context);
        $targetTable = (string) ($map['target_table'] ?? '');
        $lookup = $area === null
            ? ['table' => $targetTable]
            : TargetChoices::lookup($area, $this->targets($context), $targetTable, self::candidate($record));

        return new RecordActionDescriptor(
            self::text($context, 'chooseTarget.label', 'Choose the target'),
            RecordActionDescriptor::SECONDARY,
            dialog: new RecordActionDialog(
                self::text($context, 'chooseTarget.title', 'Choose the target of the entry'),
                [RecordActionField::lookup(
                    self::FIELD,
                    self::text($context, 'chooseTarget.field', 'Target'),
                    $lookup['table'],
                    $lookup['filter'] ?? [],
                    required: true,
                )],
                self::text($context, 'chooseTarget.intro', 'The entry is mapped to the chosen record and the decision is approved right away.'),
                self::text($context, 'chooseTarget.submit', 'Choose'),
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $store = $this->store($context);
        $entry = $store->entry((int) ($record['id'] ?? 0));
        $map = $entry === null ? null : $store->map((int) $entry['map']);
        if ($entry === null || $map === null) {
            throw RecordActionValidationException::form(self::text($context, 'entry.gone', 'The map entry no longer exists.'));
        }
        $id = $input->int(self::FIELD);
        $ref = $id === null || $id <= 0 ? null : $this->targets($context)->refOf((string) $map['target_table'], $id);
        if ($ref === null) {
            throw RecordActionValidationException::field(
                self::FIELD,
                self::text($context, 'chooseTarget.gone', 'The chosen record does not exist in the data source.'),
            );
        }
        try {
            $this->decisions($context)->mapTo($entry, $map, $ref, $context->userId);
        } catch (DecisionRefused $e) {
            throw RecordActionValidationException::field(self::FIELD, $e->getMessage());
        }

        return RecordActionResult::success(self::text($context, 'chooseTarget.done', 'The target has been chosen and the entry approved.'));
    }

    /**
     * Oblast mapy položky, má-li položka výběr cíle ({@see TargetChoices::offered()}).
     *
     * @param array<string, mixed> $record
     */
    private function areaOf(array $record, RecordActionContext $context): ?PlanArea
    {
        $mapId = (int) ($record['map'] ?? 0);
        $map = $this->store($context)->map($mapId);
        $area = $map === null ? null : $this->plan($context)->area((string) ($map['area'] ?? ''));
        // Zámek se čte jen u oblasti, která výběr vůbec má.
        return $area?->targetChoice !== null && TargetChoices::offered($area, $record, $this->mapLocked($mapId, $context)) ? $area : null;
    }

    /** @param array<string, mixed> $record */
    private static function candidate(array $record): ?string
    {
        $candidate = $record['same_code_candidate'] ?? null;
        return is_string($candidate) && $candidate !== '' ? $candidate : null;
    }
}
