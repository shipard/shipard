<?php

declare(strict_types=1);

namespace Shipard\Core\RecordAction;

/**
 * Potvrzení před odesláním dialogu akce (#225 D23): tlačítko odeslání
 * nejdřív otevře okno s tímto textem a dialog se odešle až po potvrzení;
 * Zrušit se vrací k rozepsaným hodnotám beze změny. Je pro změnu, o které
 * dialog sám neřekne dost nahlas, co zahodí — zaškrtávací pole na konci
 * dlouhého dialogu člověk nevidí.
 *
 * Okno říká `title`, `text` a řádky `items` (co přesně se stane).
 *
 * **Jméno potvrzení** ({@see $name}) posílá frontend po potvrzení vedle
 * hodnot (`confirm` v těle požadavku). Platí jen tehdy, když se shoduje se
 * jménem v popisu složeném pro poslané hodnoty — akce se ptá
 * {@see RecordActionInput::confirmed()}. Jméno proto má nést otisk toho, co
 * potvrzení kryje: jiná změna = jiné jméno = nové potvrzení. Živý dialog
 * ({@see LiveRecordAction}) dostává potvrzení s každým popisem znovu.
 *
 * Potvrzení je věc dialogu: **pravidlo drží akce** — bez platného potvrzení
 * vrátí z `execute()` chybu dialogu ({@see RecordActionValidationException::form()}).
 * Jádro samo nic nevynucuje.
 */
final class RecordActionConfirm
{
    /** @var list<string> */
    public readonly array $items;

    /**
     * @param string $name jméno potvrzení — tvar id pole
     * @param string|null $text věta nad řádky
     * @param list<string> $items řádky: co se potvrzením stane
     * @param string|null $submitLabel popisek potvrzovacího tlačítka; bez něj
     *        popisek tlačítka odeslání dialogu
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly ?string $text = null,
        array $items = [],
        public readonly ?string $submitLabel = null,
    ) {
        if (preg_match('/^[a-z][a-zA-Z0-9_]*$/', $name) !== 1) {
            throw new \InvalidArgumentException("Record action confirm: name '{$name}' is not valid");
        }
        if (trim($title) === '') {
            throw new \InvalidArgumentException('Record action confirm needs a title');
        }
        if ($text !== null && trim($text) === '') {
            throw new \InvalidArgumentException('Record action confirm: text must not be empty');
        }
        if ($submitLabel !== null && trim($submitLabel) === '') {
            throw new \InvalidArgumentException('Record action confirm: submitLabel must not be empty');
        }
        if (!array_is_list($items)) {
            throw new \InvalidArgumentException('Record action confirm: items must be a list');
        }
        foreach ($items as $idx => $item) {
            if (!is_string($item) || trim($item) === '') {
                throw new \InvalidArgumentException("Record action confirm: items[{$idx}] must be a non-empty text");
            }
        }
        if ($text === null && $items === []) {
            throw new \InvalidArgumentException('Record action confirm needs a text or items');
        }
        $this->items = $items;
    }

    /** @return array{name: string, title: string, text: ?string, items: list<string>, submitLabel: ?string} */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'text' => $this->text,
            'items' => $this->items,
            'submitLabel' => $this->submitLabel,
        ];
    }
}
