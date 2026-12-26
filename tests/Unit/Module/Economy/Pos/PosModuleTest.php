<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\ColumnDefinition;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\AddonOffer;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleKind;
use Shipard\Core\Module\ModuleKindRules;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Economy\Pos\Command\PosSalesPruneCommand;
use Shipard\Module\Economy\Pos\Device\DeviceRegisterFormTab;
use Shipard\Module\Economy\Pos\Device\DeviceRegisterHandler;
use Shipard\Module\Economy\Pos\PosApi;
use Shipard\Module\Economy\Pos\RegisterCodeGenerator;
use Shipard\Module\Economy\Pos\RegisterCodeProvisioner;
use Shipard\Module\Economy\Pos\RegisterDocument;
use Shipard\Module\Economy\Pos\Sale\Payables;
use Shipard\Module\Economy\Pos\Sale\SaleDocumentBuilder;
use Shipard\Module\Economy\Pos\Sale\SaleState;

/**
 * Deklarace doplňku economy.pos nad skutečnými soubory (#222 D1, U1, U2,
 * U7, U8, U12): doplněk mimo install.base spravovaný jen z konzole,
 * tabulky s unikátními tableId, skupiny a tlačítka mimo navigaci, výchozí
 * hodnoty sloupců proti svým číselníkům a pravidlo „jádro o doplňku neví“.
 * Prodejní obrazovka (U13, U18): miniaplikace `pos`, tabulka prodejů psaná
 * jen službou a denní úklid.
 */
class PosModuleTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../../..';
    private const MODULES = self::ROOT . '/modules';
    private const MODULE = self::MODULES . '/economy/pos';

    /** @return array<string, mixed> */
    private static function module(): array
    {
        return JsoncParser::parseFile(self::MODULE . '/module.jsonc');
    }

    /** @return array<string, mixed> */
    private static function table(string $name): array
    {
        return JsoncParser::parseFile(self::MODULE . '/tables/' . $name . '.jsonc');
    }

    /** @return array<string, ColumnDefinition> */
    private static function columns(string $table): array
    {
        $columns = [];
        foreach (TableDefinition::fromArray(self::table($table))->columns as $column) {
            $columns[$column->id] = $column;
        }
        return $columns;
    }

    public function testModuleIsAnAddonOfferedOnTheAddonsPage(): void
    {
        $module = ModuleDefinition::fromArray(self::module());

        $this->assertSame('economy.pos', $module->id);
        $this->assertSame(ModuleKind::Addon, $module->kind);
        $this->assertSame(AddonOffer::Enable, $module->offer, 'kasa se nabízí na stránce Doplňky');
        $this->assertArrayNotHasKey('offer', self::module(), 'výchozí nabídka — pole se nepíše');
        $this->assertSame([], self::module()['disableChecks'] ?? [], 'hotové prodejky na doplňku nezávisí');
        $this->assertSame(
            ['core.system', 'core.exchange', 'core.devices', 'economy.codebooks', 'economy.items', 'docs.cashRegister'],
            $module->dependencies,
        );

        $ids = [];
        foreach ($module->tables as $table) {
            $ids[$table] = TableDefinition::fromArray(self::table($table))->tableId;
        }
        $this->assertSame(
            ['economy_pos_registers' => 501, 'economy_pos_groups' => 502, 'economy_pos_buttons' => 503, 'economy_pos_sales' => 504],
            $ids,
        );
    }

    public function testSaleScreenIsAMiniAppWithItsOwnOperations(): void
    {
        $apps = self::module()['miniApps'];
        $this->assertCount(1, $apps);
        $this->assertSame('pos', $apps[0]['id']);
        $this->assertSame('pos', $apps[0]['component']);
        $this->assertSame(PosApi::class, $apps[0]['api']);
        $this->assertSame('sales', $apps[0]['navSection'], 'v navigaci v sekci Prodej');
        $this->assertArrayNotHasKey('adminOnly', $apps[0], 'prodává obsluha, ne jen správce');

        // Co zapisuje, je POST — zdroj dat jen ke čtení to odmítne před třídou.
        $this->assertSame(
            ['registers' => 'GET', 'open' => 'GET', 'save' => 'POST', 'cancel' => 'POST', 'pay' => 'POST', 'search' => 'GET', 'sales' => 'GET'],
            (new PosApi())->operations(),
        );
    }

    public function testSaleScreenComponentIsInTheFrontendRegistry(): void
    {
        $key = self::module()['miniApps'][0]['component'];
        $registry = (string) file_get_contents(self::ROOT . '/frontend/src/miniApps/index.js');

        $this->assertMatchesRegularExpression(
            '/^\s*' . preg_quote($key, '/') . ':\s*\(\)\s*=>\s*import\(\'\.\/' . preg_quote($key, '/') . '\/[A-Za-z]+\.svelte\'\)/m',
            $registry,
            "komponenta '{$key}' musí mít řádek v registru frontendu",
        );
    }

    /**
     * Paleta barev tlačítka (#222 D3): každý klíč číselníku má ve stylech
     * tokeny podkladu a textu pro světlý i tmavý vzhled, hlídanou dvojici
     * kontrastu a třídu dlaždice — a nic z toho nemá klíč navíc.
     */
    public function testEveryButtonColorHasTileTokensInBothThemes(): void
    {
        $keys = array_keys(JsoncParser::parseFile(self::MODULE . '/config/buttonColors.jsonc'));
        $this->assertNotSame([], $keys);

        $css = (string) file_get_contents(self::ROOT . '/frontend/src/styles/variables.css');
        $dark = strpos($css, '[data-theme="dark"]');
        $this->assertNotFalse($dark);
        $themes = ['světlý' => substr($css, 0, $dark), 'tmavý' => substr($css, $dark)];
        foreach ($themes as $theme => $block) {
            preg_match_all('/--shpd-color-tile-([a-z]+)-(bg|text)\s*:/', $block, $m, PREG_SET_ORDER);
            $found = [];
            foreach ($m as [, $key, $part]) {
                $found[$key][] = $part;
            }
            $this->assertSame($keys, array_keys($found), "klíče tokenů dlaždic, vzhled {$theme}");
            foreach ($found as $key => $parts) {
                $this->assertSame(['bg', 'text'], $parts, "tokeny dlaždice '{$key}', vzhled {$theme}");
            }
        }

        $contrast = (string) file_get_contents(self::ROOT . '/scripts/check-contrast.py');
        $this->assertSame(1, preg_match('/^TILES = \(([^)]*)\)/m', $contrast, $tiles));
        preg_match_all('/"([a-z]+)"/', $tiles[1], $guarded);
        $this->assertSame($keys, $guarded[1], 'dvojice dlaždic v kontrole kontrastu');

        $palette = (string) file_get_contents(self::ROOT . '/frontend/src/miniApps/pos/tileColors.js');
        $this->assertSame(1, preg_match('/TILE_COLORS = \[([^\]]*)\]/', $palette, $list));
        preg_match_all("/'([a-z]+)'/", $list[1], $known);
        $this->assertSame($keys, $known[1], 'klíče, které obrazovka umí vykreslit');

        $tiles = (string) file_get_contents(self::ROOT . '/frontend/src/miniApps/pos/PosTiles.svelte');
        foreach ($keys as $key) {
            $this->assertStringContainsString(
                ".shpd-pos-tile--{$key} { background-color: var(--shpd-color-tile-{$key}-bg); color: var(--shpd-color-tile-{$key}-text); }",
                $tiles,
            );
        }
        $this->assertSame(count($keys), preg_match_all('/^\s*\.shpd-pos-tile--[a-z]+ \{/m', $tiles));
    }

    public function testSalesTableIsWrittenOnlyByItsService(): void
    {
        $table = self::table('economy_pos_sales');
        $this->assertTrue($table['systemManaged']);
        $this->assertTrue($table['adminOnly']);
        $this->assertTrue($table['hideFromNavigation']);

        $columns = self::columns('economy_pos_sales');
        foreach ($columns as $id => $column) {
            if ($id !== 'id') {
                $this->assertTrue($column->system, "sloupec {$id} nesmí jít přepsat obecným CRUD");
            }
        }
        $this->assertSame('utf8mb4_bin', self::table('economy_pos_sales')['columns'][1]['collation']);
        $this->assertSame(SaleState::CFG_ITEM, $columns['state']->cfgItem);
        $this->assertSame(
            [SaleState::OPEN, SaleState::DONE],
            array_keys(JsoncParser::parseFile(self::MODULE . '/config/saleStates.jsonc')),
        );

        $unique = array_values(array_filter(
            $table['indexes'],
            static fn (array $index): bool => ($index['type'] ?? '') === 'unique',
        ));
        $this->assertSame([['column' => 'sale_uuid']], $unique[0]['columns'], 'souběžné první uložení hlídá unikátní UUID');

        // Prodej odkazuje na kasu a položky — reset ho zahodí s nimi.
        $this->assertNotContains('economy_pos_sales', self::module()['keepOnReset'] ?? []);
    }

    public function testFinishedSaleKeepsWhatThePaymentCreated(): void
    {
        $columns = self::columns('economy_pos_sales');

        // Prodejka, úhrada, zaplacená částka a čas — prázdné, dokud prodej není dokončený.
        foreach (['doc', 'payment_method', 'paid_amount', 'completed_at'] as $id) {
            $this->assertTrue($columns[$id]->nullable, $id);
        }
        $this->assertSame('docs_core_heads', $columns['doc']->reference);
        $this->assertSame('economy.pos.paymentMethods', $columns['payment_method']->cfgItem);
        $this->assertSame(
            array_keys(Payables::METHOD_CODES),
            array_keys(JsoncParser::parseFile(self::MODULE . '/config/paymentMethods.jsonc')),
            'číselník způsobů úhrady odpovídá konstantám',
        );
        // Přijatá hotovost se neukládá nikam (D10).
        $this->assertSame([], preg_grep('/received|tendered|change/', array_keys($columns)));

        $done = array_values(array_filter(
            self::table('economy_pos_sales')['indexes'],
            static fn (array $index): bool => $index['id'] === 'idx_register_done',
        ));
        $this->assertSame(['register', 'state', 'completed_at'], array_column($done[0]['columns'], 'column'), 'dnešní prodeje kasy');
    }

    public function testReceiptFromTheRegisterHasItsOwnSourceKind(): void
    {
        // Druh původu je v číselníku dokladů — jádro o doplňku neví, klíč je obecný.
        $kinds = JsoncParser::parseFile(dirname(self::MODULE, 3) . '/modules/docs/core/config/sourceKinds.jsonc');
        $this->assertSame('Prodej na kase', $kinds[SaleDocumentBuilder::SOURCE_KIND]['name:cs'] ?? null);
    }

    public function testAbandonedSalesArePrunedDailyInActiveDataSourcesOnly(): void
    {
        $module = self::module();
        $this->assertSame([PosSalesPruneCommand::class], $module['commands']);
        $this->assertSame([['command' => 'pos-sales-prune', 'slot' => 'daily']], $module['cronJobs']);
        $this->assertSame('pos-sales-prune', (new PosSalesPruneCommand())->getName());
    }

    public function testTableIdsAreUniqueAcrossAllModules(): void
    {
        $seen = [];
        foreach (glob(self::MODULES . '/*/*/tables/*.jsonc') as $file) {
            $id = (int) (JsoncParser::parseFile($file)['tableId'] ?? 0);
            $this->assertArrayNotHasKey($id, $seen, "tableId {$id}: {$file} i " . ($seen[$id] ?? ''));
            $seen[$id] = $file;
        }
    }

    public function testRegisterOfADeviceIsAnExtensionWithItsTabAndCheck(): void
    {
        $module = self::module();
        $extension = JsoncParser::parseFile(self::MODULE . '/extensions/core_devices_devices.jsonc');

        $this->assertSame(['core_devices_devices'], $module['extensions']);
        $this->assertSame('core_devices_devices', $extension['table']);
        $this->assertSame(['pos_register'], array_column($extension['columns'], 'id'));
        $this->assertSame('economy_pos_registers', $extension['columns'][0]['reference']);
        $this->assertTrue($extension['columns'][0]['nullable'], 'zařízení bez kasy je běžný stav');
        $this->assertArrayNotHasKey('system', $extension['columns'][0], 'sloupec edituje záložka formuláře');

        $this->assertSame(
            [['table' => 'core_devices_devices', 'class' => DeviceRegisterFormTab::class]],
            $module['formTabs'],
        );
        $this->assertSame(
            [['table' => 'core_devices_devices', 'class' => DeviceRegisterHandler::class, 'events' => ['beforeSave']]],
            $module['documentEventHandlers'],
        );

        // Zařízení přežívají reset zdroje dat, kasy ne — sloupec proto smí
        // ukazovat do prázdna a čtení s tím počítá (DeviceSettingsTest).
        $devices = JsoncParser::parseFile(self::MODULES . '/core/devices/module.jsonc');
        $this->assertContains('core_devices_devices', $devices['keepOnReset']);
        $this->assertArrayNotHasKey('keepOnReset', $module);
    }

    public function testBaseInstallationDoesNotPullTheAddon(): void
    {
        $all = ModuleLoader::loadAllModules(new ModulePathResolver([self::MODULES]));
        $this->assertSame([], ModuleKindRules::violations($all));

        $errors = [];
        $ids = array_map(
            static fn (ModuleDefinition $m): string => $m->id,
            ModuleResolver::resolve($all, ['install.base'], $errors),
        );
        $this->assertSame([], $errors);
        $this->assertNotEmpty($ids);
        $this->assertNotContains('economy.pos', $ids);

        // Zapnutý doplněk přinese jen sebe — závislosti už install.base má,
        // takže ho zdroj dat bez dalšího modulu jádra zapnout smí (#216).
        $withAddon = array_map(
            static fn (ModuleDefinition $m): string => $m->id,
            ModuleResolver::resolve($all, ['install.base', 'economy.pos'], $errors),
        );
        $this->assertSame([], $errors);
        $this->assertSame(['economy.pos'], array_values(array_diff($withAddon, $ids)));
    }

    public function testCoreDoesNotNameTheAddon(): void
    {
        $roots = [self::ROOT . '/src', self::ROOT . '/frontend/src', self::ROOT . '/bin', self::ROOT . '/public/index.php'];
        foreach (glob(self::MODULES . '/*/*', GLOB_ONLYDIR) as $moduleDir) {
            if (realpath($moduleDir) !== realpath(self::MODULE)) {
                $roots[] = $moduleDir;
            }
        }

        $offenders = [];
        foreach ($roots as $root) {
            $files = is_file($root)
                ? [new \SplFileInfo($root)]
                : new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'js', 'svelte', 'jsonc', 'json', 'twig', ''], true)) {
                    continue;
                }
                $content = (string) file_get_contents($file->getPathname());
                // `economy.posting…` a podobná delší slova doplněk nejmenují.
                if (preg_match('/economy[._]pos(?![a-zA-Z])|Economy\\\\+Pos(?![a-zA-Z])/', $content) === 1) {
                    $offenders[] = substr((string) realpath($file->getPathname()), strlen((string) realpath(self::ROOT)) + 1);
                }
            }
        }
        $this->assertSame([], $offenders);
    }

    public function testOwnSettingsSectionListsRegistersOnly(): void
    {
        $module = self::module();
        $settings = array_column(
            JsoncParser::parseFile(self::MODULES . '/install/base/config/settingsSections.jsonc')['sections'],
            'order',
            'id',
        );

        $this->assertSame(['pos'], array_column($module['settingsSections'], 'id'));
        $this->assertArrayNotHasKey('pos', $settings, 'sekci přidává doplněk, ne instalační modul');
        $this->assertNotContains($module['settingsSections'][0]['order'], $settings, 'pořadí sekce se s jinou nekryje');

        // Skupiny a tlačítka samostatný seznam nemají (U2).
        $this->assertCount(1, $module['settingsItems']);
        $this->assertSame('pos', $module['settingsItems'][0]['section']);
        $this->assertArrayNotHasKey('hideFromNavigation', self::table('economy_pos_registers'));
        $this->assertTrue(self::table('economy_pos_groups')['hideFromNavigation']);
        $this->assertTrue(self::table('economy_pos_buttons')['hideFromNavigation']);
    }

    public function testRegisterHasCodebookStatesAndCodeAsNaturalKey(): void
    {
        $table = TableDefinition::fromArray(self::table('economy_pos_registers'));

        $this->assertSame('core.system.docStatesArchive', $table->docStates?->cfgItem);
        $this->assertTrue($table->stateTransitionsRunDocumentHooks, 'přechod do V pořádku musí projít kontrolou terminálu (U4)');
        // Přirozený klíč kasy je kód (#224 U1) — obsluha ji dál rozlišuje názvem (U12).
        $this->assertSame('code', $table->exchangeKey);

        $columns = self::columns('economy_pos_registers');
        $this->assertSame('varchar', $columns['code']->type);
        $this->assertSame(RegisterCodeGenerator::MAX_LENGTH, $columns['code']->length);
        $this->assertTrue($columns['code']->nullable, 'kasy z doby před sloupcem kód dostanou až při ds-upgrade');
        $unique = array_values(array_filter(
            self::table('economy_pos_registers')['indexes'],
            static fn (array $index): bool => ($index['type'] ?? '') === 'unique'
                && array_column($index['columns'], 'column') === ['code'],
        ));
        $this->assertCount(1, $unique, 'kód kasy drží unikátní index');
        // Kód doplňuje provisioner modulu, ne ds-upgrade jádra.
        $this->assertContains(
            RegisterCodeProvisioner::class,
            array_column(self::module()['provisioners'] ?? [], 'class'),
        );
        $this->assertSame('economy_codebooks_cash_desks', $columns['cash_desk']->reference);
        $this->assertFalse($columns['cash_desk']->nullable);
        $this->assertSame(
            ['pay_cash' => 1, 'pay_card' => 0, 'show_payment_buttons' => 1, 'allow_item_search' => 1, 'allow_price_change' => 0],
            array_map(
                static fn (string $id): int => (int) $columns[$id]->default,
                array_combine(
                    ['pay_cash', 'pay_card', 'show_payment_buttons', 'allow_item_search', 'allow_price_change'],
                    ['pay_cash', 'pay_card', 'show_payment_buttons', 'allow_item_search', 'allow_price_change'],
                ),
            ),
        );
        $this->assertSame('onRequest', $columns['receipt_print']->default);
        // Šířka účtenky v prohlížeči (U49): výchozí 80 mm.
        $this->assertSame('enumInt', $columns['receipt_width']->type);
        $this->assertSame(80, (int) $columns['receipt_width']->default);
        $this->assertFalse($columns['receipt_width']->nullable);
        // Zásuvka se sama neotevírá, dokud to kasa nezapne (U41).
        $this->assertSame('boolean', $columns['open_drawer']->type);
        $this->assertSame(0, (int) $columns['open_drawer']->default);
        $this->assertFalse($columns['open_drawer']->nullable);
    }

    public function testRegistersAreADatasetSectionWithItsOwnSchema(): void
    {
        // #224 U6: sekce `posRegisters/` — deklarace, schéma ve dvou kopiích
        // a pole obálky, která odpovídají sloupcům tabulek.
        $this->assertSame(
            [['id' => 'posRegisters', 'class' => \Shipard\Module\Economy\Pos\Dataset\PosRegistersSection::class]],
            self::module()['datasetSections'],
        );
        $section = new \Shipard\Module\Economy\Pos\Dataset\PosRegistersSection();
        $this->assertSame('posRegisters', $section::ID);
        $this->assertSame(realpath(self::MODULE . '/schemas'), realpath($section->schemasDir()));

        $base = self::MODULE . '/schemas/' . $section->formatId() . '.v1';
        $schema = JsoncParser::parseFile($base . '.jsonc');
        $this->assertSame($schema, json_decode((string) file_get_contents($base . '.json'), true), 'schéma má dvě shodné kopie');
        $envelope = \Shipard\Module\Economy\Pos\Dataset\RegisterEnvelope::class;
        $this->assertSame($envelope::FORMAT, $schema['properties']['format']['const']);

        $registerFields = array_keys($schema['properties']['register']['properties']);
        $this->assertEqualsCanonicalizing(
            [...array_keys($envelope::REGISTER_FIELDS), 'cashDesk', 'state'],
            $registerFields,
        );
        $this->assertSame(array_keys($envelope::STATES), $schema['properties']['register']['properties']['state']['enum']);
        $registerColumns = self::columns('economy_pos_registers');
        foreach ($envelope::REGISTER_FIELDS as $field => $column) {
            $this->assertArrayHasKey($column, $registerColumns, $field);
        }
        // Obálka nese všechny sloupce kasy kromě systémových — nový sloupec patří i do sady.
        $carried = [...array_values($envelope::REGISTER_FIELDS), 'cash_desk', 'docState'];
        $this->assertEqualsCanonicalizing(
            array_values(array_diff(array_keys($registerColumns), ['id', 'docStateMain'])),
            $carried,
        );

        $buttonSchema = $schema['properties']['groups']['items']['properties']['buttons']['items']['properties'];
        $this->assertEqualsCanonicalizing([...array_keys($envelope::BUTTON_FIELDS), 'item'], array_keys($buttonSchema));
        $this->assertEqualsCanonicalizing(
            array_values(array_diff(array_keys(self::columns('economy_pos_buttons')), ['id', 'button_group', 'order_pos'])),
            [...array_values($envelope::BUTTON_FIELDS), 'item'],
        );
        $this->assertSame(['name', 'buttons'], array_keys($schema['properties']['groups']['items']['properties']));
    }

    public function testGroupsAndButtonsFollowTheRegisterAndCascade(): void
    {
        $groups = TableDefinition::fromArray(self::table('economy_pos_groups'));
        $buttons = TableDefinition::fromArray(self::table('economy_pos_buttons'));

        // Vlastní stavy nemají — řídí se kasou (U8).
        $this->assertNull($groups->docStates);
        $this->assertNull($buttons->docStates);

        // Smazání skupiny smaže její tlačítka v transakci gateway.
        $this->assertSame(
            [['table' => 'economy_pos_buttons', 'foreignKey' => 'button_group', 'dataKey' => 'buttons']],
            $groups->childTables,
        );

        $groupColumns = self::columns('economy_pos_groups');
        $buttonColumns = self::columns('economy_pos_buttons');
        $this->assertSame('economy_pos_registers', $groupColumns['register']->reference);
        $this->assertSame('economy_pos_groups', $buttonColumns['button_group']->reference);
        $this->assertSame('economy_items', $buttonColumns['item']->reference);
        $this->assertArrayHasKey('order_pos', $groupColumns);
        $this->assertArrayHasKey('order_pos', $buttonColumns);

        // Text tlačítka je nepovinný, nejvýš 40 znaků (U6); cena na tlačítku není (D13).
        $this->assertTrue($buttonColumns['label']->nullable);
        $this->assertSame(40, $buttonColumns['label']->length);
        $this->assertSame([], preg_grep('/price/', array_keys($buttonColumns)));
    }

    public function testEnumColumnsMatchTheirCodebooks(): void
    {
        $catalogs = [];
        foreach (self::module()['config'] as $entry) {
            $catalogs[$entry['id']] = JsoncParser::parseFile(self::MODULE . '/' . $entry['file']);
        }

        $this->assertSame(['always', 'onRequest'], array_keys($catalogs['economy.pos.receiptPrintModes']));
        $this->assertSame([80, 58], array_keys($catalogs['economy.pos.receiptWidths']));
        $this->assertSame(RegisterDocument::RECEIPT_WIDTH_DEFAULT, (int) self::columns('economy_pos_registers')['receipt_width']->default);
        $this->assertSame(
            ['gray', 'blue', 'teal', 'green', 'yellow', 'orange', 'red', 'purple'],
            array_keys($catalogs['economy.pos.buttonColors']),
        );
        $this->assertSame(['none', 'quantity', 'price'], array_keys($catalogs['economy.pos.buttonAsks']));

        $enums = [
            ['economy_pos_registers', 'receipt_print', 'onRequest'],
            ['economy_pos_buttons', 'color', 'gray'],
            ['economy_pos_buttons', 'ask', 'none'],
        ];
        foreach ($enums as [$table, $columnId, $default]) {
            $column = self::columns($table)[$columnId];
            $catalog = $catalogs[(string) $column->cfgItem] ?? null;
            $this->assertIsArray($catalog, "{$table}.{$columnId}: číselník {$column->cfgItem}");
            $this->assertSame($default, $column->default, "{$table}.{$columnId}");
            $this->assertArrayHasKey($default, $catalog, "{$table}.{$columnId}: výchozí hodnota v číselníku");
            foreach ($catalog as $key => $item) {
                $this->assertLessThanOrEqual($column->length, strlen((string) $key), "{$table}.{$columnId}: klíč {$key}");
                foreach (['name', 'name:cs', 'name:en'] as $field) {
                    $this->assertNotSame('', trim((string) ($item[$field] ?? '')), "{$column->cfgItem}.{$key}.{$field}");
                }
            }
        }
    }
}
