<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\ProposalRules;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Akce **Zrušit rozhodnutí** na položce mapy (#185 task U7): položka se
 * vrátí k návrhu, jaký by jí dala obnova map. Cílový záznam založený dřív
 * tímto rozhodnutím v datech zůstává.
 */
class ResetEntryAction extends ImportActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return ProposalRules::isDecided($record) && !$this->mapLocked((int) ($record['map'] ?? 0), $context);
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return new RecordActionDescriptor(
            self::text($context, 'reset.label', 'Undo the decision'),
            confirm: self::text(
                $context,
                'reset.confirm',
                'The decision will be dropped and the entry gets the proposal a maps refresh would give it. Continue?',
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

        // Jestli mapa navrhuje „založit“, říká konektor zdroje.
        $source = $context->db->fetchRow('SELECT [source_kind] FROM [' . RawRegistry::SOURCES . '] WHERE [id] = %i', (int) $map['source']);
        $definition = $source === null
            ? null
            : $this->connectors($context)->map((string) $source['source_kind'], (string) $map['map_id']);

        $proposal = $this->decisions($context)->reset($entry, $map, $definition);
        return $proposal->state === EntryState::Proposed
            ? RecordActionResult::success(self::text($context, 'reset.proposed', 'The decision has been dropped, the entry has a proposal again.'))
            : RecordActionResult::info(self::text($context, 'reset.unmapped', 'The decision has been dropped, the entry is unmapped.'));
    }
}
