<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;

/**
 * Akce **Založit je zvlášť** (#225 D13): položky skupiny, které míří na
 * jeden cíl, dostanou schválené „založit“ (#185 D91) — v cíli vznikne
 * každá jako vlastní záznam. Záznamy zakládá až Převést (D68).
 *
 * Vynechá položku, jejíž klíč je cílem samým (ta na svém záznamu
 * zůstává), a položku, kterou založit nejde; výsledek je vyjmenuje.
 * Nabízí se jen v oblasti, kde se z mapy smí zakládat.
 */
class SplitMergedAction extends MergedActionBase
{
    /** Kolik vynechaných položek výsledek vypíše. */
    private const int SHOWN = 5;

    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return $this->groupOf($record, $context) !== null
            && $this->store($context)->allowsCreate((int) ($record['map'] ?? 0), $this->plan($context));
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        $found = $this->groupOf($record, $context);
        return new RecordActionDescriptor(
            self::text($context, 'splitMerged.label', 'Create them separately'),
            RecordActionDescriptor::SECONDARY,
            confirm: $found === null ? null : self::text(
                $context,
                'splitMerged.confirm',
                'The entries that point to {target} ({count}) will not be mapped to it — each will be created as a record of its own. Convert creates the records. Continue?',
                ['target' => $this->targetLabel($found['map'], $found['group'], $context), 'count' => $found['group']->count()],
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $found = $this->groupOf($record, $context);
        if ($found === null) {
            throw RecordActionValidationException::form(self::text($context, 'merged.gone', 'The entries no longer point to one target.'));
        }
        ['map' => $map, 'group' => $group] = $found;
        $store = $this->store($context);
        $decisions = $this->decisions($context);
        $targetKey = ltrim($group->targetRef, '@');

        $created = 0;
        $kept = [];
        $refused = [];
        $decisions->deferNeed(function () use ($group, $store, $decisions, $map, $targetKey, $context, &$created, &$kept, &$refused): void {
            foreach ($group->entries as $row) {
                $entry = $store->entry((int) $row['id']);
                if ($entry === null) {
                    continue;
                }
                $sourceKey = (string) $entry['source_key'];
                // Položka, jejíž klíč je cílem samým, na svém záznamu zůstává.
                if ($sourceKey === $targetKey) {
                    $kept[] = $sourceKey;
                    continue;
                }
                try {
                    $decisions->create($entry, $map, $context->userId);
                    $created++;
                } catch (DecisionRefused $e) {
                    $refused[] = $sourceKey . ': ' . $e->getMessage();
                }
            }
        });

        $message = self::text($context, 'splitMerged.done', 'Entries to be created separately: {count}. Convert creates the records.', ['count' => $created]);
        if ($kept !== []) {
            $message .= ' ' . self::text($context, 'splitMerged.kept', 'Stays as it is — it is the target itself: {entries}.', ['entries' => implode(', ', $kept)]);
        }
        if ($refused === []) {
            return RecordActionResult::success($message);
        }
        $shown = array_slice($refused, 0, self::SHOWN);
        if (count($refused) > self::SHOWN) {
            $shown[] = '…';
        }
        return RecordActionResult::warning($message . ' ' . self::text(
            $context,
            'splitMerged.refused',
            'Cannot be created ({count}): {entries}',
            ['count' => count($refused), 'entries' => implode(' | ', $shown)],
        ));
    }
}
