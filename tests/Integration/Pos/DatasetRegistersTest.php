<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Pos;

use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Core\Attachments\AttachmentService;
use Shipard\Module\Core\Exchange\Dataset\DatasetManifest;
use Shipard\Module\Core\Exchange\Dataset\DatasetPreflight;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;
use Shipard\Module\Core\Exchange\Dataset\DatasetSections;
use Shipard\Module\Core\Exchange\Dataset\DatasetSeeder;
use Shipard\Module\Core\Exchange\Dataset\DatasetWriter;
use Shipard\Module\Core\Exchange\Dataset\SectionExportContext;
use Shipard\Module\Core\Exchange\Dataset\SeedContext;
use Shipard\Module\Core\Exchange\Dataset\SeedReport;
use Shipard\Module\Economy\Pos\ButtonAvailability;
use Shipard\Module\Economy\Pos\Dataset\PosRegistersSection;
use Shipard\Module\Economy\Pos\Dataset\RegisterExporter;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Kasy v datové sadě nad skutečným zdrojem dat se zapnutým doplňkem (#224
 * U6–U8): soubor sekce `posRegisters/` → kasa se skupinami a tlačítky přes
 * dokumenty → export vrátí tentýž soubor. Neznámá pokladna a položka jsou
 * chyba souboru beze stopy v databázi, neprodejná položka jen varování,
 * kasa s kartou bez terminálu do V pořádku nejde, kód, který zdroj dat už
 * má, se přeskočí.
 *
 * Sekci test bere z registru sekcí zdroje dat — stejnou cestou jako
 * `dataset-seed` a `dataset-dump`.
 */
class DatasetRegistersTest extends IntegrationTestCase
{
    private const PREFIX = 'IT-POSD';
    private const CODE = 'it-posd-bar';
    private const REGISTERS = 'economy_pos_registers';
    private const GROUPS = 'economy_pos_groups';
    private const BUTTONS = 'economy_pos_buttons';
    private const ITEM = self::PREFIX . '-KAVA';
    private const ITEM_NO_PRICE = self::PREFIX . '-BEZCENY';

    private DocumentRegistry $documents;
    private ConfigRuntime $config;
    private ModulePathResolver $resolver;
    private DatasetSections $sections;
    private string $cashDeskCode;
    private int $cashDesk;

    protected function setUp(): void
    {
        parent::setUp();

        if (!isset($this->tables[self::GROUPS])) {
            $this->markTestSkipped('Zdroj dat nemá zapnutý doplněk economy.pos.');
        }
        if (!$this->dsConfig->isFree()) {
            $this->markTestSkipped('Test zapisuje a maže kasy — jen nad zdrojem dat s třídou `free`.');
        }
        $this->resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
        $this->documents = DocumentLoader::load($this->dsConfig, $this->resolver);
        $this->sections = DatasetSections::forDataSource($this->dsConfig, $this->resolver);

        $homeCurrency = (string) ((new SettingsStore($this->db))->get('economy.homeCurrency') ?? 'czk');
        $cashDesk = $this->db->fetchRow(
            'SELECT [id], [code] FROM [economy_codebooks_cash_desks] WHERE [docState] = 40 AND LOWER([currency]) = %s ORDER BY [id] LIMIT 1',
            strtolower($homeCurrency),
        );
        $template = $this->db->fetchRow('SELECT [item_kind], [unit] FROM [economy_items] WHERE [docState] = 40 ORDER BY [id] LIMIT 1');
        $group = $this->db->fetchSingle('SELECT [id] FROM [economy_items_vat_groups] WHERE [system_code] = %s', 'standard');
        if ($cashDesk === null || $template === null || $group === null) {
            $this->markTestSkipped('Zdroj dat nemá pokladnu V pořádku v domácí měně, položku V pořádku a základní daňovou skupinu.');
        }
        $this->cashDesk = (int) $cashDesk['id'];
        $this->cashDeskCode = (string) $cashDesk['code'];

        $this->purge();

        $item = [
            'item_kind' => (int) $template['item_kind'], 'item_type' => 0, 'unit' => (int) $template['unit'],
            'vat_group' => (int) $group, 'docState' => 40, 'docStateMain' => 2,
        ];
        $itemId = $this->db->insertRow('economy_items', $item + ['code' => self::ITEM, 'name' => self::PREFIX . ' káva', 'sales_price_with_vat' => 45]);
        $this->db->insertRow('economy_items', $item + ['code' => self::ITEM_NO_PRICE, 'name' => self::PREFIX . ' bez ceny']);
        $state = ButtonAvailability::create($this->db, $this->config, $this->dsConfig, new SettingsStore($this->db), date('Y-m-d'))->of($itemId);
        if (!$state->isAvailable()) {
            $this->markTestSkipped("Položku testu tu prodat nejde ({$state->reason}).");
        }
    }

    protected function onTearDown(): void
    {
        if (isset($this->tables[self::GROUPS]) && $this->dsConfig->isFree()) {
            $this->purge();
        }
    }

    public function testSectionBelongsToTheAddonOfThisDataSource(): void
    {
        $this->assertContains(PosRegistersSection::ID, $this->sections->ids());
        $this->assertSame('economy.pos', $this->sections->moduleOf(PosRegistersSection::ID));
        $this->assertInstanceOf(PosRegistersSection::class, $this->sections->section(PosRegistersSection::ID));
    }

    public function testRegisterSurvivesTheRoundTripAndTheSecondSeedSkipsIt(): void
    {
        $file = $this->file();
        $reader = $this->set('set', [$file]);

        $preflight = (new DatasetPreflight())->check($reader, null, $this->sections);
        $this->assertSame([], $preflight['errors'], implode("\n", $preflight['errors']));

        $report = $this->seed($reader);
        $this->assertSame([], $report->errors(), implode("\n", $report->errors()));
        $this->assertSame([], $report->warnings(), implode("\n", $report->warnings()));
        $this->assertSame(1, $report->counts()[PosRegistersSection::ID]['ok']);

        $register = $this->db->fetchRow('SELECT * FROM %n WHERE [code] = %s', self::REGISTERS, self::CODE);
        $this->assertNotNull($register);
        $this->assertSame([40, $this->cashDesk, 1, 0, 'always', 58], [
            (int) $register['docState'], (int) $register['cash_desk'], (int) $register['pay_cash'], (int) $register['pay_card'],
            (string) $register['receipt_print'], (int) $register['receipt_width'],
        ]);
        $this->assertNotSame(1, (int) $register['docStateMain'], 'hlavní stav odvozený dokumentem');
        $groups = $this->db->fetchAll('SELECT [id], [name], [order_pos] FROM %n WHERE [register] = %i ORDER BY [order_pos]', self::GROUPS, (int) $register['id']);
        $this->assertSame(
            [[self::PREFIX . ' Nápoje', 1], [self::PREFIX . ' Pečivo', 2]],
            array_map(static fn (array $g): array => [(string) $g['name'], (int) $g['order_pos']], $groups),
            'pořadí skupin je pořadí v souboru',
        );
        $buttons = $this->db->fetchAll(
            'SELECT b.[label], b.[color], b.[ask], b.[order_pos], i.[code] FROM %n b JOIN [economy_items] i ON i.[id] = b.[item] WHERE b.[button_group] = %i ORDER BY b.[order_pos]',
            self::BUTTONS,
            (int) $groups[0]['id'],
        );
        $this->assertSame(
            [[self::ITEM, null, 'blue', 'none', 1], [self::ITEM, 'Velká káva', 'gray', 'quantity', 2], [self::ITEM_NO_PRICE, null, 'gray', 'price', 3]],
            array_map(static fn (array $b): array => [(string) $b['code'], $b['label'], (string) $b['color'], (string) $b['ask'], (int) $b['order_pos']], $buttons),
            'pořadí tlačítek je pořadí v souboru; chybějící barva a dotaz = výchozí',
        );

        // Export vrátí soubor, jak přišel.
        $exporter = $this->exporter();
        $records = $exporter->exportByIds([(int) $register['id']]);
        $this->assertCount(1, $records);
        $this->assertSame(self::CODE, $records[0]->slug);
        $this->assertSame($file, $records[0]->data);
        $this->assertSame([], $exporter->getWarnings());

        // Druhé nahrání: kasa s tímto kódem už je — přeskočí se, nic nepřibude.
        $again = $this->seed($reader);
        $this->assertSame([], $again->errors());
        $this->assertSame(1, $again->counts()[PosRegistersSection::ID]['skipped']);
        $this->assertStringContainsString("kasa s kódem '" . self::CODE . "' na tomto zdroji dat už je", implode("\n", $again->warnings()));
        $this->assertSame(1, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [code] = %s', self::REGISTERS, self::CODE));
        $this->assertSame(2, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [register] = %i', self::GROUPS, (int) $register['id']));

        // Zámek se neobchází: tlačítka potvrzené kasy dál měnit nejde.
        $locked = $this->gateway(self::GROUPS)->saveDocument(['register' => (int) $register['id'], 'name' => self::PREFIX . ' Další']);
        $this->assertSame(['locked'], array_column($locked->getValidation()?->toArray() ?? [], 'code'));

        // V opravě se přenáší jako V pořádku, kasa v koši vůbec — a kód drží dál.
        $this->assertTrue($this->gateway(self::REGISTERS)->saveDocument(['id' => (int) $register['id'], 'docState' => 80])->isSuccess());
        $this->assertSame('confirmed', $this->exporter()->exportByIds([(int) $register['id']])[0]->data['register']['state']);
        $this->assertTrue($this->gateway(self::REGISTERS)->saveDocument(['id' => (int) $register['id'], 'docState' => 90])->isSuccess());
        $this->assertSame([], $this->exporter()->exportByIds([(int) $register['id']]));
        $trashed = $this->seed($reader);
        $this->assertStringContainsString('už je (v koši)', implode("\n", $trashed->warnings()));
    }

    public function testMinimalFileTakesColumnDefaultsAndStaysADraft(): void
    {
        $reader = $this->set('set-min', [[
            'format' => 'shpd.dataset.posRegister.v1',
            'register' => ['code' => self::CODE, 'name' => self::PREFIX . ' bar', 'cashDesk' => $this->cashDeskCode],
        ]]);
        $this->assertSame([], (new DatasetPreflight())->check($reader, null, $this->sections)['errors']);

        $report = $this->seed($reader);
        $this->assertSame([], $report->errors(), implode("\n", $report->errors()));

        $exported = $this->exporter()->exportAll();
        $mine = array_values(array_filter($exported, static fn ($r): bool => $r->slug === self::CODE));
        $this->assertSame(
            [
                'code' => self::CODE, 'name' => self::PREFIX . ' bar', 'notice' => null,
                'cashDesk' => $this->cashDeskCode, 'state' => 'draft',
                'sortOrder' => 0, 'payCash' => true, 'payCard' => false, 'showPaymentButtons' => true,
                'allowItemSearch' => true, 'allowPriceChange' => false,
                'receiptPrint' => 'onRequest', 'receiptWidth' => 80, 'openDrawer' => false,
            ],
            $mine[0]->data['register'],
            'chybějící pole = výchozí hodnota sloupce',
        );
        $this->assertSame([], $mine[0]->data['groups']);
    }

    public function testUnknownCashDeskAndItemsFailTheFileAndWriteNothing(): void
    {
        $desk = $this->file();
        $desk['register']['cashDesk'] = 'IT-POSD-NENI';
        $items = $this->file();
        $items['register']['code'] = self::CODE . '-2';
        $items['register']['name'] = self::PREFIX . ' bar 2';
        $items['groups'][0]['buttons'][0]['item'] = 'IT-POSD-NENI-A';
        $items['groups'][1]['buttons'][0]['item'] = 'IT-POSD-NENI-B';

        $report = $this->seed($this->set('set-unknown', [$desk, $items]));

        $this->assertCount(2, $report->errors());
        $this->assertStringContainsString("0001-" . self::CODE . ".jsonc: pokladna 'IT-POSD-NENI' na tomto zdroji dat není", $report->errors()[0]);
        $this->assertStringContainsString(
            "položka 'IT-POSD-NENI-A' na tomto zdroji dat není; položka 'IT-POSD-NENI-B' na tomto zdroji dat není",
            $report->errors()[1],
        );
        $this->assertSame(0, $this->registerCount());
    }

    public function testUnsellableItemGivesAButtonAndAWarning(): void
    {
        // Položka bez ceny na tlačítku, které se na cenu neptá: formulář by ji
        // odmítl, sada tlačítko založí a řekne proč dnes nejde prodat (U8).
        $file = $this->file();
        $file['groups'][0]['buttons'][2] = ['item' => self::ITEM_NO_PRICE];

        $report = $this->seed($this->set('set-unsellable', [$file]));

        $this->assertSame([], $report->errors(), implode("\n", $report->errors()));
        $this->assertCount(1, $report->warnings(), implode("\n", $report->warnings()));
        $this->assertStringContainsString(
            'tlačítko položky ' . self::ITEM_NO_PRICE . ' ve skupině „' . self::PREFIX . ' Nápoje“ dnes nejde prodat — ',
            $report->warnings()[0],
        );
        $this->assertSame(1, (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM %n b JOIN [economy_items] i ON i.[id] = b.[item] WHERE i.[code] = %s AND b.[ask] = %s',
            self::BUTTONS,
            self::ITEM_NO_PRICE,
            'none',
        ));

        // Tatáž položka přes dokument bez značky sady neprojde — formulář se nemění.
        $group = (int) $this->db->fetchSingle('SELECT MAX([id]) FROM %n', self::GROUPS);
        $this->assertTrue($this->gateway(self::REGISTERS)->saveDocument(['id' => $this->registerId(), 'docState' => 80])->isSuccess());
        $refused = $this->gateway(self::BUTTONS)->saveDocument([
            'button_group' => $group,
            'item' => (int) $this->db->fetchSingle('SELECT [id] FROM [economy_items] WHERE [code] = %s', self::ITEM_NO_PRICE),
        ]);
        $this->assertSame(['item_noPrice'], array_column($refused->getValidation()?->toArray() ?? [], 'code'));
    }

    public function testCardWithoutATerminalFailsTheFileAndRollsEverythingBack(): void
    {
        $hasTerminal = (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM [economy_codebooks_payment_terminals] WHERE [cash_desk] = %i AND [docState] = 40',
            $this->cashDesk,
        );
        if ($hasTerminal > 0) {
            $this->markTestIncomplete('Pokladna má platební terminál — pravidlo karty bez terminálu tu ověřit nejde.');
        }
        $file = $this->file();
        $file['register']['payCard'] = true;

        $report = $this->seed($this->set('set-card', [$file]));

        $this->assertCount(1, $report->errors());
        $this->assertStringContainsString('kasa: Úhrada kartou chce výchozí platební terminál pokladny', $report->errors()[0]);
        $this->assertSame(0, $this->registerCount(), 'kasa, skupiny i tlačítka se vrátily');
        $this->assertSame(0, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [name] LIKE %like~', self::GROUPS, self::PREFIX . ' '));

        // Jako Koncept kasa s kartou projde — terminál hlídá až potvrzení.
        $file['register']['state'] = 'draft';
        $draft = $this->seed($this->set('set-card-draft', [$file]));
        $this->assertSame([], $draft->errors(), implode("\n", $draft->errors()));
        $this->assertSame(1, $this->registerCount());
    }

    public function testArchivedRegisterAndInvalidValuesOfCodebooks(): void
    {
        $archived = $this->file();
        $archived['register']['state'] = 'archived';
        $bad = $this->file();
        $bad['register']['code'] = self::CODE . '-2';
        $bad['register']['name'] = self::PREFIX . ' bar 2';
        $bad['groups'][0]['buttons'][0]['color'] = 'neon';

        $report = $this->seed($this->set('set-archived', [$archived, $bad]));

        $this->assertCount(1, $report->errors());
        $this->assertStringContainsString('Neznámá barva tlačítka', $report->errors()[0]);
        $this->assertSame(
            [[self::CODE, 70]],
            array_map(
                static fn (array $r): array => [(string) $r['code'], (int) $r['docState']],
                $this->db->fetchAll('SELECT [code], [docState] FROM %n WHERE [name] LIKE %like~', self::REGISTERS, self::PREFIX . ' '),
            ),
        );
        $this->assertSame('archived', $this->exporter()->exportByIds([$this->registerId()])[0]->data['register']['state']);
    }

    // ── Pomocníci ───────────────────────────────────────────────────────────

    /** Soubor kasy, jak ho píše export: kasa celá, tlačítka bez výchozích hodnot. */
    private function file(): array
    {
        return [
            'format' => 'shpd.dataset.posRegister.v1',
            'register' => [
                'code' => self::CODE, 'name' => self::PREFIX . ' bar', 'notice' => 'Kasa testu',
                'cashDesk' => $this->cashDeskCode, 'state' => 'confirmed',
                'sortOrder' => 7, 'payCash' => true, 'payCard' => false, 'showPaymentButtons' => false,
                'allowItemSearch' => false, 'allowPriceChange' => true,
                'receiptPrint' => 'always', 'receiptWidth' => 58, 'openDrawer' => true,
            ],
            'groups' => [
                ['name' => self::PREFIX . ' Nápoje', 'buttons' => [
                    ['item' => self::ITEM, 'color' => 'blue'],
                    ['item' => self::ITEM, 'label' => 'Velká káva', 'ask' => 'quantity'],
                    ['item' => self::ITEM_NO_PRICE, 'ask' => 'price'],
                ]],
                ['name' => self::PREFIX . ' Pečivo', 'buttons' => [
                    ['item' => self::ITEM],
                ]],
            ],
        ];
    }

    /** @param list<array<string, mixed>> $files */
    private function set(string $name, array $files): DatasetReader
    {
        $dir = $this->dsPath . '/' . $name;
        $writer = DatasetWriter::create($dir);
        foreach ($files as $index => $file) {
            $writer->writeJsonc(
                PosRegistersSection::ID . '/' . DatasetWriter::fileName($index + 1, (string) $file['register']['code'], '.jsonc'),
                $file,
            );
        }
        $writer->writeManifest(new DatasetManifest(
            'it-posd', 'Integration — POS registers', null, 'fixed', '2026-12-26T10:00:00Z',
            [PosRegistersSection::ID => count($files)],
            addons: ['economy.pos'],
        ));
        return DatasetReader::open($dir);
    }

    private function seed(DatasetReader $reader): SeedReport
    {
        $dibi = $this->db->getDibiConnection();
        $ctx = new SeedContext(
            reader: $reader,
            db: $dibi,
            dsConnection: $this->db,
            config: $this->config,
            dsConfig: $this->dsConfig,
            registry: $this->documents,
            tables: $this->tables,
            dsDir: $this->dsPath,
            attachments: new AttachmentService($this->db, $this->dsPath, $this->tables),
            dispatcher: DocumentEventHandlerLoader::load($this->dsConfig, $this->resolver, $dibi, $this->config),
            merge: true,
        );
        return (new DatasetSeeder())->seed($ctx, [$this->sections->seeder(PosRegistersSection::ID, $ctx)]);
    }

    private function exporter(): RegisterExporter
    {
        $exporter = $this->sections->exporter(PosRegistersSection::ID, new SectionExportContext(
            $this->db->getDibiConnection(), $this->tables, $this->config, $this->dsConfig, $this->realDsPath,
        ));
        $this->assertInstanceOf(RegisterExporter::class, $exporter);
        return $exporter;
    }

    private function gateway(string $table): TableGateway
    {
        $dibi = $this->db->getDibiConnection();
        $def = $this->tables[$table];
        return new TableGateway(
            $table, $dibi, $this->documents, $def->childTables, $this->config, $this->dsConfig,
            DocumentEventHandlerLoader::load($this->dsConfig, $this->resolver, $dibi, $this->config),
            $def->docStates, $def,
        );
    }

    private function registerCount(): int
    {
        return (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [name] LIKE %like~', self::REGISTERS, self::PREFIX . ' ');
    }

    private function registerId(): int
    {
        return (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [code] = %s', self::REGISTERS, self::CODE);
    }

    /** Smaže vše, co test založil (i zbytky po spadlém běhu). */
    private function purge(): void
    {
        $dibi = $this->db->getDibiConnection();
        $registers = $dibi->fetchPairs('SELECT [id], [id] FROM %n WHERE [name] LIKE %like~', self::REGISTERS, self::PREFIX . ' ');
        if ($registers !== []) {
            $groups = $dibi->fetchPairs('SELECT [id], [id] FROM %n WHERE [register] IN %in', self::GROUPS, $registers);
            if ($groups !== []) {
                $dibi->query('DELETE FROM %n WHERE [button_group] IN %in', self::BUTTONS, $groups);
                $dibi->query('DELETE FROM %n WHERE [id] IN %in', self::GROUPS, $groups);
            }
            $dibi->query('DELETE FROM %n WHERE [id] IN %in', self::REGISTERS, $registers);
        }
        $dibi->query('DELETE FROM [economy_items] WHERE [code] LIKE %like~', self::PREFIX . '-');
    }
}
