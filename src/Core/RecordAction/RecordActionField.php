<?php

declare(strict_types=1);

namespace Shipard\Core\RecordAction;

/**
 * Pole dialogu akce záznamu (#172 D13). Vzniká pojmenovanou továrnou podle
 * typu — `text()`, `textarea()`, `password()`, `number()`, `date()`,
 * `datetime()`, `checkbox()`, `select()`, `file()`, `notice()`; tvar hlídá
 * konstruktor, takže pole mimo kontrakt je výjimka z `describe()` (akce se
 * v detailu vynechá, #172 D19).
 *
 * Výchozí hodnota `"now"` u `date` / `datetime` znamená „teď“ — doplní ji
 * frontend při otevření dialogu. `notice` je jen text bez hodnoty.
 *
 * **Umístění a stav pole** (#225 D1) přidávají metody nad hotovým polem,
 * každá vrací nové pole: {@see inGroup()} (nadpis skupiny), {@see indented()}
 * (pole podřízené předchozímu), {@see withMeta()} (krátký text vpravo —
 * počet), {@see disabledWith()} (zakázané pole s hodnotou od serveru
 * a důvodem) a u `select` {@see segmented()} (volby jako přepínač).
 * Hodnotu zakázaného pole bere server při provedení ze svého popisu, ne
 * z požadavku ({@see RecordActionInputValidator}).
 */
final class RecordActionField
{
    public const string TEXT = 'text';
    public const string TEXTAREA = 'textarea';
    public const string PASSWORD = 'password';
    public const string NUMBER = 'number';
    public const string DATE = 'date';
    public const string DATETIME = 'datetime';
    public const string CHECKBOX = 'checkbox';
    public const string SELECT = 'select';
    public const string FILE = 'file';
    public const string LOOKUP = 'lookup';
    public const string NOTICE = 'notice';

    public const array TYPES = [
        self::TEXT, self::TEXTAREA, self::PASSWORD, self::NUMBER, self::DATE,
        self::DATETIME, self::CHECKBOX, self::SELECT, self::FILE, self::LOOKUP, self::NOTICE,
    ];

    /** `display` pole `select`: volby jako přepínač místo rozbalovací nabídky. */
    public const string DISPLAY_SEGMENTED = 'segmented';
    /** Volby pod sebou, každá smí nést větu `description` (#225 D12). */
    public const string DISPLAY_RADIO = 'radio';

    /** Kolik voleb se do přepínače vejde. */
    public const int MAX_SEGMENTS = 4;

    /** Výchozí hodnota `date` / `datetime`: okamžik otevření dialogu. */
    public const string NOW = 'now';

    /** Strop velikosti souboru, který deklarace `maxBytes` nesmí překročit. */
    public const int MAX_FILE_BYTES = 10 * 1024 * 1024;

    public const string DATE_FORMAT = 'Y-m-d';
    /** Tvar hodnoty `<input type="datetime-local">`. */
    public const string DATETIME_FORMAT = 'Y-m-d\TH:i';

    /**
     * @param list<array{value: string|int, label: string, description?: string}>|null $options nabídka pole `select`
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $label,
        public readonly bool $required = false,
        public readonly string|int|float|bool|null $default = null,
        public readonly ?string $hint = null,
        public readonly ?array $options = null,
        public readonly int|float|null $min = null,
        public readonly int|float|null $max = null,
        public readonly int|float|null $step = null,
        public readonly ?string $accept = null,
        public readonly ?int $maxBytes = null,
        public readonly ?string $group = null,
        public readonly bool $indent = false,
        public readonly ?string $meta = null,
        public readonly bool $disabled = false,
        public readonly string|int|float|bool|null $value = null,
        public readonly ?string $disabledReason = null,
        public readonly ?string $display = null,
        public readonly ?array $lookup = null,
        public readonly ?array $resolved = null,
    ) {
        if (preg_match('/^[a-z][a-zA-Z0-9_]*$/', $id) !== 1) {
            throw new \InvalidArgumentException("Record action field id '{$id}' must match [a-z][a-zA-Z0-9_]*");
        }
        if (trim($label) === '') {
            throw new \InvalidArgumentException("Record action field '{$id}' needs a label");
        }
        if ($hint !== null && trim($hint) === '') {
            throw new \InvalidArgumentException("Record action field '{$id}': hint must not be empty");
        }
    }

    public static function text(
        string $id,
        string $label,
        bool $required = false,
        ?string $default = null,
        ?string $hint = null,
    ): self {
        return new self($id, self::TEXT, $label, $required, $default, $hint);
    }

    public static function textarea(
        string $id,
        string $label,
        bool $required = false,
        ?string $default = null,
        ?string $hint = null,
    ): self {
        return new self($id, self::TEXTAREA, $label, $required, $default, $hint);
    }

    /** Heslo nemá výchozí hodnotu — do prohlížeče se žádné tajemství neposílá. */
    public static function password(string $id, string $label, bool $required = false, ?string $hint = null): self
    {
        return new self($id, self::PASSWORD, $label, $required, null, $hint);
    }

    public static function number(
        string $id,
        string $label,
        bool $required = false,
        int|float|null $default = null,
        ?string $hint = null,
        int|float|null $min = null,
        int|float|null $max = null,
        int|float|null $step = null,
    ): self {
        if ($min !== null && $max !== null && $min > $max) {
            throw new \InvalidArgumentException("Record action field '{$id}': min is greater than max");
        }
        if ($step !== null && $step <= 0) {
            throw new \InvalidArgumentException("Record action field '{$id}': step must be positive");
        }
        return new self($id, self::NUMBER, $label, $required, $default, $hint, min: $min, max: $max, step: $step);
    }

    /** @param string|null $default `YYYY-MM-DD`, nebo {@see self::NOW} */
    public static function date(
        string $id,
        string $label,
        bool $required = false,
        ?string $default = null,
        ?string $hint = null,
    ): self {
        if ($default !== null && $default !== self::NOW && self::parseDate($default) === null) {
            throw new \InvalidArgumentException("Record action field '{$id}': default must be YYYY-MM-DD or 'now'");
        }
        return new self($id, self::DATE, $label, $required, $default, $hint);
    }

    /** @param string|null $default `YYYY-MM-DDTHH:MM`, nebo {@see self::NOW} */
    public static function datetime(
        string $id,
        string $label,
        bool $required = false,
        ?string $default = null,
        ?string $hint = null,
    ): self {
        if ($default !== null && $default !== self::NOW && self::parseDateTime($default) === null) {
            throw new \InvalidArgumentException(
                "Record action field '{$id}': default must be YYYY-MM-DDTHH:MM or 'now'",
            );
        }
        return new self($id, self::DATETIME, $label, $required, $default, $hint);
    }

    public static function checkbox(string $id, string $label, bool $default = false, ?string $hint = null): self
    {
        return new self($id, self::CHECKBOX, $label, false, $default, $hint);
    }

    /**
     * Výběr z pevné nabídky. Volba smí nést nepovinnou větu `description`
     * — co volba znamená; ukazuje ji jen podoba {@see radio()}.
     *
     * @param list<array{value: string|int, label: string, description?: string}> $options
     */
    public static function select(
        string $id,
        string $label,
        array $options,
        bool $required = false,
        string|int|null $default = null,
        ?string $hint = null,
    ): self {
        if ($options === [] || !array_is_list($options)) {
            throw new \InvalidArgumentException("Record action field '{$id}': options must be a non-empty list");
        }
        $checked = [];
        $seen = [];
        foreach ($options as $idx => $option) {
            $value = is_array($option) ? ($option['value'] ?? null) : null;
            $optionLabel = is_array($option) ? ($option['label'] ?? null) : null;
            if ((!is_string($value) && !is_int($value)) || !is_string($optionLabel) || trim($optionLabel) === '') {
                throw new \InvalidArgumentException(
                    "Record action field '{$id}': options[{$idx}] must be {value: string|int, label: string}",
                );
            }
            if (isset($seen[(string) $value])) {
                throw new \InvalidArgumentException("Record action field '{$id}': option '{$value}' is listed twice");
            }
            $seen[(string) $value] = true;
            $description = $option['description'] ?? null;
            if ($description !== null && (!is_string($description) || trim($description) === '')) {
                throw new \InvalidArgumentException(
                    "Record action field '{$id}': options[{$idx}].description must be a non-empty string",
                );
            }
            $checked[] = ['value' => $value, 'label' => $optionLabel] + ($description === null ? [] : ['description' => $description]);
        }
        if ($default !== null && !isset($seen[(string) $default])) {
            throw new \InvalidArgumentException("Record action field '{$id}': default is not one of the options");
        }
        return new self($id, self::SELECT, $label, $required, $default, $hint, options: $checked);
    }

    /**
     * Jeden soubor.
     *
     * @param int $maxBytes limit velikosti, nejvýš {@see self::MAX_FILE_BYTES}
     * @param string|null $accept hodnota atributu `accept` (`.p12,.pfx`)
     */
    public static function file(
        string $id,
        string $label,
        int $maxBytes,
        ?string $accept = null,
        bool $required = false,
        ?string $hint = null,
    ): self {
        if ($maxBytes < 1 || $maxBytes > self::MAX_FILE_BYTES) {
            throw new \InvalidArgumentException(
                "Record action field '{$id}': maxBytes must be between 1 and " . self::MAX_FILE_BYTES,
            );
        }
        if ($accept !== null && trim($accept) === '') {
            throw new \InvalidArgumentException("Record action field '{$id}': accept must not be empty");
        }
        return new self($id, self::FILE, $label, $required, null, $hint, accept: $accept, maxBytes: $maxBytes);
    }

    /**
     * Jeden záznam z velké tabulky (#225 D9) — hodnota je celé kladné id.
     * Hledá týž lookup jako pole formuláře (`GET /_ui/lookup/{table}/search`),
     * `$filter` jsou jeho povolené filtry. Jestli záznam existuje a smí být
     * vybrán, ověřuje akce — validace vstupu hlídá jen tvar.
     *
     * @param array<string, scalar> $filter
     * @param array{primary: string, secondary?: ?string}|null $resolved popis výchozího záznamu
     */
    public static function lookup(
        string $id,
        string $label,
        string $table,
        array $filter = [],
        bool $required = false,
        ?int $default = null,
        ?array $resolved = null,
        ?string $hint = null,
    ): self {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $table) !== 1) {
            throw new \InvalidArgumentException("Record action field '{$id}': lookup table '{$table}' is not a table name");
        }
        foreach ($filter as $name => $value) {
            if (!is_string($name) || !is_scalar($value)) {
                throw new \InvalidArgumentException("Record action field '{$id}': lookup filter must be {name: scalar}");
            }
        }
        if ($default !== null && $default <= 0) {
            throw new \InvalidArgumentException("Record action field '{$id}': default must be a positive record id");
        }
        if ($resolved !== null && !is_string($resolved['primary'] ?? null)) {
            throw new \InvalidArgumentException("Record action field '{$id}': resolved must be {primary, secondary?}");
        }
        return new self(
            $id,
            self::LOOKUP,
            $label,
            $required,
            $default,
            $hint,
            lookup: ['table' => $table] + ($filter !== [] ? ['filter' => $filter] : []),
            resolved: $default !== null ? $resolved : null,
        );
    }

    /** Text v dialogu bez hodnoty (upozornění, co akce udělá). */
    public static function notice(string $id, string $text): self
    {
        return new self($id, self::NOTICE, $text);
    }

    /** Pole pod nadpisem skupiny; pole téže skupiny jdou v dialogu za sebou. */
    public function inGroup(string $group): self
    {
        if (trim($group) === '') {
            throw new \InvalidArgumentException("Record action field '{$this->id}': group must not be empty");
        }
        return clone($this, ['group' => $group]);
    }

    /** Pole podřízené předchozímu (odsazené). */
    public function indented(): self
    {
        return clone($this, ['indent' => true]);
    }

    /** Krátký text vpravo od pole — typicky počet. */
    public function withMeta(string $meta): self
    {
        if (trim($meta) === '') {
            throw new \InvalidArgumentException("Record action field '{$this->id}': meta must not be empty");
        }
        return clone($this, ['meta' => $meta]);
    }

    /**
     * Zakázané pole: ukazuje hodnotu serveru a důvod pod sebou. Při
     * provedení platí tato hodnota, ať klient pošle cokoli. Heslo, soubor
     * a `notice` zakázat nejde.
     */
    public function disabledWith(string|int|float|bool|null $value, ?string $reason = null): self
    {
        if (in_array($this->type, [self::PASSWORD, self::FILE, self::NOTICE], true)) {
            throw new \InvalidArgumentException("Record action field '{$this->id}': type '{$this->type}' cannot be disabled");
        }
        if ($reason !== null && trim($reason) === '') {
            throw new \InvalidArgumentException("Record action field '{$this->id}': disabledReason must not be empty");
        }
        if ($this->type === self::CHECKBOX && !is_bool($value)) {
            throw new \InvalidArgumentException("Record action field '{$this->id}': value of a disabled checkbox must be a boolean");
        }
        if ($this->type === self::SELECT && $value !== null) {
            $option = is_string($value) || is_int($value) ? $this->optionValue($value) : null;
            if ($option === null) {
                throw new \InvalidArgumentException("Record action field '{$this->id}': value of a disabled select is not one of the options");
            }
            $value = $option;
        }
        if ($this->type === self::LOOKUP && $value !== null && (!is_int($value) || $value <= 0)) {
            throw new \InvalidArgumentException("Record action field '{$this->id}': value of a disabled lookup must be a record id");
        }
        return clone($this, ['disabled' => true, 'value' => $value, 'disabledReason' => $reason]);
    }

    /** Volby pole `select` jako přepínač — nejvýš {@see MAX_SEGMENTS}. */
    public function segmented(): self
    {
        if ($this->type !== self::SELECT) {
            throw new \InvalidArgumentException("Record action field '{$this->id}': only a select can be segmented");
        }
        if (count($this->options ?? []) > self::MAX_SEGMENTS) {
            throw new \InvalidArgumentException(
                "Record action field '{$this->id}': a segmented select has at most " . self::MAX_SEGMENTS . ' options',
            );
        }
        return clone($this, ['display' => self::DISPLAY_SEGMENTED]);
    }

    /**
     * Volby pole `select` pod sebou jako přepínací řádky — každá se svou
     * větou `description`, má-li ji (#225 D12). Pro několik málo voleb,
     * které potřebují vysvětlit; počet se neomezuje.
     */
    public function radio(): self
    {
        if ($this->type !== self::SELECT) {
            throw new \InvalidArgumentException("Record action field '{$this->id}': only a select can be shown as radio rows");
        }
        return clone($this, ['display' => self::DISPLAY_RADIO]);
    }

    /** Nese pole hodnotu? `notice` ne. */
    public function hasValue(): bool
    {
        return $this->type !== self::NOTICE;
    }

    /**
     * Hodnota z nabídky pole `select` v typu, v jakém ji nabídka deklaruje;
     * `null`, když v nabídce není. Porovnává se textová podoba (z JSON
     * může přijít `"2"` i `2`).
     */
    public function optionValue(string|int $value): string|int|null
    {
        foreach ($this->options ?? [] as $option) {
            if ((string) $option['value'] === (string) $value) {
                return $option['value'];
            }
        }
        return null;
    }

    /** `YYYY-MM-DD` → datum o půlnoci; cokoli jiného (i 30. únor) `null`. */
    public static function parseDate(string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, $value);
        return $date !== false && $date->format(self::DATE_FORMAT) === $value ? $date : null;
    }

    /**
     * `YYYY-MM-DDTHH:MM` (hodnota `datetime-local`, volitelně se sekundami)
     * → okamžik v místním čase serveru; cokoli jiného `null`.
     */
    public static function parseDateTime(string $value): ?\DateTimeImmutable
    {
        foreach ([self::DATETIME_FORMAT, 'Y-m-d\TH:i:s'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
            if ($date !== false && $date->format($format) === $value) {
                return $date;
            }
        }
        return null;
    }

    /**
     * Tvar pro frontend: `{id, type, label, required?, default?, hint?}`
     * a klíče podle typu; `notice` je `{id, type, text}`. Umístění
     * (`group`, `indent`) nese i `notice`.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $placement = [];
        if ($this->group !== null) {
            $placement['group'] = $this->group;
        }
        if ($this->indent) {
            $placement['indent'] = true;
        }
        if ($this->type === self::NOTICE) {
            return ['id' => $this->id, 'type' => $this->type, 'text' => $this->label] + $placement;
        }

        $field = ['id' => $this->id, 'type' => $this->type, 'label' => $this->label, 'required' => $this->required];
        foreach ([
            'default' => $this->default,
            'hint' => $this->hint,
            'options' => $this->options,
            'min' => $this->min,
            'max' => $this->max,
            'step' => $this->step,
            'accept' => $this->accept,
            'maxBytes' => $this->maxBytes,
            'lookup' => $this->lookup,
            'resolved' => $this->resolved,
        ] as $key => $value) {
            if ($value !== null) {
                $field[$key] = $value;
            }
        }
        $field += $placement;
        if ($this->meta !== null) {
            $field['meta'] = $this->meta;
        }
        if ($this->display !== null) {
            $field['display'] = $this->display;
        }
        if ($this->disabled) {
            // `value` vždy, i `null` — zakázané pole ukazuje hodnotu serveru.
            $field['disabled'] = true;
            $field['value'] = $this->value;
            if ($this->disabledReason !== null) {
                $field['disabledReason'] = $this->disabledReason;
            }
        }
        return $field;
    }
}
