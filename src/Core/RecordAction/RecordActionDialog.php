<?php

declare(strict_types=1);

namespace Shipard\Core\RecordAction;

/**
 * Dialog akce záznamu (#172 D12, D13): titulek, nepovinný úvodní text,
 * popisek tlačítka odeslání (bez něj obecné „Provést“) a pole. Dialog bez
 * polí je jen potvrzení s textem.
 */
final class RecordActionDialog
{
    /** Široký dialog: pole vlevo, {@see $side} vpravo; na úzké obrazovce pod sebou. */
    public const string SIZE_WIDE = 'wide';

    public const array SIZES = [self::SIZE_WIDE];

    /** @var list<RecordActionField> */
    public readonly array $fields;

    /**
     * @param list<RecordActionField> $fields
     * @param string|null $size `null` = běžný dialog, {@see SIZE_WIDE} = široký
     * @param list<array<string, mixed>> $side bloky sdíleného obsahu vedle polí
     *        ({@see RecordActionContent}); u běžného dialogu pod poli
     * @param bool $deferred jen živý dialog ({@see LiveRecordAction}): popis
     *        z detailu je jen zástupný a frontend si o skutečný řekne při
     *        otevření — `describe()` pak nemusí nic počítat
     * @param bool $submitDisabled odeslat teď nejde (proč, říká obsah dialogu).
     *        Jen pro tlačítko — akce stejný stav odmítne i v `execute()`
     * @param RecordActionConfirm|null $confirm potvrzení před odesláním
     *        (#225 D23): tlačítko odeslání nejdřív otevře okno s jeho textem.
     *        Pravidlo drží akce — viz {@see RecordActionConfirm}
     */
    public function __construct(
        public readonly string $title,
        array $fields = [],
        public readonly ?string $intro = null,
        public readonly ?string $submitLabel = null,
        public readonly ?string $size = null,
        public readonly array $side = [],
        public readonly bool $deferred = false,
        public readonly bool $submitDisabled = false,
        public readonly ?RecordActionConfirm $confirm = null,
    ) {
        if (trim($title) === '') {
            throw new \InvalidArgumentException('Record action dialog needs a title');
        }
        if ($intro !== null && trim($intro) === '') {
            throw new \InvalidArgumentException('Record action dialog: intro must not be empty');
        }
        if ($submitLabel !== null && trim($submitLabel) === '') {
            throw new \InvalidArgumentException('Record action dialog: submitLabel must not be empty');
        }
        if ($size !== null && !in_array($size, self::SIZES, true)) {
            throw new \InvalidArgumentException(
                "Record action dialog: size '{$size}' is not one of: " . implode(', ', self::SIZES),
            );
        }
        RecordActionContent::assert($side, 'Record action dialog side');
        if (!array_is_list($fields)) {
            throw new \InvalidArgumentException('Record action dialog: fields must be a list');
        }
        $seen = [];
        $closedGroups = [];
        $group = null;
        foreach ($fields as $idx => $field) {
            if (!$field instanceof RecordActionField) {
                throw new \InvalidArgumentException("Record action dialog: fields[{$idx}] must be a RecordActionField");
            }
            if (isset($seen[$field->id])) {
                throw new \InvalidArgumentException("Record action dialog: field id '{$field->id}' is used twice");
            }
            $seen[$field->id] = true;

            // Pole téže skupiny jdou za sebou — skupina je nadpis, ne značka.
            if ($field->group !== $group) {
                if ($group !== null) {
                    $closedGroups[$group] = true;
                }
                $group = $field->group;
                if ($group !== null && isset($closedGroups[$group])) {
                    throw new \InvalidArgumentException(
                        "Record action dialog: fields of the group '{$group}' must follow one another",
                    );
                }
            }
        }
        // Potvrzení není pole — jméno shodné s polem by se v požadavku pletlo.
        if ($confirm !== null && isset($seen[$confirm->name])) {
            throw new \InvalidArgumentException(
                "Record action dialog: confirm name '{$confirm->name}' is also a field id",
            );
        }
        $this->fields = $fields;
    }

    /**
     * @param bool $live dialog živé akce ({@see LiveRecordAction}) — frontend
     *        si při změně pole říká o nový popis
     *
     * @return array<string, mixed>
     */
    public function toArray(bool $live = false): array
    {
        $dialog = [
            'title' => $this->title,
            'intro' => $this->intro,
            'submitLabel' => $this->submitLabel,
            'fields' => array_map(static fn (RecordActionField $field): array => $field->toArray(), $this->fields),
        ];
        if ($this->size !== null) {
            $dialog['size'] = $this->size;
        }
        if ($this->side !== []) {
            $dialog['side'] = $this->side;
        }
        if ($this->submitDisabled) {
            $dialog['submitDisabled'] = true;
        }
        if ($this->confirm !== null) {
            $dialog['confirm'] = $this->confirm->toArray();
        }
        if ($live) {
            $dialog['live'] = true;
            if ($this->deferred) {
                $dialog['deferred'] = true;
            }
        }
        return $dialog;
    }
}
