<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Module;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Module\AddonOffer;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleKind;

class ModuleDefinitionTest extends TestCase
{
    public function testFromArrayValid(): void
    {
        $data = [
            'id' => 'economy.docs',
            'name' => 'Documents',
            'description' => 'Invoices and orders',
            'dependencies' => ['core.system', 'base.persons'],
            'tables' => ['economy_docs_heads', 'economy_docs_rows'],
            'extensions' => [['table' => 'base_persons_contacts', 'file' => 'extensions/ext.jsonc']],
            'config' => [['id' => 'economy.docs.vatRates', 'file' => 'config/vatRates.jsonc']],
        ];

        $def = ModuleDefinition::fromArray($data);

        $this->assertSame('economy.docs', $def->id);
        $this->assertSame('Documents', $def->name);
        $this->assertSame('Invoices and orders', $def->description);
        $this->assertSame(['core.system', 'base.persons'], $def->dependencies);
        $this->assertSame(['economy_docs_heads', 'economy_docs_rows'], $def->tables);
        $this->assertSame([['table' => 'base_persons_contacts', 'file' => 'extensions/ext.jsonc']], $def->extensions);
        $this->assertSame([['id' => 'economy.docs.vatRates', 'file' => 'config/vatRates.jsonc']], $def->config);
    }

    public function testLocalizedNameAndDescriptionInRequestedLanguage(): void
    {
        $def = ModuleDefinition::fromArray([
            'id' => 'facility.buildings',
            'name' => 'Buildings (bare)',
            'name:cs' => 'Budovy',
            'name:en' => 'Buildings',
            'description' => 'Bare description',
            'description:cs' => 'Správa budovy',
            'description:en' => 'Building management',
        ]);

        $this->assertSame('Budovy', $def->localizedName('cs'));
        $this->assertSame('Buildings', $def->localizedName('en'));
        $this->assertSame('Správa budovy', $def->localizedDescription('cs'));
        $this->assertSame('Building management', $def->localizedDescription('en'));
        // Holá pole zůstávají, jak jsou v souboru.
        $this->assertSame('Buildings (bare)', $def->name);
        $this->assertSame('Bare description', $def->description);
    }

    public function testLocalizedNameFallsBackToEnglishThenBareField(): void
    {
        $withEnglish = ModuleDefinition::fromArray([
            'id' => 'facility.buildings',
            'name' => 'Buildings (bare)',
            'name:en' => 'Buildings',
            'description' => 'Bare description',
            'description:en' => 'Building management',
        ]);
        $this->assertSame('Buildings', $withEnglish->localizedName('cs'));
        $this->assertSame('Building management', $withEnglish->localizedDescription('de'));

        $bareOnly = ModuleDefinition::fromArray(['id' => 'facility.buildings', 'name' => 'Buildings (bare)']);
        $this->assertSame('Buildings (bare)', $bareOnly->localizedName('cs'));
        $this->assertSame('', $bareOnly->localizedDescription('cs'));
    }

    public function testEmptyOrNonStringLanguageVariantIsSkipped(): void
    {
        $def = ModuleDefinition::fromArray([
            'id' => 'facility.buildings',
            'name' => 'Buildings (bare)',
            'name:cs' => '',
            'name:en' => 'Buildings',
            'description' => 'Bare description',
            'description:cs' => ['not', 'a', 'string'],
        ]);

        $this->assertSame('Buildings', $def->localizedName('cs'));
        $this->assertSame('Bare description', $def->localizedDescription('cs'));
    }

    public function testMissingIdThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ModuleDefinition::fromArray(['name' => 'Test']);
    }

    public function testEmptyIdThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ModuleDefinition::fromArray(['id' => '', 'name' => 'Test']);
    }

    public function testMissingNameThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ModuleDefinition::fromArray(['id' => 'core.system']);
    }

    public function testInvalidIdFormatNoDotThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ModuleDefinition::fromArray(['id' => 'nodot', 'name' => 'Test']);
    }

    public function testInvalidIdFormatUppercaseGroupThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ModuleDefinition::fromArray(['id' => 'A.b', 'name' => 'Test']);
    }

    public function testIdFormatCamelCaseModulePartAllowed(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'docs.invoicesOut', 'name' => 'Issued']);
        $this->assertSame('docs.invoicesOut', $def->id);
    }

    public function testIdFormatModulePartMustStartLowercaseThrows(): void
    {
        // First char of module part must be lowercase (PSR-4-friendly directory name).
        $this->expectException(\InvalidArgumentException::class);
        ModuleDefinition::fromArray(['id' => 'docs.InvoicesOut', 'name' => 'Issued']);
    }

    public function testOptionalFieldsDefault(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System']);

        $this->assertSame('', $def->description);
        $this->assertSame([], $def->dependencies);
        $this->assertSame([], $def->tables);
        $this->assertSame([], $def->extensions);
        $this->assertSame([], $def->config);
        $this->assertSame([], $def->documentClasses);
    }

    public function testDocumentClassesSingleClass(): void
    {
        $documentClasses = [
            ['table' => 'base_persons_persons', 'class' => 'Shipard\\Module\\Base\\Persons\\PersonDocument'],
        ];

        $def = ModuleDefinition::fromArray([
            'id' => 'base.persons',
            'name' => 'Persons',
            'documentClasses' => $documentClasses,
        ]);

        $this->assertSame($documentClasses, $def->documentClasses);
    }

    public function testDocumentClassesWithTypeColumn(): void
    {
        $documentClasses = [
            [
                'table' => 'economy_docs_heads',
                'typeColumn' => 'doc_type',
                'classes' => [
                    'inv_issued' => 'Shipard\\Module\\Economy\\Docs\\IssuedInvoiceDocument',
                    'inv_received' => 'Shipard\\Module\\Economy\\Docs\\ReceivedInvoiceDocument',
                ],
                'defaultClass' => 'Shipard\\Module\\Economy\\Docs\\GenericDocDocument',
            ],
        ];

        $def = ModuleDefinition::fromArray([
            'id' => 'economy.docs',
            'name' => 'Documents',
            'documentClasses' => $documentClasses,
        ]);

        $this->assertSame($documentClasses, $def->documentClasses);
    }

    public function testWithoutDocumentClassesDefaultsToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'economy.docs', 'name' => 'Documents']);

        $this->assertSame([], $def->documentClasses);
    }

    public function testSettingsItemsParsedCorrectly(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.codebooks',
            'name' => 'Codebooks',
            'settingsItems' => [
                ['viewer' => 'economy.codebooks.cashDesks', 'section' => 'accounting'],
                ['viewer' => 'economy.codebooks.warehouses', 'section' => 'warehouses', 'order' => 5],
            ],
        ]);

        $this->assertCount(2, $def->settingsItems);
        $this->assertSame('economy.codebooks.cashDesks', $def->settingsItems[0]['viewer']);
        $this->assertNull($def->settingsItems[0]['table']);
        $this->assertSame('accounting', $def->settingsItems[0]['section']);
        $this->assertNull($def->settingsItems[0]['subsection']);
        $this->assertNull($def->settingsItems[0]['order']);
        $this->assertNull($def->settingsItems[0]['visibilityClass']);
        $this->assertSame(5, $def->settingsItems[1]['order']);
    }

    public function testSettingsItemsVisibilityClassParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.codebooks',
            'name' => 'Codebooks',
            'settingsItems' => [
                [
                    'viewer'          => 'economy.codebooks.vatRegistrations',
                    'section'         => 'accounting',
                    'visibilityClass' => 'Shipard\\Module\\Economy\\Codebooks\\VatAgendaNavGate',
                ],
            ],
        ]);

        $this->assertSame(
            'Shipard\\Module\\Economy\\Codebooks\\VatAgendaNavGate',
            $def->settingsItems[0]['visibilityClass'],
        );
    }

    public function testSettingsItemsSubsectionParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'core.mail',
            'name' => 'Mail',
            'settingsItems' => [
                ['table' => 'core_mail_mailboxes', 'section' => 'other', 'subsection' => 'other.mail', 'order' => 10],
                ['table' => 'core_attachments_files', 'section' => 'other'],
            ],
        ]);

        $this->assertSame('other.mail', $def->settingsItems[0]['subsection']);
        // Bez subsection → null (zpětná kompatibilita — položka padne přímo do sekce).
        $this->assertNull($def->settingsItems[1]['subsection']);
    }

    public function testSettingsItemsMissingSectionIgnored(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.codebooks',
            'name' => 'Codebooks',
            'settingsItems' => [
                ['viewer' => 'economy.codebooks.cashDesks'],
            ],
        ]);

        $this->assertSame([], $def->settingsItems);
    }

    public function testSettingsItemsBothViewerAndTableIgnored(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.codebooks',
            'name' => 'Codebooks',
            'settingsItems' => [
                ['viewer' => 'economy.codebooks.cashDesks', 'table' => 'some_table', 'section' => 'accounting'],
            ],
        ]);

        $this->assertSame([], $def->settingsItems);
    }

    public function testSettingsItemsNeitherViewerNorTableIgnored(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.codebooks',
            'name' => 'Codebooks',
            'settingsItems' => [
                ['section' => 'accounting'],
            ],
        ]);

        $this->assertSame([], $def->settingsItems);
    }

    public function testSettingsItemsAbsentDefaultsToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'economy.docs', 'name' => 'Documents']);

        $this->assertSame([], $def->settingsItems);
    }

    public function testSettingsItemsPageParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'core.system',
            'name' => 'System',
            'settingsItems' => [
                ['page' => 'appSettings', 'section' => 'app', 'order' => 10],
            ],
        ]);

        $this->assertCount(1, $def->settingsItems);
        $this->assertSame('appSettings', $def->settingsItems[0]['page']);
        $this->assertNull($def->settingsItems[0]['viewer']);
        $this->assertNull($def->settingsItems[0]['table']);
        $this->assertSame('app', $def->settingsItems[0]['section']);
        $this->assertSame(10, $def->settingsItems[0]['order']);
    }

    public function testSettingsItemsPageCombinedWithViewerIgnored(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'core.system',
            'name' => 'System',
            'settingsItems' => [
                ['page' => 'appSettings', 'viewer' => 'core.units', 'section' => 'app'],
            ],
        ]);

        $this->assertSame([], $def->settingsItems);
    }

    public function testSettingsPagesParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'core.system',
            'name' => 'System',
            'settingsPages' => [
                [
                    'id'      => 'appSettings',
                    'name'    => 'Application',
                    'name:cs' => 'Aplikace',
                    'icon'    => 'settings',
                    'fields'  => [
                        ['id' => 'app.name', 'type' => 'text', 'name' => 'Name', 'maxLength' => 120],
                        ['id' => 'app.icon', 'type' => 'image', 'slot' => 'icon', 'name' => 'Icon'],
                    ],
                ],
            ],
        ]);

        $this->assertCount(1, $def->settingsPages);
        $page = $def->settingsPages[0];
        $this->assertSame('appSettings', $page['id']);
        $this->assertSame('Aplikace', $page['name:cs']);
        $this->assertCount(2, $page['fields']);
        $this->assertSame('app.name', $page['fields'][0]['id']);
        $this->assertSame('image', $page['fields'][1]['type']);
        $this->assertSame('icon', $page['fields'][1]['slot']);
    }

    public function testSettingsPagesInvalidEntriesSkipped(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'core.system',
            'name' => 'System',
            'settingsPages' => [
                'not-an-object',
                ['name' => 'Missing id', 'fields' => []],
                ['id' => 'noFields'],
                [
                    'id'     => 'valid',
                    'fields' => [
                        ['type' => 'text'],                                  // chybí id pole
                        ['id' => 'a.b', 'type' => 'toggle'],                  // nepodporovaný typ
                        ['id' => 'a.c'],                                      // type default = text
                        ['id' => 'a.d', 'type' => 'shell'],                   // podporovaný typ (UI shells Fáze 4)
                        ['id' => 'a.e', 'type' => 'select'],                  // select bez nabídky
                        ['id' => 'a.f', 'type' => 'select', 'options' => [
                            'junk',
                            ['label' => 'no value'],
                            ['value' => 'year', 'label' => 'Yearly', 'label:cs' => 'Ročně'],
                        ]],
                        ['id' => 'a.g', 'type' => 'color'],                   // podporovaný typ (#90 D46)
                        ['id' => 'a.h', 'type' => 'checkbox', 'default' => true], // podporovaný typ (#162 D132)
                        // mezinadpis bez hodnoty (#162 D138): default a nabídka se zahodí
                        ['id' => 'a.i', 'type' => 'section', 'name' => 'Group', 'hint' => 'Intro',
                         'default' => true, 'options' => [['value' => 'x', 'label' => 'X']], 'optionsProvider' => 'Foo'],
                    ],
                ],
            ],
        ]);

        $this->assertCount(1, $def->settingsPages);
        $this->assertSame('valid', $def->settingsPages[0]['id']);
        $this->assertCount(6, $def->settingsPages[0]['fields']);
        $this->assertSame(
            ['id' => 'a.i', 'type' => 'section', 'name' => 'Group', 'hint' => 'Intro'],
            $def->settingsPages[0]['fields'][5],
        );
        $this->assertSame('color', $def->settingsPages[0]['fields'][3]['type']);
        $this->assertSame('checkbox', $def->settingsPages[0]['fields'][4]['type']);
        $this->assertTrue($def->settingsPages[0]['fields'][4]['default']);
        $this->assertSame('a.c', $def->settingsPages[0]['fields'][0]['id']);
        $this->assertSame('shell', $def->settingsPages[0]['fields'][1]['type']);
        // select drží jen platné položky nabídky
        $this->assertSame('a.f', $def->settingsPages[0]['fields'][2]['id']);
        $this->assertSame([['value' => 'year', 'label' => 'Yearly', 'label:cs' => 'Ročně']], $def->settingsPages[0]['fields'][2]['options']);
    }

    public function testSettingsPagesAbsentDefaultsToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'economy.docs', 'name' => 'Documents']);

        $this->assertSame([], $def->settingsPages);
    }

    public function testSettingsPagesScopeDefaultsToDs(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'core.system',
            'name' => 'System',
            'settingsPages' => [
                ['id' => 'appSettings', 'fields' => [['id' => 'app.name', 'type' => 'text']]],
            ],
        ]);

        $this->assertSame('ds', $def->settingsPages[0]['scope']);
    }

    public function testSettingsPagesScopeUserPreserved(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'core.system',
            'name' => 'System',
            'settingsPages' => [
                ['id' => 'accountBasic', 'scope' => 'user', 'fields' => [['id' => 'account.theme', 'type' => 'theme']]],
            ],
        ]);

        $this->assertSame('user', $def->settingsPages[0]['scope']);
    }

    public function testSettingsPagesUnknownScopeFallsBackToDs(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'core.system',
            'name' => 'System',
            'settingsPages' => [
                ['id' => 'p', 'scope' => 'bogus', 'fields' => [['id' => 'a.b', 'type' => 'text']]],
            ],
        ]);

        $this->assertSame('ds', $def->settingsPages[0]['scope']);
    }

    public function testSettingsPagesThemeAndLanguageFieldTypesAccepted(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'core.system',
            'name' => 'System',
            'settingsPages' => [
                [
                    'id'     => 'accountBasic',
                    'scope'  => 'user',
                    'fields' => [
                        ['id' => 'account.theme', 'type' => 'theme'],
                        ['id' => 'account.language', 'type' => 'language'],
                        ['id' => 'account.bogus', 'type' => 'select'],  // nepodporovaný → zahozeno
                    ],
                ],
            ],
        ]);

        $fields = $def->settingsPages[0]['fields'];
        $this->assertCount(2, $fields);
        $this->assertSame('theme', $fields[0]['type']);
        $this->assertSame('language', $fields[1]['type']);
    }

    public function testAccountItemsParsedLikeSettingsItems(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'core.system',
            'name' => 'System',
            'accountItems' => [
                ['page' => 'accountBasic', 'section' => 'basic', 'order' => 10],
            ],
        ]);

        $this->assertCount(1, $def->accountItems);
        $this->assertSame('accountBasic', $def->accountItems[0]['page']);
        $this->assertSame('basic', $def->accountItems[0]['section']);
        $this->assertSame(10, $def->accountItems[0]['order']);
        $this->assertNull($def->accountItems[0]['viewer']);
    }

    public function testAccountItemsAbsentDefaultsToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System']);

        $this->assertSame([], $def->accountItems);
    }

    public function testLookupsParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'base.persons',
            'name' => 'Persons',
            'lookups' => [
                ['table' => 'base_persons_persons', 'class' => 'Foo\\Bar\\PersonsLookup'],
                ['table' => 'base_persons_addresses', 'class' => 'Foo\\Bar\\AddressesLookup'],
            ],
        ]);

        $this->assertCount(2, $def->lookups);
        $this->assertSame('base_persons_persons', $def->lookups[0]['table']);
        $this->assertSame('Foo\\Bar\\PersonsLookup', $def->lookups[0]['class']);
    }

    public function testLookupsMissingTableIgnored(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'base.persons',
            'name' => 'Persons',
            'lookups' => [
                ['class' => 'Foo\\Bar\\Lookup'],
                ['table' => 't', 'class' => 'Foo\\Bar\\Lookup'],
            ],
        ]);

        $this->assertCount(1, $def->lookups);
    }

    public function testLookupsAbsentDefaultsToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons']);

        $this->assertSame([], $def->lookups);
    }

    public function testAlertChecksAbsentDefaultsToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons']);

        $this->assertSame([], $def->alertChecks);
    }

    public function testAlertChecksRawPassthrough(): void
    {
        $raw = [
            [
                'id' => 'base.persons.missing_own_person',
                'name' => 'Own Person is missing',
                'name:cs' => 'Chybí vlastní Osoba',
                'class' => 'Foo\\Bar',
                'interval' => '1h',
            ],
            [
                'id' => 'base.persons.duplicate_own',
                'name' => 'Multiple own persons',
                'class' => 'Foo\\Baz',
                'interval' => '4h',
            ],
        ];

        $def = ModuleDefinition::fromArray([
            'id' => 'base.persons',
            'name' => 'Persons',
            'alertChecks' => $raw,
        ]);

        // Module-level passthrough — :cs suffix zůstává až do ConfigLocalizeru.
        $this->assertCount(2, $def->alertChecks);
        $this->assertSame('base.persons.missing_own_person', $def->alertChecks[0]['id']);
        $this->assertSame('Chybí vlastní Osoba', $def->alertChecks[0]['name:cs']);
    }

    public function testAlertChecksMissingIdThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("missing 'id'");
        ModuleDefinition::fromArray([
            'id' => 'base.persons',
            'name' => 'Persons',
            'alertChecks' => [
                ['name' => 'x', 'class' => 'Y', 'interval' => '1h'],
            ],
        ]);
    }

    public function testAlertChecksDuplicateIdWithinModuleThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicate alertChecks id');
        ModuleDefinition::fromArray([
            'id' => 'base.persons',
            'name' => 'Persons',
            'alertChecks' => [
                ['id' => 'x.y', 'name' => 'a', 'class' => 'A', 'interval' => '1h'],
                ['id' => 'x.y', 'name' => 'b', 'class' => 'B', 'interval' => '2h'],
            ],
        ]);
    }

    public function testAlertChecksNonArrayEntryThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be an object');
        ModuleDefinition::fromArray([
            'id' => 'base.persons',
            'name' => 'Persons',
            'alertChecks' => ['not-an-array'],
        ]);
    }

    public function testKeepOnResetParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'     => 'core.system',
            'name'   => 'System',
            'tables' => ['core_system_users', 'core_system_sessions'],
            'keepOnReset' => ['core_system_users', 'core_system_sessions'],
        ]);

        $this->assertSame(['core_system_users', 'core_system_sessions'], $def->keepOnReset);
    }

    public function testKeepOnResetAbsentDefaultsToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons']);

        $this->assertSame([], $def->keepOnReset);
    }

    public function testClearSettingsOnResetParsed(): void
    {
        // #131 D42: nastavení s id řádku cizí tabulky — ds-reset ho smaže s ní.
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.assets',
            'name' => 'Assets',
            'clearSettingsOnReset' => [
                ['key' => 'economy.assets.accountingSeries', 'table' => 'docs_core_number_series', 'note' => 'ignored'],
            ],
        ]);

        $this->assertSame(
            [['key' => 'economy.assets.accountingSeries', 'table' => 'docs_core_number_series']],
            $def->clearSettingsOnReset,
        );
    }

    public function testClearSettingsOnResetAbsentDefaultsToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons']);

        $this->assertSame([], $def->clearSettingsOnReset);
    }

    public function testClearSettingsOnResetNotListThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('clearSettingsOnReset must be a JSON array of {key, table} objects');
        ModuleDefinition::fromArray([
            'id'   => 'economy.assets',
            'name' => 'Assets',
            'clearSettingsOnReset' => ['key' => 'economy.assets.accountingSeries', 'table' => 'docs_core_number_series'],
        ]);
    }

    public function testClearSettingsOnResetItemWithoutTableThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("clearSettingsOnReset[0] requires non-empty 'key' and 'table'");
        ModuleDefinition::fromArray([
            'id'   => 'economy.assets',
            'name' => 'Assets',
            'clearSettingsOnReset' => [['key' => 'economy.assets.accountingSeries']],
        ]);
    }

    public function testClearSettingsOnResetItemWithEmptyKeyThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("clearSettingsOnReset[1] requires non-empty 'key' and 'table'");
        ModuleDefinition::fromArray([
            'id'   => 'economy.assets',
            'name' => 'Assets',
            'clearSettingsOnReset' => [
                ['key' => 'economy.assets.accountingSeries', 'table' => 'docs_core_number_series'],
                ['key' => '', 'table' => 'docs_core_number_series'],
            ],
        ]);
    }

    public function testClearSettingsOnResetStringItemThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("clearSettingsOnReset[0] requires non-empty 'key' and 'table'");
        ModuleDefinition::fromArray([
            'id'   => 'economy.assets',
            'name' => 'Assets',
            'clearSettingsOnReset' => ['economy.assets.accountingSeries'],
        ]);
    }

    public function testKeepOnResetForeignTableThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not a table owned by this module');
        ModuleDefinition::fromArray([
            'id'     => 'core.system',
            'name'   => 'System',
            'tables' => ['core_system_users'],
            'keepOnReset' => ['base_persons_persons'],
        ]);
    }

    public function testKeepOnResetEmptyStringThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a non-empty string');
        ModuleDefinition::fromArray([
            'id'     => 'core.system',
            'name'   => 'System',
            'tables' => ['core_system_users'],
            'keepOnReset' => [''],
        ]);
    }

    public function testKeepOnResetNonStringThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a non-empty string');
        ModuleDefinition::fromArray([
            'id'     => 'core.system',
            'name'   => 'System',
            'tables' => ['core_system_users'],
            'keepOnReset' => [123],
        ]);
    }

    public function testKeepOnResetNotListThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a JSON array of table names');
        ModuleDefinition::fromArray([
            'id'     => 'core.system',
            'name'   => 'System',
            'tables' => ['core_system_users'],
            'keepOnReset' => ['key' => 'core_system_users'],
        ]);
    }

    public function testNavigationProvidersParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.accbal',
            'name' => 'Open items',
            'navigationProviders' => [
                ['class' => 'Shipard\\Module\\Economy\\Accbal\\BalancesNavigationProvider'],
            ],
        ]);

        $this->assertSame(
            [['class' => 'Shipard\\Module\\Economy\\Accbal\\BalancesNavigationProvider']],
            $def->navigationProviders,
        );
    }

    public function testNavigationProvidersAbsentDefaultsToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons']);

        $this->assertSame([], $def->navigationProviders);
    }

    public function testNavigationProvidersMissingClassThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("navigationProviders[0] requires 'class'");
        ModuleDefinition::fromArray([
            'id'   => 'economy.accbal',
            'name' => 'Open items',
            'navigationProviders' => [['klass' => 'Foo\\Bar']],
        ]);
    }

    // ── documentLockProviders (#55 D24) ─────────────────────────────────────

    public function testDocumentLockProvidersParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.vat',
            'name' => 'VAT',
            'documentLockProviders' => [
                ['table' => 'docs_core_heads', 'class' => 'Foo\\VatPeriodLockProvider', 'extra' => 'ignored'],
            ],
        ]);

        $this->assertSame(
            [['table' => 'docs_core_heads', 'class' => 'Foo\\VatPeriodLockProvider']],
            $def->documentLockProviders,
        );
    }

    public function testDocumentLockProvidersAbsentDefaultsToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons']);

        $this->assertSame([], $def->documentLockProviders);
    }

    public function testDocumentLockProvidersMissingTableThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("documentLockProviders[0] requires 'table' and 'class'");
        ModuleDefinition::fromArray([
            'id'   => 'economy.vat',
            'name' => 'VAT',
            'documentLockProviders' => [['class' => 'Foo\\Bar']],
        ]);
    }

    // ── periodicInvoicingContributors (#110 D10, #175 D5) ─────────────────────────────

    public function testPeriodicInvoicingContributorsParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.energy',
            'name' => 'Energy',
            'periodicInvoicingContributors' => [
                ['id' => 'energy.consumption', 'class' => 'Foo\\ConsumptionContributor', 'name' => 'Consumption', 'name:cs' => 'Spotřeba', 'extra' => 'ignored'],
            ],
        ]);

        $this->assertSame(
            [['id' => 'energy.consumption', 'class' => 'Foo\\ConsumptionContributor', 'name' => 'Consumption', 'name:cs' => 'Spotřeba']],
            $def->periodicInvoicingContributors,
        );
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->periodicInvoicingContributors);
    }

    public function testPeriodicInvoicingContributorsValidation(): void
    {
        foreach ([
            [[['class' => 'Foo\\Bar', 'name' => 'X']], '.id must be an identifier'],
            [[['id' => 'Bad Id', 'class' => 'Foo\\Bar', 'name' => 'X']], '.id must be an identifier'],
            [[['id' => 'ok', 'name' => 'X']], "requires 'class'"],
            [[['id' => 'ok', 'class' => 'Foo\\Bar']], "requires 'name'"],
            [[['id' => 'ok', 'class' => 'Foo\\Bar', 'name' => 'X'], ['id' => 'ok', 'class' => 'Foo\\Baz', 'name' => 'Y']], "duplicate id 'ok'"],
        ] as [$contributors, $message]) {
            try {
                ModuleDefinition::fromArray(['id' => 'economy.energy', 'name' => 'Energy', 'periodicInvoicingContributors' => $contributors]);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    // ── periodicInvoicingSources (#175 D3) ──────────────────────────────────

    public function testPeriodicInvoicingSourcesParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.workOrders',
            'name' => 'Work orders',
            'periodicInvoicingSources' => [
                ['id' => 'workOrders', 'class' => 'Foo\\WorkOrderSource', 'extra' => 'ignored'],
            ],
        ]);

        $this->assertSame([['id' => 'workOrders', 'class' => 'Foo\\WorkOrderSource']], $def->periodicInvoicingSources);
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->periodicInvoicingSources);
    }

    public function testPeriodicInvoicingSourcesValidation(): void
    {
        foreach ([
            ['not a list', 'must be a JSON array'],
            [['x'], 'must be an object'],
            [[['class' => 'Foo\\Bar']], '.id must be an identifier'],
            // Id jde do CLI (--source) a do klíče nálezu „zdroj:id“ — bez teček a mezer.
            [[['id' => 'work.orders', 'class' => 'Foo\\Bar']], '.id must be an identifier'],
            [[['id' => 'ok']], "requires 'class'"],
            [[['id' => 'ok', 'class' => 'Foo\\Bar'], ['id' => 'ok', 'class' => 'Foo\\Baz']], "duplicate id 'ok'"],
        ] as [$sources, $message]) {
            try {
                ModuleDefinition::fromArray(['id' => 'economy.workOrders', 'name' => 'Work orders', 'periodicInvoicingSources' => $sources]);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    // ── hostingAddressKeyOwners / hostingMailLookupSources (#191 D29, D30),
    //    datasetSections (#224 U3) — seznamy {id, class} ──

    public function testHostingExtensionPointsParsed(): void
    {
        foreach (['hostingAddressKeyOwners', 'hostingMailLookupSources', 'datasetSections'] as $field) {
            $def = ModuleDefinition::fromArray([
                'id'   => 'hosting.legacy',
                'name' => 'Legacy',
                $field => [
                    ['id' => 'legacyDataSources', 'class' => 'Foo\\Legacy', 'extra' => 'ignored'],
                ],
            ]);

            $this->assertSame([['id' => 'legacyDataSources', 'class' => 'Foo\\Legacy']], $def->{$field}, $field);
            $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->{$field}, $field);
        }
    }

    public function testHostingExtensionPointsValidation(): void
    {
        foreach (['hostingAddressKeyOwners', 'hostingMailLookupSources', 'datasetSections'] as $field) {
            foreach ([
                ['not a list', 'must be a JSON array'],
                [['x'], 'must be an object'],
                [[['class' => 'Foo\\Bar']], '.id must be an identifier'],
                [[['id' => 'legacy.ds', 'class' => 'Foo\\Bar']], '.id must be an identifier'],
                [[['id' => 'ok']], "requires 'class'"],
                [[['id' => 'ok', 'class' => 'Foo\\Bar'], ['id' => 'ok', 'class' => 'Foo\\Baz']], "duplicate id 'ok'"],
            ] as [$entries, $message]) {
                try {
                    ModuleDefinition::fromArray(['id' => 'hosting.legacy', 'name' => 'Legacy', $field => $entries]);
                    $this->fail("{$field}: {$message}");
                } catch (\InvalidArgumentException $e) {
                    $this->assertStringContainsString($field, $e->getMessage());
                    $this->assertStringContainsString($message, $e->getMessage());
                }
            }
        }
    }

    // ── accountingRuleConditions (#197 U10) ─────────────────────────────────

    public function testAccountingRuleConditionsParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.accounting',
            'name' => 'Accounting',
            'accountingRuleConditions' => [
                ['id' => 'itemKind', 'ruleColumn' => 'item_kind', 'source' => 'item.item_kind', 'priority' => 60,
                 'table' => 'economy_items_kinds', 'name' => 'Item kind', 'name:cs' => 'Druh položky', 'extra' => 'ignored'],
                ['id' => 'currency', 'ruleColumn' => 'currency', 'source' => 'head.doc_currency', 'priority' => 10,
                 'cfgItem' => 'world.base.currencies', 'labelField' => 'alpha3', 'name' => 'Currency'],
                ['id' => 'partner', 'ruleColumn' => 'partner', 'source' => 'line.partner', 'priority' => 30,
                 'table' => 'base_persons_persons', 'lookup' => true, 'name' => 'Person'],
                ['id' => 'docKind', 'ruleColumn' => 'doc_kind', 'source' => 'head.doc_kind', 'priority' => 40,
                 'table' => 'docs_core_kinds', 'lookup' => false, 'name' => 'Document kind'],
            ],
        ]);

        $this->assertSame([
            ['id' => 'itemKind', 'ruleColumn' => 'item_kind', 'source' => 'item.item_kind', 'priority' => 60,
             'table' => 'economy_items_kinds', 'name' => 'Item kind', 'name:cs' => 'Druh položky'],
            ['id' => 'currency', 'ruleColumn' => 'currency', 'source' => 'head.doc_currency', 'priority' => 10,
             'cfgItem' => 'world.base.currencies', 'labelField' => 'alpha3', 'name' => 'Currency'],
            ['id' => 'partner', 'ruleColumn' => 'partner', 'source' => 'line.partner', 'priority' => 30,
             'table' => 'base_persons_persons', 'lookup' => true, 'name' => 'Person'],
            ['id' => 'docKind', 'ruleColumn' => 'doc_kind', 'source' => 'head.doc_kind', 'priority' => 40,
             'table' => 'docs_core_kinds', 'name' => 'Document kind'],
        ], $def->accountingRuleConditions);
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->accountingRuleConditions);
    }

    public function testAccountingRuleConditionsValidation(): void
    {
        $valid = ['id' => 'docKind', 'ruleColumn' => 'doc_kind', 'source' => 'head.doc_kind', 'priority' => 40,
                  'table' => 'docs_core_kinds', 'name' => 'Document kind'];
        foreach ([
            ['not a list', 'must be a JSON array'],
            [['x'], 'must be an object'],
            [[['id' => 'doc.kind'] + $valid], '.id must be an identifier'],
            [[['ruleColumn' => 'DocKind'] + $valid], '.ruleColumn must be a column name'],
            [[['source' => 'doc_kind'] + $valid], '.source must be row.<column>'],
            [[['source' => 'line.amount'] + $valid], '.source must be row.<column>'],
            [[['source' => 'person.name'] + $valid], '.source must be row.<column>'],
            [[['priority' => 0] + $valid], '.priority must be a positive integer'],
            [[['priority' => '40'] + $valid], '.priority must be a positive integer'],
            [[['cfgItem' => 'docs.core.kinds'] + $valid], "exactly one of 'table' and 'cfgItem'"],
            [[array_diff_key($valid, ['table' => 1])], "exactly one of 'table' and 'cfgItem'"],
            [[['labelField' => 'code'] + $valid], 'labelField must be a field name and needs \'cfgItem\''],
            [[['lookup' => 'yes'] + $valid], "lookup must be a boolean and needs 'table'"],
            [[['cfgItem' => 'world.base.currencies', 'lookup' => true] + array_diff_key($valid, ['table' => 1])], "lookup must be a boolean and needs 'table'"],
            [[array_diff_key($valid, ['name' => 1])], "requires 'name'"],
            [[$valid, $valid], "duplicate id 'docKind'"],
        ] as [$conditions, $message]) {
            try {
                ModuleDefinition::fromArray(['id' => 'economy.accounting', 'name' => 'Accounting', 'accountingRuleConditions' => $conditions]);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    // ── importConnectors (#185 U1) ──────────────────────────────────────────

    public function testImportConnectorsParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'custacme.legacy',
            'name' => 'Legacy connector',
            'importConnectors' => [
                ['id' => 'oldShipard', 'class' => 'Foo\\LegacyConnector', 'extra' => 'ignored'],
            ],
        ]);

        $this->assertSame([['id' => 'oldShipard', 'class' => 'Foo\\LegacyConnector']], $def->importConnectors);
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->importConnectors);
    }

    public function testImportConnectorsValidation(): void
    {
        foreach ([
            ['not a list', 'must be a JSON array'],
            [['x'], 'must be an object'],
            [[['class' => 'Foo\\Bar']], '.id must be an identifier'],
            // Id je druh zdroje z manifestu balíku — bez teček, pomlček a mezer.
            [[['id' => 'old-shipard', 'class' => 'Foo\\Bar']], '.id must be an identifier'],
            [[['id' => 'ok']], "requires 'class'"],
            [[['id' => 'ok', 'class' => 'Foo\\Bar'], ['id' => 'ok', 'class' => 'Foo\\Baz']], "duplicate id 'ok'"],
        ] as [$connectors, $message]) {
            try {
                ModuleDefinition::fromArray(['id' => 'custacme.legacy', 'name' => 'Legacy', 'importConnectors' => $connectors]);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    // ── importTransports (#185 D50) ─────────────────────────────────────────

    public function testImportTransportsParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'imports.core',
            'name' => 'Imports',
            'importTransports' => [
                ['id' => 'sshGateway', 'class' => 'Foo\\SshGatewayTransport', 'extra' => 'ignored'],
            ],
        ]);

        $this->assertSame([['id' => 'sshGateway', 'class' => 'Foo\\SshGatewayTransport']], $def->importTransports);
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->importTransports);
    }

    public function testImportTransportsValidation(): void
    {
        // Stejné chyby jako u `importConnectors`.
        foreach ([
            ['not a list', 'must be a JSON array'],
            [['x'], 'must be an object'],
            [[['class' => 'Foo\\Bar']], '.id must be an identifier'],
            [[['id' => 'ssh-gateway', 'class' => 'Foo\\Bar']], '.id must be an identifier'],
            [[['id' => 'ok']], "requires 'class'"],
            [[['id' => 'ok', 'class' => 'Foo\\Bar'], ['id' => 'ok', 'class' => 'Foo\\Baz']], "duplicate id 'ok'"],
        ] as [$transports, $message]) {
            try {
                ModuleDefinition::fromArray(['id' => 'imports.core', 'name' => 'Imports', 'importTransports' => $transports]);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('importTransports', $e->getMessage());
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }


    // ── importPlanSteps (#185 D125) ─────────────────────────────────────────

    public function testImportPlanStepsKeepTheWholeStep(): void
    {
        $step = [
            'id' => 'contracts',
            'order' => 80,
            'name' => 'Contracts',
            'name:cs' => 'Smlouvy',
            'requires' => ['docsPrep'],
            'areas' => [['id' => 'contractKinds', 'name' => 'Kinds', 'name:cs' => 'Druhy', 'table' => 'x_y_kinds']],
        ];
        $def = ModuleDefinition::fromArray(['id' => 'custacme.contracts', 'name' => 'Contracts', 'importPlanSteps' => [$step]]);

        // Jádro krok nevykládá — nese ho celý, včetně jazykových variant.
        $this->assertSame([$step], $def->importPlanSteps);
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->importPlanSteps);
    }

    public function testImportPlanStepsValidation(): void
    {
        foreach ([
            ['not a list', 'must be a JSON array'],
            [['x'], 'must be an object'],
            [[['x', 'y']], 'must be an object'],
            [[['areas' => []]], '.id must be an identifier'],
            [[['id' => 'my-step', 'areas' => []]], '.id must be an identifier'],
            [[['id' => 'ok']], '.areas must be a JSON array'],
            [[['id' => 'ok', 'areas' => ['a' => 1]]], '.areas must be a JSON array'],
            [[['id' => 'ok', 'areas' => []], ['id' => 'ok', 'areas' => []]], "duplicate id 'ok'"],
        ] as [$steps, $message]) {
            try {
                ModuleDefinition::fromArray(['id' => 'custacme.contracts', 'name' => 'Contracts', 'importPlanSteps' => $steps]);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('importPlanSteps', $e->getMessage());
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    // ── importRecordFormats (#185 D126) ─────────────────────────────────────

    public function testImportRecordFormatsKeepIdAndClass(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'custacme.contracts', 'name' => 'Contracts', 'importRecordFormats' => [
            ['id' => 'shpd.contracts.contract.v1', 'class' => 'Custacme\\ContractFormat', 'note' => 'ignored'],
            ['id' => 'shpd.docs.document.v12', 'class' => 'Custacme\\DocumentFormat'],
        ]]);

        $this->assertSame([
            ['id' => 'shpd.contracts.contract.v1', 'class' => 'Custacme\\ContractFormat'],
            ['id' => 'shpd.docs.document.v12', 'class' => 'Custacme\\DocumentFormat'],
        ], $def->importRecordFormats);
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->importRecordFormats);
    }

    public function testImportRecordFormatsValidation(): void
    {
        foreach ([
            ['not a list', 'must be a JSON array'],
            [['x'], 'must be an object'],
            [[['class' => 'A']], '.id must be an id of an exchange format'],
            [[['id' => 'contract', 'class' => 'A']], '.id must be an id of an exchange format'],
            [[['id' => 'shpd.contracts.contract', 'class' => 'A']], '.id must be an id of an exchange format'],
            [[['id' => 'shpd.contracts.contract.v0', 'class' => 'A']], '.id must be an id of an exchange format'],
            [[['id' => 'acme.contracts.contract.v1', 'class' => 'A']], '.id must be an id of an exchange format'],
            [[['id' => 'shpd.contracts.contract.v1']], "requires 'class'"],
            [[['id' => 'shpd.contracts.contract.v1', 'class' => '']], "requires 'class'"],
            [[['id' => 'shpd.a.b.v1', 'class' => 'A'], ['id' => 'shpd.a.b.v1', 'class' => 'B']], "duplicate id 'shpd.a.b.v1'"],
        ] as [$formats, $message]) {
            try {
                ModuleDefinition::fromArray(['id' => 'custacme.contracts', 'name' => 'Contracts', 'importRecordFormats' => $formats]);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('importRecordFormats', $e->getMessage());
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testIdsOfKnownExchangeFormatsFitTheRecordFormatPattern(): void
    {
        foreach (['shpd.docs.document.v1', 'shpd.workOrders.workOrder.v1', 'shpd.assets.asset.v1', 'shpd.exchangeRates.list.v1'] as $id) {
            $this->assertMatchesRegularExpression(ModuleDefinition::RECORD_FORMAT_ID_PATTERN, $id);
        }
    }
    // ── overviewBlocks (#120 D2) ────────────────────────────────────────────

    public function testOverviewBlocksParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.bank',
            'name' => 'Bank',
            'overviewBlocks' => [
                ['id' => 'economy.bank.balances', 'section' => 'money', 'order' => 10, 'class' => 'Foo\\BankBalancesBlock', 'extra' => 'ignored'],
                ['id' => 'economy.bank.other', 'section' => 'money', 'class' => 'Foo\\OtherBlock'],
            ],
        ]);

        $this->assertSame(
            [
                ['id' => 'economy.bank.balances', 'section' => 'money', 'order' => 10, 'class' => 'Foo\\BankBalancesBlock'],
                ['id' => 'economy.bank.other', 'section' => 'money', 'order' => 1000, 'class' => 'Foo\\OtherBlock'],
            ],
            $def->overviewBlocks,
        );
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->overviewBlocks);
    }

    public function testOverviewBlocksValidation(): void
    {
        foreach ([
            [['not' => 'a list'], 'must be a JSON array'],
            [['x'], 'must be an object'],
            [[['section' => 'money', 'class' => 'Foo\\Bar']], '.id must be an identifier'],
            [[['id' => 'Bad Id', 'section' => 'money', 'class' => 'Foo\\Bar']], '.id must be an identifier'],
            [[['id' => 'ok', 'class' => 'Foo\\Bar']], '.section must be an identifier'],
            [[['id' => 'ok', 'section' => 'money']], "requires 'class'"],
            [[['id' => 'ok', 'section' => 'money', 'class' => 'Foo\\Bar', 'order' => '10']], '.order must be an integer'],
            [[['id' => 'ok', 'section' => 'money', 'class' => 'A'], ['id' => 'ok', 'section' => 'vat', 'class' => 'B']], "duplicate id 'ok'"],
        ] as [$blocks, $message]) {
            try {
                ModuleDefinition::fromArray(['id' => 'economy.bank', 'name' => 'Bank', 'overviewBlocks' => $blocks]);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    // ── pages (#194 D1) ─────────────────────────────────────────────────────

    public function testPagesParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'imports.core',
            'name' => 'Imports',
            'pages' => [
                [
                    'id' => 'conversion', 'name' => 'Data conversion', 'name:cs' => 'Převod dat',
                    'icon' => 'cloud-download', 'navSection' => 'imports', 'navOrder' => 5,
                    'adminOnly' => true, 'class' => '\\Foo\\ConversionPage',
                ],
                ['id' => 'other', 'name' => 'Other', 'navSection' => '_top', 'class' => 'Foo\\OtherPage'],
            ],
        ]);

        $this->assertSame(
            [
                [
                    'id' => 'conversion', 'name' => 'Data conversion', 'name:cs' => 'Převod dat',
                    'icon' => 'cloud-download', 'navSection' => 'imports', 'navOrder' => 5,
                    'adminOnly' => true, 'class' => 'Foo\\ConversionPage',
                ],
                [
                    'id' => 'other', 'name' => 'Other', 'navSection' => '_top',
                    'navOrder' => ModuleDefinition::PAGE_DEFAULT_NAV_ORDER, 'adminOnly' => false, 'class' => 'Foo\\OtherPage',
                ],
            ],
            $def->pages,
        );
        $this->assertSame(1000, ModuleDefinition::PAGE_DEFAULT_NAV_ORDER);
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->pages);
    }

    public function testPagesValidation(): void
    {
        $ok = ['id' => 'ok', 'name' => 'Ok', 'navSection' => 'imports', 'class' => 'Foo\\Page'];

        foreach ([
            [['not' => 'a list'], 'must be a JSON array'],
            [['x'], 'must be an object'],
            [[array_diff_key($ok, ['id' => 1])], '.id must match'],
            [[['id' => 'Bad'] + $ok], '.id must match'],
            [[['id' => 'bad.id'] + $ok], '.id must match'],
            [[array_diff_key($ok, ['name' => 1])], '.name must be a non-empty string'],
            [[$ok + ['name:cs' => '']], '.name:cs must be a non-empty string'],
            [[$ok + ['icon' => 'Bad Icon']], '.icon must be an icon name'],
            [[array_diff_key($ok, ['navSection' => 1])], '.navSection must be a navigation section id'],
            [[['navSection' => 'bad section'] + $ok], '.navSection must be a navigation section id'],
            [[$ok + ['navOrder' => '5']], '.navOrder must be an integer'],
            [[$ok + ['adminOnly' => 'yes']], '.adminOnly must be a boolean'],
            [[array_diff_key($ok, ['class' => 1])], '.class must be a non-empty class name'],
            [[$ok + ['table' => 'x']], "has unknown key 'table'"],
            [[$ok, ['name' => 'Again'] + $ok], "duplicate id 'ok'"],
        ] as [$pages, $message]) {
            try {
                ModuleDefinition::fromArray(['id' => 'imports.core', 'name' => 'Imports', 'pages' => $pages]);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('pages', $e->getMessage());
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    // ── miniApps (#184 U3) ──────────────────────────────────────────────────

    public function testMiniAppsParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'dev.demo',
            'name' => 'Demo',
            'miniApps' => [
                [
                    'id' => 'clock', 'name' => 'Clock', 'name:cs' => 'Hodiny', 'icon' => 'clock',
                    'component' => 'clock', 'api' => '\\Foo\\ClockApi', 'adminOnly' => true,
                    'navSection' => 'system', 'navOrder' => 5,
                ],
                ['id' => 'deviceOnly', 'name' => 'Device only', 'component' => 'deviceOnly'],
            ],
        ]);

        $this->assertSame(
            [
                [
                    'id' => 'clock', 'name' => 'Clock', 'name:cs' => 'Hodiny', 'icon' => 'clock',
                    'component' => 'clock', 'api' => 'Foo\\ClockApi', 'adminOnly' => true,
                    'navSection' => 'system', 'navOrder' => 5,
                ],
                [
                    'id' => 'deviceOnly', 'name' => 'Device only', 'component' => 'deviceOnly',
                    'adminOnly' => false, 'navOrder' => ModuleDefinition::MINI_APP_DEFAULT_NAV_ORDER,
                ],
            ],
            $def->miniApps,
        );
        $this->assertSame(1000, ModuleDefinition::MINI_APP_DEFAULT_NAV_ORDER);
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->miniApps);
    }

    public function testMiniAppIdShapeIsLeftToTheRules(): void
    {
        // Tvar id, rezervovaná id a shodu napříč moduly hlídá MiniAppRules
        // nad stromem — definice modulu se kvůli nim načíst musí.
        $def = ModuleDefinition::fromArray([
            'id' => 'dev.demo', 'name' => 'Demo',
            'miniApps' => [['id' => 'Bad-Id', 'name' => 'Bad', 'component' => 'bad']],
        ]);

        $this->assertSame('Bad-Id', $def->miniApps[0]['id']);
    }

    public function testMiniAppsValidation(): void
    {
        $ok = ['id' => 'ok', 'name' => 'Ok', 'component' => 'ok'];

        foreach ([
            [['not' => 'a list'], 'must be a JSON array'],
            [['x'], 'must be an object'],
            [[array_diff_key($ok, ['id' => 1])], '.id must be a non-empty string'],
            [[['id' => 5] + $ok], '.id must be a non-empty string'],
            [[array_diff_key($ok, ['name' => 1])], '.name must be a non-empty string'],
            [[$ok + ['name:cs' => '']], '.name:cs must be a non-empty string'],
            [[$ok + ['icon' => 'Bad Icon']], '.icon must be an icon name'],
            [[array_diff_key($ok, ['component' => 1])], '.component must match'],
            [[['component' => 'bad-key'] + $ok], '.component must match'],
            [[$ok + ['api' => '']], '.api must be a non-empty class name'],
            [[$ok + ['navSection' => 'bad section']], '.navSection must be a navigation section id'],
            [[$ok + ['navOrder' => '5']], '.navOrder must be an integer'],
            [[$ok + ['adminOnly' => 'yes']], '.adminOnly must be a boolean'],
            [[$ok + ['class' => 'Foo\\Api']], "has unknown key 'class'"],
            [[$ok, ['name' => 'Again'] + $ok], "duplicate id 'ok'"],
        ] as [$apps, $message]) {
            try {
                ModuleDefinition::fromArray(['id' => 'dev.demo', 'name' => 'Demo', 'miniApps' => $apps]);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('miniApps', $e->getMessage());
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    // ── statusItems (#128 D6) ───────────────────────────────────────────────

    public function testStatusItemsParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'core.system',
            'name' => 'System',
            'statusItems' => [
                ['id' => 'core.system.dataSource', 'order' => 10, 'class' => 'Foo\\DataSourceStatusProvider', 'extra' => 'ignored'],
                ['id' => 'core.system.other', 'class' => 'Foo\\OtherProvider'],
            ],
        ]);

        $this->assertSame(
            [
                ['id' => 'core.system.dataSource', 'order' => 10, 'class' => 'Foo\\DataSourceStatusProvider'],
                ['id' => 'core.system.other', 'order' => 1000, 'class' => 'Foo\\OtherProvider'],
            ],
            $def->statusItems,
        );
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->statusItems);
    }

    public function testStatusItemsValidation(): void
    {
        foreach ([
            [['not' => 'a list'], 'must be a JSON array'],
            [['x'], 'must be an object'],
            [[['class' => 'Foo\\Bar']], '.id must be an identifier'],
            [[['id' => 'Bad Id', 'class' => 'Foo\\Bar']], '.id must be an identifier'],
            [[['id' => 'ok']], "requires 'class'"],
            [[['id' => 'ok', 'class' => 'Foo\\Bar', 'order' => '10']], '.order must be an integer'],
            [[['id' => 'ok', 'class' => 'A'], ['id' => 'ok', 'class' => 'B']], "duplicate id 'ok'"],
        ] as [$providers, $message]) {
            try {
                ModuleDefinition::fromArray(['id' => 'core.system', 'name' => 'System', 'statusItems' => $providers]);
                $this->fail($message);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('statusItems', $e->getMessage());
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    // ── openItemLookup (#69 D3/D8) ──────────────────────────────────────────

    public function testOpenItemLookupParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.accbal',
            'name' => 'Open items',
            'openItemLookup' => 'Shipard\\Module\\Economy\\Accbal\\LedgerOpenItemLookup',
        ]);

        $this->assertSame('Shipard\\Module\\Economy\\Accbal\\LedgerOpenItemLookup', $def->openItemLookup);
    }

    public function testOpenItemLookupAbsentDefaultsToNull(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons']);

        $this->assertNull($def->openItemLookup);
    }

    public function testOpenItemLookupEmptyThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('openItemLookup must be a non-empty class name');
        ModuleDefinition::fromArray([
            'id'   => 'economy.accbal',
            'name' => 'Open items',
            'openItemLookup' => '',
        ]);
    }

    public function testOpenItemLookupNonStringThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('openItemLookup must be a non-empty class name');
        ModuleDefinition::fromArray([
            'id'   => 'economy.accbal',
            'name' => 'Open items',
            'openItemLookup' => ['class' => 'Foo\\Bar'],
        ]);
    }

    // ── journalContributors (#79 D3b) ───────────────────────────────────────

    public function testJournalContributorsParsedInOrder(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.accbal',
            'name' => 'Open items',
            'journalContributors' => [
                'Shipard\\Module\\Economy\\Accbal\\CaseClosureContributor',
                'Shipard\\Module\\Economy\\Accbal\\OtherContributor',
            ],
        ]);

        $this->assertSame([
            'Shipard\\Module\\Economy\\Accbal\\CaseClosureContributor',
            'Shipard\\Module\\Economy\\Accbal\\OtherContributor',
        ], $def->journalContributors);
    }

    public function testJournalContributorsAbsentDefaultsToEmptyList(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons']);

        $this->assertSame([], $def->journalContributors);
    }

    public function testJournalContributorsNotAListThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('journalContributors must be a JSON array of class names');
        ModuleDefinition::fromArray([
            'id'   => 'economy.accbal',
            'name' => 'Open items',
            'journalContributors' => 'Shipard\\Module\\Economy\\Accbal\\CaseClosureContributor',
        ]);
    }

    public function testJournalContributorsEmptyClassThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('journalContributors[1] must be a non-empty class name');
        ModuleDefinition::fromArray([
            'id'   => 'economy.accbal',
            'name' => 'Open items',
            'journalContributors' => ['Shipard\\Module\\Economy\\Accbal\\CaseClosureContributor', ''],
        ]);
    }

    public function testJournalContributorsObjectEntryThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('journalContributors[0] must be a non-empty class name');
        ModuleDefinition::fromArray([
            'id'   => 'economy.accbal',
            'name' => 'Open items',
            'journalContributors' => [['class' => 'Foo\\Bar']],
        ]);
    }

    // ── recordSenderProviders (#90 D39) ─────────────────────────────────────

    public function testRecordSenderProvidersParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'docs.core',
            'name' => 'Docs',
            'recordSenderProviders' => [['table' => 'docs_core_heads', 'class' => 'Foo\\Provider', 'ignored' => 1]],
        ]);

        $this->assertSame([['table' => 'docs_core_heads', 'class' => 'Foo\\Provider']], $def->recordSenderProviders);
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'docs.core', 'name' => 'Docs'])->recordSenderProviders);
    }

    public function testRecordSenderProviderWithoutClassIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches("/recordSenderProviders\\[0\\] requires 'table' and 'class'/");

        ModuleDefinition::fromArray([
            'id'   => 'docs.core',
            'name' => 'Docs',
            'recordSenderProviders' => [['table' => 'docs_core_heads']],
        ]);
    }

    // ── sendPurposes (#90 D34) ──────────────────────────────────────────────

    public function testSendPurposesParsedWithLocalizedNamesAndDefaultOrder(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'base.persons',
            'name' => 'Persons',
            'sendPurposes' => [
                ['id' => 'invoices', 'name' => 'Invoices', 'name:cs' => 'Faktury', 'order' => 10, 'ignored' => 'x'],
                ['id' => 'offersOrders', 'name' => 'Offers and orders'],
            ],
        ]);

        $this->assertSame([
            ['id' => 'invoices', 'order' => 10, 'name' => 'Invoices', 'name:cs' => 'Faktury'],
            ['id' => 'offersOrders', 'order' => 1000, 'name' => 'Offers and orders'],
        ], $def->sendPurposes);
    }

    public function testSendPurposesAbsentDefaultsToEmptyList(): void
    {
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons'])->sendPurposes);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSendPurposes')]
    public function testInvalidSendPurposesAreRejected(mixed $purposes, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches($message);

        ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons', 'sendPurposes' => $purposes]);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidSendPurposes(): array
    {
        return [
            'not a list'    => [['invoices' => ['name' => 'Invoices']], '/must be a JSON array/'],
            'not an object' => [['invoices'], '/sendPurposes\[0\] must be an object/'],
            'bad id'        => [[['id' => 'Faktury a doklady', 'name' => 'X']], '/id must be an identifier/'],
            'missing name'  => [[['id' => 'invoices']], "/requires 'name'/"],
            'bad order'     => [[['id' => 'invoices', 'name' => 'X', 'order' => 'first']], '/order must be an integer/'],
            'duplicate id'  => [
                [['id' => 'invoices', 'name' => 'X'], ['id' => 'invoices', 'name' => 'Y']],
                "/duplicate id 'invoices'/",
            ],
        ];
    }

    // ── aiFunctions (#85 D36) ───────────────────────────────────────────────

    public function testAiFunctionsParsedWithTextsDefaultsAndRequires(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'core.mail',
            'name' => 'Mail',
            'aiFunctions' => [
                [
                    'id' => 'mail.extraction', 'name' => 'Incoming mail extraction', 'name:cs' => 'Vytěžení došlé pošty',
                    'description:cs' => 'Popis', 'tier' => 'balanced',
                    'defaults' => ['maxTokens' => 32768, 'temperature' => 0], 'requires' => ['pdf', 'pdf'], 'ignored' => 'x',
                ],
                ['id' => 'mail.titles', 'name' => 'Titles', 'tier' => 'fast', 'defaults' => ['maxTokens' => 500]],
            ],
        ]);

        $this->assertSame([
            [
                'id' => 'mail.extraction', 'tier' => 'balanced',
                'defaults' => ['maxTokens' => 32768, 'temperature' => 0.0], 'requires' => ['pdf'],
                'name' => 'Incoming mail extraction', 'name:cs' => 'Vytěžení došlé pošty', 'description:cs' => 'Popis',
            ],
            ['id' => 'mail.titles', 'tier' => 'fast', 'defaults' => ['maxTokens' => 500], 'requires' => [], 'name' => 'Titles'],
        ], $def->aiFunctions);
    }

    public function testAiFunctionsAbsentDefaultsToEmptyList(): void
    {
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'core.mail', 'name' => 'Mail'])->aiFunctions);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidAiFunctions')]
    public function testInvalidAiFunctionsAreRejected(mixed $functions, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches($message);

        ModuleDefinition::fromArray(['id' => 'core.mail', 'name' => 'Mail', 'aiFunctions' => $functions]);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidAiFunctions(): array
    {
        $ok = ['id' => 'mail.extraction', 'name' => 'X', 'tier' => 'balanced', 'defaults' => ['maxTokens' => 100]];
        return [
            'not a list'        => [['mail.extraction' => $ok], '/must be a JSON array/'],
            'not an object'     => [['mail.extraction'], '/aiFunctions\[0\] must be an object/'],
            'bad id'            => [[['id' => 'extraction'] + $ok], "/id must be '<area>.<name>'/"],
            'missing name'      => [[['id' => 'mail.extraction', 'tier' => 'fast', 'defaults' => ['maxTokens' => 1]]], "/requires 'name'/"],
            'unknown tier'      => [[['tier' => 'huge'] + $ok], '/tier must be one of fast, balanced, strong/'],
            'missing defaults'  => [[['id' => 'mail.extraction', 'name' => 'X', 'tier' => 'fast']], '/defaults must be an object/'],
            'unknown default'   => [[['defaults' => ['maxTokens' => 1, 'max_tokens' => 2]] + $ok], "/unknown key 'max_tokens'/"],
            'zero maxTokens'    => [[['defaults' => ['maxTokens' => 0]] + $ok], '/maxTokens must be a positive integer/'],
            'string maxTokens'  => [[['defaults' => ['maxTokens' => '100']] + $ok], '/maxTokens must be a positive integer/'],
            'bad temperature'   => [[['defaults' => ['maxTokens' => 1, 'temperature' => 'cold']] + $ok], '/temperature must be a number/'],
            'requires not list' => [[['requires' => 'tools'] + $ok], '/requires must be a JSON array/'],
            'unknown require'   => [[['requires' => ['vision']] + $ok], '/requires must contain only tools, pdf/'],
            'duplicate id'      => [[$ok, $ok], "/duplicate id 'mail.extraction'/"],
        ];
    }

    // ── journalDimensions (assets D47) ──────────────────────────────────────

    /** @return array<string, mixed> */
    private function assetDimension(array $overrides = []): array
    {
        return $overrides + [
            'id' => 'asset', 'rowColumn' => 'asset', 'headColumn' => null,
            'journalColumn' => 'asset', 'table' => 'economy_assets_assets',
            'name' => 'Asset', 'name:cs' => 'Majetek',
        ];
    }

    public function testJournalDimensionsParsedWithLocalizedNames(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.assets',
            'name' => 'Assets',
            'journalDimensions' => [$this->assetDimension(['headColumn' => 'asset', 'rowFlag' => 'rowAsset', 'ignored' => 'x'])],
        ]);

        $this->assertSame([[
            'id' => 'asset', 'rowColumn' => 'asset', 'headColumn' => 'asset',
            'journalColumn' => 'asset', 'table' => 'economy_assets_assets',
            'rowFlag' => 'rowAsset',
            'name' => 'Asset', 'name:cs' => 'Majetek',
        ]], $def->journalDimensions);
    }

    public function testJournalDimensionsAbsentDefaultsToEmptyList(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'base.persons', 'name' => 'Persons']);

        $this->assertSame([], $def->journalDimensions);
    }

    public function testJournalDimensionMissingRequiredKeyThrows(): void
    {
        $dimension = $this->assetDimension();
        unset($dimension['journalColumn']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("journalDimensions[0] requires 'journalColumn'");
        ModuleDefinition::fromArray(['id' => 'economy.assets', 'name' => 'Assets', 'journalDimensions' => [$dimension]]);
    }

    public function testJournalDimensionNoLongerDeclaresExchangeKey(): void
    {
        // #166 D8: přirozený klíč říká definice cílové tabulky. Pole u dimenze
        // by se tiše ignorovalo — proto je chyba, která řekne, kam patří.
        $without = ModuleDefinition::fromArray([
            'id' => 'economy.accounting', 'name' => 'Accounting',
            'journalDimensions' => [$this->assetDimension()],
        ]);
        $this->assertArrayNotHasKey('exchangeKey', $without->journalDimensions[0]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "journalDimensions[0].exchangeKey is no longer supported — declare exchangeKey in the definition of table 'economy_assets_assets'",
        );
        ModuleDefinition::fromArray([
            'id' => 'economy.accounting', 'name' => 'Accounting',
            'journalDimensions' => [$this->assetDimension(['exchangeKey' => 'asset_number'])],
        ]);
    }

    public function testJournalDimensionColumnMustBeIdentifier(): void
    {
        // Sloupce a tabulka jdou do SQL — nic než identifikátor.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('journalDimensions[0].rowColumn must be an identifier');
        ModuleDefinition::fromArray([
            'id' => 'economy.assets', 'name' => 'Assets',
            'journalDimensions' => [$this->assetDimension(['rowColumn' => 'asset`; DROP'])],
        ]);
    }

    public function testJournalDimensionDuplicateIdThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("duplicate id 'asset'");
        ModuleDefinition::fromArray([
            'id' => 'economy.assets', 'name' => 'Assets',
            'journalDimensions' => [$this->assetDimension(), $this->assetDimension()],
        ]);
    }

    public function testJournalDimensionsNotAListThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('journalDimensions must be a JSON array');
        ModuleDefinition::fromArray([
            'id' => 'economy.assets', 'name' => 'Assets',
            'journalDimensions' => $this->assetDimension(),
        ]);
    }

    public function testJournalDimensionFormsParsedWithDefaults(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.assets',
            'name' => 'Assets',
            'journalDimensions' => [$this->assetDimension([
                'headColumn' => 'asset',
                'forms' => [
                    'docTypes' => ['invni', 'cash', 'invni'],
                    'head' => true,
                    'enabledBySetting' => 'economy.accounting.dimension.asset',
                    'ignored' => 1,
                ],
            ])],
        ]);

        $this->assertSame([
            'docTypes' => ['invni', 'cash'],
            'head' => true,
            'rows' => false,
            'enabledBySetting' => 'economy.accounting.dimension.asset',
        ], $def->journalDimensions[0]['forms']);
    }

    /** @return iterable<string, array{array<string, mixed>, mixed, string}> */
    public static function invalidJournalDimensionForms(): iterable
    {
        yield 'list'           => [[], ['invni'], 'forms must be an object'];
        yield 'no docTypes'    => [[], ['rows' => true], 'forms.docTypes must be a non-empty array'];
        yield 'empty docType'  => [[], ['docTypes' => ['']], 'forms.docTypes must contain non-empty strings'];
        yield 'rows not bool'  => [[], ['docTypes' => ['invni'], 'rows' => 1], 'forms.rows must be a boolean'];
        yield 'setting'        => [[], ['docTypes' => ['invni'], 'enabledBySetting' => ''], 'forms.enabledBySetting must be'];
        // Pole na hlavičce nemá bez headColumn kam uložit hodnotu.
        yield 'head no column' => [['headColumn' => null], ['docTypes' => ['invni'], 'head' => true], 'forms.head requires headColumn'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidJournalDimensionForms')]
    public function testJournalDimensionFormsAreValidated(array $overrides, mixed $forms, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        ModuleDefinition::fromArray([
            'id' => 'economy.assets', 'name' => 'Assets',
            'journalDimensions' => [$this->assetDimension($overrides + ['headColumn' => 'asset', 'forms' => $forms])],
        ]);
    }

    // ── settingsPages: select s optionsProvider (assets D54) ────────────────

    public function testSelectFieldMayTakeOptionsFromProvider(): void
    {
        $def = ModuleDefinition::fromArray([
            'id'   => 'economy.assets',
            'name' => 'Assets',
            'settingsPages' => [[
                'id' => 'p', 'name' => 'P',
                'fields' => [
                    ['id' => 'a.series', 'type' => 'select', 'name' => 'Series', 'optionsProvider' => 'Foo\\SeriesOptions'],
                    ['id' => 'a.static', 'type' => 'select', 'name' => 'Static', 'options' => [['value' => 'x', 'label' => 'X']]],
                    // Bez nabídky i bez provideru pole nejde uložit → zahodí se.
                    ['id' => 'a.none', 'type' => 'select', 'name' => 'None'],
                    ['id' => 'a.empty', 'type' => 'select', 'name' => 'Empty', 'optionsProvider' => ''],
                ],
            ]],
        ]);

        $fields = array_column($def->settingsPages[0]['fields'], null, 'id');
        $this->assertSame(['a.series', 'a.static'], array_keys($fields));
        $this->assertSame('Foo\\SeriesOptions', $fields['a.series']['optionsProvider']);
        $this->assertSame([], $fields['a.series']['options']);
        $this->assertArrayNotHasKey('optionsProvider', $fields['a.static']);
    }

    // ── prints: deklarace tisků v JSONC souborech (#90 D4) ──────────────────

    public function testPrintsDefaultToEmptyAndParseFileEntries(): void
    {
        $this->assertSame([], ModuleDefinition::fromArray(['id' => 'docs.core', 'name' => 'Docs'])->prints);

        $def = ModuleDefinition::fromArray([
            'id'     => 'docs.invoicesOut',
            'name'   => 'Issued invoices',
            'prints' => [['file' => 'config/prints.jsonc', 'ignored' => true]],
        ]);
        $this->assertSame([['file' => 'config/prints.jsonc']], $def->prints);
    }

    public function testPrintsEntryWithoutFileThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("prints[0] requires 'file'");
        ModuleDefinition::fromArray([
            'id'     => 'docs.invoicesOut',
            'name'   => 'Issued invoices',
            'prints' => [['path' => 'config/prints.jsonc']],
        ]);
    }

    // ── kind: druh modulu (#170 D4) ─────────────────────────────────────────

    public function testModuleWithoutKindIsCore(): void
    {
        $this->assertSame(ModuleKind::Core, ModuleDefinition::fromArray(['id' => 'economy.docs', 'name' => 'Docs'])->kind);
    }

    public function testKindAddonMakesAnAddon(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'facility.core', 'name' => 'Facility', 'kind' => 'addon']);
        $this->assertSame(ModuleKind::Addon, $def->kind);
    }

    public function testInstallGroupMakesAnInstallModule(): void
    {
        $this->assertSame(ModuleKind::Install, ModuleDefinition::fromArray(['id' => 'install.base', 'name' => 'Base'])->kind);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidKinds')]
    public function testOtherKindValueOrTypeThrows(mixed $kind): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('kind must be "addon"');
        ModuleDefinition::fromArray(['id' => 'facility.core', 'name' => 'Facility', 'kind' => $kind]);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidKinds(): array
    {
        return [
            'core'    => ['core'],
            'install' => ['install'],
            'unknown' => ['plugin'],
            'case'    => ['Addon'],
            'bool'    => [true],
            'null'    => [null],
            'list'    => [['addon']],
        ];
    }

    public function testKindOnInstallModuleThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('an install module must not declare kind');
        ModuleDefinition::fromArray(['id' => 'install.facility', 'name' => 'Facility', 'kind' => 'addon']);
    }

    // ── restricted: politika modulů serveru (#201 D1) ───────────────────────

    public function testRestrictedDefaultsToFalse(): void
    {
        $base = ['id' => 'facility.core', 'name' => 'Facility', 'kind' => 'addon'];

        $this->assertFalse(ModuleDefinition::fromArray($base)->restricted);
        $this->assertFalse(ModuleDefinition::fromArray($base + ['restricted' => false])->restricted);
        $this->assertTrue(ModuleDefinition::fromArray($base + ['restricted' => true])->restricted);
    }

    public function testRestrictedOfAnotherTypeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Module 'facility.core': restricted must be true or false");
        ModuleDefinition::fromArray(['id' => 'facility.core', 'name' => 'Facility', 'kind' => 'addon', 'restricted' => 'yes']);
    }

    // ── offer: způsob nabídky (#216 D4, D7) ──────────────────────────────────

    public function testOfferDefaultsToEnable(): void
    {
        $base = ['id' => 'facility.core', 'name' => 'Facility', 'kind' => 'addon'];

        $this->assertSame(AddonOffer::Enable, ModuleDefinition::fromArray($base)->offer);
        $this->assertSame(AddonOffer::Enable, ModuleDefinition::fromArray($base + ['offer' => 'enable'])->offer);
        $this->assertSame(AddonOffer::None, ModuleDefinition::fromArray($base + ['offer' => 'none'])->offer);
        // Modul bez druhu může ležet v dalším kořeni — kde pole smí být,
        // hlídá ModuleKindRules nad hlavním stromem.
        $this->assertSame(AddonOffer::None, ModuleDefinition::fromArray(['id' => 'custacme.reporting', 'name' => 'Reporting', 'offer' => 'none'])->offer);
    }

    /** D7: hodnota je rezervovaná pro doplněk na žádost. */
    public function testOfferRequestIsReserved(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Module 'facility.core': offer \"request\" is not supported yet (#216 D7)");
        ModuleDefinition::fromArray(['id' => 'facility.core', 'name' => 'Facility', 'kind' => 'addon', 'offer' => 'request']);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidOffers(): array
    {
        return ['jiný text' => ['always'], 'velká písmena' => ['None'], 'boolean' => [false], 'null' => [null], 'číslo' => [0]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidOffers')]
    public function testOtherOfferValueOrTypeThrows(mixed $offer): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Module 'facility.core': offer must be \"enable\" or \"none\"");
        ModuleDefinition::fromArray(['id' => 'facility.core', 'name' => 'Facility', 'kind' => 'addon', 'offer' => $offer]);
    }

    public function testOfferOnInstallModuleThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('an install module must not declare offer');
        ModuleDefinition::fromArray(['id' => 'install.facility', 'name' => 'Facility', 'offer' => 'none']);
    }

    // ── navSections / settingsSections: vlastní sekce modulu (#170 D13) ─────

    public function testSectionsDefaultToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'facility.core', 'name' => 'Facility']);

        $this->assertSame([], $def->navSections);
        $this->assertSame([], $def->settingsSections);
    }

    public function testValidSectionsPassWithNameVariants(): void
    {
        $def = ModuleDefinition::fromArray([
            'id' => 'facility.core', 'name' => 'Facility', 'kind' => 'addon',
            'navSections' => [
                ['id' => 'facility', 'name' => 'Facility', 'name:cs' => 'Správa budovy', 'name:en' => 'Facility', 'icon' => 'company', 'order' => 37],
                ['id' => 'facilityMeters', 'name' => 'Meters', 'order' => 38],
            ],
            'settingsSections' => [
                [
                    'id' => 'facility', 'name' => 'Facility', 'name:cs' => 'Správa budovy', 'icon' => 'company', 'order' => 16,
                    'subsections' => [
                        ['id' => 'facility.meters', 'name' => 'Meters', 'name:cs' => 'Měřiče', 'order' => 10],
                    ],
                ],
            ],
        ]);

        $this->assertSame(
            [
                ['id' => 'facility', 'name' => 'Facility', 'name:cs' => 'Správa budovy', 'name:en' => 'Facility', 'icon' => 'company', 'order' => 37],
                ['id' => 'facilityMeters', 'name' => 'Meters', 'order' => 38],
            ],
            $def->navSections,
        );
        $this->assertSame(
            [[
                'id' => 'facility', 'name' => 'Facility', 'name:cs' => 'Správa budovy', 'icon' => 'company', 'order' => 16,
                'subsections' => [
                    ['id' => 'facility.meters', 'name' => 'Meters', 'name:cs' => 'Měřiče', 'order' => 10],
                ],
            ]],
            $def->settingsSections,
        );
    }

    /** @param array<int|string, mixed>|string $sections */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSections')]
    public function testInvalidNavSectionsThrow(mixed $sections, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        ModuleDefinition::fromArray(['id' => 'facility.core', 'name' => 'Facility', 'navSections' => $sections]);
    }

    /** @param array<int|string, mixed>|string $sections */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSections')]
    public function testInvalidSettingsSectionsThrow(mixed $sections, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(str_replace('navSections', 'settingsSections', $message));
        ModuleDefinition::fromArray(['id' => 'facility.core', 'name' => 'Facility', 'settingsSections' => $sections]);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidSections(): array
    {
        $valid = ['id' => 'facility', 'name' => 'Facility', 'order' => 37];

        return [
            'není pole'          => ['facility', 'navSections must be a JSON array'],
            'objekt místo pole'  => [$valid, 'navSections must be a JSON array'],
            'položka není objekt' => [['facility'], 'navSections[0] must be an object'],
            'chybí id'           => [[['name' => 'Facility', 'order' => 37]], 'navSections[0].id is missing or invalid'],
            'id s podtržítkem'   => [[['id' => 'facility_core'] + $valid], 'navSections[0].id is missing or invalid'],
            'id s tečkou'        => [[['id' => 'facility.core'] + $valid], 'navSections[0].id is missing or invalid'],
            'id velkým písmenem' => [[['id' => 'Facility'] + $valid], 'navSections[0].id is missing or invalid'],
            'rezervované _top'   => [[['id' => '_top'] + $valid], 'navSections[0].id is missing or invalid'],
            'id číslo'           => [[['id' => 7] + $valid], 'navSections[0].id is missing or invalid'],
            'chybí name'         => [[['id' => 'facility', 'order' => 37]], "navSections[0] requires a non-empty 'name'"],
            'prázdné name'       => [[['name' => ''] + $valid], "navSections[0] requires a non-empty 'name'"],
            'name:cs není text'  => [[$valid + ['name:cs' => 5]], 'navSections[0].name:cs must be a non-empty string'],
            'chybí order'        => [[['id' => 'facility', 'name' => 'Facility']], 'navSections[0].order must be an integer'],
            'order jako text'    => [[['order' => '37'] + $valid], 'navSections[0].order must be an integer'],
            'icon není text'     => [[$valid + ['icon' => true]], 'navSections[0].icon must be a non-empty string'],
            'neznámý klíč'       => [[$valid + ['oder' => 1]], "navSections[0] has unknown key 'oder'"],
            'druhá položka'      => [[$valid, ['id' => 'other']], "navSections[1] requires a non-empty 'name'"],
            'stejné id dvakrát'  => [[$valid, $valid], "navSections has duplicate id 'facility'"],
        ];
    }

    public function testNavSectionsDoNotTakeSubsections(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("navSections[0] has unknown key 'subsections'");
        ModuleDefinition::fromArray(['id' => 'facility.core', 'name' => 'Facility', 'navSections' => [
            ['id' => 'facility', 'name' => 'Facility', 'order' => 37, 'subsections' => []],
        ]]);
    }

    /** @param array<int|string, mixed>|string $subsections */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSubsections')]
    public function testInvalidSettingsSubsectionsThrow(mixed $subsections, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        ModuleDefinition::fromArray(['id' => 'facility.core', 'name' => 'Facility', 'settingsSections' => [
            ['id' => 'facility', 'name' => 'Facility', 'order' => 16, 'subsections' => $subsections],
        ]]);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidSubsections(): array
    {
        $valid = ['id' => 'facility.meters', 'name' => 'Meters', 'order' => 10];

        return [
            'není pole'           => ['meters', 'settingsSections[0].subsections must be a JSON array'],
            'bez prefixu sekce'   => [[['id' => 'meters'] + $valid], 'settingsSections[0].subsections[0].id is missing or invalid'],
            'prefix cizí sekce'   => [[['id' => 'other.meters'] + $valid], 'settingsSections[0].subsections[0].id is missing or invalid'],
            'chybí name'          => [[['id' => 'facility.meters', 'order' => 10]], "settingsSections[0].subsections[0] requires a non-empty 'name'"],
            'chybí order'         => [[['id' => 'facility.meters', 'name' => 'Meters']], 'settingsSections[0].subsections[0].order must be an integer'],
            'ikona u podsekce'    => [[$valid + ['icon' => 'gauge']], "settingsSections[0].subsections[0] has unknown key 'icon'"],
            'stejné id dvakrát'   => [[$valid, $valid], "settingsSections[0].subsections has duplicate id 'facility.meters'"],
        ];
    }

    // ── serverConfig (#172 D7, D10) ─────────────────────────────────────────

    public function testServerConfigDefaultsToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'economy.exchangeRates', 'name' => 'Rates']);

        $this->assertSame([], $def->serverConfig);
    }

    public function testServerConfigSectionsAreParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id' => 'core.mail',
            'name' => 'Mail',
            'serverConfig' => [
                ['key' => 'ai.analysis', 'class' => '\\Shipard\\Module\\Core\\Mail\\Analysis\\MailAnalysisServerConfig'],
                ['class' => 'Shipard\\Module\\Core\\Mail\\Other', 'key' => 'mailRouter2'],
            ],
        ]);

        $this->assertSame([
            ['key' => 'ai.analysis', 'class' => 'Shipard\\Module\\Core\\Mail\\Analysis\\MailAnalysisServerConfig'],
            ['key' => 'mailRouter2', 'class' => 'Shipard\\Module\\Core\\Mail\\Other'],
        ], $def->serverConfig, 'úvodní zpětné lomítko se odřízne, pořadí klíčů položky je pevné');
    }

    /** @param mixed $serverConfig */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidServerConfig')]
    public function testInvalidServerConfigThrows(mixed $serverConfig, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Module 'core.mail': " . $message);
        ModuleDefinition::fromArray(['id' => 'core.mail', 'name' => 'Mail', 'serverConfig' => $serverConfig]);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidServerConfig(): array
    {
        $valid = ['key' => 'ai.analysis', 'class' => 'A\\B'];
        $keyMessage = 'serverConfig[0].key must be a path of segments [a-z][a-zA-Z0-9]* separated by dots';
        return [
            'objekt místo pole'     => [$valid, 'serverConfig must be a JSON array'],
            'řetězec místo pole'    => ['ai.analysis', 'serverConfig must be a JSON array'],
            'řetězec místo položky' => [['ai.analysis'], 'serverConfig[0] must be an object'],
            'pole místo položky'    => [[['ai.analysis', 'A\\B']], 'serverConfig[0] must be an object'],
            'neznámý klíč'          => [[$valid + ['clas' => 'A\\B']], "serverConfig[0] has unknown key 'clas'"],
            'bez klíče'             => [[['class' => 'A\\B']], $keyMessage],
            'klíč číslem'           => [[['key' => 5, 'class' => 'A\\B']], $keyMessage],
            'prázdný klíč'          => [[['key' => '', 'class' => 'A\\B']], $keyMessage],
            'velké první písmeno'   => [[['key' => 'Ai.analysis', 'class' => 'A\\B']], $keyMessage],
            'prázdný segment'       => [[['key' => 'ai..analysis', 'class' => 'A\\B']], $keyMessage],
            'tečka na konci'        => [[['key' => 'ai.', 'class' => 'A\\B']], $keyMessage],
            'podtržítko'            => [[['key' => 'ai.max_concurrent', 'class' => 'A\\B']], $keyMessage],
            'segment od číslice'    => [[['key' => 'ai.2fast', 'class' => 'A\\B']], $keyMessage],
            'druhá položka'         => [[$valid, ['key' => 'x y', 'class' => 'A\\B']], 'serverConfig[1].key must be a path'],
            'bez třídy'             => [[['key' => 'ai.analysis']], 'serverConfig[0].class must be a non-empty class name'],
            'prázdná třída'         => [[['key' => 'ai.analysis', 'class' => '\\']], 'serverConfig[0].class must be a non-empty class name'],
            'třída číslem'          => [[['key' => 'ai.analysis', 'class' => 7]], 'serverConfig[0].class must be a non-empty class name'],
        ];
    }

    // ── detailExtensions / formTabs / rowDecorators (#172 D16–D19), attachmentGroups (#202 U7) ──

    public function testUiExtensionsDefaultToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'economy.vat', 'name' => 'VAT']);

        $this->assertSame([], $def->detailExtensions);
        $this->assertSame([], $def->formTabs);
        $this->assertSame([], $def->rowDecorators);
        $this->assertSame([], $def->attachmentGroups);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('uiExtensionKeys')]
    public function testUiExtensionsAreParsed(string $key): void
    {
        $def = ModuleDefinition::fromArray([
            'id' => 'economy.salesRegistration',
            'name' => 'Sales',
            $key => [
                ['table' => 'docs_core_heads', 'class' => '\\Shipard\\Module\\Economy\\SalesRegistration\\First'],
                ['order' => 100, 'class' => 'Shipard\\Module\\Economy\\SalesRegistration\\Second', 'table' => 'docs_core_rows'],
            ],
        ]);

        $this->assertSame([
            ['table' => 'docs_core_heads', 'class' => 'Shipard\\Module\\Economy\\SalesRegistration\\First', 'order' => 500],
            ['table' => 'docs_core_rows', 'class' => 'Shipard\\Module\\Economy\\SalesRegistration\\Second', 'order' => 100],
        ], $def->{$key}, 'úvodní zpětné lomítko se odřízne, výchozí order je 500, pořadí klíčů položky je pevné');
    }

    /** @return array<string, array{string}> */
    public static function uiExtensionKeys(): array
    {
        return [
            'detailExtensions' => ['detailExtensions'],
            'formTabs' => ['formTabs'],
            'rowDecorators' => ['rowDecorators'],
            'attachmentGroups' => ['attachmentGroups'],
        ];
    }

    /** @param mixed $value */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidUiExtensions')]
    public function testInvalidUiExtensionThrows(string $key, mixed $value, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Module 'economy.vat': " . $key . $message);
        ModuleDefinition::fromArray(['id' => 'economy.vat', 'name' => 'VAT', $key => $value]);
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function invalidUiExtensions(): array
    {
        $valid = ['table' => 'docs_core_heads', 'class' => 'A\\B'];

        $cases = [];
        foreach (['detailExtensions', 'formTabs', 'rowDecorators', 'attachmentGroups'] as $key) {
            $cases += [
                "{$key}: objekt místo pole"     => [$key, $valid, ' must be a JSON array'],
                "{$key}: řetězec místo položky" => [$key, ['A\\B'], '[0] must be an object'],
                "{$key}: pole místo položky"    => [$key, [['docs_core_heads', 'A\\B']], '[0] must be an object'],
                "{$key}: neznámý klíč"          => [$key, [$valid + ['clas' => 'A\\B']], "[0] has unknown key 'clas'"],
                "{$key}: bez tabulky"           => [$key, [['class' => 'A\\B']], '[0].table must be a table name'],
                "{$key}: tabulka s tečkou"      => [$key, [['table' => 'docs.core', 'class' => 'A\\B']], '[0].table must be a table name'],
                "{$key}: tabulka číslem"        => [$key, [['table' => 7, 'class' => 'A\\B']], '[0].table must be a table name'],
                "{$key}: bez třídy"             => [$key, [$valid, ['table' => 'docs_core_heads']], '[1].class must be a non-empty class name'],
                "{$key}: prázdná třída"         => [$key, [['table' => 'docs_core_heads', 'class' => '\\']], '[0].class must be a non-empty class name'],
                "{$key}: order řetězcem"        => [$key, [$valid + ['order' => '500']], '[0].order must be an integer'],
                "{$key}: order desetinné"       => [$key, [$valid + ['order' => 1.5]], '[0].order must be an integer'],
            ];
        }
        return $cases;
    }

    // ── recordActions (#172 D12) ────────────────────────────────────────────

    public function testRecordActionsDefaultToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'economy.vat', 'name' => 'VAT']);

        $this->assertSame([], $def->recordActions);
    }

    public function testRecordActionsAreParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id' => 'economy.salesRegistration',
            'name' => 'Sales',
            'recordActions' => [
                ['id' => 'uploadCertificate', 'table' => 'docs_core_heads', 'class' => '\\Shipard\\Module\\Economy\\SalesRegistration\\Upload'],
                ['order' => 100, 'admin' => true, 'class' => 'Shipard\\Module\\Economy\\SalesRegistration\\Check', 'table' => 'docs_core_rows', 'id' => 'check'],
            ],
        ]);

        $this->assertSame([
            ['id' => 'uploadCertificate', 'table' => 'docs_core_heads', 'class' => 'Shipard\\Module\\Economy\\SalesRegistration\\Upload', 'admin' => false, 'order' => 500],
            ['id' => 'check', 'table' => 'docs_core_rows', 'class' => 'Shipard\\Module\\Economy\\SalesRegistration\\Check', 'admin' => true, 'order' => 100],
        ], $def->recordActions, 'výchozí admin je false a order 500, pořadí klíčů položky je pevné');
    }

    /** @param mixed $value */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRecordActions')]
    public function testInvalidRecordActionThrows(mixed $value, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Module 'economy.vat': recordActions" . $message);
        ModuleDefinition::fromArray(['id' => 'economy.vat', 'name' => 'VAT', 'recordActions' => $value]);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidRecordActions(): array
    {
        $valid = ['id' => 'run', 'table' => 'docs_core_heads', 'class' => 'A\\B'];

        return [
            'objekt místo pole'    => [$valid, ' must be a JSON array'],
            'řetězec místo položky' => [['A\\B'], '[0] must be an object'],
            'neznámý klíč'         => [[$valid + ['label' => 'Run']], "[0] has unknown key 'label'"],
            'bez id'               => [[['table' => 'docs_core_heads', 'class' => 'A\\B']], '[0].id must match [a-z][a-zA-Z0-9]*'],
            'id s tečkou'          => [[['id' => 'sales.run'] + $valid], '[0].id must match [a-z][a-zA-Z0-9]*'],
            'id velkým písmenem'   => [[['id' => 'Run'] + $valid], '[0].id must match [a-z][a-zA-Z0-9]*'],
            'id s podtržítkem'     => [[['id' => 'run_now'] + $valid], '[0].id must match [a-z][a-zA-Z0-9]*'],
            'bez tabulky'          => [[['id' => 'run', 'class' => 'A\\B']], '[0].table must be a table name'],
            'bez třídy'            => [[$valid, ['id' => 'other', 'table' => 'docs_core_heads']], '[1].class must be a non-empty class name'],
            'admin řetězcem'       => [[$valid + ['admin' => 'true']], '[0].admin must be a boolean'],
            'admin číslem'         => [[$valid + ['admin' => 1]], '[0].admin must be a boolean'],
            'order řetězcem'       => [[$valid + ['order' => '500']], '[0].order must be an integer'],
        ];
    }

    public function testUiExtensionsDoNotAcceptActionKeys(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("detailExtensions[0] has unknown key 'id'");
        ModuleDefinition::fromArray([
            'id' => 'economy.vat',
            'name' => 'VAT',
            'detailExtensions' => [['id' => 'run', 'table' => 'docs_core_heads', 'class' => 'A\\B']],
        ]);
    }

    // ── commands / serverCommands / cronJobs (#172 D2, D6) ──────────────────

    public function testCommandsAndCronJobsDefaultToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'economy.vat', 'name' => 'VAT']);

        $this->assertSame([], $def->commands);
        $this->assertSame([], $def->serverCommands);
        $this->assertSame([], $def->cronJobs);
    }

    public function testCommandsAreParsedAsClassNames(): void
    {
        $def = ModuleDefinition::fromArray([
            'id' => 'economy.vat',
            'name' => 'VAT',
            'commands' => ['Shipard\\Module\\Economy\\Vat\\Command\\VatPeriodsEnsureCommand', '\\Shipard\\Module\\Economy\\Vat\\Command\\Other'],
            'serverCommands' => ['Shipard\\Module\\Economy\\Vat\\Command\\ServerThing'],
        ]);

        $this->assertSame(
            ['Shipard\\Module\\Economy\\Vat\\Command\\VatPeriodsEnsureCommand', 'Shipard\\Module\\Economy\\Vat\\Command\\Other'],
            $def->commands,
            'úvodní zpětné lomítko se odřízne',
        );
        $this->assertSame(['Shipard\\Module\\Economy\\Vat\\Command\\ServerThing'], $def->serverCommands);
    }

    /** @param mixed $value */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCommandLists')]
    public function testInvalidCommandListThrows(string $key, mixed $value, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Module 'economy.vat': " . $message);
        ModuleDefinition::fromArray(['id' => 'economy.vat', 'name' => 'VAT', $key => $value]);
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function invalidCommandLists(): array
    {
        return [
            'řetězec místo pole' => ['commands', 'A\\B', 'commands must be a JSON array of class names'],
            'objekt místo pole'  => ['serverCommands', ['a' => 'A\\B'], 'serverCommands must be a JSON array of class names'],
            'prázdné jméno'      => ['commands', [''], 'commands[0] must be a non-empty class name'],
            'číslo'              => ['commands', ['A\\B', 5], 'commands[1] must be a non-empty class name'],
            'dvakrát'            => ['serverCommands', ['A\\B', '\\A\\B'], "serverCommands lists 'A\\B' twice"],
        ];
    }

    public function testCronJobGetsDefaultOrderAndStates(): void
    {
        $def = ModuleDefinition::fromArray([
            'id' => 'economy.vat',
            'name' => 'VAT',
            'cronJobs' => [
                ['command' => 'vat-periods-ensure', 'slot' => 'daily'],
                ['command' => ' mail-preprocess --sweep ', 'slot' => 'minute', 'order' => 900, 'states' => ['active', 'read_only', 'active']],
            ],
        ]);

        $this->assertSame([
            ['command' => 'vat-periods-ensure', 'slot' => 'daily', 'order' => 500, 'states' => ['active']],
            ['command' => 'mail-preprocess --sweep', 'slot' => 'minute', 'order' => 900, 'states' => ['active', 'read_only']],
        ], $def->cronJobs);
    }

    /** @param mixed $cronJobs */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCronJobs')]
    public function testInvalidCronJobThrows(mixed $cronJobs, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Module 'economy.vat': " . $message);
        ModuleDefinition::fromArray(['id' => 'economy.vat', 'name' => 'VAT', 'cronJobs' => $cronJobs]);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidCronJobs(): array
    {
        $valid = ['command' => 'vat-periods-ensure', 'slot' => 'daily'];

        return [
            'objekt místo pole'   => [$valid, 'cronJobs must be a JSON array'],
            'řetězec místo úlohy' => [['vat-periods-ensure'], 'cronJobs[0] must be an object'],
            'pole místo úlohy'    => [[['vat-periods-ensure', 'daily']], 'cronJobs[0] must be an object'],
            'neznámý klíč'        => [[$valid + ['stats' => ['active']]], "cronJobs[0] has unknown key 'stats'"],
            'bez příkazu'         => [[['slot' => 'daily']], 'cronJobs[0].command must be a non-empty string'],
            'prázdný příkaz'      => [[['command' => '  ', 'slot' => 'daily']], 'cronJobs[0].command must be a non-empty string'],
            'bez slotu'           => [[['command' => 'vat-periods-ensure']], 'cronJobs[0].slot is missing or unknown'],
            'neznámý slot'        => [[$valid, ['command' => 'x', 'slot' => 'hourly']], 'cronJobs[1].slot is missing or unknown'],
            'order řetězcem'      => [[$valid + ['order' => '500']], 'cronJobs[0].order must be an integer'],
            'order desetinné'     => [[$valid + ['order' => 1.5]], 'cronJobs[0].order must be an integer'],
            'states řetězcem'     => [[$valid + ['states' => 'active']], 'cronJobs[0].states must be a non-empty JSON array'],
            'states prázdné'      => [[$valid + ['states' => []]], 'cronJobs[0].states must be a non-empty JSON array'],
            'neznámý stav'        => [[$valid + ['states' => ['active', 'readonly']]], 'cronJobs[0].states has an unknown state'],
        ];
    }

    // ── provisioners (#174 D28) ─────────────────────────────────────────────

    public function testProvisionersDefaultToEmpty(): void
    {
        $def = ModuleDefinition::fromArray(['id' => 'economy.vat', 'name' => 'VAT']);

        $this->assertSame([], $def->provisioners);
    }

    public function testProvisionersAreParsed(): void
    {
        $def = ModuleDefinition::fromArray([
            'id' => 'facility.buildings',
            'name' => 'Buildings',
            'provisioners' => [
                ['class' => '\\Shipard\\Module\\Facility\\Buildings\\KindsProvisioner'],
                ['order' => 10, 'class' => 'Shipard\\Module\\Facility\\Buildings\\OtherProvisioner'],
            ],
        ]);

        $this->assertSame([
            ['class' => 'Shipard\\Module\\Facility\\Buildings\\KindsProvisioner', 'order' => 500],
            ['class' => 'Shipard\\Module\\Facility\\Buildings\\OtherProvisioner', 'order' => 10],
        ], $def->provisioners, 'výchozí order je 500, úvodní lomítko třídy se zahodí, pořadí deklarace zůstává');
    }

    /** @param mixed $value */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidProvisioners')]
    public function testInvalidProvisionerThrows(mixed $value, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Module 'economy.vat': provisioners" . $message);
        ModuleDefinition::fromArray(['id' => 'economy.vat', 'name' => 'VAT', 'provisioners' => $value]);
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidProvisioners(): array
    {
        $valid = ['class' => 'Shipard\\Module\\Economy\\Vat\\SeedProvisioner'];

        return [
            'objekt místo pole'    => [$valid, ' must be a JSON array'],
            'řetězec místo položky' => [[$valid['class']], '[0] must be an object'],
            'pole místo položky'   => [[[$valid['class']]], '[0] must be an object'],
            'neznámý klíč'         => [[$valid + ['skip' => true]], "[0] has unknown key 'skip'"],
            'bez třídy'            => [[['order' => 10]], '[0].class must be a non-empty class name'],
            'prázdná třída'        => [[['class' => '\\']], '[0].class must be a non-empty class name'],
            'order řetězcem'       => [[$valid + ['order' => '10']], '[0].order must be an integer'],
            'třída dvakrát'        => [[$valid, ['class' => '\\' . $valid['class']]], " lists 'Shipard\\Module\\Economy\\Vat\\SeedProvisioner' twice"],
        ];
    }
}
