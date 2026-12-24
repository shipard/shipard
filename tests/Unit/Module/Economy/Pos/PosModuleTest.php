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
use Shipard\Module\Economy\Pos\PosApi;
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

    public function testModuleIsAnAddonManagedFromTheConsoleOnly(): void
    {
        $module = ModuleDefinition::fromArray(self::module());

        $this->assertSame('economy.pos', $module->id);
        $this->assertSame(ModuleKind::Addon, $module->kind);
        $this->assertSame(AddonOffer::None, $module->offer, 'do dokončení fáze 1 se doplněk nenabízí (U1)');
        $this->assertSame(['core.system', 'core.exchange', 'economy.codebooks', 'economy.items', 'docs.cashRegister'], $module->dependencies);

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
            ['registers' => 'GET', 'open' => 'GET', 'save' => 'POST', 'cancel' => 'POST'],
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

    public function testRegisterHasCodebookStatesAndNoNaturalKey(): void
    {
        $table = TableDefinition::fromArray(self::table('economy_pos_registers'));

        $this->assertSame('core.system.docStatesArchive', $table->docStates?->cfgItem);
        $this->assertTrue($table->stateTransitionsRunDocumentHooks, 'přechod do V pořádku musí projít kontrolou terminálu (U4)');
        $this->assertNull($table->exchangeKey, 'kód kasy se nezavádí (U12)');

        $columns = self::columns('economy_pos_registers');
        $this->assertArrayNotHasKey('code', $columns);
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
