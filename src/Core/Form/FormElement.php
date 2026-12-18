<?php

declare(strict_types=1);

namespace Shipard\Core\Form;

use Shipard\Core\Viewer\Detail\DetailContent;

/**
 * Prvek formuláře. Typ `html` zanikl (#150 D82, obdoba D30 v detailu):
 * formulář HTML se vzhledem neposílá — jednoduchý obsah nese prvek
 * `content` s bloky detailu (`$blocks`), složitější pojmenovaná komponenta
 * (`component`). Hlídá `FormContractTest`.
 */
final class FormElement
{
    public const ALLOWED_TYPES = [
        'input',
        'select',
        'multiselect',
        'lookup',
        'multilookup',
        'separator',
        'inline',
        'component',
        'content',
    ];

    public const ALLOWED_INPUT_TYPES = [
        null,
        'text',
        'email',
        'tel',
        'url',
        'password',
        'number',
        'checkbox',
        'date',
        'datetime',
        'time',
        'textarea',
        'markdown',
    ];

    /** Input types that may appear inside an inline group. */
    private const INLINE_INNER_ALLOWED_TYPES = ['input', 'select'];

    /**
     * @param FormElement[]|null $elements Used by inline groups.
     * @param array<int, array{value: mixed, label: string}>|null $options
     * @param array{table: string, filter: array<string, scalar>|null}|null $lookup
     *     U prvku `multilookup` (#176) navíc nepovinné `ref_column` — odkazový
     *     sloupec child tabulky, když ho nejde odvodit (`MultiLookupBinding`);
     *     klientovi se neposílá.
     * @param list<array<string, mixed>>|null $blocks Bloky obsahu prvku `content`
     *     (#150 D83) — kontrakt detailu záznamu (`DetailContent`), jen typy
     *     sdílené komponenty frontendu (`DetailContent::SHARED_TYPES`).
     * @param bool $template Jen `inputType: markdown` (#192 D16): text je
     *     šablona — editor nechává značky Twig `{{ … }}`, `{% … %}`, `{# … #}`
     *     beze změny a zvýrazní je.
     */
    public function __construct(
        public readonly string $type,
        public readonly ?string $column = null,
        public readonly ?string $label = null,
        public readonly ?string $placeholder = null,
        public readonly bool $required = false,
        public readonly bool $readOnly = false,
        public readonly bool $hidden = false,
        public readonly ?string $triggers = null,
        public readonly ?string $hint = null,
        public readonly ?array $options = null,
        public readonly ?array $elements = null,
        public readonly ?string $componentName = null,
        public readonly ?string $inputType = null,
        public readonly ?array $lookup = null,
        public readonly ?array $params = null,
        public readonly bool $allowCustom = false,
        public readonly ?array $blocks = null,
        public readonly bool $template = false,
    ) {
        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            throw new \InvalidArgumentException(sprintf(
                'Invalid element type "%s". Allowed: %s',
                $type,
                implode(', ', self::ALLOWED_TYPES),
            ));
        }

        if ($type === 'input' && !in_array($inputType, self::ALLOWED_INPUT_TYPES, true)) {
            throw new \InvalidArgumentException(sprintf(
                'Invalid inputType "%s". Allowed: %s',
                $inputType,
                implode(', ', array_map(fn($t) => $t ?? 'null', self::ALLOWED_INPUT_TYPES)),
            ));
        }

        if ($type === 'inline') {
            if ($elements === null || $elements === []) {
                throw new \InvalidArgumentException('inline element requires non-empty elements[]');
            }
            foreach ($elements as $i => $inner) {
                if (!$inner instanceof FormElement) {
                    throw new \InvalidArgumentException(
                        sprintf('inline.elements[%d] must be FormElement, got %s', $i, get_debug_type($inner)),
                    );
                }
                if (!in_array($inner->type, self::INLINE_INNER_ALLOWED_TYPES, true)) {
                    throw new \InvalidArgumentException(sprintf(
                        'inline.elements[%d] has type "%s"; only %s are allowed inside inline groups',
                        $i,
                        $inner->type,
                        implode(', ', self::INLINE_INNER_ALLOWED_TYPES),
                    ));
                }
                // Editor Markdownu je blok přes celou šířku pole — vedle
                // jiných polí v řádku se nevykreslí.
                if ($inner->inputType === 'markdown') {
                    throw new \InvalidArgumentException(
                        sprintf('inline.elements[%d]: markdown input is not allowed inside inline groups', $i),
                    );
                }
            }
        }

        if ($template && !($type === 'input' && $inputType === 'markdown')) {
            throw new \InvalidArgumentException('template is only valid for markdown inputs');
        }

        // allowCustom (tasks/ai-functions.md D44): select, do kterého jde
        // napsat i hodnota mimo nabídku — klient vykreslí vstup s datalistem.
        if ($allowCustom && $type !== 'select') {
            throw new \InvalidArgumentException('allowCustom is only valid for select elements');
        }

        if ($type === 'multiselect' && ($column === null || $column === '')) {
            throw new \InvalidArgumentException('multiselect element requires column');
        }

        if ($type === 'component' && ($componentName === null || $componentName === '')) {
            throw new \InvalidArgumentException('component element requires componentName');
        }

        if ($type === 'content') {
            self::assertContentBlocks($blocks);
        } elseif ($blocks !== null) {
            throw new \InvalidArgumentException('blocks are only valid for content elements');
        }

        if ($type === 'lookup') {
            if ($column === null || $column === '') {
                throw new \InvalidArgumentException('lookup element requires column');
            }
            if ($lookup === null) {
                throw new \InvalidArgumentException('lookup element requires lookup config {table, filter?}');
            }
            $table = $lookup['table'] ?? null;
            if (!is_string($table) || $table === '') {
                throw new \InvalidArgumentException('lookup.table must be a non-empty string');
            }
            if (array_key_exists('filter', $lookup) && $lookup['filter'] !== null && !is_array($lookup['filter'])) {
                throw new \InvalidArgumentException('lookup.filter must be array|null');
            }
            if (array_key_exists('edit_form', $lookup) && !is_bool($lookup['edit_form'])) {
                throw new \InvalidArgumentException('lookup.edit_form must be bool');
            }
            if (array_key_exists('create_form', $lookup) && !is_bool($lookup['create_form'])) {
                throw new \InvalidArgumentException('lookup.create_form must be bool');
            }
            if (array_key_exists('edit_triggers', $lookup) && !is_bool($lookup['edit_triggers'])) {
                throw new \InvalidArgumentException('lookup.edit_triggers must be bool');
            }
            if (array_key_exists('create_defaults', $lookup) && !is_bool($lookup['create_defaults'])) {
                throw new \InvalidArgumentException('lookup.create_defaults must be bool');
            }
        }

        // Výběr více záznamů z tabulky (#176 D1): `column` = `dataKey` child
        // tabulky rodiče, hodnota = seznam id. Úprava ani založení záznamu
        // z pole není (D6), proto žádné příznaky `lookup`.
        if ($type === 'multilookup') {
            if ($column === null || $column === '') {
                throw new \InvalidArgumentException('multilookup element requires column');
            }
            if ($lookup === null) {
                throw new \InvalidArgumentException('multilookup element requires lookup config {table, filter?, ref_column?}');
            }
            $table = $lookup['table'] ?? null;
            if (!is_string($table) || $table === '') {
                throw new \InvalidArgumentException('multilookup lookup.table must be a non-empty string');
            }
            if (array_key_exists('filter', $lookup) && $lookup['filter'] !== null && !is_array($lookup['filter'])) {
                throw new \InvalidArgumentException('multilookup lookup.filter must be array|null');
            }
            $refColumn = $lookup['ref_column'] ?? null;
            if ($refColumn !== null && (!is_string($refColumn) || $refColumn === '')) {
                throw new \InvalidArgumentException('multilookup lookup.ref_column must be a non-empty string');
            }
            foreach (['edit_form', 'create_form', 'edit_triggers', 'create_defaults'] as $flag) {
                if (array_key_exists($flag, $lookup)) {
                    throw new \InvalidArgumentException("multilookup does not support lookup.{$flag}");
                }
            }
        }
    }

    /**
     * Prvek `content`: neprázdný seznam bloků, každý blok pole s typem ze
     * sdílené komponenty — včetně bloků vnořených v `composite`. Blok vázaný
     * na viewer (`document`, `attachments`…) ani HTML do formuláře nepatří.
     */
    private static function assertContentBlocks(?array $blocks): void
    {
        if ($blocks === null || $blocks === [] || !array_is_list($blocks)) {
            throw new \InvalidArgumentException('content element requires a non-empty list of blocks');
        }
        foreach ($blocks as $i => $block) {
            if (!is_array($block)) {
                throw new \InvalidArgumentException(
                    sprintf('content.blocks[%d] must be array, got %s', $i, get_debug_type($block)),
                );
            }
            $unshared = DetailContent::unsharedTypes($block);
            if ($unshared !== []) {
                throw new \InvalidArgumentException(sprintf(
                    'content.blocks[%d] has type "%s"; allowed: %s',
                    $i,
                    $unshared[0],
                    implode(', ', DetailContent::SHARED_TYPES),
                ));
            }
            $problems = DetailContent::blockProblems($block);
            if ($problems !== []) {
                throw new \InvalidArgumentException(sprintf('content.blocks[%d]: %s', $i, $problems[0]));
            }
        }
    }

    public function toArray(): array
    {
        $result = ['type' => $this->type];

        if ($this->column !== null) {
            $result['column'] = $this->column;
        }
        if ($this->label !== null) {
            $result['label'] = $this->label;
        }
        if ($this->placeholder !== null) {
            $result['placeholder'] = $this->placeholder;
        }
        if ($this->required) {
            $result['required'] = true;
        }
        if ($this->readOnly) {
            $result['read_only'] = true;
        }
        if ($this->hidden) {
            $result['hidden'] = true;
        }
        if ($this->triggers !== null) {
            $result['triggers'] = $this->triggers;
        }
        if ($this->hint !== null) {
            $result['hint'] = $this->hint;
        }
        if ($this->options !== null) {
            $result['options'] = $this->options;
        }
        if ($this->allowCustom) {
            $result['allow_custom'] = true;
        }
        if ($this->elements !== null) {
            $result['elements'] = array_map(
                fn(FormElement $el) => $el->toArray(),
                $this->elements,
            );
        }
        if ($this->blocks !== null) {
            $result['blocks'] = $this->blocks;
        }
        if ($this->componentName !== null) {
            $result['component_name'] = $this->componentName;
        }
        if ($this->params !== null) {
            $result['params'] = $this->params;
        }
        if ($this->inputType !== null) {
            $result['input_type'] = $this->inputType;
        }
        if ($this->template) {
            $result['template'] = true;
        }
        if ($this->lookup !== null) {
            $filter = $this->lookup['filter'] ?? null;
            $lookupOut = [
                'table'  => $this->lookup['table'],
                'filter' => is_array($filter) && $filter !== [] ? $filter : null,
            ];
            if (!empty($this->lookup['edit_form'])) {
                $lookupOut['edit_form'] = true;
            }
            if (!empty($this->lookup['create_form'])) {
                $lookupOut['create_form'] = true;
            }
            if (!empty($this->lookup['edit_triggers'])) {
                $lookupOut['edit_triggers'] = true;
            }
            if (!empty($this->lookup['create_defaults'])) {
                $lookupOut['create_defaults'] = true;
            }
            $result['lookup'] = $lookupOut;
        }

        return $result;
    }
}
