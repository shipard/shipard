<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\EntryUsage;

/**
 * Akce **Nepřevádět** na položce mapy (#185 task U7): rozhodnutí člověka, že
 * se hodnota zdroje nepřevede — bez ohledu na návrh.
 *
 * Hodnotu, kterou něco používá, akce nejdřív pojmenuje a zeptá se (#225
 * D22): kolik převáděných záznamů na ni odkazuje a kolikrát je
 * v dokladech — a jestli se bez ní převedou. Co je „použitá“, říká jen
 * {@see EntryUsage}; návrhy „nepoužito“ a hromadná schválení se neptají.
 */
class SkipEntryAction extends ImportActionBase
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        // Schválené „nepřevádět“ už platí.
        return !((string) ($record['state'] ?? '') === EntryState::Approved->value
            && (string) ($record['action'] ?? '') === EntryAction::Skip->value)
            && !$this->mapLocked((int) ($record['map'] ?? 0), $context);
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        // Použitou hodnotu akce nejdřív pojmenuje: kdo ji používá a co se s ním stane (#225 D22).
        $map = $this->store($context)->map((int) ($record['map'] ?? 0));
        $usage = EntryUsage::of(
            $record,
            $map === null ? null : $this->plan($context)->area((string) ($map['area'] ?? '')),
            $this->plan($context),
            EntryUsage::modes(new AreaStore($context->db)),
        );
        return new RecordActionDescriptor(
            self::text($context, 'skip.label', 'Do not convert'),
            confirm: $usage->sentence($context->config, self::entryName($record), ask: true),
        );
    }

    /** Hodnota zdroje, jak ji člověk zná — popisek, bez něj klíč. */
    public static function entryName(array $record): string
    {
        $label = trim((string) ($record['source_label'] ?? ''));
        return $label !== '' ? $label : (string) ($record['source_key'] ?? '');
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $entry = $this->store($context)->entry((int) ($record['id'] ?? 0));
        if ($entry === null) {
            throw RecordActionValidationException::form(self::text($context, 'entry.gone', 'The map entry no longer exists.'));
        }
        try {
            $this->decisions($context)->skip($entry, $context->userId);
        } catch (DecisionRefused $e) {
            throw RecordActionValidationException::form($e->getMessage());
        }
        return RecordActionResult::success(self::text($context, 'skip.done', 'The value will not be converted.'));
    }
}
