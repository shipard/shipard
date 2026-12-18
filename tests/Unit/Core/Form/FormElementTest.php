<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Form\FormElement;

class FormElementTest extends TestCase
{
    public static function validInputTypesProvider(): array
    {
        return [
            'null'     => [null],
            'text'     => ['text'],
            'email'    => ['email'],
            'tel'      => ['tel'],
            'url'      => ['url'],
            'password' => ['password'],
            'number'   => ['number'],
            'checkbox' => ['checkbox'],
            'date'     => ['date'],
            'datetime' => ['datetime'],
            'time'     => ['time'],
            'textarea' => ['textarea'],
            'markdown' => ['markdown'],
        ];
    }

    public function testMarkdownTemplateGoesToWireOnlyWhenSet(): void
    {
        $plain = new FormElement(type: 'input', column: 'body', inputType: 'markdown');
        $this->assertFalse($plain->template);
        $this->assertSame('markdown', $plain->toArray()['input_type']);
        $this->assertArrayNotHasKey('template', $plain->toArray());

        $template = new FormElement(type: 'input', column: 'body', inputType: 'markdown', template: true);
        $this->assertTrue($template->toArray()['template']);
    }

    public function testTemplateOnlyForMarkdownInput(): void
    {
        foreach ([
            ['type' => 'input', 'inputType' => 'textarea'],
            ['type' => 'input', 'inputType' => null],
            ['type' => 'select', 'inputType' => null],
        ] as $case) {
            try {
                new FormElement(type: $case['type'], column: 'body', inputType: $case['inputType'], template: true);
                $this->fail('Prvek ' . json_encode($case) . ' příznak template přijal.');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('template is only valid for markdown inputs', $e->getMessage());
            }
        }
    }

    public function testMarkdownInsideInlineRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('markdown input is not allowed inside inline groups');

        new FormElement(type: 'inline', elements: [
            new FormElement(type: 'input', column: 'body', inputType: 'markdown'),
        ]);
    }

    #[DataProvider('validInputTypesProvider')]
    public function testValidInputTypesPass(?string $inputType): void
    {
        $el = new FormElement(type: 'input', column: 'x', inputType: $inputType);
        $this->assertSame($inputType, $el->inputType);
    }

    public function testDatetimeLocalRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid inputType "datetime-local"');

        new FormElement(type: 'input', column: 'x', inputType: 'datetime-local');
    }

    public function testBogusInputTypeRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid inputType "bogus"');

        new FormElement(type: 'input', column: 'x', inputType: 'bogus');
    }

    public function testUnknownElementTypeRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid element type "group"');

        new FormElement(type: 'group');
    }

    public function testSubtableTypeRejected(): void
    {
        // subtable is now a tab, no longer a field element
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid element type "subtable"');

        new FormElement(type: 'subtable');
    }

    public function testWhitelistDoesNotApplyToNonInputElements(): void
    {
        // separator, select etc. don't render inputs — inputType is ignored
        $el = new FormElement(type: 'separator', inputType: 'datetime-local');
        $this->assertSame('separator', $el->type);
    }

    public function testInlineRequiresNonEmptyElements(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('inline element requires non-empty elements[]');

        new FormElement(type: 'inline');
    }

    public function testInlineWithDisallowedInnerTypeRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only input, select are allowed inside inline groups');

        new FormElement(type: 'inline', elements: [
            new FormElement(type: 'separator'),
        ]);
    }

    public function testInlineWithValidInnerElements(): void
    {
        $el = new FormElement(type: 'inline', elements: [
            new FormElement(type: 'input', column: 'date_tax', label: 'DUZP', inputType: 'date'),
            new FormElement(type: 'input', column: 'date_tax_duty', label: 'DPPD', inputType: 'date'),
        ]);
        $this->assertSame('inline', $el->type);
        $this->assertCount(2, $el->elements);
    }

    public function testComponentRequiresName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('component element requires componentName');

        new FormElement(type: 'component');
    }

    /** Prvek `html` zanikl (#150 D82) — formulář HTML se vzhledem neposílá. */
    public function testHtmlTypeIsRejected(): void
    {
        $this->assertNotContains('html', FormElement::ALLOWED_TYPES);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid element type "html"');

        new FormElement(type: 'html');
    }

    // ── content (#150 D83) ───────────────────────────────────────────────────

    public function testContentSerializesBlocks(): void
    {
        $blocks = [
            ['type' => 'hint', 'text' => 'Nápověda'],
            ['type' => 'composite', 'blocks' => [
                ['type' => 'heading', 'text' => 'Nadpis'],
                ['type' => 'properties', 'groups' => [['title' => '', 'items' => [['label' => 'A', 'value' => 'B']]]]],
            ]],
        ];
        $el = new FormElement(type: 'content', blocks: $blocks);
        $arr = $el->toArray();

        $this->assertSame('content', $arr['type']);
        $this->assertSame($blocks, $arr['blocks']);
        $this->assertArrayNotHasKey('content', $arr);
    }

    public function testContentRequiresBlocks(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('content element requires a non-empty list of blocks');

        new FormElement(type: 'content');
    }

    public function testContentRejectsEmptyBlocks(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('content element requires a non-empty list of blocks');

        new FormElement(type: 'content', blocks: []);
    }

    public function testContentRejectsUnknownBlockType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('content.blocks[1] has type "html"');

        new FormElement(type: 'content', blocks: [
            ['type' => 'text', 'text' => 'ok'],
            ['type' => 'html', 'html' => '<p>no</p>'],
        ]);
    }

    public function testContentRejectsBlockWithoutType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('content.blocks[0] has type ""');

        new FormElement(type: 'content', blocks: [['text' => 'bez typu']]);
    }

    /** Blok `code`: `copy` je boolean (#191 D41) — jiná hodnota je porušení kontraktu. */
    public function testContentRejectsCodeBlockOutsideItsShape(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('content.blocks[1]: code.copy must be a boolean');

        new FormElement(type: 'content', blocks: [
            ['type' => 'code', 'text' => 'ls', 'copy' => true],
            ['type' => 'code', 'text' => 'ls', 'copy' => 'yes'],
        ]);
    }

    /** Blok vázaný na viewer do formuláře nesmí ani vnořený v `composite`. */
    public function testContentRejectsViewerBlockInsideComposite(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('content.blocks[0] has type "document"');

        new FormElement(type: 'content', blocks: [
            ['type' => 'composite', 'blocks' => [['type' => 'document']]],
        ]);
    }

    public function testContentRejectsNonArrayBlock(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('content.blocks[0] must be array');

        new FormElement(type: 'content', blocks: ['text']);
    }

    public function testBlocksOnlyValidForContent(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('blocks are only valid for content elements');

        new FormElement(type: 'separator', blocks: [['type' => 'text', 'text' => 'x']]);
    }

    public function testToArrayOmitsNullProperties(): void
    {
        $el = new FormElement(type: 'input', column: 'name', label: 'Name');
        $arr = $el->toArray();

        $this->assertSame('input', $arr['type']);
        $this->assertSame('name', $arr['column']);
        $this->assertSame('Name', $arr['label']);
        $this->assertArrayNotHasKey('placeholder', $arr);
        $this->assertArrayNotHasKey('triggers', $arr);
        $this->assertArrayNotHasKey('options', $arr);
        $this->assertArrayNotHasKey('content', $arr);
        $this->assertArrayNotHasKey('cols', $arr);
    }

    public function testToArrayIncludesBooleanFlags(): void
    {
        $el = new FormElement(type: 'input', column: 'email', required: true, readOnly: true, hidden: true);
        $arr = $el->toArray();

        $this->assertTrue($arr['required']);
        $this->assertTrue($arr['read_only']);
        $this->assertTrue($arr['hidden']);
    }

    public function testAllowCustomOnlyOnSelectAndGoesToWireFormat(): void
    {
        $el = new FormElement(type: 'select', column: 'model', options: [['value' => 'a', 'label' => 'A']], allowCustom: true);
        $this->assertTrue($el->toArray()['allow_custom']);
        $this->assertArrayNotHasKey('allow_custom', (new FormElement(type: 'select', column: 'model'))->toArray());

        $this->expectException(\InvalidArgumentException::class);
        new FormElement(type: 'input', column: 'model', allowCustom: true);
    }

    public function testToArrayOmitsFalseBooleans(): void
    {
        $el = new FormElement(type: 'input', column: 'x');
        $arr = $el->toArray();

        $this->assertArrayNotHasKey('required', $arr);
        $this->assertArrayNotHasKey('read_only', $arr);
        $this->assertArrayNotHasKey('hidden', $arr);
    }

    public function testInlineSerialization(): void
    {
        $el = new FormElement(type: 'inline', elements: [
            new FormElement(type: 'input', column: 'date_tax', label: 'DUZP', inputType: 'date'),
            new FormElement(type: 'input', column: 'date_tax_duty', label: 'DPPD', inputType: 'date'),
        ]);
        $arr = $el->toArray();

        $this->assertSame('inline', $arr['type']);
        $this->assertCount(2, $arr['elements']);
        $this->assertSame('date_tax', $arr['elements'][0]['column']);
        $this->assertSame('DPPD', $arr['elements'][1]['label']);
    }

    public function testSelectWithOptions(): void
    {
        $el = new FormElement(
            type: 'select',
            column: 'person_type',
            label: 'Type',
            options: [
                ['value' => 0, 'label' => 'Undefined'],
                ['value' => 1, 'label' => 'Person'],
            ],
        );
        $arr = $el->toArray();

        $this->assertSame('select', $arr['type']);
        $this->assertCount(2, $arr['options']);
        $this->assertSame('Person', $arr['options'][1]['label']);
    }

    public function testMultiselectWithOptions(): void
    {
        $el = new FormElement(
            type: 'multiselect',
            column: 'content_tags',
            label: 'Tags',
            options: [
                ['value' => 'vehicle.fuel', 'label' => 'Pohonné hmoty'],
                ['value' => 'it.software', 'label' => 'Software a SaaS'],
            ],
        );
        $arr = $el->toArray();

        $this->assertSame('multiselect', $arr['type']);
        $this->assertSame('content_tags', $arr['column']);
        $this->assertCount(2, $arr['options']);
        $this->assertSame('it.software', $arr['options'][1]['value']);
    }

    public function testMultiselectRequiresColumn(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('multiselect element requires column');

        new FormElement(type: 'multiselect');
    }

    public function testMultiselectInsideInlineRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FormElement(type: 'inline', elements: [
            new FormElement(type: 'multiselect', column: 'content_tags'),
        ]);
    }

    public function testComponentSerialization(): void
    {
        $el = new FormElement(type: 'component', componentName: 'recapitulation');
        $arr = $el->toArray();

        $this->assertSame('component', $arr['type']);
        $this->assertSame('recapitulation', $arr['component_name']);
        $this->assertArrayNotHasKey('params', $arr);
    }

    public function testComponentParamsSerialization(): void
    {
        $el = new FormElement(type: 'component', componentName: 'printTextVariables', params: ['table_id' => 303]);
        $arr = $el->toArray();

        $this->assertSame(['table_id' => 303], $arr['params']);
    }

    // -------- Lookup --------

    public function testLookupBasic(): void
    {
        $el = new FormElement(
            type: 'lookup',
            column: 'partner',
            label: 'Partner',
            lookup: ['table' => 'base_persons_persons', 'filter' => null],
        );

        $this->assertSame('lookup', $el->type);
        $this->assertSame('partner', $el->column);
        $this->assertSame(['table' => 'base_persons_persons', 'filter' => null], $el->lookup);
    }

    public function testLookupRequiresColumn(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('lookup element requires column');

        new FormElement(
            type: 'lookup',
            lookup: ['table' => 'base_persons_persons'],
        );
    }

    public function testLookupRequiresLookupConfig(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('lookup element requires lookup config');

        new FormElement(type: 'lookup', column: 'partner');
    }

    public function testLookupRequiresTable(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('lookup.table must be a non-empty string');

        new FormElement(
            type: 'lookup',
            column: 'partner',
            lookup: ['table' => ''],
        );
    }

    public function testLookupFilterMustBeArrayOrNull(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('lookup.filter must be array|null');

        new FormElement(
            type: 'lookup',
            column: 'partner',
            lookup: ['table' => 't', 'filter' => 'oops'],
        );
    }

    public function testLookupSerializationWithFilter(): void
    {
        $el = new FormElement(
            type: 'lookup',
            column: 'partner_address',
            lookup: ['table' => 'base_persons_addresses', 'filter' => ['person' => 42]],
        );
        $arr = $el->toArray();

        $this->assertSame('lookup', $arr['type']);
        $this->assertSame('partner_address', $arr['column']);
        $this->assertSame(['table' => 'base_persons_addresses', 'filter' => ['person' => 42]], $arr['lookup']);
    }

    public function testLookupSerializationEmptyFilterAsNull(): void
    {
        $el = new FormElement(
            type: 'lookup',
            column: 'partner',
            lookup: ['table' => 't', 'filter' => []],
        );

        $this->assertNull($el->toArray()['lookup']['filter']);
    }

    public function testLookupInsideInlineRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only input, select are allowed inside inline groups');

        new FormElement(
            type: 'inline',
            elements: [
                new FormElement(
                    type: 'lookup',
                    column: 'partner',
                    lookup: ['table' => 't'],
                ),
            ],
        );
    }


    // -------- Multilookup (#176) --------

    public function testMultiLookupBasic(): void
    {
        $el = new FormElement(
            type: 'multilookup',
            column: 'places',
            label: 'Místa',
            lookup: ['table' => 'base_places_places', 'filter' => ['types' => 'office'], 'ref_column' => 'place'],
        );

        $this->assertSame('multilookup', $el->type);
        $this->assertSame('places', $el->column);
        $this->assertSame('place', $el->lookup['ref_column']);
        // Klient dostane jen tabulku a filtr — odkazový sloupec je věc serveru.
        $this->assertSame(
            ['table' => 'base_places_places', 'filter' => ['types' => 'office']],
            $el->toArray()['lookup'],
        );
    }

    public function testMultiLookupRequiresColumn(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('multilookup element requires column');

        new FormElement(type: 'multilookup', lookup: ['table' => 't']);
    }

    public function testMultiLookupRequiresLookupTable(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('multilookup lookup.table must be a non-empty string');

        new FormElement(type: 'multilookup', column: 'places', lookup: ['table' => '']);
    }

    public function testMultiLookupRequiresLookupConfig(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('multilookup element requires lookup config');

        new FormElement(type: 'multilookup', column: 'places');
    }

    public function testMultiLookupRejectsEmptyRefColumn(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('multilookup lookup.ref_column must be a non-empty string');

        new FormElement(type: 'multilookup', column: 'places', lookup: ['table' => 't', 'ref_column' => '']);
    }

    public function testMultiLookupRejectsEditAndCreateFlags(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('multilookup does not support lookup.create_form');

        new FormElement(type: 'multilookup', column: 'places', lookup: ['table' => 't', 'create_form' => true]);
    }

    public function testMultiLookupNotAllowedInInline(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only input, select are allowed inside inline groups');

        new FormElement(
            type: 'inline',
            elements: [
                new FormElement(type: 'multilookup', column: 'places', lookup: ['table' => 't']),
            ],
        );
    }
}
