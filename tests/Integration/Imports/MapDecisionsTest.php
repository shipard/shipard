<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Auth\CurrentUser;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Core\Viewer\Detail\DetailContent;
use Shipard\Module\Imports\Core\Actions\ApproveCreateAction;
use Shipard\Module\Imports\Core\Actions\ApproveEntryAction;
use Shipard\Module\Imports\Core\Actions\ApproveProposedAction;
use Shipard\Module\Imports\Core\Actions\ApproveSameCodeAction;
use Shipard\Module\Imports\Core\Actions\ApproveSamePrefixAction;
use Shipard\Module\Imports\Core\Actions\ApproveUnusedAction;
use Shipard\Module\Imports\Core\Actions\ChooseTargetAction;
use Shipard\Module\Imports\Core\Actions\KeepMergedAction;
use Shipard\Module\Imports\Core\Actions\RefreshMapsAction;
use Shipard\Module\Imports\Core\Actions\ResetEntryAction;
use Shipard\Module\Imports\Core\Actions\SkipEntryAction;
use Shipard\Module\Imports\Core\Actions\SplitMergedAction;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\EntryTabs;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Texts;
use Shipard\Module\Imports\Core\Ui\LineageDetailExtension;
use Shipard\Module\Imports\Core\Ui\MapEntriesViewer;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithOwnerAmongPersons;

/**
 * Rozhodnutí o položkách map proti skutečné databázi (#185 task U7, U8,
 * U11; D68): akce záznamu na položce, mapě a zdroji a ruční cíl uložený
 * z formuláře. Rozhodnutí do cíle nezapisuje — to dělá až Převést.
 */
class MapDecisionsTest extends ImportMapsTestCase
{
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
    private const AC = 'accounts';
    private const USER = 7;

    private ConfigRuntime $config;
    private DocumentRegistry $documents;
    /** @var array<string, mixed>|null resolvované moduly zdroje dat (jedno čtení na test) */
    private ?array $modules = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = $this->connectorConfig();
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
        CurrentUser::set(self::USER);
    }

    protected function onTearDown(): void
    {
        CurrentUser::reset();
        parent::onTearDown();
    }

    // ── Pomocníci ──────────────────────────────────────────────────────────

    /**
     * Akce s konektorem `testSystem` — zkompilovaná konfigurace zdroje dat
     * ho nezná, fixture modul v něm zapnutý není.
     *
     * @param class-string<RecordAction> $class
     */
    private function action(string $class, ?ImportConnectors $connectors = null): RecordAction
    {
        $connectors ??= $this->connectors();
        return match ($class) {
            ResetEntryAction::class => new class ($connectors) extends ResetEntryAction {
                public function __construct(private readonly ImportConnectors $registry)
                {
                }

                protected function connectors(RecordActionContext $context): ImportConnectors
                {
                    return $this->registry;
                }
            },
            RefreshMapsAction::class => new class ($connectors) extends RefreshMapsAction {
                public function __construct(private readonly ImportConnectors $registry)
                {
                }

                protected function connectors(RecordActionContext $context): ImportConnectors
                {
                    return $this->registry;
                }
            },
            default => new $class(),
        };
    }

    /** Kontext při vykreslení detailu — bez definic tabulek a dokumentů. */
    private function detailContext(string $table): RecordActionContext
    {
        return new RecordActionContext($table, $this->db, $this->config, $this->dsConfig, 'cs', userId: self::USER, isAdmin: true);
    }

    private function executeContext(string $table): RecordActionContext
    {
        return new RecordActionContext(
            $table,
            $this->db,
            $this->config,
            $this->dsConfig,
            'cs',
            userId: self::USER,
            isAdmin: true,
            documents: $this->documents,
            tables: $this->tables,
        );
    }

    /** @return array<string, mixed> holý řádek tabulky, jak ho akce dostává */
    private function row(string $table, int $id): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', $table, $id);
        $this->assertNotNull($row);
        return $row;
    }

    /** @param class-string<RecordAction> $class */
    private function runAction(string $class, string $table, int $id): RecordActionResult
    {
        $action = $this->action($class);
        $record = $this->row($table, $id);
        $this->assertTrue($action->available($table, $record, $this->detailContext($table)), $class . ' není dostupná');
        $action->describe($table, $record, $this->detailContext($table));
        return $action->execute($table, $record, new RecordActionInput([]), $this->executeContext($table));
    }

    /** @param class-string<RecordAction> $class */
    private function isAvailable(string $class, string $table, int $id): bool
    {
        return $this->action($class)->available($table, $this->row($table, $id), $this->detailContext($table));
    }

    /** Agenda Položky map s akcemi záznamu, jak ji staví API. */
    private function entriesViewer(bool $admin = true): MapEntriesViewer
    {
        $errors = [];
        $this->modules ??= ModuleResolver::resolve(
            ModuleLoader::loadAllModules(new ModulePathResolver([dirname(__DIR__, 3) . '/modules'])),
            $this->dsConfig->getModules(),
            $errors,
        );
        $viewer = new MapEntriesViewer($this->db, MapStore::ENTRIES);
        $viewer->setConfig($this->config);
        $viewer->setDsConfig($this->dsConfig);
        $viewer->setLanguage('cs');
        $viewer->setTables($this->tables);
        $viewer->setUiExtensions(ModuleUiExtensions::fromModules($this->modules));
        $viewer->setRecordActionUser(self::USER, $admin);
        return $viewer;
    }

    /** Filtry seznamu: mapa a záložka. */
    private static function tabFilters(int $mapId, string $tab): array
    {
        return [['id' => 'map', 'value' => (string) $mapId], ['id' => 'bottomTab', 'value' => $tab]];
    }

    private function entryId(string $mapId, string $letter): int
    {
        return (int) $this->entries($mapId)[$letter]['id'];
    }

    private function countTargets(string $table, string $letter): int
    {
        return (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [code] = %s', $table, $this->prefix . $letter);
    }

    private function gateway(string $table): TableGateway
    {
        return new TableGateway(
            $table,
            $this->db->getDibiConnection(),
            $this->documents,
            null,
            $this->config,
            $this->dsConfig,
            tableDef: $this->tables[$table],
        );
    }

    /** Středisko, které převodník založil z položky — nese její původ (D70). */
    private function convertedCostCenter(string $letter, string $name = 'Converted cost center'): int
    {
        return $this->db->insertRow(self::COST_CENTERS, [
            'code' => $this->prefix . $letter,
            'name' => $name,
            'docState' => 40,
            'docStateMain' => 3,
            'source_kind' => 'import.' . $this->code->kind,
            'source_ref' => $this->prefix . $letter,
        ]);
    }

    private function prepare(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
    }

    // ── Položka ────────────────────────────────────────────────────────────

    /**
     * Nepřevádět u použité hodnoty (#225 D22): akce nejdřív řekne, kolik
     * převáděných záznamů hodnotu používá a kolikrát je v dokladech, co se
     * s nimi stane, a zeptá se. Doklady se počítají, jen když se převádějí;
     * hodnota, kterou nikdo nepoužívá, se neptá.
     */
    public function testSkipAsksWhenTheValueIsUsed(): void
    {
        $this->prepare();
        $entryId = $this->entryId(self::CC, 'C');
        $name = (string) $this->entries(self::CC)['C']['source_label'];
        $this->assertNotSame('', $name);
        $set = fn (array $change): bool => $this->db->updateWhere(MapStore::ENTRIES, $change, '[id] = %i', $entryId) >= 0;
        $confirm = fn (): ?string => (new SkipEntryAction())
            ->describe(MapStore::ENTRIES, $this->row(MapStore::ENTRIES, $entryId), $this->detailContext(MapStore::ENTRIES))
            ->confirm;
        $areas = new AreaStore($this->db);
        $documents = $areas->mode('documents');

        try {
            // Nikdo ji nepoužívá — bez potvrzení.
            $areas->setMode('documents', AreaMode::Skip, self::USER);
            $set(['need' => 2, 'need_count' => 0, 'stats' => '{"count":7,"countTotal":9}']);
            $this->assertNull($confirm());
            // Odkazují na ni převáděné záznamy.
            $set(['need_count' => 3]);
            $this->assertSame("Hodnotu {$name} používají jiné převáděné záznamy (3). Bez ní se nepřevedou. Opravdu nepřevádět?", $confirm());
            // Odkaz, který smí zůstat prázdný: převedou se bez ní.
            $set(['need' => 1]);
            $this->assertSame("Hodnotu {$name} používají jiné převáděné záznamy (3). Převedou se bez ní. Opravdu nepřevádět?", $confirm());
            // S Doklady se počítá i použití v dokladech; nulová část se vynechá.
            $areas->setMode('documents', AreaMode::Source, self::USER);
            $set(['need' => 2]);
            $this->assertSame(
                "Hodnotu {$name} používají jiné převáděné záznamy (3) a doklady (7×). Bez ní se nepřevedou. Opravdu nepřevádět?",
                $confirm(),
            );
            $set(['need_count' => null]);
            $this->assertSame("Hodnotu {$name} používají doklady (7×). Bez ní se nepřevedou. Opravdu nepřevádět?", $confirm());
            // Sloupec „Použito u“ ukáže i použití v dokladech — hodnota používaná jen doklady nemá nulu.
            $viewer = $this->entriesViewer();
            $usedBy = fn (): mixed => $this->entriesViewer()->renderGridRow($viewer->gridRecord($entryId) ?? [])['cells']['used_by'];
            $this->assertSame('doklady 7×', $usedBy());
            $set(['need_count' => 0]);
            $this->assertSame('doklady 7×', $usedBy());
            $set(['need_count' => 3]);
            $this->assertSame('3 · doklady 7×', $usedBy());
            $areas->setMode('documents', AreaMode::Skip, self::USER);
            $this->assertSame('3', $usedBy());
        } finally {
            $areas->setMode('documents', $documents, self::USER);
        }
    }

    public function testApproveSkipAndResetOnAnEntry(): void
    {
        $this->prepare();

        // Schválení návrhu „stejný kód“.
        $result = $this->runAction(ApproveEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'A'));
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $entry = $this->entries(self::CC)['A'];
        $this->assertSame('approved/map/@A/sameCode', $this->decisions(self::CC)['A']);
        $this->assertSame(self::USER, (int) $entry['approved_by']);
        $this->assertNotNull($entry['approved_at']);
        $this->assertFalse($this->isAvailable(ApproveEntryAction::class, MapStore::ENTRIES, (int) $entry['id']));

        // Nepřevádět — rozhodnutí člověka bez ohledu na návrh.
        $this->runAction(SkipEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'C'));
        $this->assertSame('approved/skip/-/user', $this->decisions(self::CC)['C']);
        $this->assertFalse($this->isAvailable(SkipEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'C')));

        // Obnova map rozhodnutí nemění.
        $this->refresher()->refresh($this->code);
        $this->assertSame('approved/map/@A/sameCode', $this->decisions(self::CC)['A']);
        $this->assertSame('approved/skip/-/user', $this->decisions(self::CC)['C']);

        // Zrušení vrátí návrh, jaký by dala obnova.
        $this->assertFalse($this->isAvailable(ResetEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'B')));
        $this->runAction(ResetEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'C'));
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['C']);
        $this->runAction(ResetEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'A'));
        $entry = $this->entries(self::CC)['A'];
        $this->assertSame('proposed/map/@A/sameCode', $this->decisions(self::CC)['A']);
        $this->assertSame([null, null], [$entry['approved_by'], $entry['approved_at']]);
    }

    public function testApprovingACreateProposalOnlyDecides(): void
    {
        $this->prepare();
        $id = $this->entryId(self::CC, 'B');

        // Schválení nic nezakládá — potvrzení není potřeba.
        $this->assertNull($this->action(ApproveEntryAction::class)->describe(MapStore::ENTRIES, $this->row(MapStore::ENTRIES, $id), $this->detailContext(MapStore::ENTRIES))->confirm);
        $result = $this->runAction(ApproveEntryAction::class, MapStore::ENTRIES, $id);

        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertStringContainsString('Převést', $result->message);
        // V cíli nic nevzniklo; položka zůstává „založit“ bez cíle (D68).
        $this->assertSame(0, $this->countTargets(self::COST_CENTERS, 'B'));
        $this->assertSame('approved/create/-/create', $this->decisions(self::CC)['B']);
        $this->assertSame(self::USER, (int) $this->entries(self::CC)['B']['approved_by']);

        // Další obnova na rozhodnutí nesáhne.
        $this->refresher()->refresh($this->code);
        $this->assertSame('approved/create/-/create', $this->decisions(self::CC)['B']);

        // Klíč, který v cíli mezitím obsadil řádek lidí, schválení nebrání —
        // konflikt ukáže plán převodu oblasti.
        $this->targetCostCenter('C', 'Created meanwhile');
        $this->runAction(ApproveEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'C'));
        $this->assertSame('approved/create/-/create', $this->decisions(self::CC)['C']);
        $this->assertSame(1, $this->countTargets(self::COST_CENTERS, 'C'));
    }

    /**
     * Oblast plněná ručně nebo výchozími daty Shipardu (#185 D86): převod
     * v ní cíl nestaví, takže „založit“ se nenavrhuje, neschválí a schválené
     * se změnou způsobu vrací mezi nerozhodnuté.
     */
    public function testNothingIsCreatedInAnAreaTheConversionDoesNotBuild(): void
    {
        $this->prepare();
        $this->runAction(ApproveEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'A'));
        $this->runAction(ApproveEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'B'));
        $this->assertSame(
            ['A' => 'approved/map/@A/sameCode', 'B' => 'approved/create/-/create', 'C' => 'proposed/create/-/create', 'D' => 'proposed/skip/-/unused'],
            $this->decisions(self::CC),
        );

        // Ručně: schválené „založit“ se vrací, návrh „založit“ mizí, ostatní rozhodnutí zůstávají.
        $manual = ['A' => 'approved/map/@A/sameCode', 'B' => 'unmapped/-/-/-', 'C' => 'unmapped/-/-/-', 'D' => 'proposed/skip/-/unused'];
        $change = $this->areaModes()->change(self::CC, AreaMode::Manual, self::USER);
        $this->assertSame([$this->code->code() . ':' . self::CC], $change->refreshedMaps);
        $this->assertSame($manual, $this->decisions(self::CC));
        $this->assertNull($this->entries(self::CC)['B']['approved_by']);
        // Obnova map ani zrušení rozhodnutí „založit“ nenavrhnou.
        $this->refresher()->refresh($this->code);
        $this->runAction(SkipEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'C'));
        $this->runAction(ResetEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'C'));
        $this->assertSame($manual, $this->decisions(self::CC));

        // Návrh „založit“ z doby před změnou způsobu (mapa bez obnovy) schválit nejde…
        $this->store->updateEntry($this->entryId(self::CC, 'B'), ['state' => 'proposed', 'action' => 'create', 'proposed_by' => 'create']);
        try {
            $this->runAction(ApproveEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'B'));
            $this->fail('„založit“ v ručně plněné oblasti');
        } catch (RecordActionValidationException $e) {
            $this->assertSame(
                'V oblasti plněné ručně se nezakládá — zmapuj na existující záznam, nebo nepřeváděj.',
                $e->fieldErrors()[RecordActionValidationException::FORM],
            );
        }
        // …ani hromadně: schválí se jen návrhy, které tu platí.
        $this->runAction(ApproveCreateAction::class, MapStore::MAPS, (int) $this->map(self::CC)['id']);
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['B']);
        // Ani formulář položky „založit“ neuloží.
        $refused = $this->gateway(MapStore::ENTRIES)->saveDocument(['id' => $this->entryId(self::CC, 'C'), 'action' => 'create']);
        $this->assertFalse($refused->isSuccess());
        $error = $refused->getValidation()->getErrors()[0];
        $this->assertSame(['action', 'create_not_built'], [$error->column, $error->code]);
        $this->assertStringContainsString('se nezakládá', $error->message);
        // Zmapovat na existující záznam jde dál.
        $saved = $this->gateway(MapStore::ENTRIES)->saveDocument(['id' => $this->entryId(self::CC, 'C'), 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'A']);
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());

        // Zpět „ze zdroje“ se návrhy „založit“ vracejí.
        $plan = ConversionPlan::fromConfig($this->config);
        $mapId = (int) $this->map(self::CC)['id'];
        $this->assertSame([false, false], [$this->store->allowsCreate($mapId, $plan), $this->store->proposesCreate($mapId, $plan)]);
        $this->assertContains($mapId, $this->store->mapsWithoutCreate($plan));
        $change = $this->areaModes()->change(self::CC, AreaMode::Source, self::USER);
        $this->assertSame([$this->code->code() . ':' . self::CC], $change->refreshedMaps);
        $this->assertSame(
            ['A' => 'approved/map/@A/sameCode', 'B' => 'proposed/create/-/create', 'C' => 'approved/map/@A/user', 'D' => 'proposed/skip/-/unused'],
            $this->decisions(self::CC),
        );
        $this->assertSame([true, true], [$this->store->allowsCreate($mapId, $plan), $this->store->proposesCreate($mapId, $plan)]);
        $this->assertNotContains($mapId, $this->store->mapsWithoutCreate($plan));
    }

    public function testResetOfAConvertedEntryDoesNotProposeItsOwnRecord(): void
    {
        $this->prepare();
        // Položka B je schválená a převedená: v cíli je řádek s jejím původem.
        $this->runAction(ApproveEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'B'));
        $this->convertedCostCenter('B');

        // Zrušení rozhodnutí vlastní řádek jako kandidáta „stejný kód“ nebere…
        $this->runAction(ResetEntryAction::class, MapStore::ENTRIES, $this->entryId(self::CC, 'B'));
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['B']);
        // …a obnova map také ne.
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/create/-/create', $this->decisions(self::CC)['B']);

        // Řádek lidí se stejným kódem kandidát je.
        $this->db->updateWhere(self::COST_CENTERS, ['source_kind' => null, 'source_ref' => null], '[code] = %s', $this->prefix . 'B');
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/map/@B/sameCode', $this->decisions(self::CC)['B']);
    }

    public function testCreateWithASourceKeyLongerThanLineageIsRefused(): void
    {
        $this->prepare();
        // Klíč ve zdroji se nevejde do `source_ref` (60 znaků) — položka
        // mapy ho unese (100), původ záznamu ne.
        $id = $this->entryId(self::CC, 'B');
        $longKey = $this->prefix . 'B' . str_repeat('x', 61 - strlen($this->prefix . 'B'));
        $this->db->updateWhere(MapStore::ENTRIES, ['source_key' => $longKey], '[id] = %i', $id);

        try {
            $this->runAction(ApproveEntryAction::class, MapStore::ENTRIES, $id);
            $this->fail('klíč delší než původ záznamu');
        } catch (RecordActionValidationException $e) {
            $this->assertStringContainsString($longKey, implode(' ', $e->fieldErrors()));
        }
        $this->assertSame('proposed', $this->row(MapStore::ENTRIES, $id)['state']);

        // Formulář „založit“ u takové položky také odmítne.
        $this->db->updateWhere(MapStore::ENTRIES, ['action' => 'skip'], '[id] = %i', $id);
        $saved = $this->gateway(MapStore::ENTRIES)->saveDocument(['id' => $id, 'action' => 'create']);
        $this->assertFalse($saved->isSuccess());
        $this->assertSame(['action', 'create_unavailable'], [$saved->getValidation()->getErrors()[0]->column, $saved->getValidation()->getErrors()[0]->code]);
    }

    public function testRefreshRevertsCreatesApprovedBeforeTheConversion(): void
    {
        $this->prepare();
        // Stav z doby, kdy schválení „založit“ záznam rovnou založilo
        // a položku přepnulo na převod.
        $this->store->updateEntry($this->entryId(self::CC, 'B'), ['state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'B']);
        // Ruční převod člověka vypadá podobně, ale navrhl ho uživatel.
        $this->store->updateEntry($this->entryId(self::CC, 'C'), ['state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'A', 'proposed_by' => 'user']);

        $this->refresher()->refresh($this->code);

        $this->assertSame('approved/create/-/create', $this->decisions(self::CC)['B']);
        $this->assertSame('approved/map/@A/user', $this->decisions(self::CC)['C']);
        // Druhá obnova už nic nemění.
        $updated = $this->entries(self::CC)['B']['updated'];
        $this->refresher()->refresh($this->code);
        $this->assertEquals($updated, $this->entries(self::CC)['B']['updated']);
    }

    // ── Původ v detailu ────────────────────────────────────────────────────

    public function testConvertedRecordHasTheLineageBadgeAndLinkToItsMapEntry(): void
    {
        $this->prepare();
        $entryId = $this->entryId(self::CC, 'B');
        $this->runAction(ApproveEntryAction::class, MapStore::ENTRIES, $entryId);
        $created = $this->row(self::COST_CENTERS, $this->convertedCostCenter('B'));

        $extension = new LineageDetailExtension();
        $context = $this->lineageContext();

        $this->assertSame(
            [['label' => Texts::t($this->config, 'lineage.badge', 'Imported by conversion'), 'style' => 'neutral']],
            $extension->badges(self::COST_CENTERS, $created, $context),
        );

        $tabs = $extension->tabs(self::COST_CENTERS, $created, $context);
        $this->assertCount(1, $tabs);
        $this->assertSame(LineageDetailExtension::TAB_ID, $tabs[0]['id']);
        $this->assertSame([], array_diff(DetailContent::types($tabs[0]['content']), DetailContent::SHARED_TYPES));
        [$properties, $table] = $tabs[0]['content']['blocks'];
        // Zdroj převodu a klíč ve zdroji.
        $values = array_column($properties['groups'][0]['items'], 'value');
        $this->assertStringContainsString((string) $this->code, $values[0]);
        $this->assertSame($this->prefix . 'B', $values[1]);
        // Odkaz na položku mapy.
        $this->assertSame(
            ['id' => 'openMapEntry', 'kind' => 'open_viewer', 'target' => ['viewerId' => 'imports.core.mapEntries', 'recordId' => $entryId]],
            $table['rows'][0]['_action'],
        );

        // Viewer, který záznam načte bez sloupců původu, dostane totéž.
        $this->assertCount(1, (new LineageDetailExtension())->badges(self::COST_CENTERS, ['id' => $created['id']], $context));
    }

    public function testRecordWithoutConverterLineageHasNoBadge(): void
    {
        $this->prepare();
        $extension = new LineageDetailExtension();
        $context = $this->lineageContext();

        // Záznam bez původu patří lidem.
        $manual = $this->db->fetchRow('SELECT * FROM %n WHERE [code] = %s', self::COST_CENTERS, $this->prefix . 'A');
        $this->assertNotNull($manual);
        $this->assertSame([], $extension->badges(self::COST_CENTERS, $manual, $context));
        $this->assertSame([], $extension->tabs(self::COST_CENTERS, $manual, $context));

        // Původ z jiné cesty než z převodu (druh, který žádný zdroj převodu nemá).
        $this->db->updateWhere(
            self::COST_CENTERS,
            ['source_kind' => 'import.itNoSuchSource', 'source_ref' => $this->prefix . 'A'],
            '[id] = %i',
            (int) $manual['id'],
        );
        $other = $this->row(self::COST_CENTERS, (int) $manual['id']);
        $fresh = new LineageDetailExtension();
        $this->assertSame([], $fresh->badges(self::COST_CENTERS, $other, $context));
        $this->assertSame([], $fresh->tabs(self::COST_CENTERS, $other, $context));
    }

    /**
     * Záznam s původem ze zdroje převodu, ale bez položky mapy (mapa cílové
     * tabulky ho nezná): štítek má, odkaz ne.
     */
    public function testLineageWithoutAMapEntryHasTheBadgeButNoLink(): void
    {
        $this->prepare();
        $manual = $this->db->fetchRow('SELECT * FROM %n WHERE [code] = %s', self::COST_CENTERS, $this->prefix . 'A');
        $this->assertNotNull($manual);
        $this->db->updateWhere(
            self::COST_CENTERS,
            ['source_kind' => 'import.' . $this->code->kind, 'source_ref' => $this->prefix . 'unknown'],
            '[id] = %i',
            (int) $manual['id'],
        );
        $record = $this->row(self::COST_CENTERS, (int) $manual['id']);

        $extension = new LineageDetailExtension();
        $this->assertCount(1, $extension->badges(self::COST_CENTERS, $record, $this->lineageContext()));
        $tabs = $extension->tabs(self::COST_CENTERS, $record, $this->lineageContext());
        $this->assertSame(['properties'], array_column($tabs[0]['content']['blocks'], 'type'));
    }

    private function lineageContext(): ModuleExtensionContext
    {
        return new ModuleExtensionContext(
            self::COST_CENTERS,
            $this->db,
            $this->config,
            $this->dsConfig,
            'cs',
            $this->tables[self::COST_CENTERS],
        );
    }

    public function testCreateChosenInTheFormIsAnApprovedDecision(): void
    {
        $this->prepare();
        // Bankovní účty „založit“ nenavrhují — člověk ho volí ve formuláři.
        $id = $this->entryId(self::BA, 'Y');
        $saved = $this->gateway(MapStore::ENTRIES)->saveDocument(['id' => $id, 'action' => 'create']);
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());

        // Rozhodnutí je rovnou schválené a do cíle nezapisuje (D68).
        $entry = $this->entries(self::BA)['Y'];
        $this->assertSame('approved/create/-/user', $this->decisions(self::BA)['Y']);
        $this->assertSame(self::USER, (int) $entry['approved_by']);
        $this->assertNotNull($entry['approved_at']);
        $this->assertSame(0, $this->countTargets(self::BANK_ACCOUNTS, 'Y'));
        $this->assertFalse($this->isAvailable(ApproveEntryAction::class, MapStore::ENTRIES, $id));

        // Položku, ke které konektor nedal hodnoty, založit nejde.
        $other = $this->entryId(self::BA, 'Z');
        $this->db->updateWhere(MapStore::ENTRIES, ['create_values' => null], '[id] = %i', $other);
        $refused = $this->gateway(MapStore::ENTRIES)->saveDocument(['id' => $other, 'action' => 'create']);
        $this->assertFalse($refused->isSuccess());
        $this->assertSame(['action', 'create_unavailable'], [$refused->getValidation()->getErrors()[0]->column, $refused->getValidation()->getErrors()[0]->code]);
    }

    // ── Návrh podle syntetiky (#225 D5) ────────────────────────────────────

    /**
     * Účet zdroje bez stejného čísla v cíli dostane návrh na jediný živý
     * analytický účet pod stejnou syntetikou — jen kde se „založit“
     * nenavrhuje. Syntetika `9Z1` v žádné osnově není, takže kandidáty
     * dává jen test.
     */
    public function testTheOnlyAccountUnderTheSyntheticAccountIsProposedWhereNothingIsCreated(): void
    {
        $source = '9Z1' . $this->prefix;
        $this->loadSnapshot('converter.sql', ["'321{p}'" => "'{$source}'"]);
        $target = fn (string $suffix, array $extra = []): int => $this->db->insertRow(self::ACCOUNTS, $extra + [
            'number' => $source . $suffix, 'name' => 'Target ' . $suffix, 'account_level' => 4,
            'g1' => '9', 'g2' => '9Z', 'g3' => '9Z1', 'docState' => 40, 'docStateMain' => 3,
        ]);
        $state = function (int $id, int $docState, int $main): void {
            $this->db->updateWhere(self::ACCOUNTS, ['docState' => $docState, 'docStateMain' => $main], '[id] = %i', $id);
        };
        $proposal = function (): string {
            $this->refresher()->refresh($this->code);
            return $this->decisions(TestSystemConnector::MAP_ACCOUNTS)['9Z1'];
        };
        $a = $target('A');
        // Syntetický účet (jiná úroveň) kandidát není.
        $target('S', ['account_level' => 3]);

        // Nerozhodnutá oblast i způsob „ze zdroje“: účet má vzniknout, ne splynout s jiným.
        $this->assertSame('proposed/create/-/create', $proposal());
        $this->areaModes()->change('accounts', AreaMode::Source, self::USER);
        $this->assertSame('proposed/create/-/create', $proposal());

        // Ručně (a výchozí Shipardu): jediný analytický účet pod 9Z1.
        $this->areaModes()->change('accounts', AreaMode::Manual, self::USER);
        $this->assertSame('proposed/map/@9Z1A/samePrefix', $proposal());
        // Stejný kód má přednost před předponou; nepoužitý účet se nepřevádí.
        $this->assertSame('proposed/skip/-/unused', $this->decisions(TestSystemConnector::MAP_ACCOUNTS)['799']);

        // Dva živé účty pod syntetikou — není z čeho vybrat. Archiv ani koš se nepočítají.
        $b = $target('B');
        $this->assertSame('unmapped/-/-/-', $proposal());
        $state($b, 70, 5);
        $this->assertSame('proposed/map/@9Z1A/samePrefix', $proposal());
        $state($b, 90, 4);
        $this->assertSame('proposed/map/@9Z1A/samePrefix', $proposal());
        // Jediný živý účet v archivu — návrh na archivovaný účet nevznikne.
        $state($a, 70, 5);
        $this->assertSame('unmapped/-/-/-', $proposal());
        $state($a, 40, 3);

        // Řádek, který převod založil z téže položky, kandidát není.
        $this->db->updateWhere(self::ACCOUNTS, ['source_kind' => 'import.' . TestSystemConnector::KIND, 'source_ref' => $source], '[id] = %i', $a);
        $this->assertSame('unmapped/-/-/-', $proposal());
        $this->db->updateWhere(self::ACCOUNTS, ['source_kind' => null, 'source_ref' => null], '[id] = %i', $a);
        $this->assertSame('proposed/map/@9Z1A/samePrefix', $proposal());

        // Stejné číslo v cíli vyhrává.
        $same = $target('');
        $this->assertSame('proposed/map/@9Z1/sameCode', $proposal());
        $this->db->deleteWhere(self::ACCOUNTS, '[id] = %i', $same);
        $this->assertSame('proposed/map/@9Z1A/samePrefix', $proposal());

        $mapId = (int) $this->map(TestSystemConnector::MAP_ACCOUNTS)['id'];
        // Viewer položek: filtr podle navrhovatele a důvod se syntetikou.
        $viewer = new MapEntriesViewer($this->db, MapStore::ENTRIES);
        $viewer->setConfig($this->config);
        $viewer->setDsConfig($this->dsConfig);
        $viewer->setLanguage('cs');
        $viewer->setTables($this->tables);
        $rows = $viewer->selectRows($source, [['id' => 'map', 'value' => (string) $mapId], ['id' => 'proposed_by', 'value' => 'samePrefix']], 0);
        $this->assertSame([$source], array_column($rows, 'source_key'));
        $this->assertSame('Jediný účet pod 9Z1', $viewer->renderGridRow($rows[0])['cells']['reason']);
        $this->assertSame([], $viewer->selectRows($source, [['id' => 'map', 'value' => (string) $mapId], ['id' => 'proposed_by', 'value' => 'sameCode']], 0));

        // Hromadné schválení na mapě i na zdroji; potvrzení říká počet.
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $this->assertTrue($this->isAvailable(ApproveSamePrefixAction::class, RawRegistry::SOURCES, $sourceId));
        $confirm = (string) (new ApproveSamePrefixAction())->describe(MapStore::MAPS, $this->row(MapStore::MAPS, $mapId), $this->detailContext(MapStore::MAPS))->confirm;
        // Další účty fixtury mohou mít jediný účet pod syntetikou v osnově zdroje dat testu.
        $proposed = count(array_filter($this->decisions(TestSystemConnector::MAP_ACCOUNTS), static fn (string $decision): bool => str_ends_with($decision, '/samePrefix')));
        $this->assertStringContainsString("jediným účtem pod svou syntetikou v cíli: {$proposed}.", $confirm);
        $this->assertSame(RecordActionResult::SUCCESS, $this->runAction(ApproveSamePrefixAction::class, MapStore::MAPS, $mapId)->level);
        $this->assertSame('approved/map/@9Z1A/samePrefix', $this->decisions(TestSystemConnector::MAP_ACCOUNTS)['9Z1']);
        $this->assertFalse($this->isAvailable(ApproveSamePrefixAction::class, MapStore::MAPS, $mapId));
        $this->assertFalse($this->isAvailable(ApproveSamePrefixAction::class, RawRegistry::SOURCES, $sourceId));

        // Schválení je rozhodnutí: druhý účet pod syntetikou ho nemění a zmizelý
        // cíl obnova nevrací (D153 platí jen pro „stejný kód“) — hlásí ho nález.
        $state($b, 40, 3);
        $this->assertSame('approved/map/@9Z1A/samePrefix', $proposal());
        $state($a, 90, 4);
        $this->assertSame('approved/map/@9Z1A/samePrefix', $proposal());
        $missing = $this->store->targetMissingIds($mapId, $this->targets()->targetMissingCondition(self::ACCOUNTS, 'e'));
        $this->assertArrayHasKey($this->entryId(TestSystemConnector::MAP_ACCOUNTS, '9Z1'), $missing);

        // Zrušení rozhodnutí navrhuje týmž pravidlem jako obnova: teď jediný živý účet B.
        $this->assertSame(RecordActionResult::SUCCESS, $this->runAction(ResetEntryAction::class, MapStore::ENTRIES, $this->entryId(TestSystemConnector::MAP_ACCOUNTS, '9Z1'))->level);
        $this->assertSame('proposed/map/@9Z1B/samePrefix', $this->decisions(TestSystemConnector::MAP_ACCOUNTS)['9Z1']);
    }

    /**
     * Výběr cíle v řádku (#225 D9): účet bez návrhu má ve sloupci Cíl výběr
     * z cílové tabulky s předností účtů pod svou syntetikou a důvod říká,
     * z kolika se vybírá. Akce `chooseTarget` převede id na `@klíč`, rovnou
     * schválí „zmapovat“ a řádek jde načíst bez ohledu na filtr seznamu.
     */
    public function testTargetChosenInTheRowIsAnApprovedDecision(): void
    {
        $source = '9Z1' . $this->prefix;
        $this->loadSnapshot('converter.sql', ["'321{p}'" => "'{$source}'"]);
        $target = fn (string $suffix, array $extra = []): int => $this->db->insertRow(self::ACCOUNTS, $extra + [
            'number' => $source . $suffix, 'name' => 'Target ' . $suffix, 'account_level' => 4,
            'g1' => '9', 'g2' => '9Z', 'g3' => '9Z1', 'docState' => 40, 'docStateMain' => 3,
        ]);
        $a = $target('A');
        $b = $target('B');
        $synthetic = $target('S', ['account_level' => 3]);
        $this->areaModes()->change('accounts', AreaMode::Manual, self::USER);
        $this->refresher()->refresh($this->code);
        $this->assertSame('unmapped/-/-/-', $this->decisions(TestSystemConnector::MAP_ACCOUNTS)['9Z1']);

        $mapId = (int) $this->map(TestSystemConnector::MAP_ACCOUNTS)['id'];
        $entryId = $this->entryId(TestSystemConnector::MAP_ACCOUNTS, '9Z1');
        $viewer = fn (bool $admin = true): MapEntriesViewer => $this->entriesViewer($admin);
        $cells = fn (bool $admin = true): array => $viewer($admin)->renderGridRow($viewer($admin)->gridRecord($entryId) ?? [])['cells'];
        $toChoose = [['id' => 'map', 'value' => (string) $mapId], ['id' => 'bottomTab', 'value' => EntryTabs::TO_CHOOSE]];
        $proposed = [['id' => 'map', 'value' => (string) $mapId], ['id' => 'bottomTab', 'value' => EntryTabs::PROPOSED]];
        $keys = fn (array $filters): array => array_column($viewer()->selectRows('', $filters, 0), 'source_key');

        // Bez návrhu: řádek je „K výběru“, důvod říká počet účtů pod syntetikou a Cíl je výběr.
        $this->assertContains($source, $keys($toChoose));
        $this->assertNotContains($source, $keys($proposed));
        $this->assertSame('Vyber z 2 účtů pod 9Z1', $cells()['reason']);
        $this->assertSame([
            'action' => ['id' => ChooseTargetAction::ID, 'target' => ['table' => MapStore::ENTRIES, 'recordId' => $entryId]],
            'field' => 'target',
            'lookup' => ['table' => self::ACCOUNTS, 'filter' => ['account_level' => 4], 'prefer' => ['number_prefix' => '9Z1']],
            'value' => null,
            'resolved' => null,
            'placeholder' => 'Vyber cíl',
        ], $cells()['target']['choice']);
        // Kdo akci dostat nesmí, má v buňce text.
        $this->assertArrayNotHasKey('choice', (array) $cells(false)['target']);

        // Počet tlačítka, počet záložky a její řádky se shodují při každé potřebě
        // (#225 D9, D10): nabízená položka (`need = 1`) se vybírá, i když na ni převod
        // nečeká; položka, kterou převod nepotřebuje, je mezi ostatními.
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $other = [['id' => 'map', 'value' => (string) $mapId], ['id' => 'bottomTab', 'value' => EntryTabs::OTHER]];
        $others = array_values(array_diff($keys($toChoose), [$source]));
        foreach ([0 => false, 1 => true, 2 => true] as $need => $offered) {
            $this->db->updateWhere(MapStore::ENTRIES, ['need' => $need], '[id] = %i', $entryId);
            $counts = $this->store->entryCounts($sourceId)[$mapId];
            $this->assertSame($offered, in_array($source, $keys($toChoose), true), "need {$need}: K výběru");
            $this->assertSame(!$offered, in_array($source, $keys($other), true), "need {$need}: Ostatní");
            $this->assertSame(count($keys($toChoose)), $viewer()->getBottomTabCounts('', [['id' => 'map', 'value' => (string) $mapId]])[EntryTabs::TO_CHOOSE], "need {$need}: počet záložky");
            $this->assertSame(count($keys($toChoose)), $counts->offeredUnmapped, "need {$need}: počet tlačítka");
            $this->assertSame(count($others) + ($offered ? 1 : 0), $counts->offeredUnmapped, "need {$need}");
        }

        // Dialog akce z detailu má týž lookup.
        $action = new ChooseTargetAction();
        $record = $this->row(MapStore::ENTRIES, $entryId);
        $this->assertTrue($action->available(MapStore::ENTRIES, $record, $this->detailContext(MapStore::ENTRIES)));
        $field = $action->describe(MapStore::ENTRIES, $record, $this->detailContext(MapStore::ENTRIES))->toArray(true)['dialog']['fields'][0];
        $this->assertSame(['target', 'lookup', self::ACCOUNTS, ['account_level' => 4]], [$field['id'], $field['type'], $field['lookup']['table'], $field['lookup']['filter']]);
        $choose = fn (?int $id): RecordActionResult => $action->execute(
            MapStore::ENTRIES,
            $this->row(MapStore::ENTRIES, $entryId),
            new RecordActionInput(['target' => $id]),
            $this->executeContext(MapStore::ENTRIES),
        );
        $refused = function (?int $id) use ($choose): array {
            try {
                $choose($id);
            } catch (RecordActionValidationException $e) {
                return array_keys($e->fieldErrors());
            }
            $this->fail('Výběr měl být odmítnut.');
        };

        // Id, které v cílové tabulce není, a prázdný výběr jsou chyba pole.
        $this->assertSame(['target'], $refused(null));
        $this->assertSame(['target'], $refused(999999999));
        $this->assertSame('unmapped/-/-/-', $this->decisions(TestSystemConnector::MAP_ACCOUNTS)['9Z1']);

        // Výběr: uloží se klíč, ne id, a rozhodnutí je rovnou schválené člověkem.
        $this->assertSame(RecordActionResult::SUCCESS, $choose($b)->level);
        $this->assertSame('approved/map/@9Z1B/user', $this->decisions(TestSystemConnector::MAP_ACCOUNTS)['9Z1']);
        $this->assertSame(self::USER, (int) $this->row(MapStore::ENTRIES, $entryId)['approved_by']);

        // Řádek po výběru zůstává k načtení, i když filtru „K výběru“ už nevyhovuje,
        // a výběr drží vybraný účet — jde změnit.
        $this->assertNotContains($source, $keys($toChoose));
        $choice = $cells()['target']['choice'];
        $this->assertSame([$b, ['primary' => $source . 'B — Target B']], [$choice['value'], $choice['resolved']]);
        $this->assertSame(RecordActionResult::SUCCESS, $choose($a)->level);
        $this->assertSame('approved/map/@9Z1A/user', $this->decisions(TestSystemConnector::MAP_ACCOUNTS)['9Z1']);

        // Jediný účet pod syntetikou má návrh: je „S návrhem“ a výběr téhož účtu návrh schválí.
        $this->runAction(ResetEntryAction::class, MapStore::ENTRIES, $entryId);
        $this->db->updateWhere(self::ACCOUNTS, ['docState' => 70, 'docStateMain' => 5], '[id] = %i', $b);
        $this->refresher()->refresh($this->code);
        $this->assertSame('proposed/map/@9Z1A/samePrefix', $this->decisions(TestSystemConnector::MAP_ACCOUNTS)['9Z1']);
        $this->assertContains($source, $keys($proposed));
        $this->assertNotContains($source, $keys($toChoose));
        $this->assertSame($a, $cells()['target']['choice']['value']);
        $this->assertSame(RecordActionResult::SUCCESS, $choose($a)->level);
        $this->assertSame('approved/map/@9Z1A/samePrefix', $this->decisions(TestSystemConnector::MAP_ACCOUNTS)['9Z1']);
        // Účet mimo výběr lookupu (syntetický) akce neodmítá — pravidlo cíle je existence záznamu.
        $this->assertSame(RecordActionResult::SUCCESS, $choose($synthetic)->level);
        $this->assertSame('approved/map/@9Z1S/user', $this->decisions(TestSystemConnector::MAP_ACCOUNTS)['9Z1']);

        // Schválené „nepřevádět“ výběr nemá — rozhodnutí se nejdřív ruší.
        $this->runAction(SkipEntryAction::class, MapStore::ENTRIES, $entryId);
        $this->assertFalse($this->isAvailable(ChooseTargetAction::class, MapStore::ENTRIES, $entryId));
        $this->assertArrayNotHasKey('choice', (array) $cells()['target']);
        $this->runAction(ResetEntryAction::class, MapStore::ENTRIES, $entryId);

        // Zamčená oblast: výběr se nenabídne a akce rozhodnutí odmítne.
        $this->assertTrue($this->isAvailable(ChooseTargetAction::class, MapStore::ENTRIES, $entryId));
        (new AreaStore($this->db))->setLocked('accounts', true, self::USER);
        $this->assertFalse($this->isAvailable(ChooseTargetAction::class, MapStore::ENTRIES, $entryId));
        $this->assertArrayNotHasKey('choice', (array) $cells()['target']);
        $this->assertSame(['target'], $refused($a));

        // Mapa oblasti bez pravidla předpony: výběr bez filtru a přednosti.
        $this->targetCostCenter('A');
        $this->refresher()->refresh($this->code);
        $ccEntry = $this->entryId(self::CC, 'B');
        $ccCell = $viewer()->renderGridRow($viewer()->gridRecord($ccEntry) ?? [])['cells']['target'];
        $this->assertSame(['table' => self::COST_CENTERS], $ccCell['choice']['lookup']);
    }

    // ── Mapa ───────────────────────────────────────────────────────────────

    public function testBulkApprovalsOnAMap(): void
    {
        $this->prepare();
        $mapId = (int) $this->map(self::CC)['id'];
        $context = $this->detailContext(MapStore::MAPS);
        $record = $this->row(MapStore::MAPS, $mapId);

        // Potvrzení ukazuje počet položek.
        $this->assertStringContainsString(': 1.', (string) (new ApproveSameCodeAction())->describe(MapStore::MAPS, $record, $context)->confirm);
        $this->assertStringContainsString(': 1.', (string) (new ApproveUnusedAction())->describe(MapStore::MAPS, $record, $context)->confirm);
        $this->assertStringContainsString(': 2.', (string) (new ApproveCreateAction())->describe(MapStore::MAPS, $record, $context)->confirm);

        // Jedné položce konektor nedal hodnoty — chyba ostatní nezastaví.
        $this->db->updateWhere(MapStore::ENTRIES, ['create_values' => null], '[id] = %i', $this->entryId(self::CC, 'C'));
        $result = $this->runAction(ApproveCreateAction::class, MapStore::MAPS, $mapId);
        $this->assertSame(RecordActionResult::WARNING, $result->level);
        $this->assertStringContainsString($this->prefix . 'C', $result->message);
        $this->assertStringContainsString('nedodal hodnoty', $result->message);
        // Schválení do cíle nezapisuje (D68).
        $this->assertSame(0, $this->countTargets(self::COST_CENTERS, 'B'));

        $this->assertSame(RecordActionResult::SUCCESS, $this->runAction(ApproveUnusedAction::class, MapStore::MAPS, $mapId)->level);
        $this->assertSame(RecordActionResult::SUCCESS, $this->runAction(ApproveSameCodeAction::class, MapStore::MAPS, $mapId)->level);

        $this->assertSame([
            'A' => 'approved/map/@A/sameCode',
            'B' => 'approved/create/-/create',
            'C' => 'proposed/create/-/create',
            'D' => 'approved/skip/-/unused',
        ], $this->decisions(self::CC));
        // Co není k schválení, se nenabízí.
        $this->assertFalse($this->isAvailable(ApproveSameCodeAction::class, MapStore::MAPS, $mapId));
        $this->assertFalse($this->isAvailable(ApproveUnusedAction::class, MapStore::MAPS, $mapId));
        $this->assertTrue($this->isAvailable(ApproveCreateAction::class, MapStore::MAPS, $mapId));
    }

    public function testBulkApprovalsOnASourceGoAcrossItsMaps(): void
    {
        $this->targetCostCenter('A');
        $this->targetBankAccount('X');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $bankMap = (int) $this->map(self::BA)['id'];
        $context = $this->detailContext(RawRegistry::SOURCES);
        $record = $this->row(RawRegistry::SOURCES, $sourceId);
        $confirm = fn (string $class): string => (string) (new $class())->describe(RawRegistry::SOURCES, $record, $context)->confirm;

        // Potvrzení ukazuje počet celkem a podle map.
        $this->assertStringContainsString(': 2 (Střediska: 1, Bankovní účty: 1).', $confirm(ApproveSameCodeAction::class));
        $this->assertStringContainsString(': 2 (Střediska: 1, Účty: 1).', $confirm(ApproveUnusedAction::class));
        // Rok 2022 má měsíce neúplné — založit ho nejde, takže se k založení nenavrhuje.
        $this->assertStringContainsString(': 7 (Střediska: 2, Účty: 5).', $confirm(ApproveCreateAction::class));

        // Mapa s politikou „nepoužívat“ se vynechá.
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'skip'], '[id] = %i', $bankMap);
        $this->assertStringContainsString(': 1 (Střediska: 1).', $confirm(ApproveSameCodeAction::class));
        $this->assertSame(RecordActionResult::SUCCESS, $this->runAction(ApproveSameCodeAction::class, RawRegistry::SOURCES, $sourceId)->level);
        $this->assertSame('approved/map/@A/sameCode', $this->decisions(self::CC)['A']);
        $this->assertSame('proposed/map/@X/sameCode', $this->decisions(self::BA)['X']);

        // Položka, která ve snímku chybí, také — akce pak nemá co dělat.
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'block'], '[id] = %i', $bankMap);
        $this->assertTrue($this->isAvailable(ApproveSameCodeAction::class, RawRegistry::SOURCES, $sourceId));
        $this->store->updateEntry($this->entryId(self::BA, 'X'), ['present' => 0]);
        $this->assertFalse($this->isAvailable(ApproveSameCodeAction::class, RawRegistry::SOURCES, $sourceId));
        $this->store->updateEntry($this->entryId(self::BA, 'X'), ['present' => 1]);
        $this->runAction(ApproveSameCodeAction::class, RawRegistry::SOURCES, $sourceId);
        $this->assertSame('approved/map/@X/sameCode', $this->decisions(self::BA)['X']);

        // „Založit“: chyba jedné položky ostatní nezastaví a výsledek ji jmenuje i s mapou.
        $this->db->updateWhere(MapStore::ENTRIES, ['create_values' => null], '[id] = %i', $this->entryId(self::CC, 'C'));
        $result = $this->runAction(ApproveCreateAction::class, RawRegistry::SOURCES, $sourceId);
        $this->assertSame(RecordActionResult::WARNING, $result->level);
        $this->assertStringContainsString('Střediska / ' . $this->prefix . 'C', $result->message);
        $this->assertStringContainsString('nedodal hodnoty', $result->message);
        $this->assertSame(0, $this->countTargets(self::COST_CENTERS, 'B'));

        $this->assertSame(RecordActionResult::SUCCESS, $this->runAction(ApproveUnusedAction::class, RawRegistry::SOURCES, $sourceId)->level);
        $this->assertSame([
            'A' => 'approved/map/@A/sameCode',
            'B' => 'approved/create/-/create',
            'C' => 'proposed/create/-/create',
            'D' => 'approved/skip/-/unused',
        ], $this->decisions(self::CC));
        // Co není k schválení, se nenabízí.
        $this->assertFalse($this->isAvailable(ApproveSameCodeAction::class, RawRegistry::SOURCES, $sourceId));
        $this->assertFalse($this->isAvailable(ApproveUnusedAction::class, RawRegistry::SOURCES, $sourceId));
        $this->assertTrue($this->isAvailable(ApproveCreateAction::class, RawRegistry::SOURCES, $sourceId));
    }

    /**
     * Schválit návrhy (#225 D11): jedno tlačítko schválí všechny nabízené
     * návrhy mapy bez ohledu na druh — přesně záložku „S návrhem“. Popisek
     * nese počet, potvrzení rozepíše, co se stane.
     */
    public function testApproveProposedApprovesEveryKindOnAMapAtOnce(): void
    {
        $this->prepare();
        $mapId = (int) $this->map(self::CC)['id'];
        $context = $this->detailContext(MapStore::MAPS);
        $record = $this->row(MapStore::MAPS, $mapId);

        $descriptor = (new ApproveProposedAction())->describe(MapStore::MAPS, $record, $context);
        $this->assertSame('Schválit návrhy (4)', $descriptor->label);
        // Nejdřív co se zmapuje, pak co se založí, nakonec co se nepřevádí.
        $this->assertMatchesRegularExpression(
            '/^Převést na záznam se stejným kódem: 1\. Založit: 2\. Nepřevádět, protože se (od roku \d{4} )?nepoužily: 1\.$/u',
            (string) $descriptor->confirm,
        );
        // Počet tlačítka je počet záložky „S návrhem“.
        $this->assertSame(4, $this->entriesViewer()->getBottomTabCounts('', [['id' => 'map', 'value' => (string) $mapId]])[EntryTabs::PROPOSED]);
        // Nad seznamem v záložce „S návrhem“ je totéž tlačítko — akce záznamu mapy.
        $header = $this->entriesViewer()->getListHeader('', self::tabFilters($mapId, EntryTabs::PROPOSED));
        $this->assertSame('composite', $header['type']);
        $this->assertSame(['hint', 'actions'], array_column($header['blocks'], 'type'));
        $button = $header['blocks'][1]['items'][0];
        $this->assertSame(
            ['imports.core.approveMapProposed', 'Schválit návrhy (4)', 'record_action', 'primary', ['table' => MapStore::MAPS, 'recordId' => $mapId]],
            [$button['id'], $button['label'], $button['kind'], $button['variant'], $button['target']],
        );
        $this->assertSame((string) $descriptor->confirm, $button['confirm']);
        // Jinde ani bez zvolené mapy tlačítko není; kdo akci dostat nesmí, vidí jen větu.
        $this->assertSame('hint', $this->entriesViewer()->getListHeader('', self::tabFilters($mapId, EntryTabs::TO_CHOOSE))['type']);
        $this->assertSame('hint', $this->entriesViewer()->getListHeader('', [['id' => 'bottomTab', 'value' => EntryTabs::PROPOSED]])['type']);
        $this->assertSame('hint', $this->entriesViewer(false)->getListHeader('', self::tabFilters($mapId, EntryTabs::PROPOSED))['type']);

        // Položka, kterou výběr nepotřebuje, se neschvaluje — a v počtu není.
        $this->db->updateWhere(MapStore::ENTRIES, ['need' => 0], '[id] = %i', $this->entryId(self::CC, 'D'));
        $this->assertSame('Schválit návrhy (3)', (new ApproveProposedAction())->describe(MapStore::MAPS, $record, $context)->label);

        // Jedné položce konektor nedal hodnoty — chyba ostatní nezastaví a výsledek ji jmenuje.
        $this->db->updateWhere(MapStore::ENTRIES, ['create_values' => null], '[id] = %i', $this->entryId(self::CC, 'C'));
        $result = $this->runAction(ApproveProposedAction::class, MapStore::MAPS, $mapId);
        $this->assertSame(RecordActionResult::WARNING, $result->level);
        $this->assertStringContainsString('Schváleno položek: 2, selhalo: 1.', $result->message);
        $this->assertStringContainsString($this->prefix . 'C', $result->message);
        $this->assertSame([
            'A' => 'approved/map/@A/sameCode',
            'B' => 'approved/create/-/create',
            'C' => 'proposed/create/-/create',
            'D' => 'proposed/skip/-/unused',
        ], $this->decisions(self::CC));
        // Schválení do cíle nezapisuje (D68).
        $this->assertSame(0, $this->countTargets(self::COST_CENTERS, 'B'));

        // Zbývá položka, kterou schválit nejde — tlačítko ji dál nabízí; dosavadní akce podle druhu zůstaly.
        $this->assertSame('Schválit návrhy (1)', (new ApproveProposedAction())->describe(MapStore::MAPS, $this->row(MapStore::MAPS, $mapId), $context)->label);
        $this->assertTrue($this->isAvailable(ApproveCreateAction::class, MapStore::MAPS, $mapId));
        $this->db->updateWhere(MapStore::ENTRIES, ['state' => 'unmapped', 'action' => null, 'proposed_by' => null], '[id] = %i', $this->entryId(self::CC, 'C'));
        $this->assertFalse($this->isAvailable(ApproveProposedAction::class, MapStore::MAPS, $mapId));
    }

    /** Na zdroji akce nejdřív vyjmenuje mapy a vynechá ty, jejichž položky jdou jen číst. */
    public function testApproveProposedOnASourceListsItsMapsAndSkipsTheLockedOnes(): void
    {
        $this->targetCostCenter('A');
        $this->targetBankAccount('X');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $context = $this->detailContext(RawRegistry::SOURCES);
        $describe = fn (): \Shipard\Core\RecordAction\RecordActionDescriptor
            => (new ApproveProposedAction())->describe(RawRegistry::SOURCES, $this->row(RawRegistry::SOURCES, $sourceId), $context);

        $confirm = (string) $describe()->confirm;
        // Každá mapa na svém řádku: název, počet a co se stane.
        $lines = explode("\n", $confirm);
        $this->assertGreaterThan(1, count($lines));
        $this->assertContains('Střediska (4) — Převést na záznam se stejným kódem: 1. Založit: 2. Nepřevádět, protože se nepoužily: 1.', $lines, $confirm);
        // Měří-li mapa použití od určitého roku, potvrzení ho řekne.
        $this->db->updateWhere(MapStore::MAPS, ['period_from' => '2024-01-01'], '[id] = %i', (int) $this->map(self::CC)['id']);
        $this->assertStringContainsString('Nepřevádět, protože se od roku 2024 nepoužily: 1.', (string) $describe()->confirm);
        $total = 0;
        foreach ($lines as $line) {
            $this->assertSame(1, preg_match('/^.+ \((\d+)\) — .+\.$/u', $line, $m), $line);
            $total += (int) $m[1];
        }
        $this->assertSame('Schválit návrhy (' . $total . ')', $describe()->label);

        // Mapa s politikou „nepoužívat“ a mapa zamčené oblasti se vynechají.
        $bankMap = (int) $this->map(self::BA)['id'];
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'skip'], '[id] = %i', $bankMap);
        $this->assertStringNotContainsString('Bankovní účty', (string) $describe()->confirm);
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'block'], '[id] = %i', $bankMap);
        (new AreaStore($this->db))->setLocked(self::CC, true, self::USER);
        $this->assertStringNotContainsString('Střediska', (string) $describe()->confirm);
        $this->assertStringContainsString('Bankovní účty', (string) $describe()->confirm);

        $this->runAction(ApproveProposedAction::class, RawRegistry::SOURCES, $sourceId);
        // Zamčená oblast zůstala, jak byla; ostatní mapy jsou schválené.
        $this->assertSame('proposed/map/@A/sameCode', $this->decisions(self::CC)['A']);
        $this->assertSame('approved/map/@X/sameCode', $this->decisions(self::BA)['X']);
    }

    // ── Formulář ───────────────────────────────────────────────────────────

    public function testManualTargetSavedFromTheFormIsAnApprovedDecision(): void
    {
        $this->prepare();
        $gateway = $this->gateway(MapStore::ENTRIES);
        $id = $this->entryId(self::CC, 'D');

        // Uložení beze změny rozhodnutí nemění.
        $this->assertTrue($gateway->saveDocument(['id' => $id, 'action' => 'skip', 'target_ref' => null])->isSuccess());
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::CC)['D']);

        // Neexistující cíl a id místo klíče se odmítnou u pole.
        foreach (['@' . $this->prefix . 'Q' => 'reference_not_found', '42' => 'reference_invalid'] as $target => $code) {
            $result = $gateway->saveDocument(['id' => $id, 'action' => 'map', 'target_ref' => (string) $target]);
            $this->assertFalse($result->isSuccess());
            $errors = $result->getValidation()?->getErrors() ?? [];
            $this->assertSame(['target_ref', $code], [$errors[0]->column, $errors[0]->code]);
        }
        $this->assertFalse($gateway->saveDocument(['id' => $id, 'action' => 'map', 'target_ref' => ''])->isSuccess());
        $this->assertSame('proposed/skip/-/unused', $this->decisions(self::CC)['D']);

        // Platný cíl položku rovnou schválí jako rozhodnutí člověka.
        $this->assertTrue($gateway->saveDocument(['id' => $id, 'action' => 'map', 'target_ref' => '@' . $this->prefix . 'A'])->isSuccess());
        $entry = $this->entries(self::CC)['D'];
        $this->assertSame('approved/map/@A/user', $this->decisions(self::CC)['D']);
        $this->assertSame(self::USER, (int) $entry['approved_by']);
        $this->refresher()->refresh($this->code);
        $this->assertSame('approved/map/@A/user', $this->decisions(self::CC)['D']);

        // Položky zakládá jen obnova map.
        $insert = $gateway->saveDocument(['map' => (int) $entry['map'], 'source_key' => 'manual', 'action' => 'skip']);
        $this->assertFalse($insert->isSuccess());
        $this->assertSame('system_managed', ($insert->getValidation()?->getErrors() ?? [])[0]->code);
    }

    public function testMapPolicyAndDefaultTargetAreSavedFromTheForm(): void
    {
        $this->prepare();
        $gateway = $this->gateway(MapStore::MAPS);
        $id = (int) $this->map(self::CC)['id'];

        $missing = $gateway->saveDocument(['id' => $id, 'policy' => 'default', 'default_target' => '']);
        $this->assertFalse($missing->isSuccess());
        $this->assertSame(['default_target', 'required'], [$missing->getValidation()->getErrors()[0]->column, $missing->getValidation()->getErrors()[0]->code]);
        $this->assertFalse($gateway->saveDocument(['id' => $id, 'policy' => 'default', 'default_target' => '@' . $this->prefix . 'Q'])->isSuccess());

        $this->assertTrue($gateway->saveDocument(['id' => $id, 'policy' => 'default', 'default_target' => '@' . $this->prefix . 'A'])->isSuccess());
        $this->assertSame(['default', '@' . $this->prefix . 'A'], [$this->map(self::CC)['policy'], $this->map(self::CC)['default_target']]);

        // Obnova politiku ani výchozí cíl nepřepíše.
        $this->refresher()->refresh($this->code);
        $this->assertSame(['default', '@' . $this->prefix . 'A'], [$this->map(self::CC)['policy'], $this->map(self::CC)['default_target']]);

        $this->assertTrue($gateway->saveDocument(['id' => $id, 'policy' => 'block', 'default_target' => ''])->isSuccess());
        $this->assertSame(['block', null], [$this->map(self::CC)['policy'], $this->map(self::CC)['default_target']]);

        // Mapu oblasti plánu vypíná a zapíná způsob oblasti, ne politika (D67).
        $skip = $gateway->saveDocument(['id' => $id, 'policy' => 'skip']);
        $this->assertFalse($skip->isSuccess());
        $this->assertSame(['policy', 'area_mode'], [$skip->getValidation()->getErrors()[0]->column, $skip->getValidation()->getErrors()[0]->code]);
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'skip'], '[id] = %i', $id);
        $back = $gateway->saveDocument(['id' => $id, 'policy' => 'block']);
        $this->assertSame('area_mode', $back->getValidation()->getErrors()[0]->code);
        // Mapa z doby před oblastmi (bez oblasti) se řídí jen politikou.
        $this->db->updateWhere(MapStore::MAPS, ['area' => null], '[id] = %i', $id);
        $this->assertTrue($gateway->saveDocument(['id' => $id, 'policy' => 'block'])->isSuccess());
        $this->assertTrue($gateway->saveDocument(['id' => $id, 'policy' => 'skip'])->isSuccess());
    }

    // ── Zdroj ──────────────────────────────────────────────────────────────

    public function testRefreshActionOnTheSource(): void
    {
        $sourceId = fn (): int => (int) $this->sourceRow($this->code)['id'];
        $context = $this->detailContext(RawRegistry::SOURCES);

        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $record = $this->row(RawRegistry::SOURCES, $sourceId());

        // Bez konektoru se akce nenabízí.
        $this->assertFalse($this->action(RefreshMapsAction::class, new ImportConnectors())->available(RawRegistry::SOURCES, $record, $context));

        $result = $this->runAction(RefreshMapsAction::class, RawRegistry::SOURCES, $sourceId());
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertStringContainsString('map: 11.', $result->message);
        $this->assertCount(4, $this->entries(self::CC));
        $this->assertCount(3, $this->entries(self::BA));

        // Bez aktivního snímku také ne.
        $this->db->updateWhere(RawRegistry::SNAPSHOTS, ['state' => 'dropped'], '[source] = %i', $sourceId());
        $this->assertFalse($this->action(RefreshMapsAction::class)->available(RawRegistry::SOURCES, $record, $context));
        $this->db->updateWhere(RawRegistry::SNAPSHOTS, ['state' => 'active'], '[source] = %i', $sourceId());
    }

    /** Kolizi klíčů mezi mapami (#185 D93) řekne akce správci jeho jazykem a nic nezapíše. */
    public function testRefreshActionTellsTheKeyCollisionOfTheConnector(): void
    {
        $this->loadSnapshot();
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $colliding = new ImportConnectors([TestSystemConnector::KIND => new WithOwnerAmongPersons()]);

        try {
            $this->action(RefreshMapsAction::class, $colliding)->execute(
                RawRegistry::SOURCES,
                $this->row(RawRegistry::SOURCES, $sourceId),
                new RecordActionInput([]),
                $this->executeContext(RawRegistry::SOURCES),
            );
            $this->fail('Akce měla kolizi klíčů odmítnout.');
        } catch (RecordActionValidationException $e) {
            $this->assertSame(
                "Konektor dodal hodnotu {$this->prefix}O do map ownPerson i persons nad stejnou tabulkou base_persons_persons — to je chyba konektoru.",
                $e->fieldErrors()[RecordActionValidationException::FORM],
            );
        }
        $this->assertNull($this->store->findMap($sourceId, 'persons'));
    }

    // ── Položky mířící na jeden cíl (#225 D13) ─────────────────────────────

    /** Položky mapy účtů zmapované na jeden účet: `number` → stav, potřeba. */
    private function mergeAccounts(string $target, array $entries): void
    {
        foreach ($entries as $number => [$state, $need]) {
            $this->store->updateEntry((int) $this->entries(self::AC)[$number]['id'], [
                'state' => $state,
                'action' => 'map',
                'target_ref' => '@' . $this->account($target),
                'proposed_by' => $state === 'approved' ? 'user' : 'sameCode',
                'need' => $need,
            ]);
        }
    }

    /** @return list<array<string, mixed>> bloky obsahu nad seznamem */
    private function headerBlocks(int $mapId, string $tab): array
    {
        $header = $this->entriesViewer()->getListHeader('', self::tabFilters($mapId, $tab));
        return ($header['type'] ?? null) === 'composite' ? $header['blocks'] : [$header];
    }

    /**
     * Víc starých účtů na jednom účtu: upozornění nad seznamem v záložkách
     * „S návrhem“ a „Vybrané“, Nechat sloučené ho skryje do další položky,
     * Založit je zvlášť dá položkám schválené „založit“.
     */
    public function testMergedAccountsAreWarnedAboutAndCanBeSplitOrLeft(): void
    {
        $this->targetAccount($this->account('501'), 'Spotřeba');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $mapId = (int) $this->map(self::AC)['id'];
        // Tři vybrané a jedna nabízená s návrhem míří na 501; položka, kterou výběr nepotřebuje, se nepočítá.
        $this->mergeAccounts('501', ['501' => ['approved', 2], '518' => ['approved', 2], '321' => ['approved', 1], '221' => ['proposed', 1], '395' => ['proposed', 0]]);

        foreach ([EntryTabs::PROPOSED, EntryTabs::CHOSEN] as $tab) {
            $blocks = $this->headerBlocks($mapId, $tab);
            $notices = array_values(array_filter($blocks, static fn (array $block): bool => $block['type'] === 'notice'));
            $this->assertCount(1, $notices, $tab);
            $this->assertSame('warning', $notices[0]['tone']);
            $this->assertMatchesRegularExpression('/^4 účty se sloučí do 501\S* Spotřeba\. V účetnictví je pak nerozlišíš\.$/u', $notices[0]['text']);
        }
        // Tlačítka jsou akce záznamu první položky skupiny.
        $blocks = $this->headerBlocks($mapId, EntryTabs::CHOSEN);
        $actions = end($blocks);
        $this->assertSame('actions', $actions['type']);
        $this->assertSame(['imports.core.splitMerged', 'imports.core.keepMerged'], array_column($actions['items'], 'id'));
        $this->assertSame(['Založit je zvlášť', 'Nechat sloučené'], array_column($actions['items'], 'label'));
        $first = $this->entryId(self::AC, '221');
        $this->assertSame(['table' => MapStore::ENTRIES, 'recordId' => $first], $actions['items'][0]['target']);
        $this->assertStringContainsString('(4)', (string) $actions['items'][0]['confirm']);
        // Jinde, bez zvolené mapy a v mapě bez `warnMerge` upozornění není.
        $noticeTypes = static fn (array $blocks): array => array_values(array_filter(array_column($blocks, 'type'), static fn (string $type): bool => $type === 'notice'));
        $this->assertSame([], $noticeTypes($this->headerBlocks($mapId, EntryTabs::TO_CHOOSE)));
        $this->assertSame('hint', $this->entriesViewer()->getListHeader('', [['id' => 'bottomTab', 'value' => EntryTabs::CHOSEN]])['type']);

        // Nechat sloučené: upozornění zmizí pro všechny, rozhodnutí se nemění.
        $before = $this->decisions(self::AC);
        $result = $this->runAction(KeepMergedAction::class, MapStore::ENTRIES, $this->entryId(self::AC, '518'));
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertSame($before, $this->decisions(self::AC));
        $this->assertSame([], $noticeTypes($this->headerBlocks($mapId, EntryTabs::CHOSEN)));
        $this->assertFalse($this->isAvailable(KeepMergedAction::class, MapStore::ENTRIES, $first));
        $this->assertFalse($this->isAvailable(SplitMergedAction::class, MapStore::ENTRIES, $first));
        // Do skupiny přibude položka — upozornění je zpátky.
        $this->mergeAccounts('501', ['395' => ['approved', 2]]);
        $blocks = $this->headerBlocks($mapId, EntryTabs::CHOSEN);
        $this->assertStringStartsWith('5 účtů se sloučí do 501', $blocks[1]['text']);

        // Založit je zvlášť: položka, která je cílem sama, zůstává; co založit nejde, výsledek jmenuje.
        $this->db->updateWhere(MapStore::ENTRIES, ['create_values' => null], '[id] = %i', $this->entryId(self::AC, '395'));
        $result = $this->runAction(SplitMergedAction::class, MapStore::ENTRIES, $first);
        $this->assertSame(RecordActionResult::WARNING, $result->level);
        $this->assertStringContainsString('Zvlášť se založí položek: 3.', $result->message);
        $this->assertStringContainsString('Beze změny zůstává, protože je cílem sama: ' . $this->account('501') . '.', $result->message);
        $this->assertStringContainsString('Založit nejde (1): ' . $this->account('395'), $result->message);
        $decisions = $this->decisions(self::AC);
        $this->assertSame('approved/map/@501/user', $decisions['501']);
        $this->assertSame('approved/map/@501/user', $decisions['395']);
        foreach (['221', '321', '518'] as $number) {
            $this->assertSame('approved/create/-/user', $decisions[$number], $number);
        }
        // Rozhodnutí do cíle nezapisuje (D68).
        $this->assertSame(0, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [number] = %s', self::ACCOUNTS, $this->account('518')));

        // Zamčená oblast: položky jdou jen číst, upozornění ani akce nejsou.
        (new AreaStore($this->db))->setLocked(self::AC, true, self::USER);
        $this->assertSame([], $noticeTypes($this->headerBlocks($mapId, EntryTabs::CHOSEN)));
        $this->assertFalse($this->isAvailable(KeepMergedAction::class, MapStore::ENTRIES, $this->entryId(self::AC, '501')));
    }

    /** Nejvýš tři největší skupiny, zbytek počtem. */
    public function testOnlyTheThreeBiggestMergedGroupsAreListed(): void
    {
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $mapId = (int) $this->map(self::AC)['id'];
        $entries = array_keys($this->entries(self::AC));
        $this->assertGreaterThanOrEqual(6, count($entries));
        // Čtyři cíle: tři po dvou položkách… a čtvrtý se nevejde, proto dvě položky na cíl nestačí — položky se opakují po dvojicích.
        $pairs = array_chunk(array_slice($entries, 0, 6), 2);
        foreach ($pairs as $index => $pair) {
            $this->targetAccount($this->account('60' . $index), 'Cíl ' . $index);
            $this->mergeAccounts('60' . $index, [$pair[0] => ['approved', 2], $pair[1] => ['approved', 2]]);
        }
        $blocks = $this->headerBlocks($mapId, EntryTabs::CHOSEN);
        $this->assertSame(['hint', 'notice', 'actions', 'notice', 'actions', 'notice', 'actions'], array_column($blocks, 'type'));

        // Čtvrtá skupina: upozornění vypíše tři a zbytek počtem.
        $this->db->insertRow(MapStore::ENTRIES, ['map' => $mapId, 'source_key' => $this->account('901'), 'source_label' => 'x', 'present' => 1, 'need' => 2, 'state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->account('603'), 'created' => new \DateTimeImmutable(), 'updated' => new \DateTimeImmutable()]);
        $this->db->insertRow(MapStore::ENTRIES, ['map' => $mapId, 'source_key' => $this->account('902'), 'source_label' => 'y', 'present' => 1, 'need' => 2, 'state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->account('603'), 'created' => new \DateTimeImmutable(), 'updated' => new \DateTimeImmutable()]);
        $blocks = $this->headerBlocks($mapId, EntryTabs::CHOSEN);
        $last = end($blocks);
        $this->assertSame(['hint', 'Dalších cílů se sloučenými položkami: 1.'], [$last['type'], $last['text']]);
        $this->assertCount(3, array_filter($blocks, static fn (array $block): bool => $block['type'] === 'notice'));
    }
}
