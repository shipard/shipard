<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Page\PageContract;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Economy\Accounting\Actions\SetItemAccountAction;
use Shipard\Module\Economy\Items\ItemsWithoutAccount;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Module\Imports\Core\Overview\AreaAdvice;
use Shipard\Module\Imports\Core\Overview\NextStep;
use Shipard\Module\Imports\Core\Ui\AreasViewer;
use Shipard\Module\Imports\Core\Ui\AreaTelling;
use Shipard\Module\Imports\Core\Ui\ConversionPage;
use Shipard\Module\Imports\Core\Ui\Page\ItemAccountsCard;
use Shipard\Module\Imports\Core\Actions\RebuildAction;
use Shipard\Module\Imports\Core\Ui\MapEntriesViewer;
use Shipard\Module\Imports\Core\Areas\ValueReferences;
use Shipard\Module\Imports\Core\Actions\ResolveConflictAction;
use Shipard\Module\Core\Exchange\Export\ItemExporter;
use Shipard\Module\Core\Exchange\Resolve\KindResolver;
use Shipard\Module\Core\Exchange\Resolve\ResolveStatus;
use Shipard\Module\Economy\Items\ItemKinds;
use Shipard\Module\Economy\Items\ItemKindsProvisioner;
use Shipard\Module\Economy\Items\ItemKindsRule;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Standard\ItemKindsFill;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\Standard\UnitsFill;
use Shipard\Module\Imports\Core\Areas\Standard\VatGroupsFill;
use Shipard\Module\Imports\Core\Areas\StepState;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\FilledInProposals;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\EntryTabs;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithUnits;
use Shipard\Module\Test\ImportConnector\WithVatGroups;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Krok **Položky** (#185 D105, D106, tasks/import-items.md U3–U4): Jednotky
 * a Druhy položek jako výchozí data Shipardu, typy položek zdroje jako mapa
 * druhů a položky, které na jednotku, druh a účet odkazují.
 *
 * Sdílený zdroj dat testů systémové jednotky i druhy má — plniče proto běží
 * nad vlastním seedem s prefixem testu (jednotka `<prefix>U`, druhy
 * `<prefix>S` a `<prefix>A`); skutečné seznamy kryjí unit testy provisionerů
 * a plničů. Typ zdroje `<prefix>X` výchozí data nemají — vlastní druh navíc.
 *
 * Vlastní jednotky zdroje (#185 D137–D139, tasks/import-units.md U2) kryjí
 * testy s konektorem {@see WithUnits} — mapa jednotek navíc k výchozím datům.
 */
class ItemsAreaTest extends ImportMapsTestCase
{
    use ConversionPageHarness;

    private const AREA = self::AREA_ITEMS;
    private const KINDS = self::AREA_ITEM_KINDS;
    private const UNITS_AREA = self::AREA_UNITS;
    private const FY = 'fiscalYears';
    private const ACC = 'accounts';
    private const KIND = 'import.testSystem';
    private const USER = 7;

    private ConfigRuntime $config;
    private DocumentRegistry $documents;
    private ?StandardFills $standardFills = null;
    /** @var list<string> dočasné seed soubory */
    private array $seedFiles = [];
    /** Konektor s mapou jednotek ({@see WithUnits}) místo konektoru testu. */
    private bool $unitsMap = false;
    /** Konektor, jehož položky nesou daňovou skupinu ({@see WithVatGroups}). */
    private bool $vatGroups = false;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::UNITS, self::ITEM_KINDS, self::ITEMS] as $table) {
            if (!isset($this->tables[$table])) {
                $this->markTestSkipped("Zdroj dat nemá tabulku {$table}.");
            }
        }
        $this->config = $this->connectorConfig();
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
    }

    protected function onTearDown(): void
    {
        foreach ($this->seedFiles as $file) {
            @unlink($file);
        }
        foreach ($this->setAsideKinds as $id => $state) {
            $this->db->updateWhere(self::ITEM_KINDS, $state, '[id] = %i AND [docState] = 70', $id);
        }
        $this->setAsideKinds = [];
        parent::onTearDown();
    }

    /** @var array<int, array{docState: int, docStateMain: int}> systémové druhy zdroje dat odložené na dobu testu */
    private array $setAsideKinds = [];

    /**
     * Odloží živé systémové druhy sdíleného zdroje dat po dobu testu do
     * archivu — cíl převodu je před doplněním výchozích dat nemá
     * (`ds-upgrade` v režimu převodu je nezakládá) a návrh „druh téhož
     * typu“ (#225 D18) by na ně jinak mířil.
     */
    private function setAsideSystemKinds(): void
    {
        $rows = $this->db->fetchAll(
            'SELECT [id], [docState], [docStateMain] FROM %n WHERE [system_code] IS NOT NULL AND [docState] IN %in AND [code] NOT LIKE %s',
            self::ITEM_KINDS,
            [10, 40, 80],
            $this->prefix . '%',
        );
        foreach ($rows as $row) {
            $this->setAsideKinds[(int) $row['id']] = ['docState' => (int) $row['docState'], 'docStateMain' => (int) $row['docStateMain']];
            $this->db->updateWhere(self::ITEM_KINDS, ['docState' => 70, 'docStateMain' => 4], '[id] = %i', (int) $row['id']);
        }
    }

    /** Druh položek testu vložený napřímo — kandidát návrhu „druh téhož typu“. */
    private function kindOfType(string $letter, int $type, bool $system = true, int $docState = 40): int
    {
        return $this->db->insertRow(self::ITEM_KINDS, [
            'code' => $this->prefix . $letter,
            'name' => 'Druh ' . $letter,
            'item_type' => $type,
            'system_code' => $system ? $this->prefix . $letter : null,
            'docState' => $docState,
            'docStateMain' => $docState === 70 ? 4 : 3,
        ]);
    }

    protected function connectors(): ImportConnectors
    {
        return match (true) {
            $this->unitsMap => new ImportConnectors([TestSystemConnector::KIND => new WithUnits()]),
            $this->vatGroups => new ImportConnectors([TestSystemConnector::KIND => new WithVatGroups()]),
            default => parent::connectors(),
        };
    }

    /** Od teď položky zdroje nesou daňovou skupinu — odkazem na systémový kód základní skupiny. */
    private function useVatGroups(): void
    {
        $this->vatGroups = true;
        $this->config = $this->connectorConfig(WithVatGroups::class);
    }

    /** Od teď má zdroj mapu jednotek — konektor i konfigurace, ze které si ho bere formulář položky. */
    private function useUnitsMap(): void
    {
        $this->unitsMap = true;
        $this->config = $this->connectorConfig(WithUnits::class);
    }

    // ── fixture ─────────────────────────────────────────────────────────────

    /**
     * Plniče nad daty testu: jedna jednotka, dva systémové druhy a jedna
     * základní daňová skupina `<prefix>G` (konfigurace DPH země s ní místo
     * skupin Shipardu — ty sdílený zdroj dat má z `ds-upgrade`).
     */
    private function fills(): StandardFills
    {
        return $this->standardFills ??= StandardFills::default()
            ->with(StandardFills::UNITS, new UnitsFill($this->seedFile([
                ['system_code' => $this->prefix . 'U', 'name' => 'Jednotka testu', 'shortcut' => 'jt'],
            ])))
            ->with(StandardFills::ITEM_KINDS, new ItemKindsFill($this->seedFile([
                ['system_code' => $this->prefix . 'S', 'name' => 'Služba testu', 'item_type' => 0],
                ['system_code' => $this->prefix . 'A', 'name' => 'Účetní položka testu', 'item_type' => 2],
            ])))
            ->with(StandardFills::VAT_GROUPS, new VatGroupsFill($this->vatGroupsConfig()));
    }

    private function vatGroupsConfig(): ConfigRuntime
    {
        $items = (new \ReflectionProperty(ConfigRuntime::class, 'items'))->getValue($this->config);
        $country = 'world.vat.' . $this->dsConfig->getCountry();
        $items[$country]['itemVatGroups'] = [
            $this->prefix . 'G' => ['name' => 'Skupina testu', 'codes' => [['code' => 'cz-120']]],
        ];
        return ConfigRuntimeFactory::fromItems($items);
    }

    /** @param list<array<string, mixed>> $entries */
    private function seedFile(array $entries): string
    {
        $file = sys_get_temp_dir() . '/shpd_items_' . $this->prefix . '_' . count($this->seedFiles) . '.jsonc';
        file_put_contents($file, (string) json_encode($entries));
        return $this->seedFiles[] = $file;
    }

    private function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig($this->config);
    }

    private function converter(): AreaConverter
    {
        return new AreaConverter($this->db, $this->documents, $this->config, $this->dsConfig, $this->tables, $this->plan(), $this->connectors(), null, $this->fills());
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    /**
     * Snímek, hotové Úvodní nastavení a Účetní rozvrh (účty ručně: 501
     * a 518 v cíli jsou a položky mapy účtů na ně vedou), období od roku
     * 2023 a krok Položky otevřený a nerozhodnutý.
     *
     * @param array<string, string> $replace úpravy fixtury snímku
     */
    private function prepare(array $replace = []): void
    {
        $this->loadSnapshot(replace: $replace);
        $modes = $this->areaModes(null, $this->fills());
        $areas = new AreaStore($this->db);
        foreach ([self::FY, self::ACC] as $area) {
            $modes->change($area, AreaMode::Manual, self::USER);
            $areas->setLocked($area, true, self::USER);
        }
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', (int) $this->sourceRow($this->code)['id']);
        $this->openAreas(self::UNITS_AREA, self::KINDS, self::AREA);
        $this->refresher()->refresh($this->code);
        foreach (['501', '518'] as $synthetic) {
            $this->targetAccount($this->account($synthetic));
            $this->decideAccount($synthetic, 'map', $this->account($synthetic));
        }
    }

    private function mode(string $areaId, AreaMode $mode): void
    {
        $this->areaModes(null, $this->fills())->change($areaId, $mode, self::USER);
        $this->refresher()->refresh($this->code);
    }

    /** Rozhodnutí položky mapy účtů zapsané napřímo — oblast Účty je zamčená. */
    private function decideAccount(string $synthetic, string $action, ?string $target = null): void
    {
        $this->store->updateEntry((int) $this->entries(self::ACC)[$synthetic]['id'], [
            'state' => 'approved',
            'action' => $action,
            'target_ref' => $target === null ? null : '@' . $target,
        ]);
    }

    /** Rozhodne položku mapy jako formulář položky: akce a případně cíl. */
    private function decide(string $mapId, string $key, string $action, ?string $target = null): DocumentResult
    {
        $gateway = new TableGateway(
            MapStore::ENTRIES,
            $this->db->getDibiConnection(),
            $this->documents,
            null,
            $this->config,
            $this->dsConfig,
            tableDef: $this->tables[MapStore::ENTRIES],
        );
        return $gateway->saveDocument(
            ['id' => (int) $this->entries($mapId)[$key]['id'], 'action' => $action] + ($target === null ? [] : ['target_ref' => $target]),
        );
    }

    private function approveProposals(string $mapId): void
    {
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        $map = $this->map($mapId);
        foreach ($this->entries($mapId) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $decisions->approve($entry, $map, self::USER);
            }
        }
    }

    private function state(string $areaId = self::AREA): ?AreaState
    {
        return $this->converter()->status($this->source())->area($areaId)?->state;
    }

    private function stepState(): ?StepState
    {
        foreach ($this->converter()->status($this->source())->steps as $step) {
            if ($step->step->id === 'items') {
                return $step->state;
            }
        }
        return null;
    }

    private function convert(string $areaId = self::AREA, bool $dryRun = false): AreaConvertResult
    {
        return $this->converter()->convert($this->source(), $areaId, $dryRun);
    }

    /** Jednotky výchozími daty a převedené. */
    private function convertUnits(): void
    {
        $this->mode(self::UNITS_AREA, AreaMode::Standard);
        $result = $this->convert(self::UNITS_AREA);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
    }

    /**
     * Druhy výchozími daty: systémové druhy testu doplněné, typy zdroje
     * `S` a `A` zmapované na ně a vlastní typ `X` založený jako druh navíc.
     */
    private function convertKinds(): void
    {
        $this->mode(self::KINDS, AreaMode::Standard);
        $this->convert(self::KINDS);
        $this->refresher()->refresh($this->code);
        $this->approveProposals(self::KINDS);
        $saved = $this->decide(self::KINDS, 'X', 'create');
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $result = $this->convert(self::KINDS);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
    }

    /** Položky ze zdroje s návrhy schválenými. */
    private function decideItems(): void
    {
        $this->mode(self::AREA, AreaMode::Source);
        $this->approveProposals(self::AREA);
    }

    /** Celý krok až po rozhodnuté položky: jednotky a druhy převedené. */
    private function prepareItems(): void
    {
        $this->prepare();
        $this->convertUnits();
        $this->convertKinds();
        $this->decideItems();
    }

    /** @return array<string, mixed>|null jednotka testu v cíli */
    private function unit(): ?array
    {
        return $this->db->fetchRow('SELECT * FROM %n WHERE [system_code] = %s', self::UNITS, $this->prefix . 'U');
    }

    /**
     * Druhy testu v cíli podle kódu bez prefixu.
     *
     * @return array<string, array<string, mixed>>
     */
    private function kinds(): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [code] LIKE %s ORDER BY [code]', self::ITEM_KINDS, $this->prefix . '%') as $row) {
            $rows[str_replace($this->prefix, '', (string) $row['code'])] = $row;
        }
        return $rows;
    }

    /**
     * Položky testu v cíli podle klíče ve zdroji bez prefixu (řádek bez původu `#id`).
     *
     * @return array<string, array<string, mixed>>
     */
    private function items(): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [code] LIKE %s ORDER BY [id]', self::ITEMS, $this->prefix . '%') as $row) {
            $rows[$row['source_ref'] === null ? '#' . $row['id'] : str_replace($this->prefix, '', (string) $row['source_ref'])] = $row;
        }
        ksort($rows);
        return $rows;
    }

    private function accountId(string $synthetic): int
    {
        return (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [number] = %s', self::ACCOUNTS, $this->account($synthetic));
    }

    /**
     * Nevyřešené odkazy plánu oblasti Položky: klíč položky bez prefixu →
     * sloupec → důvod.
     *
     * @return array<string, array<string, string>>
     */
    private function unresolved(): array
    {
        $out = [];
        $diff = $this->converter()->status($this->source())->area(self::AREA)?->diff;
        foreach ($diff?->items(AreaDiffGroup::Unresolved) ?? [] as $item) {
            foreach ($item->unresolved as $reference) {
                $out[str_replace($this->prefix, '', $item->sourceKey)][$reference->column] = $reference->reason;
            }
        }
        ksort($out);
        return $out;
    }

    /** @return array<string, int> nenulové počty skupin plánu převodu */
    private static function counts(AreaConvertResult $result): array
    {
        return array_filter($result->counts);
    }

    /** @return list<string> nálezy zkráceně: `druh klíč` bez prefixu testu */
    private function findingsOf(AreaConvertResult $result): array
    {
        return array_map(
            fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . str_replace($this->prefix, '', $finding->sourceKey),
            $result->findings,
        );
    }

    /** @return list<string> */
    private static function findings(AreaConvertResult $result): array
    {
        return array_map(static fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . $finding->sourceKey . ': ' . $finding->message, $result->findings);
    }

    // ── Jednotky ───────────────────────────────────────────────────────────

    public function testUnitsAreFilledWithTheDefaultsOfShipard(): void
    {
        $this->prepare();
        // Krok Položky se otevřel po Účetním rozvrhu; na číselníky ani osoby nečeká.
        $this->assertSame(StepState::Undecided, $this->stepState());

        // Zdroj do Jednotek dodává jen hodnoty navíc k výchozím datům — „ze zdroje“ oblast neumí (D137).
        try {
            $this->areaModes(null, $this->fills())->change(self::UNITS_AREA, AreaMode::Source, self::USER);
            $this->fail('Oblast Jednotky nemá jít plnit ze zdroje.');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::NO_SOURCE_MODE, $e->rule);
        }

        $this->mode(self::UNITS_AREA, AreaMode::Standard);
        $this->assertSame(AreaState::ToConvert, $this->state(self::UNITS_AREA));
        $plan = $this->convert(self::UNITS_AREA, dryRun: true);
        $this->assertSame([1, []], [$plan->standardRows, self::findings($plan)]);
        $this->assertNull($this->unit(), 'suchý běh nic nezapsal');

        $result = $this->convert(self::UNITS_AREA);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame(1, $result->standardRows);
        $unit = $this->unit();
        $this->assertSame(['Jednotka testu', 'jt', 40], [$unit['name'] ?? null, $unit['shortcut'] ?? null, (int) ($unit['docState'] ?? 0)]);
        $this->assertSame(AreaState::Ready, $this->state(self::UNITS_AREA));

        // Druhý běh nic nezapíše.
        $again = $this->convert(self::UNITS_AREA);
        $this->assertSame([0, 0, true], [$again->operations(), $again->standardRows, $again->isClean()]);

        // Hotovo; po Přestavět z rozhodnutí (jednotka zmizela) ji Převést doplní.
        (new AreaStore($this->db))->setLocked(self::UNITS_AREA, true, self::USER);
        $this->assertSame(AreaState::Done, $this->state(self::UNITS_AREA));
        $this->db->deleteWhere(self::UNITS, '[id] = %i', (int) $unit['id']);
        $this->assertSame(AreaState::LockedToConvert, $this->state(self::UNITS_AREA));
        $this->assertSame(1, $this->convert(self::UNITS_AREA)->standardRows);
        $this->assertSame(AreaState::Done, $this->state(self::UNITS_AREA));
    }

    // ── Daňové skupiny ─────────────────────────────────────────────────────

    /** Řádek daňové skupiny podle systémového kódu, `null` = v cíli není. */
    private function vatGroup(string $systemCode): ?array
    {
        return $this->db->fetchRow('SELECT * FROM %n WHERE [system_code] = %s', self::VAT_GROUPS, $systemCode);
    }

    /**
     * #223 U34: zdroj převodu daňové skupiny neplní — základní doplní plnič
     * oblasti a položka na ně odkazuje systémovým kódem.
     */
    public function testItemsTakeTheirVatGroupFromTheBaseGroupsOfShipard(): void
    {
        if (!isset($this->tables[self::VAT_GROUPS])) {
            $this->markTestSkipped('Zdroj dat nemá tabulku daňových skupin — spusť ds-upgrade.');
        }
        $reduced = $this->vatGroup('reduced');
        if ($reduced === null) {
            $this->markTestSkipped('Zdroj dat nemá základní daňovou skupinu `reduced` — spusť ds-upgrade.');
        }
        $this->useVatGroups();
        $this->prepare();
        $this->openAreas(self::AREA_VAT_GROUPS);
        $this->convertUnits();
        $this->convertKinds();
        $this->decideItems();

        // Daňové skupiny zdroj neplní — „ze zdroje“ oblast neumí.
        try {
            $this->areaModes(null, $this->fills())->change(self::AREA_VAT_GROUPS, AreaMode::Source, self::USER);
            $this->fail('Oblast Daňové skupiny nemá jít plnit ze zdroje.');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::NOT_FROM_SOURCE, $e->rule);
        }

        // Skupina `reduced` v cíli je, skupina testu ne — položka, která ji nese, čeká.
        $this->assertSame(['I1' => ['vat_group' => UnresolvedReference::NOT_FOUND]], $this->unresolved());

        // Výchozí Shipardu: Převést doplní základní skupinu, která chybí.
        $this->mode(self::AREA_VAT_GROUPS, AreaMode::Standard);
        $this->assertSame(AreaState::ToConvert, $this->state(self::AREA_VAT_GROUPS));
        $plan = $this->convert(self::AREA_VAT_GROUPS, dryRun: true);
        $this->assertSame([1, []], [$plan->standardRows, self::findings($plan)]);
        $this->assertNull($this->vatGroup($this->prefix . 'G'), 'suchý běh nic nezapsal');

        $result = $this->convert(self::AREA_VAT_GROUPS);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame(1, $result->standardRows);
        $group = $this->vatGroup($this->prefix . 'G');
        $this->assertSame(
            ['Skupina testu', $this->prefix . 'G', 40, null],
            [$group['name'] ?? null, $group['code'] ?? null, (int) ($group['docState'] ?? 0), $group['source_kind'] ?? null],
        );
        $this->assertSame(AreaState::Ready, $this->state(self::AREA_VAT_GROUPS));

        // Druhý běh nic nezapíše.
        $again = $this->convert(self::AREA_VAT_GROUPS);
        $this->assertSame([0, 0, true], [$again->operations(), $again->standardRows, $again->isClean()]);

        // Položky: odkaz `@system_code:…` vyřešený na id skupiny; položka bez skupiny ji nemá.
        $this->assertSame([], $this->unresolved());
        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame(['create' => 4], self::counts($result));
        $this->assertSame(
            ['I1' => (int) $group['id'], 'I2' => (int) $reduced['id'], 'I3' => null, 'I4' => null],
            array_map(
                static fn (array $row): ?int => $row['vat_group'] === null ? null : (int) $row['vat_group'],
                $this->items(),
            ),
        );
        $again = $this->convert();
        $this->assertSame([0, true, ['unchanged' => 4]], [$again->operations(), $again->isClean(), self::counts($again)]);

        // Krok je hotový, až jsou hotové všechny čtyři oblasti.
        $locks = new AreaLocks($this->db, $this->plan());
        foreach ([self::UNITS_AREA, self::KINDS, self::AREA_VAT_GROUPS, self::AREA] as $area) {
            $this->assertNotSame(StepState::Done, $this->stepState());
            $locks->lock($this->converter()->status($this->source()), $area, self::USER);
        }
        $this->assertSame(StepState::Done, $this->stepState());
    }

    // ── Vlastní jednotky zdroje (mapa jednotek) ────────────────────────────

    /** Snímek, ve kterém položka I3 nese vlastní jednotku zdroje `<prefix>os`. */
    private function prepareWithOwnUnit(): void
    {
        $this->useUnitsMap();
        $this->prepare([
            "(3,'{p}I3','{p}I3','Poštovné',3,'{p}U',NULL)" => "(3,'{$this->prefix}I3','{$this->prefix}I3','Poštovné',3,'{$this->prefix}os',NULL)",
        ]);
    }

    /**
     * Jednotky testu v cíli podle kódu bez prefixu.
     *
     * @return array<string, array<string, mixed>>
     */
    private function units(): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [code] LIKE %s ORDER BY [code]', self::UNITS, $this->prefix . '%') as $row) {
            $rows[str_replace($this->prefix, '', (string) $row['code'])] = $row;
        }
        ksort($rows);
        return $rows;
    }

    /**
     * Výchozí jednotky doplní plnič, jednotka zdroje se stejným kódem se na
     * výchozí zmapuje a vlastní jednotka dostane „založit“ — jednotka navíc
     * s kódem a původem (D137, D138).
     */
    public function testOwnUnitsOfTheSourceJoinTheDefaultsOfShipard(): void
    {
        $this->prepareWithOwnUnit();
        // Mapa oblast ke způsobu „ze zdroje“ nepustí — ani návrhem „založit“.
        try {
            $this->areaModes(null, $this->fills())->change(self::UNITS_AREA, AreaMode::Source, self::USER);
            $this->fail('Oblast Jednotky nemá jít plnit ze zdroje ani s mapou.');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::NO_SOURCE_MODE, $e->rule);
        }

        $this->mode(self::UNITS_AREA, AreaMode::Standard);
        // Cíl staví výchozí data — „založit“ se nenavrhuje (D91); nepoužitá jednotka má návrh „nepřevádět“.
        $this->assertSame(
            ['U' => 'unmapped/-/-/-', 'bal' => 'unmapped/-/-/-', 'old' => 'proposed/skip/-/unused', 'os' => 'unmapped/-/-/-'],
            $this->decisions(self::UNITS_AREA),
        );
        $this->assertSame(AreaState::ToConvert, $this->state(self::UNITS_AREA));
        $result = $this->convert(self::UNITS_AREA);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame([1, 0], [$result->standardRows, $result->count(AreaDiffGroup::Create)]);
        // Výchozí jednotka: kód = systémový kód, bez původu — patří lidem.
        $this->assertSame(['U'], array_keys($this->units()));
        $this->assertSame([$this->prefix . 'U', null], [$this->units()['U']['system_code'], $this->units()['U']['source_kind']]);

        // Po doplnění se mapa obnovila: jednotka se stejným kódem má návrh „stejný kód“.
        $this->refresher()->refresh($this->code);
        $this->assertSame(
            ['U' => 'proposed/map/@U/sameCode', 'bal' => 'unmapped/-/-/-', 'old' => 'proposed/skip/-/unused', 'os' => 'unmapped/-/-/-'],
            $this->decisions(self::UNITS_AREA),
        );
        $this->assertSame(AreaState::ToDecide, $this->state(self::UNITS_AREA));
        $this->approveProposals(self::UNITS_AREA);

        // Vlastní jednotky: jedna „založit“, druhá zmapovaná na výchozí jednotku.
        $saved = $this->decide(self::UNITS_AREA, 'os', 'create');
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $saved = $this->decide(self::UNITS_AREA, 'bal', 'map', '@' . $this->prefix . 'U');
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $this->assertSame(AreaState::ToConvert, $this->state(self::UNITS_AREA));

        $result = $this->convert(self::UNITS_AREA);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame([1, 0], [$result->count(AreaDiffGroup::Create), $result->standardRows]);
        $this->assertSame(['U', 'os'], array_keys($this->units()));
        $own = $this->units()['os'];
        $this->assertSame(
            [$this->prefix . 'os', 'Osobohodina', 'os/h', 'time', null, self::KIND, $this->prefix . 'os', 40],
            [$own['code'], $own['name'], $own['shortcut'], $own['quantity'], $own['system_code'], $own['source_kind'], $own['source_ref'], (int) $own['docState']],
        );
        $status = $this->converter()->status($this->source())->area(self::UNITS_AREA);
        $this->assertSame([AreaState::Ready, 0], [$status?->state, $status?->lineageRows], 'řádek schváleného „založit“ nejsou data z jiného způsobu');

        // Druhý běh nic nezapíše.
        $again = $this->convert(self::UNITS_AREA);
        $this->assertSame([0, 0, true], [$again->operations(), $again->standardRows, $again->isClean()]);
    }

    /** „Založit“ na kód výchozí jednotky je konflikt — výchozí řádek zůstává (D91). */
    public function testCreateOnTheCodeOfADefaultUnitIsAConflict(): void
    {
        $this->prepareWithOwnUnit();
        $this->mode(self::UNITS_AREA, AreaMode::Standard);
        $this->convert(self::UNITS_AREA);
        // Rozhodnutí zapsané napřímo — formulář „založit“ na klíč výchozích dat nenabídne.
        $this->store->updateEntry((int) $this->entries(self::UNITS_AREA)['U']['id'], ['state' => 'approved', 'action' => 'create', 'target_ref' => null]);

        $result = $this->convert(self::UNITS_AREA);

        $this->assertSame(['conflict U'], $this->findingsOf($result));
        $this->assertSame([null, 'Jednotka testu'], [$this->units()['U']['source_kind'], $this->units()['U']['name']]);

        // Vstup do způsobu „výchozí Shipardu“ takové „založit“ vrací na návrh.
        $this->mode(self::UNITS_AREA, AreaMode::Manual);
        $this->store->updateEntry((int) $this->entries(self::UNITS_AREA)['U']['id'], ['state' => 'approved', 'action' => 'create', 'target_ref' => null]);
        $this->mode(self::UNITS_AREA, AreaMode::Standard);
        $this->assertSame('proposed/map/@U/sameCode', $this->decisions(self::UNITS_AREA)['U']);
    }

    /** Položka bere jednotku z mapy jednotek: zmapovanou výchozí i vlastní založenou (D139). */
    public function testItemTakesItsUnitFromTheMapOfUnits(): void
    {
        $this->prepareWithOwnUnit();
        $this->mode(self::UNITS_AREA, AreaMode::Standard);
        $this->convert(self::UNITS_AREA);
        $this->refresher()->refresh($this->code);
        $this->approveProposals(self::UNITS_AREA);
        $this->convertKinds();
        $this->decideItems();

        // Jednotka položky I3 ještě není rozhodnutá — nález řeší mapa jednotek.
        $this->assertSame(['I3' => ['unit' => UnresolvedReference::UNDECIDED]], $this->unresolved());
        $saved = $this->decide(self::UNITS_AREA, 'os', 'create');
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $this->assertSame(['I3' => ['unit' => UnresolvedReference::NOT_CREATED]], $this->unresolved());
        $saved = $this->decide(self::UNITS_AREA, 'bal', 'skip');
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $result = $this->convert(self::UNITS_AREA);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame([], $this->unresolved());

        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $units = $this->units();
        $items = $this->items();
        $this->assertSame(
            ['I1' => (int) $units['U']['id'], 'I2' => (int) $units['U']['id'], 'I3' => (int) $units['os']['id']],
            array_map(static fn (array $row): int => (int) $row['unit'], array_intersect_key($items, ['I1' => 1, 'I2' => 1, 'I3' => 1])),
        );
        $this->assertSame(AreaState::Ready, $this->state());

        // Změna rozhodnutí v mapě jednotek je aktualizace položky.
        $saved = $this->decide(self::UNITS_AREA, 'os', 'map', '@' . $this->prefix . 'U');
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $this->assertSame(AreaState::ToConvert, $this->state());
        $this->assertTrue($this->convert()->isClean());
        $this->assertSame((int) $units['U']['id'], (int) $this->items()['I3']['unit']);
    }

    /**
     * Oblast převedená výchozími daty dřív, než zdroj dostal mapu jednotek:
     * po přibytí mapy jen čeká na rozhodnutí a nic nepřevádí sama (U2).
     */
    public function testUnitsConvertedBeforeTheMapOnlyWaitForDecisions(): void
    {
        $this->prepare();
        $this->convertUnits();
        (new AreaStore($this->db))->setLocked(self::UNITS_AREA, true, self::USER);
        $this->assertSame(AreaState::Done, $this->state(self::UNITS_AREA));

        // Konektor dostal mapu jednotek — obnova map přidá položky.
        $this->useUnitsMap();
        $this->refresher()->refresh($this->code);
        $this->assertSame(
            ['U' => 'proposed/map/@U/sameCode', 'bal' => 'unmapped/-/-/-', 'old' => 'proposed/skip/-/unused'],
            $this->decisions(self::UNITS_AREA),
        );
        // Zamčená oblast zůstává hotová a Převést nic nezapíše.
        $this->assertSame(AreaState::Done, $this->state(self::UNITS_AREA));
        $again = $this->convert(self::UNITS_AREA);
        $this->assertSame([0, 0, true], [$again->operations(), $again->standardRows, $again->isClean()]);
        $this->assertSame(['U'], array_keys($this->units()));

        // Odemčená čeká na rozhodnutí položek mapy; ani teď se nic nezakládá samo.
        (new AreaStore($this->db))->setLocked(self::UNITS_AREA, false, self::USER);
        $this->assertSame(AreaState::ToDecide, $this->state(self::UNITS_AREA));
        $this->assertSame(0, $this->convert(self::UNITS_AREA)->operations());
        $this->assertSame(['U'], array_keys($this->units()));
    }

    // ── Druhy položek ──────────────────────────────────────────────────────

    public function testItemKindsOfShipardGetTheTypesOfTheSourceMappedOnThem(): void
    {
        $this->prepare();
        $this->setAsideSystemKinds();
        $this->mode(self::KINDS, AreaMode::Standard);
        // Cíl tu staví výchozí data — „založit“ se nenavrhuje (D91) a systémové druhy ještě nejsou.
        $this->assertSame(
            ['A' => 'unmapped/-/-/-', 'S' => 'unmapped/-/-/-', 'X' => 'unmapped/-/-/-'],
            $this->decisions(self::KINDS),
        );
        // Typ je použitý, když jeho položku nese doklad převáděného období.
        $this->assertEquals(
            [['count' => 2, 'countTotal' => 2], ['count' => 1, 'countTotal' => 3], ['count' => 1, 'countTotal' => 1]],
            array_values(array_column($this->entries(self::KINDS), 'stats')),
        );

        $plan = $this->convert(self::KINDS, dryRun: true);
        $this->assertSame(2, $plan->standardRows);
        $this->assertSame([], $this->kinds(), 'suchý běh nic nezapsal');
        $this->assertTrue($this->convert(self::KINDS)->written);

        // Systémové druhy: kód je systémový kód, bez původu — patří lidem (D71).
        $kinds = $this->kinds();
        $this->assertSame(['A', 'S'], array_keys($kinds));
        $this->assertSame(
            [[$this->prefix . 'A', 2, null, 40], [$this->prefix . 'S', 0, null, 40]],
            array_map(
                static fn (array $row): array => [$row['system_code'], (int) $row['item_type'], $row['source_kind'], (int) $row['docState']],
                array_values($kinds),
            ),
        );

        // Po doplnění se mapa obnovila: typ se stejným kódem má návrh „stejný kód“, vlastní typ je k rozhodnutí.
        $this->assertSame(
            ['A' => 'proposed/map/@A/sameCode', 'S' => 'proposed/map/@S/sameCode', 'X' => 'unmapped/-/-/-'],
            $this->decisions(self::KINDS),
        );
        $this->assertSame(AreaState::ToDecide, $this->state(self::KINDS));
        $this->approveProposals(self::KINDS);

        // Vlastní typ dostane „založit“ — druh navíc s kódem, názvem, typem a původem.
        $saved = $this->decide(self::KINDS, 'X', 'create');
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $this->assertSame(AreaState::ToConvert, $this->state(self::KINDS));
        $result = $this->convert(self::KINDS);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame([1, 0], [$result->count(AreaDiffGroup::Create), $result->standardRows]);
        $own = $this->kinds()['X'];
        $this->assertSame(
            [$this->prefix . 'X', 'Vlastní typ', 3, null, self::KIND, $this->prefix . 'X', 40],
            [$own['code'], $own['name'], (int) $own['item_type'], $own['system_code'], $own['source_kind'], $own['source_ref'], (int) $own['docState']],
        );
        $status = $this->converter()->status($this->source())->area(self::KINDS);
        $this->assertSame([AreaState::Ready, 0], [$status?->state, $status?->lineageRows], 'řádek schváleného „založit“ nejsou data z jiného způsobu');

        // Druhý běh nic nezapíše.
        $again = $this->convert(self::KINDS);
        $this->assertSame([0, 0, true], [$again->operations(), $again->standardRows, $again->isClean()]);
    }

    /**
     * Návrh „druh téhož typu“ (#225 D18): kde se druhy neberou ze zdroje,
     * dostane typ položek zdroje navržený jediný živý systémový druh téhož
     * typu. Víc takových druhů, druh od lidí ani archivovaný návrh nedají.
     */
    public function testTypeOfTheSourceIsProposedTheOnlySystemKindOfItsType(): void
    {
        $this->prepare();
        $this->setAsideSystemKinds();
        $this->mode(self::KINDS, AreaMode::Standard);
        $this->convert(self::KINDS);
        // Vlastní typ zdroje (typ 3) nemá mezi výchozími druhy protějšek.
        $this->assertSame('unmapped/-/-/-', $this->decisions(self::KINDS)['X']);

        $only = $this->kindOfType('Q', 3);
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/map/@Q/sameType', $this->decisions(self::KINDS)['X']);
        // Stejný kód má přednost — typy se stejným kódem návrh nemění.
        $this->assertSame('proposed/map/@S/sameCode', $this->decisions(self::KINDS)['S']);

        // Schválení a zrušení rozhodnutí: návrh dává totéž pravidlo.
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, $this->plan(), $this->connectors());
        $map = $this->map(self::KINDS);
        $decisions->approve($this->entries(self::KINDS)['X'], $map, self::USER);
        $this->assertSame('approved/map/@Q/sameType', $this->decisions(self::KINDS)['X']);
        $definition = $this->connectors()->map(TestSystemConnector::KIND, self::KINDS);
        $decisions->reset($this->entries(self::KINDS)['X'], $map, $definition);
        $this->assertSame('proposed/map/@Q/sameType', $this->decisions(self::KINDS)['X']);

        // Druh od lidí (bez systémového kódu) se nepočítá — návrh zůstává.
        $this->kindOfType('P', 3, system: false);
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/map/@Q/sameType', $this->decisions(self::KINDS)['X']);

        // Dva systémové druhy téhož typu — není z čeho vybrat jediný.
        $second = $this->kindOfType('R', 3);
        $this->refresher()->refresh($this->code);
        $this->assertSame('unmapped/-/-/-', $this->decisions(self::KINDS)['X']);

        // Archivovaný druh kandidát není.
        $this->db->updateWhere(self::ITEM_KINDS, ['docState' => 70, 'docStateMain' => 4], '[id] = %i', $second);
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/map/@Q/sameType', $this->decisions(self::KINDS)['X']);
        $this->db->updateWhere(self::ITEM_KINDS, ['docState' => 70, 'docStateMain' => 4], '[id] = %i', $only);
        $this->refresher()->refresh($this->code);
        $this->assertSame('unmapped/-/-/-', $this->decisions(self::KINDS)['X']);

        // Ve způsobu „ze zdroje“ má druh vzniknout, ne splynout s jiným.
        $this->db->updateWhere(self::ITEM_KINDS, ['docState' => 40, 'docStateMain' => 3], '[id] = %i', $only);
        $this->mode(self::KINDS, AreaMode::Source);
        $this->assertSame('proposed/create/-/create', $this->decisions(self::KINDS)['X']);
    }

    /** „Založit“ na kód systémového druhu je konflikt — výchozí řádek zůstává. */
    public function testCreateOnTheCodeOfASystemKindIsAConflict(): void
    {
        $this->prepare();
        $this->mode(self::KINDS, AreaMode::Standard);
        $this->convert(self::KINDS);
        // Rozhodnutí zapsané napřímo — formulář „založit“ na klíč výchozích dat nenabídne.
        $this->store->updateEntry((int) $this->entries(self::KINDS)['S']['id'], ['state' => 'approved', 'action' => 'create', 'target_ref' => null]);

        $result = $this->convert(self::KINDS);

        $this->assertSame(['conflict S'], $this->findingsOf($result));
        $this->assertSame([null, 'Služba testu'], [$this->kinds()['S']['source_kind'], $this->kinds()['S']['name']]);
    }

    public function testItemKindsFromTheSourceAreCreatedFromItsTypes(): void
    {
        $this->prepare();
        $this->mode(self::KINDS, AreaMode::Source);
        $this->assertSame(
            ['A' => 'proposed/create/-/create', 'S' => 'proposed/create/-/create', 'X' => 'proposed/create/-/create'],
            $this->decisions(self::KINDS),
        );
        $this->approveProposals(self::KINDS);

        $result = $this->convert(self::KINDS);

        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        // Druhy jen z typů zdroje: žádný není systémový a všechny mají původ.
        $this->assertSame(
            ['A' => ['Účetní položky', 2, null, self::KIND], 'S' => ['Služby', 0, null, self::KIND], 'X' => ['Vlastní typ', 3, null, self::KIND]],
            array_map(
                static fn (array $row): array => [$row['name'], (int) $row['item_type'], $row['system_code'], $row['source_kind']],
                $this->kinds(),
            ),
        );
        $this->assertSame(AreaState::Ready, $this->state(self::KINDS));
    }

    /**
     * Konec režimu převodu (#185 D108): `ds-upgrade` pak pouští provisioning
     * druhů podle typu — vedle druhů převedených ze zdroje vznikne systémový
     * druh jen typu, který žádný druh nemá, a nic se nezdvojí.
     *
     * Sdílený zdroj dat testů systémové druhy má. Čistý zdroj dat převodu
     * tu proto vzniká uvnitř transakce, která se vždy vrátí.
     */
    public function testEndOfConversionAddsASystemKindOnlyToTheTypeWithoutAKind(): void
    {
        $this->prepare();
        $this->mode(self::KINDS, AreaMode::Source);
        $this->approveProposals(self::KINDS);
        $this->assertTrue($this->convert(self::KINDS)->written);
        $own = $this->kinds();
        $this->assertSame(['A' => 2, 'S' => 0, 'X' => 3], array_map(static fn (array $row): int => (int) $row['item_type'], $own));
        $before = (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n', self::ITEM_KINDS);

        $this->db->begin();
        try {
            $this->db->deleteWhere(self::ITEM_KINDS, '[code] IS NULL OR [code] NOT LIKE %s', $this->prefix . '%');
            $provisioner = ItemKindsProvisioner::forDefaultSeed($this->db);
            $this->assertNotNull($provisioner);

            // Typy služba, účetní a ostatní druh mají — chybí jen zásoba.
            $this->assertSame(['stock'], $provisioner->plan());
            $this->assertSame(['created' => 1, 'existing' => 3], $provisioner->provision()['kinds']);
            $this->assertSame([], $provisioner->plan(), 'druhý běh nic');
            $this->assertSame(['created' => 0, 'existing' => 4], $provisioner->provision()['kinds']);
            $this->assertSame(4, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n', self::ITEM_KINDS));
            $stock = $this->db->fetchRow('SELECT * FROM %n WHERE [system_code] = %s', self::ITEM_KINDS, 'stock');
            $this->assertSame(['stock', 1, null, 40], [$stock['code'], (int) $stock['item_type'], $stock['source_kind'], (int) $stock['docState']]);
            // Plnič „výchozí Shipardu“ by systémové druhy doplnil i tak.
            $this->assertSame(['service', 'accounting', 'other'], $provisioner->plan(ItemKindsRule::ByCode));

            // Výchozí druh typu: systémový, kde je, jinak druh převedený ze zdroje.
            $kinds = new ItemKinds($this->db);
            $this->assertSame(
                [(int) $own['S']['id'], (int) $stock['id'], (int) $own['A']['id'], (int) $own['X']['id']],
                [$kinds->defaultFor(0), $kinds->defaultFor(1), $kinds->defaultFor(2), $kinds->defaultFor(3)],
            );
            // Archivovaný druh výchozím není; systémový druh má před starším vlastním přednost.
            $this->db->updateWhere(self::ITEM_KINDS, ['docState' => 70], '[id] = %i', (int) $own['A']['id']);
            $this->assertNull($kinds->defaultFor(2));
            $this->db->updateWhere(self::ITEM_KINDS, ['docState' => 40], '[id] = %i', (int) $own['A']['id']);
            $this->db->updateWhere(self::ITEM_KINDS, ['item_type' => 1], '[id] = %i', (int) $own['X']['id']);
            $this->assertSame((int) $stock['id'], $kinds->defaultFor(1), 'vlastní druh typu zásoba má nižší id');
            $this->assertLessThan((int) $stock['id'], (int) $own['X']['id']);
            $this->db->updateWhere(self::ITEM_KINDS, ['item_type' => 3], '[id] = %i', (int) $own['X']['id']);

            // Výměnný formát: kód vlastního druhu, systémový kód i druh podle typu.
            $resolver = new KindResolver($this->db->getDibiConnection());
            $byCode = $resolver->resolve(['code' => $this->prefix . 'A']);
            $this->assertSame([ResolveStatus::Matched, (int) $own['A']['id'], 'code'], [$byCode->status, $byCode->matchedId, $byCode->matchedBy]);
            $system = $resolver->resolve(['code' => 'stock']);
            $this->assertSame([(int) $stock['id'], 'code'], [$system->matchedId, $system->matchedBy]);
            $byType = $resolver->resolve(['itemType' => 2]);
            $this->assertSame([(int) $own['A']['id'], 'itemTypeFallback'], [$byType->matchedId, $byType->matchedBy]);
            // Systémový kód, který zdroj dat nemá, se nenajde — a nový druh ho smí převzít.
            $new = $resolver->resolve(['code' => 'accounting', 'name' => 'Účetní položka ' . $this->prefix, 'itemType' => 2]);
            $this->assertSame([ResolveStatus::CanCreate, 'accounting'], [$new->status, $new->createPayload['code'] ?? null]);
            // Druh v koši se podle kódu nenajde a jeho kód nový druh nedostane.
            $this->db->updateWhere(self::ITEM_KINDS, ['docState' => 90], '[id] = %i', (int) $own['A']['id']);
            $this->assertSame(ResolveStatus::NotFound, $resolver->resolve(['code' => $this->prefix . 'A'])->status);
            $taken = $resolver->resolve(['code' => $this->prefix . 'A', 'name' => 'Jiný druh ' . $this->prefix]);
            $this->assertSame(ResolveStatus::CanCreate, $taken->status);
            $this->assertArrayNotHasKey('code', $taken->createPayload);
        } finally {
            $this->db->rollback();
        }
        $this->assertSame($before, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n', self::ITEM_KINDS), 'transakce se vrátila');
    }

    /** Export položky nese kód druhu — i vlastního — a resolver podle něj druh najde. */
    public function testExportedItemCarriesTheCodeOfItsKind(): void
    {
        $this->prepareItems();
        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $items = $this->items();
        $kinds = $this->kinds();

        $exporter = new ItemExporter($this->db->getDibiConnection());
        $exported = [];
        foreach ($exporter->exportByIds([(int) $items['I1']['id'], (int) $items['I3']['id']]) as $record) {
            $exported[$record->id] = $record->data['kind'];
        }

        // I1 je v systémovém druhu testu (kód = systémový kód), I3 ve vlastním druhu.
        $this->assertSame(
            ['code' => $this->prefix . 'S', 'name' => 'Služba testu', 'itemType' => 0],
            $exported[(int) $items['I1']['id']],
        );
        $this->assertSame(
            ['code' => $this->prefix . 'X', 'name' => 'Vlastní typ', 'itemType' => 3],
            $exported[(int) $items['I3']['id']],
        );
        $this->assertNull($kinds['X']['system_code']);

        $resolver = new KindResolver($this->db->getDibiConnection());
        foreach (['I1' => 'S', 'I3' => 'X'] as $item => $kind) {
            $resolved = $resolver->resolve(['code' => $exported[(int) $items[$item]['id']]['code']]);
            $this->assertSame([(int) $kinds[$kind]['id'], 'code'], [$resolved->matchedId, $resolved->matchedBy], $item);
        }
    }

    // ── Položky ────────────────────────────────────────────────────────────

    public function testItemsUsedInThePeriodAreProposedToCreate(): void
    {
        $this->prepare();
        $this->mode(self::AREA, AreaMode::Source);

        // D106: použitá v převáděném období „založit“, ostatní „nepoužito“; kandidát „stejný kód“ není.
        $this->assertSame(
            [
                'I1' => 'proposed/create/-/create',
                'I2' => 'proposed/create/-/create',
                'I3' => 'proposed/create/-/create',
                'I4' => 'proposed/create/-/create',
                'I5' => 'proposed/skip/-/unused',
                'I6' => 'proposed/skip/-/unused',
            ],
            $this->decisions(self::AREA),
        );
        $entries = $this->entries(self::AREA);
        $this->assertEquals(
            ['count' => 2, 'countTotal' => 2, 'firstUse' => '2023-02-14', 'lastUse' => '2023-09-30', 'lastUseTotal' => '2023-09-30'],
            $entries['I1']['stats'],
        );
        $this->assertEquals(['count' => 0, 'countTotal' => 2, 'lastUseTotal' => '2022-06-20'], $entries['I5']['stats']);
        // Druh, jednotku a účet posílá konektor odkazem; typ položky neposílá — určuje ho druh.
        $this->assertSame(
            [
                'code' => $this->prefix . 'I2',
                'name' => 'Spotřeba materiálu',
                'item_kind' => ['map' => 'itemKinds', 'key' => $this->prefix . 'A'],
                'unit' => ['ref' => '@system_code:' . $this->prefix . 'U'],
                'accounting_account' => ['map' => 'accounts', 'key' => $this->account('501')],
            ],
            $entries['I2']['create_values'],
        );
        $this->assertArrayNotHasKey('accounting_account', $entries['I1']['create_values']);
    }

    public function testItemsWaitForTheirUnitAndKindAndAreCreatedThroughTheirDocument(): void
    {
        $this->prepare();
        $this->decideItems();

        // Jednotky ani druhy v cíli nejsou — položky nemají na co odkázat.
        $waiting = ['item_kind' => UnresolvedReference::UNDECIDED, 'unit' => UnresolvedReference::NOT_FOUND];
        $this->assertSame(['I1' => $waiting, 'I2' => $waiting, 'I3' => $waiting, 'I4' => $waiting], $this->unresolved());
        $result = $this->convert();
        $this->assertSame(['unresolved' => 4], self::counts($result));
        $this->assertSame(['unresolved I1', 'unresolved I2', 'unresolved I3', 'unresolved I4'], $this->findingsOf($result));
        $this->assertSame([], $this->items());
        // Nic k zápisu, jen nevyřešené odkazy: „Nejde převést“, ne „K převedení“ (#225 D19).
        $this->assertSame(AreaState::Findings, $this->state());

        // Převedené Jednotky odkaz `@system_code:…` vyřeší.
        $this->convertUnits();
        $this->assertSame(['item_kind' => UnresolvedReference::UNDECIDED], $this->unresolved()['I1']);

        // Druhy: typy zmapované na systémové druhy, vlastní typ založený.
        $this->convertKinds();
        $this->assertSame([], $this->unresolved());
        $plan = $this->convert(dryRun: true);
        $this->assertSame(['create' => 4], self::counts($plan));
        $this->assertTrue($plan->isClean());
        $this->assertSame([], $this->items());

        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame(['create' => 4], self::counts($result));

        // Položky V pořádku s původem; typ určil druh (konektor ho neposílá).
        $kinds = $this->kinds();
        $unitId = (int) $this->unit()['id'];
        $expect = fn (string $kind, int $type, string $name, ?string $account): array => [
            $name, (int) $kinds[$kind]['id'], $type, $unitId, $account === null ? null : $this->accountId($account), self::KIND, 40,
        ];
        $this->assertSame(
            [
                'I1' => $expect('S', 0, 'Konzultace', null),
                'I2' => $expect('A', 2, 'Spotřeba materiálu', '501'),
                'I3' => $expect('X', 3, 'Poštovné', null),
                'I4' => $expect('A', 2, 'Ostatní služby', '518'),
            ],
            array_map(
                static fn (array $row): array => [
                    $row['name'], (int) $row['item_kind'], (int) $row['item_type'], (int) $row['unit'],
                    $row['accounting_account'] === null ? null : (int) $row['accounting_account'], $row['source_kind'], (int) $row['docState'],
                ],
                $this->items(),
            ),
        );
        $this->assertSame($this->prefix . 'I1', $this->items()['I1']['code']);
        $this->assertSame(AreaState::Ready, $this->state());

        // Druhý běh nic nezapíše.
        $before = $this->items();
        $again = $this->convert();
        $this->assertSame([0, true, ['unchanged' => 4]], [$again->operations(), $again->isClean(), self::counts($again)]);
        $this->assertEquals($before, $this->items());

        // Krok je hotový, až jsou hotové všechny tři oblasti.
        $locks = new AreaLocks($this->db, $this->plan());
        foreach ([self::UNITS_AREA, self::KINDS, self::AREA] as $area) {
            $this->assertNotSame(StepState::Done, $this->stepState());
            $locks->lock($this->converter()->status($this->source()), $area, self::USER);
        }
        $this->assertSame(StepState::Done, $this->stepState());
    }

    public function testNewSnapshotUpdatesTheChangedItem(): void
    {
        $this->prepareItems();
        $this->convert();
        $id = (int) $this->items()['I1']['id'];

        // Druhý snímek: položka I1 má jiný název.
        $this->loadSnapshot('converter-next.sql');
        $this->refresher()->refresh($this->code);
        $this->assertSame(AreaState::ToConvert, $this->state());

        $result = $this->convert();

        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame(['update' => 1, 'unchanged' => 3], self::counts($result));
        $this->assertSame([$id, 'Konzultace a poradenství'], [(int) $this->items()['I1']['id'], $this->items()['I1']['name']]);
        $this->assertSame(AreaState::Ready, $this->state());
    }

    /** Účetní položka, jejíž účet mapa účtů nepřevádí, je nález — vyřeší ho rozhodnutí v mapě účtů. */
    public function testItemWhoseAccountIsNotConvertedIsAFinding(): void
    {
        $this->prepareItems();
        $this->decideAccount('518', 'skip');

        $result = $this->convert();

        $this->assertSame(['create' => 3, 'unresolved' => 1], self::counts($result));
        $this->assertSame(['unresolved I4'], $this->findingsOf($result));
        $this->assertSame(
            'Záznam nejde zapsat — Účet: ' . $this->account('518') . ' — Ostatní služby se podle mapy Účty nepřevádí.',
            $result->findings[0]->message,
        );
        $this->assertSame(['I4' => ['accounting_account' => UnresolvedReference::NOT_CONVERTED]], $this->unresolved());
        $this->assertSame(['I1', 'I2', 'I3'], array_keys($this->items()));
        // Převést už nemá co zapsat — oblast není „k převedení“ bez tlačítka (#225 D19).
        $this->assertSame(AreaState::Findings, $this->state());
        try {
            (new AreaLocks($this->db, $this->plan()))->lock($this->converter()->status($this->source()), self::AREA, self::USER);
            $this->fail('Oblast s nevyřešeným odkazem nemá jít označit za hotovou.');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::NOT_READY, $e->rule);
        }

        // Rozhodnutí v mapě účtů nález vyřeší — mapa položek se nemění.
        $this->decideAccount('518', 'map', $this->account('518'));
        $result = $this->convert();
        $this->assertTrue($result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame($this->accountId('518'), (int) $this->items()['I4']['accounting_account']);
        $this->assertSame(AreaState::Ready, $this->state());
    }

    /**
     * Průchod převodem (#225 D19): položka s konfliktem kódu vedle položky,
     * jejíž účet se nepřevádí. Oblast má v každém kroku hlavní tlačítko —
     * dřív zůstala „K převedení“ s nulou zápisů a bez tlačítka.
     */
    public function testConflictNextToAnUnresolvedReferenceAlwaysHasAButton(): void
    {
        $this->prepareItems();
        $this->decideAccount('518', 'skip');
        $this->assertTrue($this->decide(self::AREA, 'I6', 'create')->isSuccess());
        $row = fn (): array => $this->pageItems('items', $this->connectors(), $this->fills())[self::AREA];
        $conflictEntry = ['table' => MapStore::ENTRIES, 'recordId' => (int) $this->entries(self::AREA)['I6']['id']];

        // Je co zapsat: hlavní Převést, konflikt vedlejší a ve větě řádku — i před prvním Převést.
        $item = $row();
        $this->assertSame('imports.core.convert', $item['action']['id']);
        $this->assertSame(
            [ResolveConflictAction::ID, 'secondary', 'Vyřešit konflikt (1)', $conflictEntry],
            [$item['secondary']['id'], $item['secondary']['variant'], $item['secondary']['label'], $item['secondary']['target']],
        );
        $this->assertStringEndsWith(' · Konflikty k vyřešení: 1 — Převést je nezmění.', (string) $item['meta']);
        $this->assertNotContains('Konflikt (1)', array_column($item['badges'], 'label'));

        // Po Převést zbývá konflikt a nevyřešený odkaz: Vyřešit konflikt, vedle něj co nejde převést.
        $this->convert();
        $area = $this->converter()->status($this->source())->area(self::AREA);
        $this->assertSame(
            [AreaState::Conflict, 0, 1, 1, 1],
            [$area?->state, $area?->operations(), $area?->conflictsToResolve(), $area?->stuckFindings(), $area?->findingsToShow()],
        );
        $item = $row();
        $this->assertSame([['label' => 'Konflikt (1)', 'style' => 'cancelled']], $item['badges']);
        $this->assertSame([ResolveConflictAction::ID, 'primary', $conflictEntry], [$item['action']['id'], $item['action']['variant'], $item['action']['target']]);
        $areaId = (int) $this->area(self::AREA)['id'];
        $this->assertSame(
            ['showFindings', 'secondary', 'Ukázat, co nejde převést (1)', ['viewerId' => 'imports.core.areas', 'recordId' => $areaId, 'tabId' => 'plan']],
            [$item['secondary']['id'], $item['secondary']['variant'], $item['secondary']['label'], $item['secondary']['target']],
        );
        $reason = 'Účet: ' . $this->account('518') . ' — Ostatní služby se podle mapy Účty nepřevádí.';
        $this->assertStringEndsWith(' · 1 položka nejde převést: ' . $this->prefix . 'I4 — Ostatní služby — ' . $reason, (string) $item['meta']);
        // Rada oblasti — tutéž čte Další krok, když převod stojí na ní.
        $this->assertSame([AreaAdvice::ResolveConflicts, NextStep::ResolveConflicts], [AreaAdvice::ofArea($area), AreaAdvice::ofArea($area)?->nextStep()]);

        // Konflikt vyřešený: zbývá jen nález — vlastní stav, štítek a tlačítko, žádná rada Převést.
        $this->assertTrue($this->decide(self::AREA, 'I6', 'map', '@' . $this->prefix . 'I1')->isSuccess());
        $this->assertSame(AreaState::Findings, $this->state());
        $item = $row();
        $this->assertSame([['label' => 'Nejde převést (1)', 'style' => 'cancelled']], $item['badges']);
        $this->assertSame(['showFindings', 'primary', 'Ukázat, co nejde převést (1)'], [$item['action']['id'], $item['action']['variant'], $item['action']['label']]);
        $this->assertEmpty($item['secondary'] ?? null);
        $this->assertNotContains('imports.core.convert', [$item['action']['id'], ...array_column($item['actions'], 'id')]);
        $this->assertSame(AreaAdvice::ShowFindings, AreaAdvice::ofArea($this->converter()->status($this->source())->area(self::AREA)));

        // Plán převodu oblasti: řádek nálezu vede na položku mapy a říká obě cesty — Účty jsou hotové.
        $detail = $this->viewer(AreasViewer::class, AreaStore::TABLE)->renderDetail($areaId);
        $this->assertSame([['label' => 'Nejde převést', 'style' => 'cancelled']], $detail['badges']);
        $found = null;
        $plan = array_column($detail['tabs'], 'content', 'id')['plan'] ?? [];
        $walk = function (array $node) use (&$walk, &$found): void {
            if (($node['type'] ?? null) === 'table') {
                foreach ($node['rows'] as $planRow) {
                    $found = ($planRow['key'] ?? null) === $this->prefix . 'I4' ? [$planRow, $node['columns']] : $found;
                }
                return;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($plan);
        $this->assertNotNull($found, 'nález v plánu převodu oblasti');
        [$planRow, $columns] = $found;
        // Odkaz otevírá Položky map (#225 D24): mapa oblasti ve filtru, záznam otevřený
        // a seznam na záložce, kde položka je — schválené „založit“ je mezi Vybranými.
        $entry = $this->entries(self::AREA)['I4'];
        $this->assertSame(
            ['kind' => 'open_viewer', 'target' => [
                'viewerId' => 'imports.core.mapEntries',
                'recordId' => (int) $entry['id'],
                'filters' => ['map' => (string) (int) $entry['map']],
                'tab' => EntryTabs::CHOSEN,
            ]],
            $planRow['_action'],
        );
        // Seznam položku na té záložce opravdu má — odkaz i seznam se ptají téhož pravidla.
        $listed = $this->viewer(MapEntriesViewer::class, MapStore::ENTRIES)->selectRows(null, [
            ['id' => 'map', 'value' => (string) (int) $entry['map']],
            ['id' => 'bottomTab', 'value' => $planRow['_action']['target']['tab']],
        ], 0);
        $this->assertContains((int) $entry['id'], array_map('intval', array_column($listed, 'id')));
        $this->assertTrue(array_column($columns, 'link', 'id')['label'] ?? false);
        $this->assertSame(
            'Záznam nejde zapsat — ' . $reason . ' Rozhodni jinak tuhle položku, nebo v oblasti Účty rozhodni jinak hodnotu '
            . $this->account('518') . ' — Ostatní služby — ta oblast je hotová, nejdřív ji odemkni.',
            $planRow['note'],
        );

        // Rozhodnutí v mapě účtů nález vyřeší a oblast jde dokončit.
        $this->decideAccount('518', 'map', $this->account('518'));
        $this->assertSame('imports.core.convert', $row()['action']['id']);
        $this->assertTrue($this->convert()->isClean());
        $this->assertSame(AreaState::Ready, $this->state());
    }

    // ── Položka bez účtu, když se nepřevádějí doklady (#225 D7) ─────────────

    /** Doklady se nepřevádějí — účet položky smí zůstat prázdný. */
    private function withoutDocuments(): void
    {
        (new AreaStore($this->db))->setMode(self::AREA_DOCUMENTS, AreaMode::Skip, self::USER);
    }

    /** Položka mapy účtů zpět bez rozhodnutí (zapsané napřímo — oblast Účty je zamčená). */
    private function undecideAccount(string $synthetic): void
    {
        $this->store->updateEntry((int) $this->entries(self::ACC)[$synthetic]['id'], ['state' => 'proposed', 'action' => 'create', 'target_ref' => null]);
    }

    /** @return array<string, ?int> účet položek testu v cíli */
    private function itemAccounts(): array
    {
        return array_map(static fn (array $row): ?int => $row['accounting_account'] === null ? null : (int) $row['accounting_account'], $this->items());
    }

    /** @return array<string, string> upozornění dialogu Přestavět z rozhodnutí: id → text */
    private function rebuildNotices(): array
    {
        $action = new class extends RebuildAction {
            protected function resetCounts(RecordActionContext $context): ?array
            {
                return null;
            }
        };
        $context = new RecordActionContext(RawRegistry::SOURCES, $this->db, $this->config, $this->dsConfig, 'cs', userId: self::USER, isAdmin: true, tables: $this->tables);
        $notices = [];
        foreach ($action->describe(RawRegistry::SOURCES, $this->source(), $context)->toArray()['dialog']['fields'] as $field) {
            if ($field['type'] === 'notice') {
                $notices[(string) $field['id']] = (string) $field['text'];
            }
        }
        return $notices;
    }

    private function areaDiff(): ?AreaDiff
    {
        return $this->converter()->status($this->source())->area(self::AREA)?->diff;
    }

    public function testWithoutDocumentsAnItemIsCreatedWithoutItsUndecidedAccount(): void
    {
        $this->prepareItems();
        $this->undecideAccount('518');

        // S Doklady v rozsahu je nerozhodnutý účet nález jako dřív.
        $this->assertSame(['I4' => ['accounting_account' => UnresolvedReference::UNDECIDED]], $this->unresolved());

        $this->withoutDocuments();
        $this->assertSame([], $this->unresolved());
        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame(['create' => 4], self::counts($result));
        $this->assertSame(['I1' => null, 'I2' => $this->accountId('501'), 'I3' => null, 'I4' => null], $this->itemAccounts());

        // Oblast je vyrovnaná a jde označit Hotovo — na účet se nečeká.
        $this->assertSame(AreaState::Ready, $this->state());
        $again = $this->convert();
        $this->assertSame([0, true], [$again->operations(), $again->isClean()]);
        $locks = new AreaLocks($this->db, $this->plan());
        foreach ([self::UNITS_AREA, self::KINDS, self::AREA] as $area) {
            $locks->lock($this->converter()->status($this->source()), $area, self::USER);
        }
        $this->assertSame(StepState::Done, $this->stepState());

        // Pozdější rozhodnutí v mapě účtů prázdný účet doplní — i v hotové oblasti.
        $this->decideAccount('518', 'map', $this->account('518'));
        $this->assertSame(AreaState::LockedToConvert, $this->state());
        $result = $this->convert();
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame(['update' => 1, 'unchanged' => 3], self::counts($result));
        $this->assertSame($this->accountId('518'), $this->itemAccounts()['I4']);

        // Účet „nepřevádět“ je totéž co bez rozhodnutí: řádek se nemění, účet zůstává.
        $this->decideAccount('518', 'skip');
        $result = $this->convert();
        $this->assertSame([0, true], [$result->operations(), $result->isClean()]);
        $this->assertSame($this->accountId('518'), $this->itemAccounts()['I4']);
    }

    public function testAccountFilledInByHandSurvivesTheConversion(): void
    {
        $this->prepareItems();
        $this->withoutDocuments();
        $this->undecideAccount('518');
        $this->assertTrue($this->convert()->isClean());
        $this->assertSame(0, $this->areaDiff()?->keptValues());

        // Člověk doplní účet položce bez účtu (I4) a změní ho položce s účtem (I2).
        $manual = $this->prefix . 'M';
        $this->targetAccount($manual);
        $manualId = (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [number] = %s', self::ACCOUNTS, $manual);
        $this->db->updateWhere(self::ITEMS, ['accounting_account' => $manualId], '[id] IN %in', [(int) $this->items()['I4']['id'], (int) $this->items()['I2']['id']]);

        // Převést účty nemění; plán je vyrovnaný a ví, kolik hodnot je doplněných ručně.
        $result = $this->convert();
        $this->assertSame([0, true, ['unchanged' => 4]], [$result->operations(), $result->isClean(), self::counts($result)]);
        $this->assertSame(['I2' => $manualId, 'I4' => $manualId], array_intersect_key($this->itemAccounts(), ['I2' => 1, 'I4' => 1]));
        $this->assertSame(2, $this->areaDiff()?->keptValues());
        $this->assertSame(AreaState::Ready, $this->state());
        // Přestavba z rozhodnutí je nezachová — dialog akce to říká i s počtem.
        $this->assertSame(
            'Hodnoty doplněné ručně, které rozhodnutí v mapách neznají: 2 (účet položky). Přestavba je nezachová — chceš-li je, rozhodni účty nejdřív v mapě.',
            $this->rebuildNotices()['keptValues'] ?? null,
        );

        // Ani pozdější rozhodnutí v mapě účtů ručně doplněný účet nepřepíše.
        $this->decideAccount('518', 'map', $this->account('518'));
        $result = $this->convert();
        $this->assertSame([0, true], [$result->operations(), $result->isClean()]);
        $this->assertSame($manualId, $this->itemAccounts()['I4']);
        $this->assertSame(2, $this->areaDiff()?->keptValues());

        // Ostatní hodnoty řádku se srovnávají dál — účet se jich netýká.
        $this->db->updateWhere(self::ITEMS, ['name' => 'Jiný název'], '[id] = %i', (int) $this->items()['I4']['id']);
        $result = $this->convert();
        $this->assertSame(['update' => 1, 'unchanged' => 3], self::counts($result));
        $this->assertSame(['Ostatní služby', $manualId], [$this->items()['I4']['name'], $this->itemAccounts()['I4']]);

        // S Doklady v rozsahu platí rozhodnutí map: účet se srovná.
        (new AreaStore($this->db))->setMode(self::AREA_DOCUMENTS, AreaMode::Undecided, self::USER);
        $this->assertSame(0, $this->areaDiff()?->keptValues());
        $this->assertArrayNotHasKey('keptValues', $this->rebuildNotices());
        $result = $this->convert();
        $this->assertSame(['update' => 2, 'unchanged' => 2], self::counts($result));
        $this->assertSame(
            ['I2' => $this->accountId('501'), 'I4' => $this->accountId('518')],
            array_intersect_key($this->itemAccounts(), ['I2' => 1, 'I4' => 1]),
        );
    }

    /** @return array<string, mixed> buňky řádku položky mapy účtů v seznamu Položky map */
    private function accountEntryCells(string $synthetic): array
    {
        $viewer = $this->viewer(MapEntriesViewer::class, MapStore::ENTRIES);
        return $viewer->renderGridRow($viewer->gridRecord((int) $this->entries(self::ACC)[$synthetic]['id']) ?? [])['cells'];
    }

    /**
     * Účet doplněný ručně u položky je po přidání Dokladů **návrh** pro
     * starý účet (#225 D15) — rozhodnutí v mapě ho pak nepřepíše naslepo.
     * Bez Dokladů se nenavrhuje nic (odkaz smí být prázdný), rozhodnutá
     * položka se nemění a různé účty u položek návrh nedají.
     */
    public function testAccountFilledInByHandIsProposedOnceDocumentsAreConverted(): void
    {
        $this->prepareItems();
        $this->withoutDocuments();
        $this->undecideAccount('518');
        // Účet se stejným číslem v cíli není — přesná shoda kódu má před doplněnou hodnotou přednost.
        $this->db->deleteWhere(self::ACCOUNTS, '[number] = %s', $this->account('518'));
        $this->assertTrue($this->convert()->isClean());

        $manual = $this->prefix . 'M';
        $this->targetAccount($manual);
        $manualId = (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [number] = %s', self::ACCOUNTS, $manual);
        // I4 odkazuje na starý účet 518 (bez rozhodnutí), I2 na 501 (rozhodnutý).
        $this->db->updateWhere(self::ITEMS, ['accounting_account' => $manualId], '[id] IN %in', [(int) $this->items()['I4']['id'], (int) $this->items()['I2']['id']]);

        // Bez Dokladů pravidlo prázdného odkazu platí — obnova nic nenavrhne.
        $this->refresher()->refresh($this->code);
        $this->assertNotSame('filledIn', $this->entries(self::ACC)['518']['proposed_by']);

        // Doklady přibyly: starý účet dostane návrh na účet doplněný u položky.
        (new AreaStore($this->db))->setMode(self::AREA_DOCUMENTS, AreaMode::Undecided, self::USER);
        $this->refresher()->refresh($this->code);
        $entry = $this->entries(self::ACC)['518'];
        $this->assertSame(['proposed', 'map', '@' . $manual, 'filledIn'], [$entry['state'], $entry['action'], $entry['target_ref'], $entry['proposed_by']]);
        $cells = $this->accountEntryCells('518');
        $this->assertSame('Doplněno u položek, které na něj odkazují', $cells['reason']);
        // Rozhodnutá položka (501 → účet testu) se nemění, i když má položka jiný účet.
        $decided = $this->entries(self::ACC)['501'];
        $this->assertSame(['approved', '@' . $this->account('501')], [$decided['state'], $decided['target_ref']]);

        // Druhá obnova nic nemění; zrušené rozhodnutí se vrátí k témuž návrhu.
        $this->refresher()->refresh($this->code);
        $this->assertSame('filledIn', $this->entries(self::ACC)['518']['proposed_by']);
        (new AreaStore($this->db))->setLocked(self::ACC, false, self::USER);
        (new EntryDecisions($this->db, $this->targets(), $this->config, $this->plan(), $this->connectors()))
            ->reset($this->entries(self::ACC)['518'], $this->map(self::ACC), $this->connectors()->map(TestSystemConnector::KIND, self::ACC));
        $entry = $this->entries(self::ACC)['518'];
        $this->assertSame(['proposed', '@' . $manual, 'filledIn'], [$entry['state'], $entry['target_ref'], $entry['proposed_by']]);

        // Schválený návrh je rozhodnutí: Převést účet položky nechá, plán je vyrovnaný.
        $this->store->updateEntry((int) $entry['id'], ['state' => 'approved']);
        $this->convert();
        $this->assertSame($manualId, $this->itemAccounts()['I4']);
        $this->assertSame([], $this->unresolved());

        // Různé účty u položek téhož starého účtu návrh nedají — řekne to důvod.
        $this->store->updateEntry((int) $entry['id'], ['state' => 'unmapped', 'action' => null, 'target_ref' => null, 'proposed_by' => null]);
        $i2 = $this->entries(self::AREA)['I2'];
        $values = is_string($i2['create_values']) ? json_decode($i2['create_values'], true) : $i2['create_values'];
        $values['accounting_account'] = ['map' => self::ACC, 'key' => $this->entries(self::ACC)['518']['source_key']];
        $this->store->updateEntry((int) $i2['id'], ['create_values' => $values]);
        $this->db->updateWhere(self::ITEMS, ['accounting_account' => $this->accountId('501')], '[id] = %i', (int) $this->items()['I2']['id']);
        $proposals = FilledInProposals::load(
            $this->db,
            $this->targets(),
            $this->plan(),
            (new AreaStore($this->db))->mode(...),
            $this->map(self::ACC),
            TestSystemConnector::KIND,
            $this->config,
        );
        $key = (string) $this->entries(self::ACC)['518']['source_key'];
        $this->assertNull($proposals->targetFor($key));
        $this->assertTrue($proposals->differs($key));
        $this->assertSame(
            'U položek jsou různé účty: ' . implode(', ', $proposals->keysFor($key)),
            $this->accountEntryCells('518')['reason'],
        );
        $this->assertEqualsCanonicalizing([$manual, $this->account('501')], $proposals->keysFor($key));
    }

    // ── Doplnit účty položek (#225 D9) ─────────────────────────────────────

    private function accountsCard(): ItemAccountsCard
    {
        $ctx = $this->pageContext();
        return new ItemAccountsCard($ctx, $ctx->texts(ConversionPage::TEXTS_ITEM), new AreaTelling($ctx->config, $ctx->language));
    }

    /** @return array<string, mixed>|null karta Doplnit účty položek, jak ji dostane klient */
    private function accountsCardOf(): ?array
    {
        $card = $this->accountsCard();
        $plan = $this->converter()->status($this->source());
        return $card->card($plan, $card->remaining($plan))?->toArray();
    }

    /** @return list<array<string, mixed>> bloky těla karty po kontrole kontraktu stránek */
    private function accountsBody(): array
    {
        $body = $this->accountsCard()->body($this->converter()->status($this->source()));
        $this->assertNotNull($body);
        return PageContract::cardBody($body)['content']['blocks'];
    }

    private function setAccount(string $itemKey, int $accountId): RecordActionResult
    {
        $context = new RecordActionContext(
            self::ITEMS, $this->db, $this->config, $this->dsConfig, 'cs',
            userId: self::USER, isAdmin: false, documents: $this->documents, tables: $this->tables,
        );
        return (new SetItemAccountAction())->execute(
            self::ITEMS,
            $this->items()[$itemKey],
            new RecordActionInput([SetItemAccountAction::FIELD => $accountId]),
            $context,
        );
    }

    /**
     * Karta **Doplnit účty položek**: jen když se Položky převádějí bez
     * Dokladů; čeká na převod Položek, pak ukazuje účetní položky bez účtu
     * se starým účtem a výběrem, a po doplnění je hotová. Počet je týž jako
     * ve filtru „Účetní bez účtu“ v Položkách.
     */
    public function testCardOfItemAccountsWaitsListsTheItemsAndIsDone(): void
    {
        $this->prepareItems();
        $this->undecideAccount('518');
        $others = ItemsWithoutAccount::count($this->db);

        // S Doklady v rozsahu účet prázdný zůstat nesmí — karta není.
        $this->assertNull($this->accountsCardOf());

        // Bez Dokladů karta čeká, dokud Položky nejsou převedené.
        $this->withoutDocuments();
        $waiting = $this->accountsCardOf();
        $this->assertSame(
            ['itemAccounts', 'Doplnit účty položek', true, [['label' => 'Čeká na: Položky', 'style' => 'neutral']], false],
            [$waiting['id'], $waiting['title'], $waiting['muted'], $waiting['badges'], $waiting['lazy']],
        );
        $this->assertNull($this->accountsCard()->body($this->converter()->status($this->source())));

        // Převedeno: I4 je účetní položka bez účtu (518 není rozhodnutý), I2 účet má.
        $this->assertTrue($this->convert()->isClean());
        $this->assertSame($others + 1, ItemsWithoutAccount::count($this->db));
        $remaining = $this->accountsCardOf();
        $this->assertSame(
            [false, 'Doklad s takovou položkou se nezaúčtuje správně, dokud účet nedoplníš.', [['label' => 'Zbývá: ' . ($others + 1), 'style' => 'warning']], true],
            [$remaining['muted'], $remaining['subtitle'], $remaining['badges'], $remaining['lazy']],
        );

        $blocks = $this->accountsBody();
        $table = array_values(array_filter($blocks, static fn (array $block): bool => $block['type'] === 'table'))[0];
        $this->assertSame(['Kód', 'Název', 'Účet ve starém systému', 'Účet'], array_column($table['columns'], 'label'));
        $rows = array_column($table['rows'], null, 'code');
        $row = $rows[$this->prefix . 'I4'];
        $this->assertSame(['Ostatní služby', $this->entries(self::ACC)['518']['source_label']], [$row['name'], $row['old']]);
        $this->assertStringStartsWith($this->account('518'), $row['old']);
        $this->assertSame(
            [
                'action'      => ['id' => SetItemAccountAction::ID, 'target' => ['table' => self::ITEMS, 'recordId' => (int) $this->items()['I4']['id']]],
                'field'       => SetItemAccountAction::FIELD,
                'lookup'      => ['table' => self::ACCOUNTS, 'filter' => ['account_level' => 4]],
                'value'       => null,
                'resolved'    => null,
                'placeholder' => 'Vyber účet',
            ],
            $row['account']['choice'],
        );
        $this->assertArrayNotHasKey($this->prefix . 'I2', $rows, 'položka s účtem v tabulce není');
        // Položky se starým účtem jdou před položkami bez něj.
        $this->assertSame($this->prefix . 'I4', $table['rows'][0]['code']);

        // Odkaz otevírá Položky jako tabulku s filtrem — týž počet.
        $links = array_merge(...array_column(array_filter($blocks, static fn (array $block): bool => $block['type'] === 'actions'), 'items'));
        $this->assertSame(
            ['viewerId' => 'economy.items', 'filters' => ['account' => 'missing'], 'layout' => 'grid'],
            array_column($links, 'target', 'id')['openItemsWithoutAccount'],
        );
        // Účty jsou hotové (zamčené) — upozornění na přestavbu není.
        $this->assertSame([], array_filter($blocks, static fn (array $block): bool => $block['type'] === 'notice'));

        // Dokud oblast Účty hotová není, karta na přestavbu upozorní a odkáže do mapy účtů.
        (new AreaStore($this->db))->setLocked(self::ACC, false, self::USER);
        $blocks = $this->accountsBody();
        $notices = array_values(array_filter($blocks, static fn (array $block): bool => $block['type'] === 'notice'));
        $this->assertSame('warning', $notices[0]['tone']);
        $this->assertStringContainsString('nepřežije Přestavět z rozhodnutí', $notices[0]['text']);
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);

        // Stránka má kartu za kroky plánu a převod kvůli ní nedokončený není.
        $page = $this->buildPage(null, $this->connectors(), true, $this->fills());
        $ids = array_column($page['cards'], 'id');
        $this->assertContains('itemAccounts', $ids);
        $this->assertGreaterThan(array_search('items', $ids, true), array_search('itemAccounts', $ids, true));
        $this->assertNotNull($this->conversionPage(null, $this->connectors(), $this->fills())->cardBody($this->pageContext(), 'itemAccounts'));

        // Výběr účtu položku z karty odebere.
        $this->assertSame(RecordActionResult::SUCCESS, $this->setAccount('I4', $this->accountId('518'))->level);
        $this->assertSame($this->accountId('518'), $this->itemAccounts()['I4']);
        $this->assertSame($others, ItemsWithoutAccount::count($this->db));
        // Bez zbývajících položek je karta hotová (sdílený zdroj dat může mít cizí položky bez účtu — počet jde parametrem).
        $done = $this->accountsCard()->card($this->converter()->status($this->source()), 0)?->toArray();
        $this->assertSame(
            ['success', 'Všechny účetní položky mají účet.', [['label' => 'Dokončeno', 'style' => 'success']], false],
            [$done['tone'], $done['subtitle'], $done['badges'], $done['muted']],
        );
        if ($others === 0) {
            $this->assertSame([['type' => 'text', 'text' => 'Všechny účetní položky mají účet.']], $this->accountsBody());
        }
    }

    /** `setAccount` ukládá přes dokument položky: syntetický a archivovaný účet odmítne, jinou než účetní položku taky. */
    public function testSetAccountRefusesASyntheticAndAnArchivedAccount(): void
    {
        $this->prepareItems();
        $this->withoutDocuments();
        $this->undecideAccount('518');
        $this->assertTrue($this->convert()->isClean());

        $account = fn (string $number, int $level, int $state): int => $this->db->insertRow(self::ACCOUNTS, [
            'number' => $number, 'name' => 'Účet ' . $number, 'account_level' => $level,
            'g1' => substr($number, 0, 1), 'g2' => substr($number, 0, 2), 'g3' => substr($number, 0, 3),
            'docState' => $state, 'docStateMain' => $state === 40 ? 3 : 5,
        ]);
        $refused = function (string $itemKey, int $accountId): array {
            try {
                $this->setAccount($itemKey, $accountId);
            } catch (RecordActionValidationException $e) {
                return array_keys($e->fieldErrors());
            }
            $this->fail('akce účet přijala');
        };

        $this->assertSame([SetItemAccountAction::FIELD], $refused('I4', $account($this->prefix . 'S', 3, 40)), 'syntetický účet');
        $this->assertSame([SetItemAccountAction::FIELD], $refused('I4', $account($this->prefix . 'Z', 4, 70)), 'archivovaný účet');
        $this->assertSame([SetItemAccountAction::FIELD], $refused('I4', 0), 'bez účtu');
        $this->assertNull($this->itemAccounts()['I4']);

        // Služba účet nenese — akce se jí nenabízí a provedení odmítne.
        $context = new RecordActionContext(self::ITEMS, $this->db, $this->config, $this->dsConfig, 'cs', userId: self::USER, isAdmin: false, tables: $this->tables);
        $this->assertFalse((new SetItemAccountAction())->available(self::ITEMS, $this->items()['I1'], $context));
        $this->assertTrue((new SetItemAccountAction())->available(self::ITEMS, $this->items()['I4'], $context));
        $this->assertSame([RecordActionValidationException::FORM], $refused('I1', $this->accountId('501')), 'chyba akce, ne pole');
        $this->assertNull($this->itemAccounts()['I1']);

        // Aktivní analytický účet projde.
        $this->assertSame(RecordActionResult::SUCCESS, $this->setAccount('I4', $account($this->prefix . 'N', 4, 40))->level);
        $this->assertNotNull($this->itemAccounts()['I4']);
    }

    /** Výjimka je jen pro nerozhodnutý a nepřeváděný účet — jiný výsledek zůstává nálezem. */
    public function testOtherOutcomesOfTheAccountStayAFindingWithoutDocuments(): void
    {
        $this->prepareItems();
        $this->withoutDocuments();
        // Účet, který v aktivním snímku už není.
        $this->db->updateWhere(MapStore::ENTRIES, ['present' => 0], '[id] = %i', (int) $this->entries(self::ACC)['518']['id']);

        $result = $this->convert();
        $this->assertSame(['unresolved I4'], $this->findingsOf($result));
        $this->assertSame(['I4' => ['accounting_account' => UnresolvedReference::NOT_IN_SNAPSHOT]], $this->unresolved());
        $this->assertSame(AreaState::Findings, $this->state());
    }

    /** Dvě položky zdroje se stejným kódem: druhé „založit“ je konflikt, dokud se nezmapuje na první. */
    public function testSecondItemWithTheSameCodeIsAConflictUntilItIsMappedOnTheFirst(): void
    {
        $this->prepareItems();
        // I6 se v období nepoužívá a má kód položky I1 — člověk ji přesto chce založit.
        $saved = $this->decide(self::AREA, 'I6', 'create');
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());

        $plan = $this->convert(dryRun: true);
        $this->assertSame(['create' => 4, 'conflict' => 1], self::counts($plan));
        $result = $this->convert();
        $this->assertSame(['conflict I6'], $this->findingsOf($result));
        $status = $this->converter()->status($this->source())->area(self::AREA);
        $this->assertSame(
            [AreaDiffItem::REASON_KEY_TAKEN],
            array_map(static fn (AreaDiffItem $item): ?string => $item->reason, $status?->diff?->items(AreaDiffGroup::Conflict) ?? []),
        );
        $this->assertSame(['I1', 'I2', 'I3', 'I4'], array_keys($this->items()));
        // Převést už nemá co zapsat — oblast stojí na konfliktu (#225 D12).
        $this->assertSame(AreaState::Conflict, $this->state());

        // Zmapovaná na první položku nic nezakládá — oblast je vyrovnaná.
        $saved = $this->decide(self::AREA, 'I6', 'map', '@' . $this->prefix . 'I1');
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $this->assertSame(AreaState::Ready, $this->state());
        $this->assertSame(0, $this->convert()->operations());
    }

    private function conflictAction(): ResolveConflictAction
    {
        return new class ($this->connectors(), $this->plan()) extends ResolveConflictAction {
            use TestSystemActionWiring;
        };
    }

    private function entryContext(bool $execute = false): RecordActionContext
    {
        return new RecordActionContext(
            MapStore::ENTRIES, $this->db, $this->config, $this->dsConfig, 'cs',
            userId: self::USER, isAdmin: true, documents: $execute ? $this->documents : null, tables: $this->tables,
        );
    }

    /** @param array<string, mixed> $values */
    private function resolveConflict(string $key, array $values): RecordActionResult
    {
        return $this->conflictAction()->execute(MapStore::ENTRIES, $this->entries(self::AREA)[$key], new RecordActionInput($values), $this->entryContext(true));
    }

    /**
     * Pole dialogu akce Vyřešit konflikt: volby řešení, navržený klíč a věta o tom, kdo klíč drží.
     *
     * @return array{options: list<string>, key: ?string, holder: string}
     */
    private function conflictDialog(string $key): array
    {
        $dialog = $this->liveConflictDialog($key);
        $told = ['options' => [], 'key' => null, 'holder' => (string) $dialog['intro']];
        foreach ($dialog['fields'] as $field) {
            match ((string) $field['id']) {
                ResolveConflictAction::FIELD_RESOLUTION => $told['options'] = array_map(static fn (array $option): string => (string) $option['value'], $field['options']),
                ResolveConflictAction::FIELD_KEY => $told['key'] = (string) $field['default'],
                default => null,
            };
        }
        return $told;
    }

    /**
     * Živý dialog akce Vyřešit konflikt pro rozepsané hodnoty.
     *
     * @param array<string, string|int|float|bool|null> $values
     * @return array<string, mixed>
     */
    private function liveConflictDialog(string $key, array $values = []): array
    {
        return $this->conflictAction()
            ->describeFor(MapStore::ENTRIES, $this->entries(self::AREA)[$key], $values, $this->entryContext())
            ->toArray(true)['dialog'];
    }

    /**
     * @template T of TableViewer
     * @param class-string<T> $class
     * @return T
     */
    private function viewer(string $class, string $table): TableViewer
    {
        $viewer = new $class($this->db, $table);
        $viewer->setConfig($this->config);
        $viewer->setDsConfig($this->dsConfig);
        $viewer->setLanguage('cs');
        $viewer->setTables($this->tables);
        return $viewer;
    }

    /** @return list<string> klíče položek mapy položek na záložce Konflikty (`0` = na ostatních; bez prefixu) */
    private function conflictEntries(string $conflict = '1'): array
    {
        $rows = [];
        foreach ($conflict === '1' ? ['conflicts'] : ['proposed', 'toChoose', 'chosen', 'skipped', 'other'] as $tab) {
            $rows = [...$rows, ...$this->viewer(MapEntriesViewer::class, MapStore::ENTRIES)->selectRows(null, [
                ['id' => 'map', 'value' => (string) (int) $this->map(self::AREA)['id']],
                ['id' => 'bottomTab', 'value' => $tab],
            ], 0)];
        }
        $keys = array_map(fn (array $row): string => str_replace($this->prefix, '', (string) $row['source_key']), $rows);
        sort($keys);
        return $keys;
    }

    /**
     * Řešení konfliktu klíče (#225 D12): druhá položka se stejným kódem se
     * založí pod jiným kódem. Klíč od člověka je rozhodnutí — další Převést
     * nic nemění a nehlásí `keyChanged`, obnova map ho nechá, cíl postavený
     * znovu ho dostane zpět — a odkazy vedou přes položku, ne přes kód.
     */
    public function testSecondItemWithTheSameCodeIsConvertedUnderAnotherKey(): void
    {
        $this->prepareItems();
        $this->assertTrue($this->decide(self::AREA, 'I6', 'create')->isSuccess());

        // Před prvním Převést klíč zakládá jiná položka téhož běhu: sloučit není s čím.
        $dialog = $this->conflictDialog('I6');
        $this->assertSame([ResolveConflictAction::RENAME, ResolveConflictAction::SKIP], $dialog['options']);
        $this->assertStringContainsString('zakládá i položka', $dialog['holder']);
        $this->assertStringContainsString($this->prefix . 'I1', $dialog['holder']);

        $this->convert();
        $area = $this->converter()->status($this->source())->area(self::AREA);
        $this->assertSame([AreaState::Conflict, 1], [$area?->state, $area?->conflictsToResolve()]);
        $this->assertSame(['I6'], $this->conflictEntries());
        $this->assertNotContains('I6', $this->conflictEntries('0'));
        // Stránka: oblast je v konfliktu a hlavní akce ukáže položky, kterých se týká.
        $item = $this->pageItems('items', $this->connectors(), $this->fills())[self::AREA];
        $this->assertSame([['label' => 'Konflikt (1)', 'style' => 'cancelled']], $item['badges']);
        // Jediný konflikt otevírá tlačítko rovnou jeho řešením — akcí té položky mapy (#225 D12).
        $this->assertSame(
            [ResolveConflictAction::ID, 'primary', 'Vyřešit konflikt (1)', ['table' => MapStore::ENTRIES, 'recordId' => (int) $this->entries(self::AREA)['I6']['id']]],
            [$item['action']['id'], $item['action']['variant'], $item['action']['label'], $item['action']['target']],
        );
        $this->assertTrue($item['action']['dialog']['live']);
        // V seznamu položek má konflikt akci přímo na řádku; položka bez konfliktu ne.
        $entriesViewer = $this->viewer(MapEntriesViewer::class, MapStore::ENTRIES);
        $entriesViewer->setRecordActionUser(self::USER, true);
        $entriesViewer->setUiExtensions(\Shipard\Core\Module\ModuleUiExtensions::fromModules(self::$pageModules));
        $gridRows = [];
        foreach ($entriesViewer->selectRows(null, [['id' => 'map', 'value' => (string) (int) $this->map(self::AREA)['id']], ['id' => 'bottomTab', 'value' => 'conflicts']], 0) as $row) {
            $gridRows[str_replace($this->prefix, '', (string) $row['source_key'])] = $entriesViewer->renderGridRow($row);
        }
        $this->assertSame(['I6'], array_keys($gridRows));
        $rowAction = $gridRows['I6']['rowAction'];
        $this->assertSame(
            [ResolveConflictAction::ID, 'record_action', 'Vyřešit', true, true],
            [$rowAction['id'], $rowAction['kind'], $rowAction['label'], $rowAction['dialog']['deferred'], $rowAction['dialog']['live']],
        );
        $this->assertSame(['table' => MapStore::ENTRIES, 'recordId' => (int) $this->entries(self::AREA)['I6']['id']], $rowAction['target']);
        $this->assertNotContains('imports.core.convert', [$item['action']['id'], ...array_column($item['actions'], 'id')]);
        // Detail oblasti a detail položky říkají totéž.
        $detail = $this->viewer(AreasViewer::class, AreaStore::TABLE)->renderDetail((int) $this->area(self::AREA)['id']);
        $this->assertSame([['label' => 'Konflikt', 'style' => 'cancelled']], $detail['badges']);
        $this->assertContains('conflictEntries', array_column($detail['actions'], 'id'));
        $this->assertStringContainsString('zbylé položky mapy jsou v konfliktu (1)', (string) json_encode($detail, JSON_UNESCAPED_UNICODE));
        $entryDetail = $this->viewer(MapEntriesViewer::class, MapStore::ENTRIES)->renderDetail((int) $this->entries(self::AREA)['I6']['id']);
        $this->assertContains(['label' => 'Konflikt', 'style' => 'danger'], $entryDetail['badges']);
        $this->assertStringContainsString('Akce Vyřešit konflikt u položky nabídne, co s tím.', (string) json_encode($entryDetail, JSON_UNESCAPED_UNICODE));

        // Akce je jen pro položku s konfliktem; teď klíč drží záznam — jde i sloučit.
        $action = $this->conflictAction();
        $this->assertTrue($action->available(MapStore::ENTRIES, $this->entries(self::AREA)['I6'], $this->entryContext()));
        $this->assertFalse($action->available(MapStore::ENTRIES, $this->entries(self::AREA)['I1'], $this->entryContext()));
        $dialog = $this->conflictDialog('I6');
        $this->assertSame([ResolveConflictAction::RENAME, ResolveConflictAction::MERGE, ResolveConflictAction::SKIP], $dialog['options']);
        $this->assertSame($this->prefix . 'I1-2', $dialog['key']);
        $this->assertStringContainsString('drží záznam', $dialog['holder']);

        // Živý dialog (#225 D12): volby jsou řádky s vysvětlením, pole Nový kód jen
        // u přejmenování a tlačítko říká, co se stane.
        $live = $this->liveConflictDialog('I6');
        $this->assertTrue($live['live']);
        $resolution = $live['fields'][0];
        $this->assertSame([ResolveConflictAction::FIELD_RESOLUTION, 'radio', ResolveConflictAction::RENAME], [$resolution['id'], $resolution['display'], $resolution['default']]);
        $this->assertNotContains('', array_map(static fn (array $option): string => (string) ($option['description'] ?? ''), $resolution['options']));
        // Volby říkají, co se stane se záznamy (#225 D21) …
        $descriptions = array_column($resolution['options'], 'description', 'value');
        $this->assertSame("Zůstanou oba záznamy. Kód {$this->prefix}I1 si nechá ten, který ho už má.", $descriptions[ResolveConflictAction::RENAME]);
        $this->assertStringStartsWith('Nový záznam nevznikne. Co na starý odkazovalo, povede na ', $descriptions[ResolveConflictAction::MERGE]);
        $this->assertStringStartsWith('Záznam v Shipardu nebude.', $descriptions[ResolveConflictAction::SKIP]);
        // … a Nepřevádět u hodnoty, kterou něco používá, řekne kdo (#225 D22).
        $conflictEntry = $this->entries(self::AREA)['I6'];
        $this->db->updateWhere(MapStore::ENTRIES, ['need' => 2, 'need_count' => 3, 'stats' => '{"count":0}'], '[id] = %i', (int) $conflictEntry['id']);
        $this->assertSame(
            "Záznam v Shipardu nebude. Hodnotu {$conflictEntry['source_label']} používají jiné převáděné záznamy (3). Bez ní se nepřevedou.",
            array_column($this->liveConflictDialog('I6')['fields'][0]['options'], 'description', 'value')[ResolveConflictAction::SKIP],
        );
        $this->db->updateWhere(MapStore::ENTRIES, [
            'need' => $conflictEntry['need'],
            'need_count' => $conflictEntry['need_count'],
            'stats' => json_encode($conflictEntry['stats'] ?? [], JSON_THROW_ON_ERROR),
        ], '[id] = %i', (int) $conflictEntry['id']);
        $this->assertSame([ResolveConflictAction::FIELD_RESOLUTION, ResolveConflictAction::FIELD_KEY], array_column($live['fields'], 'id'));
        $this->assertSame('Převést pod kódem ' . $this->prefix . 'I1-2', $live['submitLabel']);
        $typed = $this->liveConflictDialog('I6', [ResolveConflictAction::FIELD_RESOLUTION => ResolveConflictAction::RENAME, ResolveConflictAction::FIELD_KEY => ' X9 ']);
        $this->assertSame('Převést pod kódem X9', $typed['submitLabel']);
        foreach ([ResolveConflictAction::MERGE => 'Sloučit', ResolveConflictAction::SKIP => 'Nepřevádět'] as $chosen => $submit) {
            $other = $this->liveConflictDialog('I6', [ResolveConflictAction::FIELD_RESOLUTION => $chosen, ResolveConflictAction::FIELD_KEY => 'X9']);
            $this->assertSame([ResolveConflictAction::FIELD_RESOLUTION], array_column($other['fields'], 'id'), $chosen);
            $this->assertSame([$chosen, $submit], [$other['fields'][0]['default'], $other['submitLabel']]);
        }
        // Nesmyslná volba je výchozí; úvod jmenuje držitele a obsah vede na jeho náhled.
        $this->assertSame(ResolveConflictAction::RENAME, $this->liveConflictDialog('I6', [ResolveConflictAction::FIELD_RESOLUTION => 'nonsense'])['fields'][0]['default']);
        $this->assertSame(
            ['kind' => 'open_detail', 'target' => ['viewerId' => 'economy.items', 'recordId' => (int) $this->items()['I1']['id']]],
            $live['side'][0]['rows'][0]['_action'],
        );

        // Obsazený, prázdný a špatně zapsaný klíč odmítne — chyba u pole, nic se nezapíše.
        foreach ([$this->prefix . 'I2', '  ', '@' . $this->prefix . 'X', $this->prefix . str_repeat('x', 40)] as $refused) {
            try {
                $this->resolveConflict('I6', [ResolveConflictAction::FIELD_RESOLUTION => ResolveConflictAction::RENAME, ResolveConflictAction::FIELD_KEY => $refused]);
                $this->fail("Klíč „{$refused}“ měl být odmítnut.");
            } catch (RecordActionValidationException $e) {
                $this->assertSame([ResolveConflictAction::FIELD_KEY], array_keys($e->fieldErrors()), $refused);
            }
        }
        $this->assertNull($this->entries(self::AREA)['I6'][MapStore::CREATE_KEY]);

        $renamed = $this->prefix . 'I1-2';
        $result = $this->resolveConflict('I6', [ResolveConflictAction::FIELD_RESOLUTION => ResolveConflictAction::RENAME, ResolveConflictAction::FIELD_KEY => ' ' . $renamed . ' ']);
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $entry = $this->entries(self::AREA)['I6'];
        $this->assertSame([$renamed, 'approved', 'create'], [$entry[MapStore::CREATE_KEY], $entry['state'], $entry['action']]);
        $this->assertSame([], $this->conflictEntries());
        $this->assertFalse($this->conflictAction()->available(MapStore::ENTRIES, $entry, $this->entryContext()));
        $this->assertSame(AreaState::ToConvert, $this->state());

        // Převést založí druhou položku pod novým kódem; první zůstává.
        $result = $this->convert();
        $this->assertSame(['create' => 1, 'unchanged' => 4], self::counts($result));
        $this->assertSame([], $this->findingsOf($result));
        $items = $this->items();
        $this->assertSame([$this->prefix . 'I1', $renamed], [$items['I1']['code'], $items['I6']['code']]);
        $this->assertSame('Konzultace podruhé', $items['I6']['name']);

        // Druhý Převést nic nemění a klíč nehlásí jako změněný.
        $again = $this->convert();
        $this->assertSame([0, []], [$again->operations(), $this->findingsOf($again)]);
        $this->assertSame(AreaState::Ready, $this->state());

        // Odkaz z jiné mapy vede přes položku: míří na přejmenovaný záznam.
        $outcomes = ValueReferences::forTables($this->db, $this->tables, $this->config)
            ->mapOutcomes(self::AREA, (int) $this->source()['id'], TestSystemConnector::KIND);
        $this->assertSame((int) $items['I6']['id'], $outcomes['keys'][$this->prefix . 'I6']);
        $this->assertSame((int) $items['I1']['id'], $outcomes['keys'][$this->prefix . 'I1']);

        // Obnova map klíč nemění; cíl postavený znovu z rozhodnutí ho dostane zpět.
        $this->refresher()->refresh($this->code);
        $this->assertSame($renamed, $this->entries(self::AREA)['I6'][MapStore::CREATE_KEY]);
        $this->db->deleteWhere(self::ITEMS, '[id] = %i', (int) $items['I6']['id']);
        $this->assertSame(['create' => 1, 'unchanged' => 4], self::counts($this->convert()));
        $this->assertSame($renamed, $this->items()['I6']['code']);

        // Jiné rozhodnutí klíč od člověka maže — „zmapovat“, „nepřevádět“ i návrat k návrhu.
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, $this->plan(), $this->connectors());
        $decisions->reset($this->entries(self::AREA)['I6'], $this->map(self::AREA), $this->connectors()->map(TestSystemConnector::KIND, self::AREA));
        $this->assertNull($this->entries(self::AREA)['I6'][MapStore::CREATE_KEY]);
    }

    /** Sloučit = zmapovat na záznam, který klíč drží; Nepřevádět = rozhodnutí „nepřevádět“. Obojí konflikt uzavře. */
    public function testConflictOfTheCodeIsResolvedByMergingOrNotConverting(): void
    {
        $this->prepareItems();
        $this->assertTrue($this->decide(self::AREA, 'I6', 'create')->isSuccess());
        $this->convert();
        $this->assertSame(AreaState::Conflict, $this->state());

        $result = $this->resolveConflict('I6', [ResolveConflictAction::FIELD_RESOLUTION => ResolveConflictAction::MERGE]);
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $entry = $this->entries(self::AREA)['I6'];
        $this->assertSame(['approved', 'map', '@' . $this->prefix . 'I1', null], [$entry['state'], $entry['action'], $entry['target_ref'], $entry[MapStore::CREATE_KEY]]);
        $this->assertSame(AreaState::Ready, $this->state());
        $this->assertSame(['I1', 'I2', 'I3', 'I4'], array_keys($this->items()));

        // Konflikt je pryč — akce se nenabízí a provedení odmítne.
        try {
            $this->resolveConflict('I6', [ResolveConflictAction::FIELD_RESOLUTION => ResolveConflictAction::SKIP]);
            $this->fail('Položka bez konfliktu nemá co řešit.');
        } catch (RecordActionValidationException $e) {
            $this->assertSame([RecordActionValidationException::FORM], array_keys($e->fieldErrors()));
        }

        // Znovu konflikt; klíč od člověka a pak Nepřevádět: klíč zmizí s rozhodnutím.
        $this->assertTrue($this->decide(self::AREA, 'I6', 'create')->isSuccess());
        $this->assertSame(AreaState::Conflict, $this->state());
        try {
            $this->resolveConflict('I6', []);
            $this->fail('Bez volby řešení se nic nestane.');
        } catch (RecordActionValidationException $e) {
            $this->assertSame([ResolveConflictAction::FIELD_RESOLUTION], array_keys($e->fieldErrors()));
        }
        $this->resolveConflict('I6', [ResolveConflictAction::FIELD_RESOLUTION => ResolveConflictAction::SKIP]);
        $entry = $this->entries(self::AREA)['I6'];
        $this->assertSame(['approved', 'skip', null], [$entry['state'], $entry['action'], $entry[MapStore::CREATE_KEY]]);
        $this->assertSame(AreaState::Ready, $this->state());
    }

    /** Změna rozhodnutí ve formuláři položky klíč od člověka maže — platí jen pro „založit“. */
    public function testKeyGivenByAPersonLastsOnlyWithTheDecisionToCreate(): void
    {
        $this->prepareItems();
        $this->assertTrue($this->decide(self::AREA, 'I6', 'create')->isSuccess());
        $this->convert();
        $renamed = $this->prefix . 'I1-2';
        $this->resolveConflict('I6', [ResolveConflictAction::FIELD_RESOLUTION => ResolveConflictAction::RENAME, ResolveConflictAction::FIELD_KEY => $renamed]);

        // Uložení „založit“ formulářem klíč nechá, „zmapovat“ ho smaže.
        $this->assertTrue($this->decide(self::AREA, 'I6', 'create')->isSuccess());
        $this->assertSame($renamed, $this->entries(self::AREA)['I6'][MapStore::CREATE_KEY]);
        $this->assertTrue($this->decide(self::AREA, 'I6', 'map', '@' . $this->prefix . 'I1')->isSuccess());
        $this->assertNull($this->entries(self::AREA)['I6'][MapStore::CREATE_KEY]);

        // Zamčená oblast: položky jsou jen ke čtení, akce se nenabízí.
        $this->assertTrue($this->decide(self::AREA, 'I6', 'create')->isSuccess());
        $this->assertTrue($this->conflictAction()->available(MapStore::ENTRIES, $this->entries(self::AREA)['I6'], $this->entryContext()));
        (new AreaStore($this->db))->setLocked(self::AREA, true, self::USER);
        $this->assertFalse($this->conflictAction()->available(MapStore::ENTRIES, $this->entries(self::AREA)['I6'], $this->entryContext()));
    }

    /** Kód, který v cíli drží položka založená člověkem, je konflikt — převod ji nepřepíše. */
    public function testCodeHeldByAnItemOfThePeopleIsAConflict(): void
    {
        $this->prepareItems();
        $manualId = $this->db->insertRow(self::ITEMS, [
            'code' => $this->prefix . 'I3',
            'name' => 'Ručně založená položka',
            'item_kind' => (int) $this->kinds()['S']['id'],
            'item_type' => 0,
            'unit' => (int) $this->unit()['id'],
            'docState' => 40,
            'docStateMain' => 3,
        ]);

        $result = $this->convert();

        $this->assertSame(['create' => 3, 'conflict' => 1], self::counts($result));
        $this->assertSame(['conflict I3'], $this->findingsOf($result));
        $this->assertSame(
            ['Ručně založená položka', null],
            array_values((array) $this->db->fetchRow('SELECT [name], [source_kind] FROM %n WHERE [id] = %i', self::ITEMS, $manualId)),
        );
    }

    // ── Přestavět z rozhodnutí ────────────────────────────────────────────────────────

    /** Po resetu cíle postaví Převést vše jednotky, druhy i položky znovu z rozhodnutí. */
    public function testConvertAllRebuildsTheUnitsKindsAndItemsAfterTheReset(): void
    {
        $this->prepareItems();
        $this->convert();
        $areas = new AreaStore($this->db);
        foreach ([self::UNITS_AREA, self::KINDS, self::AREA] as $area) {
            $areas->setLocked($area, true, self::USER);
        }
        $this->assertSame(StepState::Done, $this->stepState());
        $built = fn (): array => [
            $this->unit() !== null,
            array_map(static fn (array $row): ?string => $row['source_kind'], $this->kinds()),
            array_map(static fn (array $row): array => [$row['name'], (int) $row['item_type'], $row['accounting_account'] !== null], $this->items()),
        ];
        $before = $built();
        $this->assertSame([true, ['A' => null, 'S' => null, 'X' => self::KIND]], [$before[0], $before[1]]);
        $this->assertCount(4, $before[2]);

        // Reset zdroje dat: položky, druhy i jednotky jsou pryč; rozhodnutí, způsoby a zámky zůstávají.
        foreach ([self::ITEMS => 'code', self::ITEM_KINDS => 'code', self::UNITS => 'system_code'] as $table => $column) {
            $this->db->deleteWhere($table, '%n LIKE %s', $column, $this->prefix . '%');
        }
        $this->assertSame(StepState::LockedToConvert, $this->stepState());

        $results = $this->converter()->convertAll($this->source());

        $byArea = [];
        foreach ($results as $result) {
            $byArea[$result->area->id] = [$result->written, $result->isClean(), $result->standardRows, $result->count(AreaDiffGroup::Create)];
        }
        $this->assertSame(
            [self::UNITS_AREA => [true, true, 1, 0], self::KINDS => [true, true, 2, 1], self::AREA => [true, true, 0, 4]],
            array_intersect_key($byArea, [self::UNITS_AREA => 1, self::KINDS => 1, self::AREA => 1]),
        );
        $this->assertSame($before, $built());
        $this->assertSame(StepState::Done, $this->stepState());
    }
}
