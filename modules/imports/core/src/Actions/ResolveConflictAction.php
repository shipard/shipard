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
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\KeyConflicts;

/**
 * Akce **Vyřešit konflikt** na položce mapy (#225 D12): klíč, pod kterým se
 * má záznam založit, drží jiný záznam cíle, nebo ho v témže běhu zakládá
 * jiná položka. Tři řešení:
 *
 * | Volba | Co udělá |
 * |---|---|
 * | Převést pod jiným kódem | uloží položce nový klíč, zůstává „založit“ |
 * | Sloučit s „…“ | rozhodnutí „zmapovat“ na záznam, který klíč drží |
 * | Nepřevádět | jako akce Nepřevádět |
 *
 * Co je konflikt, říká plán převodu mapy ({@see KeyConflicts}) — akce se
 * nabízí jen položce, kterou plán jako `keyTaken` hlásí. Jiný klíč jde dát
 * jen v oblasti, která to dovoluje (`renameKey`), sloučit jen se záznamem,
 * který v cíli je. Volný klíč ověřuje server při provedení znovu.
 */
class ResolveConflictAction extends ImportActionBase
{
    public const string ID = 'imports.core.resolveConflict';
    public const string FIELD_RESOLUTION = 'resolution';
    public const string FIELD_KEY = 'key';
    public const string RENAME = 'rename';
    public const string MERGE = 'merge';
    public const string SKIP = 'skip';

    /** Jedno čtení plánu mapy na instanci akce — dostupnost i dialog se ptají na totéž. */
    private ?KeyConflicts $conflicts = null;

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->conflictOf($record, $context) !== null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $label = self::text($context, 'conflict.label', 'Resolve the conflict');
        $found = $this->conflictOf($record, $context);
        if ($found === null) {
            return new RecordActionDescriptor($label);
        }
        [$conflict, $map] = $found;
        $conflicts = $this->conflicts($context);
        $entryId = (int) ($record['id'] ?? 0);
        $key = (string) $conflict->key;
        $merge = $this->mergeTarget($conflict, $map, $context);
        $suggested = $conflicts->renamable($map) ? $conflicts->suggest($map, $key, $entryId) : null;

        $options = [];
        if ($suggested !== null) {
            $options[] = ['value' => self::RENAME, 'label' => self::text($context, 'conflict.rename', 'Convert under another key')];
        }
        if ($merge !== null) {
            $options[] = ['value' => self::MERGE, 'label' => self::text($context, 'conflict.merge', 'Merge with “{key}”', ['key' => $key])];
        }
        $options[] = ['value' => self::SKIP, 'label' => self::text($context, 'skip.label', 'Do not convert')];

        $fields = [
            RecordActionField::notice('holder', $this->holderText($conflict, $map, $merge, $context)),
            RecordActionField::select(
                self::FIELD_RESOLUTION,
                self::text($context, 'conflict.resolution', 'Resolution'),
                $options,
                required: true,
                default: $options[0]['value'],
            )->segmented(),
        ];
        if ($suggested !== null) {
            $fields[] = RecordActionField::text(
                self::FIELD_KEY,
                self::text($context, 'conflict.newKey', 'New key'),
                default: $suggested,
                hint: self::text($context, 'conflict.newKey.hint', 'Used only with the resolution Convert under another key.'),
            );
        }

        return new RecordActionDescriptor(
            $label,
            RecordActionDescriptor::PRIMARY,
            dialog: new RecordActionDialog(
                self::text($context, 'conflict.title', 'Resolve the conflict of the key {key}', ['key' => $key]),
                $fields,
                submitLabel: self::text($context, 'conflict.submit', 'Resolve'),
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
        // Stav k okamžiku provedení: konflikt mezitím mohl zmizet.
        $found = $this->conflictOf($entry, $context);
        if ($found === null) {
            throw RecordActionValidationException::form(self::text($context, 'conflict.gone', 'The entry has no conflict of the key any more.'));
        }
        [$conflict] = $found;
        $decisions = $this->decisions($context);
        try {
            switch ($input->string(self::FIELD_RESOLUTION)) {
                case self::RENAME:
                    try {
                        $key = $decisions->renameKey($entry, $map, (string) $input->string(self::FIELD_KEY), $context->userId);
                    } catch (DecisionRefused $e) {
                        throw RecordActionValidationException::field(self::FIELD_KEY, $e->getMessage());
                    }
                    return RecordActionResult::success(self::text($context, 'conflict.done.rename', 'The record will be created under the key {key}.', ['key' => $key]));
                case self::MERGE:
                    $merge = $this->mergeTarget($conflict, $map, $context);
                    if ($merge === null) {
                        throw RecordActionValidationException::field(
                            self::FIELD_RESOLUTION,
                            self::text($context, 'conflict.mergeGone', 'No record of the data source holds the key — there is nothing to merge with.'),
                        );
                    }
                    $decisions->mapTo($entry, $map, $merge['ref'], $context->userId);
                    return RecordActionResult::success(self::text($context, 'conflict.done.merge', 'The entry is mapped to the record {record}.', ['record' => $merge['label']]));
                case self::SKIP:
                    $decisions->skip($entry, $context->userId);
                    return RecordActionResult::success(self::text($context, 'skip.done', 'The value will not be converted.'));
                default:
                    throw RecordActionValidationException::field(
                        self::FIELD_RESOLUTION,
                        self::text($context, 'conflict.resolutionMissing', 'Choose how the conflict is resolved.'),
                    );
            }
        } catch (DecisionRefused $e) {
            throw RecordActionValidationException::form($e->getMessage());
        }
    }

    private function conflicts(RecordActionContext $context): KeyConflicts
    {
        return $this->conflicts ??= new KeyConflicts(
            $context->db,
            $this->targets($context),
            $this->plan($context),
            $this->connectors($context),
            $context->config,
        );
    }

    /**
     * Konflikt klíče položky a řádek její mapy; `null` = položka konflikt
     * nemá, nebo ji nejde měnit. Plán mapy se čte, až když položka konflikt
     * mít může — schválené „založit“ ve snímku v oblasti, která není jen ke čtení.
     *
     * @param array<string, mixed> $record
     * @return array{0: AreaDiffItem, 1: array<string, mixed>}|null
     */
    private function conflictOf(array $record, RecordActionContext $context): ?array
    {
        if ((string) ($record['state'] ?? '') !== EntryState::Approved->value
            || (string) ($record['action'] ?? '') !== EntryAction::Create->value
            || (int) ($record['present'] ?? 1) !== 1) {
            return null;
        }
        $mapId = (int) ($record['map'] ?? 0);
        $map = $this->mapLocked($mapId, $context) ? null : $this->store($context)->map($mapId);
        $conflict = $map === null ? null : $this->conflicts($context)->keyTaken($record, $map);
        return $conflict === null ? null : [$conflict, $map];
    }

    /**
     * Záznam cíle, který klíč drží a na který jde položku zmapovat.
     *
     * @param array<string, mixed> $map
     * @return array{ref: string, label: string}|null `null` = klíč zatím
     *         nikdo v cíli nedrží, nebo na záznam zmapovat nejde (koš)
     */
    private function mergeTarget(AreaDiffItem $conflict, array $map, RecordActionContext $context): ?array
    {
        if ($conflict->targetId === null) {
            return null;
        }
        $targets = $this->targets($context);
        $table = (string) $map['target_table'];
        $ref = $targets->refOf($table, $conflict->targetId);
        if ($ref === null || $targets->refProblem($table, $ref) !== null) {
            return null;
        }
        return ['ref' => $ref, 'label' => $targets->labels($table, [$ref], $context->language)[$ref] ?? substr($ref, 1)];
    }

    /**
     * Kdo klíč drží — záznam zdroje dat, nebo jiná položka téhož běhu.
     *
     * @param array<string, mixed> $map
     * @param array{ref: string, label: string}|null $merge
     */
    private function holderText(AreaDiffItem $conflict, array $map, ?array $merge, RecordActionContext $context): string
    {
        $key = (string) $conflict->key;
        if ($merge !== null) {
            return self::text($context, 'conflict.heldByRecord', 'The key {key} is already held by the record {record} of the data source.', ['key' => $key, 'record' => $merge['label']]);
        }
        $creator = $this->conflicts($context)->creator($map, $conflict);
        return $creator === null
            ? self::text($context, 'conflict.held', 'The key {key} is already held by another record of the data source.', ['key' => $key])
            : self::text(
                $context,
                'conflict.heldByEntry',
                'The key {key} is also created by the entry {entry} ({source}) of this map — only one record can have it.',
                ['key' => $key, 'entry' => $creator->label, 'source' => $creator->sourceKey],
            );
    }
}
