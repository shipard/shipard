<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Form;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Form\JsoncFormLoader;

class JsoncFormLoaderTest extends TestCase
{
    private string $tmpDir;

    /** @var string[] */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/shpd-jsoncformloader-' . uniqid();
        if (!is_dir($this->tmpDir)) {
            mkdir($this->tmpDir, 0700, true);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir);
    }

    private function writeJsonc(string $content): string
    {
        $path = $this->tmpDir . '/form_' . count($this->tmpFiles) . '.jsonc';
        file_put_contents($path, $content);
        $this->tmpFiles[] = $path;
        return $path;
    }

    private function makeTableDef(array $columns = []): TableDefinition
    {
        $defaultCols = [
            ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
        ];
        return TableDefinition::fromArray([
            'tableId' => 100,
            'name'    => 'test_table',
            'columns' => array_merge($defaultCols, $columns),
        ]);
    }

    public function testLoadsCreateLabelAndCloseOnCreate(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "title": "Kontakt",
            "createLabel": "Create contact",
            "createLabel:cs": "Založit kontakt",
            "closeOnCreate": true,
            "tabs": [
                {"id": "basic", "label": "Kontakt", "sections": [
                    {"columns": [{"elements": [{"type": "input", "column": "name"}]}]}
                ]}
            ]
        }
        JSON);
        $tableDef = $this->makeTableDef([['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 100]]);

        $def = (new JsoncFormLoader())->load(jsonPath: $path, tableDef: $tableDef, tableId: 'test_table', language: 'cs');

        $this->assertSame('Založit kontakt', $def->createLabel);
        $this->assertTrue($def->closeOnCreate);
    }

    public function testLoadsBasicForm(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "title": "Kontakt",
            "titleNew": "Nový kontakt",
            "tabs": [
                {
                    "id": "basic",
                    "label": "Kontakt",
                    "sections": [
                        {
                            "columns": [
                                {"elements": [
                                    {"type": "input", "column": "name", "required": true},
                                    {"type": "input", "column": "email", "inputType": "email"}
                                ]}
                            ]
                        }
                    ]
                }
            ]
        }
        JSON);

        $def = (new JsoncFormLoader())->load(
            jsonPath: $path,
            tableDef: $this->makeTableDef([
                ['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 100],
                ['id' => 'email', 'name' => 'Email', 'type' => 'varchar', 'length' => 200],
            ]),
            tableId: 'test_table',
        );

        $this->assertSame('Kontakt', $def->title);
        $this->assertSame('Nový kontakt', $def->titleNew);
        $this->assertNull($def->createLabel);
        $this->assertFalse($def->closeOnCreate);
        $this->assertCount(1, $def->tabs);

        $tab = $def->tabs[0];
        $this->assertSame('basic', $tab->id);
        $this->assertSame('fields', $tab->type);
        $this->assertCount(1, $tab->sections);

        $col = $tab->sections[0]->columns[0];
        $this->assertCount(2, $col->elements);
        $this->assertSame('name', $col->elements[0]->column);
        $this->assertTrue($col->elements[0]->required);
        $this->assertSame('email', $col->elements[1]->inputType);
    }

    public function testAutoFillsLabelFromTableDef(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "title": "T",
            "tabs": [{
                "id": "basic", "label": "B",
                "sections": [{"columns": [{"elements": [
                    {"type": "input", "column": "name"}
                ]}]}]
            }]
        }
        JSON);

        $def = (new JsoncFormLoader())->load(
            jsonPath: $path,
            tableDef: $this->makeTableDef([
                ['id' => 'name', 'name' => 'Jméno', 'type' => 'varchar', 'length' => 100],
            ]),
        );

        $this->assertSame('Jméno', $def->tabs[0]->sections[0]->columns[0]->elements[0]->label);
    }

    public function testSkipsOptionalElementsForColumnsMissingFromTableDef(): void
    {
        // Extension sloupec volitelného modulu (accounting_account) na DS bez
        // toho modulu: `optional` element se vynechá, separator a ostatní pole
        // zůstávají. Bez `optional` se element postaví jako dřív (legacy).
        $path = $this->writeJsonc(<<<JSON
        {
            "title": "T",
            "tabs": [{
                "id": "basic", "label": "B",
                "sections": [{"columns": [{"elements": [
                    {"type": "input", "column": "name"},
                    {"type": "separator", "label": "Nastavení"},
                    {"type": "lookup", "column": "accounting_account", "optional": true,
                     "lookup": {"table": "economy_accounting_accounts"}},
                    {"type": "input", "column": "legacy_missing"},
                    {"type": "input", "column": "sort_order"}
                ]}]}]
            }]
        }
        JSON);

        $def = (new JsoncFormLoader())->load(
            jsonPath: $path,
            tableDef: $this->makeTableDef([
                ['id' => 'name',       'name' => 'Jméno',  'type' => 'varchar', 'length' => 100],
                ['id' => 'sort_order', 'name' => 'Pořadí', 'type' => 'smallint'],
            ]),
        );

        $elements = $def->tabs[0]->sections[0]->columns[0]->elements;
        $this->assertSame(
            ['name', null, 'legacy_missing', 'sort_order'],
            array_map(fn($el) => $el->column, $elements),
        );
        $this->assertSame('separator', $elements[1]->type);
    }

    public function testDerivesInputTypeFromColumnType(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{
                "id": "basic", "label": "B",
                "sections": [{"columns": [{"elements": [
                    {"type": "input", "column": "birth"},
                    {"type": "input", "column": "active"},
                    {"type": "input", "column": "note"}
                ]}]}]
            }]
        }
        JSON);

        $def = (new JsoncFormLoader())->load(
            jsonPath: $path,
            tableDef: $this->makeTableDef([
                ['id' => 'birth',  'name' => 'Birth',  'type' => 'date'],
                ['id' => 'active', 'name' => 'Active', 'type' => 'boolean'],
                ['id' => 'note',   'name' => 'Note',   'type' => 'text'],
            ]),
        );

        $els = $def->tabs[0]->sections[0]->columns[0]->elements;
        $this->assertSame('date', $els[0]->inputType);
        $this->assertSame('checkbox', $els[1]->inputType);
        $this->assertSame('textarea', $els[2]->inputType);
    }

    public function testColumnFormatGivesMarkdownEditor(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{
                "id": "basic", "label": "B",
                "sections": [{"columns": [{"elements": [
                    {"type": "input", "column": "body"},
                    {"type": "input", "column": "template"},
                    {"type": "input", "column": "template", "inputType": "textarea"},
                    {"type": "input", "column": "template", "inputType": "markdown"},
                    {"type": "input", "column": "note", "inputType": "markdown"}
                ]}]}]
            }]
        }
        JSON);

        $def = (new JsoncFormLoader())->load(
            jsonPath: $path,
            tableDef: $this->makeTableDef([
                ['id' => 'body',     'name' => 'Body',     'type' => 'text', 'format' => 'markdown'],
                ['id' => 'template', 'name' => 'Template', 'type' => 'text', 'format' => 'markdownTemplate'],
                ['id' => 'note',     'name' => 'Note',     'type' => 'text'],
            ]),
        );

        $els = $def->tabs[0]->sections[0]->columns[0]->elements;
        $this->assertSame(['markdown', false], [$els[0]->inputType, $els[0]->template]);
        $this->assertSame(['markdown', true], [$els[1]->inputType, $els[1]->template]);
        // Výslovný typ v JSONC má přednost — obyčejné pole šablonu nenese.
        $this->assertSame(['textarea', false], [$els[2]->inputType, $els[2]->template]);
        // Režim šablony říká sloupec, i když typ prvku zapsal formulář.
        $this->assertSame(['markdown', true], [$els[3]->inputType, $els[3]->template]);
        $this->assertSame(['markdown', false], [$els[4]->inputType, $els[4]->template]);
    }

    public function testAutoResolvesSelectOptionsFromCfgItem(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{
                "id": "basic", "label": "B",
                "sections": [{"columns": [{"elements": [
                    {"type": "select", "column": "person_type"}
                ]}]}]
            }]
        }
        JSON);

        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(
            fn(string $id) => $id === 'base.persons.personTypes'
                ? ['0' => ['name' => 'Undefined'], '1' => ['name' => 'Person']]
                : null,
        );

        $def = (new JsoncFormLoader())->load(
            jsonPath: $path,
            tableDef: $this->makeTableDef([
                ['id' => 'person_type', 'name' => 'Type', 'type' => 'enumInt', 'cfgItem' => 'base.persons.personTypes'],
            ]),
            config: $config,
        );

        $el = $def->tabs[0]->sections[0]->columns[0]->elements[0];
        $this->assertSame('select', $el->type);
        $this->assertCount(2, $el->options);
        $this->assertSame(0, $el->options[0]['value']);
    }

    public function testLocalizationSelectsLanguage(): void
    {
        $path = $this->writeJsonc(<<<'JSON'
        {
            "title": "Default",
            "title:cs": "Kontakt",
            "title:en": "Contact",
            "tabs": [{
                "id": "basic",
                "label": "Default",
                "label:cs": "Základní",
                "label:en": "Basic",
                "sections": [{"columns": [{"elements": [
                    {"type": "input", "column": "name", "label": "Name", "label:cs": "Jméno"}
                ]}]}]
            }]
        }
        JSON);

        $loader = new JsoncFormLoader();

        $defCs = $loader->load($path, $this->makeTableDef([
            ['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 100],
        ]), language: 'cs');

        $this->assertSame('Kontakt', $defCs->title);
        $this->assertSame('Základní', $defCs->tabs[0]->label);
        $this->assertSame('Jméno', $defCs->tabs[0]->sections[0]->columns[0]->elements[0]->label);

        $defEn = $loader->load($path, $this->makeTableDef([
            ['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 100],
        ]), language: 'en');

        $this->assertSame('Contact', $defEn->title);
        $this->assertSame('Basic', $defEn->tabs[0]->label);
    }

    public function testRejectsLegacyElementsAtTabLevel(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{
                "id": "basic", "label": "B",
                "elements": [{"type": "input", "column": "name", "cols": 2}]
            }]
        }
        JSON);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('legacy "elements[]" shape');

        (new JsoncFormLoader())->load($path, $this->makeTableDef([
            ['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 100],
        ]));
    }

    public function testRejectsLegacyColsOnElement(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{
                "id": "basic", "label": "B",
                "sections": [{"columns": [{"elements": [
                    {"type": "input", "column": "name", "cols": 2}
                ]}]}]
            }]
        }
        JSON);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('legacy "cols"');

        (new JsoncFormLoader())->load($path, $this->makeTableDef([
            ['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 100],
        ]));
    }

    public function testRejectsLegacyGroupType(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{
                "id": "basic", "label": "B",
                "sections": [{"columns": [{"elements": [
                    {"type": "group", "label": "G", "elements": []}
                ]}]}]
            }]
        }
        JSON);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('element type "group" is no longer supported');

        (new JsoncFormLoader())->load($path, $this->makeTableDef());
    }

    public function testRejectsLegacySubtableElement(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{
                "id": "contacts", "label": "C",
                "sections": [{"columns": [{"elements": [
                    {"type": "subtable", "table": "base_persons_contacts", "foreignKey": "person"}
                ]}]}]
            }]
        }
        JSON);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('element type "subtable"');

        (new JsoncFormLoader())->load($path, $this->makeTableDef());
    }

    public function testLoadsSubtableTab(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [
                {
                    "id": "basic", "label": "B",
                    "sections": [{"columns": [{"elements": [
                        {"type": "input", "column": "name"}
                    ]}]}]
                },
                {
                    "id": "contacts", "label": "Kontakty",
                    "type": "subtable",
                    "subtable": {"table": "base_persons_contacts", "foreignKey": "person", "formId": "base.persons.contacts"}
                }
            ]
        }
        JSON);

        $def = (new JsoncFormLoader())->load($path, $this->makeTableDef([
            ['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 100],
        ]));

        $this->assertCount(2, $def->tabs);
        $this->assertSame('subtable', $def->tabs[1]->type);
        $this->assertSame('base_persons_contacts', $def->tabs[1]->subtable['table']);
        $this->assertSame('person', $def->tabs[1]->subtable['foreignKey']);
        $this->assertSame('base.persons.contacts', $def->tabs[1]->subtable['formId']);
    }

    public function testLoadsAttachmentsTab(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [
                {
                    "id": "basic", "label": "B",
                    "sections": [{"columns": [{"elements": [
                        {"type": "input", "column": "name"}
                    ]}]}]
                },
                {"id": "att", "label": "Přílohy", "type": "attachments", "tableId": 110}
            ]
        }
        JSON);

        $def = (new JsoncFormLoader())->load($path, $this->makeTableDef([
            ['id' => 'name', 'name' => 'Name', 'type' => 'varchar', 'length' => 100],
        ]));

        $this->assertSame('attachments', $def->tabs[1]->type);
        $this->assertSame(110, $def->tabs[1]->tableId);
    }

    public function testRequiredFromNonNullableWithoutDefault(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{
                "id": "basic", "label": "B",
                "sections": [{"columns": [{"elements": [
                    {"type": "input", "column": "must"},
                    {"type": "input", "column": "may"}
                ]}]}]
            }]
        }
        JSON);

        $def = (new JsoncFormLoader())->load($path, $this->makeTableDef([
            ['id' => 'must', 'name' => 'M', 'type' => 'varchar', 'length' => 50, 'nullable' => false],
            ['id' => 'may',  'name' => 'May', 'type' => 'varchar', 'length' => 50, 'nullable' => true],
        ]));

        $els = $def->tabs[0]->sections[0]->columns[0]->elements;
        $this->assertTrue($els[0]->required);
        $this->assertFalse($els[1]->required);
    }

    /**
     * Issue #61: u selectu se `required` odvozuje jako `!nullable` bez ohledu
     * na default — prázdná možnost vždy znamená NULL. U inputu zůstává
     * pravidlo `!nullable && default === null`. Explicitní hodnota vyhrává.
     */
    public function testSelectRequiredFromNotNullEvenWithDefault(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{
                "id": "basic", "label": "B",
                "sections": [{"columns": [{"elements": [
                    {"type": "select", "column": "mode"},
                    {"type": "input",  "column": "mode_as_input"},
                    {"type": "select", "column": "optional_mode"},
                    {"type": "select", "column": "mode_explicit", "required": false},
                    {"column": "derived_select"}
                ]}]}]
            }]
        }
        JSON);

        $def = (new JsoncFormLoader())->load($path, $this->makeTableDef([
            ['id' => 'mode',           'name' => 'M',  'type' => 'enumInt', 'cfgItem' => 'x.modes', 'nullable' => false, 'default' => 1],
            ['id' => 'mode_as_input',  'name' => 'MI', 'type' => 'enumInt', 'cfgItem' => 'x.modes', 'nullable' => false, 'default' => 1],
            ['id' => 'optional_mode',  'name' => 'OM', 'type' => 'enumInt', 'cfgItem' => 'x.modes', 'nullable' => true],
            ['id' => 'mode_explicit',  'name' => 'ME', 'type' => 'enumInt', 'cfgItem' => 'x.modes', 'nullable' => false, 'default' => 1],
            ['id' => 'derived_select', 'name' => 'DS', 'type' => 'enumString', 'length' => 8, 'cfgItem' => 'x.kinds', 'nullable' => false, 'default' => 'a'],
        ]));

        $els = $def->tabs[0]->sections[0]->columns[0]->elements;
        $this->assertSame('select', $els[0]->type);
        $this->assertTrue($els[0]->required, 'select na NOT NULL s defaultem → povinný');
        $this->assertSame('input', $els[1]->type);
        $this->assertFalse($els[1]->required, 'input na tomtéž sloupci → stávající pravidlo');
        $this->assertFalse($els[2]->required, 'select na nullable → nepovinný');
        $this->assertFalse($els[3]->required, 'explicitní false vyhrává');
        $this->assertSame('select', $els[4]->type, 'typ odvozený z enumString');
        $this->assertTrue($els[4]->required, 'odvozený select se řídí stejným pravidlem');
    }

    public function testInlineGroupParsed(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{
                "id": "basic", "label": "B",
                "sections": [{"columns": [{"elements": [
                    {"type": "inline", "elements": [
                        {"type": "input", "column": "date_tax", "inputType": "date", "label": "DUZP"},
                        {"type": "input", "column": "date_tax_duty", "inputType": "date", "label": "DPPD"}
                    ]}
                ]}]}]
            }]
        }
        JSON);

        $def = (new JsoncFormLoader())->load($path, $this->makeTableDef());
        $inline = $def->tabs[0]->sections[0]->columns[0]->elements[0];

        $this->assertSame('inline', $inline->type);
        $this->assertCount(2, $inline->elements);
        $this->assertSame('DPPD', $inline->elements[1]->label);
    }

    public function testLookupElementParsed(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{"id": "h", "label": "H", "sections": [{"columns": [{"elements": [
                {
                    "type": "lookup",
                    "column": "partner",
                    "label": "Partner",
                    "placeholder": "Hledat partnera…",
                    "lookup": {"table": "base_persons_persons"}
                }
            ]}]}]}]
        }
        JSON);

        $def = (new JsoncFormLoader())->load($path, $this->makeTableDef());
        $el = $def->tabs[0]->sections[0]->columns[0]->elements[0];

        $this->assertSame('lookup', $el->type);
        $this->assertSame('partner', $el->column);
        $this->assertSame('Partner', $el->label);
        $this->assertSame('Hledat partnera…', $el->placeholder);
        $this->assertSame(['table' => 'base_persons_persons', 'filter' => null], $el->lookup);
    }

    public function testLookupCreateDefaultsFlagParsed(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{"id": "h", "label": "H", "sections": [{"columns": [{"elements": [
                {
                    "type": "lookup",
                    "column": "partner",
                    "lookup": {"table": "base_persons_persons", "createForm": true, "createDefaults": true}
                }
            ]}]}]}]
        }
        JSON);

        $def = (new JsoncFormLoader())->load($path, $this->makeTableDef());
        $el = $def->tabs[0]->sections[0]->columns[0]->elements[0];

        $this->assertTrue($el->lookup['create_form']);
        $this->assertTrue($el->lookup['create_defaults']);
    }

    public function testLookupCreateDefaultsMustBeBoolean(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{"id": "h", "label": "H", "sections": [{"columns": [{"elements": [
                {"type": "lookup", "column": "partner", "lookup": {"table": "base_persons_persons", "createDefaults": "yes"}}
            ]}]}]}]
        }
        JSON);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('createDefaults must be boolean');
        (new JsoncFormLoader())->load($path, $this->makeTableDef());
    }

    public function testLookupWithFilterParsed(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{"id": "h", "label": "H", "sections": [{"columns": [{"elements": [
                {
                    "type": "lookup",
                    "column": "partner_address",
                    "lookup": {"table": "base_persons_addresses", "filter": {"person": 42}}
                }
            ]}]}]}]
        }
        JSON);

        $def = (new JsoncFormLoader())->load($path, $this->makeTableDef());
        $el = $def->tabs[0]->sections[0]->columns[0]->elements[0];

        $this->assertSame(['person' => 42], $el->lookup['filter']);
    }

    public function testLookupMissingTableThrows(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{"id": "h", "label": "H", "sections": [{"columns": [{"elements": [
                {"type": "lookup", "column": "partner"}
            ]}]}]}]
        }
        JSON);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('requires lookup.table');
        (new JsoncFormLoader())->load($path, $this->makeTableDef());
    }

    public function testLookupInvalidFilterThrows(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{"id": "h", "label": "H", "sections": [{"columns": [{"elements": [
                {"type": "lookup", "column": "partner", "lookup": {"table": "t", "filter": "oops"}}
            ]}]}]}]
        }
        JSON);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('filter must be object|null');
        (new JsoncFormLoader())->load($path, $this->makeTableDef());
    }


    // -------- multilookup (#176) --------

    public function testMultiLookupElementParsed(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{"id": "h", "label": "H", "sections": [{"columns": [{"elements": [
                {
                    "type": "multilookup",
                    "column": "places",
                    "label": "Místa",
                    "placeholder": "Hledat místo…",
                    "lookup": {"table": "base_places_places", "filter": {"types": "office"}, "refColumn": "place"}
                }
            ]}]}]}]
        }
        JSON);

        $def = (new JsoncFormLoader())->load($path, $this->makeTableDef());
        $el = $def->tabs[0]->sections[0]->columns[0]->elements[0];

        $this->assertSame('multilookup', $el->type);
        $this->assertSame('places', $el->column);
        $this->assertSame('Místa', $el->label);
        $this->assertSame('Hledat místo…', $el->placeholder);
        $this->assertFalse($el->required, 'klíč child tabulky není sloupec — povinnost se neodvozuje');
        $this->assertSame(
            ['table' => 'base_places_places', 'filter' => ['types' => 'office'], 'ref_column' => 'place'],
            $el->lookup,
        );
    }

    public function testMultiLookupWithoutTableThrows(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{"id": "h", "label": "H", "sections": [{"columns": [{"elements": [
                {"type": "multilookup", "column": "places"}
            ]}]}]}]
        }
        JSON);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('multilookup element "places" requires lookup.table');
        (new JsoncFormLoader())->load($path, $this->makeTableDef());
    }

    public function testMultiLookupRefColumnMustBeString(): void
    {
        $path = $this->writeJsonc(<<<JSON
        {
            "tabs": [{"id": "h", "label": "H", "sections": [{"columns": [{"elements": [
                {"type": "multilookup", "column": "places", "lookup": {"table": "t", "refColumn": 5}}
            ]}]}]}]
        }
        JSON);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('refColumn must be a non-empty string');
        (new JsoncFormLoader())->load($path, $this->makeTableDef());
    }
}
