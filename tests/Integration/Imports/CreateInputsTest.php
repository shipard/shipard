<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\AuthContext;
use Shipard\Api\Controller\FormController;
use Shipard\Api\DocumentLoader;
use Shipard\Api\FormLoader;
use Shipard\Api\Request;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Form\FormRegistry;
use Shipard\Core\Form\Lookup\LookupRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Module\Imports\Core\Actions\ApproveCreateAction;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConvertTelling;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\CreateInputs;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\InputsMissing;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Ui\MapEntriesViewer;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;
use Shipard\Module\Test\ImportConnector\WithCreateInputs;

/**
 * Vstupy založení položky mapy (#185 D127, tasks/import-module-areas.md U3):
 * mapa bankovních účtů konektoru testu nenese měnu (povinný vstup, výčet)
 * ani účet v účetnictví (nepovinný vstup, odkaz) — doplní je člověk při
 * rozhodnutí „založit“ a Převést je zapíše spolu s hodnotami konektoru.
 */
class CreateInputsTest extends ImportMapsTestCase
{
    private const BA = 'bankAccounts';
    private const ACC = 'accounts';
    private const USER = 7;

    private ConfigRuntime $config;
    private DocumentRegistry $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = $this->connectorConfig(WithCreateInputs::class);
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
    }

    protected function connectors(): ImportConnectors
    {
        return new ImportConnectors([TestSystemConnector::KIND => new WithCreateInputs()]);
    }

    private function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig($this->config);
    }

    private function converter(): AreaConverter
    {
        return new AreaConverter($this->db, $this->documents, $this->config, $this->dsConfig, $this->tables, $this->plan(), $this->connectors());
    }

    private function entryDecisions(): EntryDecisions
    {
        return new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    /**
     * Snímek, úvodní nastavení hotové, účty převedené a zamčené (odkaz
     * vstupu má na co mířit), bankovní účty ze zdroje s obnovenou mapou.
     */
    private function prepare(): void
    {
        $this->loadSnapshot();
        $modes = $this->areaModes();
        $modes->change('fiscalYears', AreaMode::Manual, self::USER);
        (new AreaStore($this->db))->setLocked('fiscalYears', true, self::USER);
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', (int) $this->sourceRow($this->code)['id']);
        $modes->change(self::ACC, AreaMode::Source, self::USER);
        $modes->change(self::BA, AreaMode::Source, self::USER);
        $this->refresher()->refresh($this->code);

        $decisions = $this->entryDecisions();
        $map = $this->map(self::ACC);
        foreach ($this->entries(self::ACC) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $decisions->approve($entry, $map, self::USER);
            }
        }
        $converted = $this->converter()->convert($this->source(), self::ACC);
        $this->assertTrue($converted->written && $converted->isClean(), json_encode($converted->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);
    }

    /** @return array<string, mixed> položka mapy bankovních účtů */
    private function entry(string $letter): array
    {
        return $this->entries(self::BA)[$letter];
    }

    /** Uloží položku jako formulář položky: sloupce a pole vstupů `_input_<sloupec>`. */
    private function save(string $letter, array $data): DocumentResult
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
        return $gateway->saveDocument(['id' => (int) $this->entry($letter)['id']] + $data);
    }

    /** @return array<string, string> pole → kód chyby uložení */
    private static function errors(DocumentResult $result): array
    {
        $errors = [];
        foreach ($result->getValidation()?->getErrors() ?? [] as $error) {
            $errors[$error->column] = (string) $error->code;
        }
        return $errors;
    }

    /** Rozhodnutí „založit“ s vstupy zapsané napřímo. */
    private function approveCreate(string $letter, ?array $inputs): void
    {
        $this->store->updateEntry((int) $this->entry($letter)['id'], [
            'state' => 'approved',
            'action' => 'create',
            'target_ref' => null,
            CreateInputs::COLUMN => $inputs,
        ]);
    }

    private function accountRef(string $synthetic): string
    {
        return '@' . $this->account($synthetic);
    }

    private function accountId(string $synthetic): int
    {
        return (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [number] = %s AND [docState] = 40', self::ACCOUNTS, $this->account($synthetic));
    }

    /** @return array{id: int, currency: string, account: ?int, state: int}|null bankovní účet v cíli */
    private function bankAccount(string $letter): ?array
    {
        $row = $this->db->fetchRow(
            'SELECT [id], [currency], [accounting_account], [docState] FROM %n WHERE [code] = %s',
            self::BANK_ACCOUNTS,
            $this->prefix . $letter,
        );
        return $row === null ? null : [
            'id' => (int) $row['id'],
            'currency' => (string) $row['currency'],
            'account' => $row['accounting_account'] === null ? null : (int) $row['accounting_account'],
            'state' => (int) $row['docState'],
        ];
    }

    private function diff(): AreaDiff
    {
        $diff = $this->converter()->status($this->source())->area(self::BA)?->diff;
        $this->assertNotNull($diff);
        return $diff;
    }

    /** @return array<string, int> nenulové počty skupin plánu převodu */
    private static function counts(AreaConvertResult|AreaDiff $plan): array
    {
        return array_filter($plan instanceof AreaDiff ? $plan->counts() : $plan->counts);
    }

    public function testConnectorMustNotDeliverAColumnOfAnInput(): void
    {
        $this->loadSnapshot();
        $connectors = new ImportConnectors([TestSystemConnector::KIND => new WithCreateInputs(null, WithCreateInputs::CURRENCY)]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("column 'currency' is a create input of the map");
        $this->refresher($connectors)->refresh($this->code);
    }

    public function testRefreshLeavesInputsAlone(): void
    {
        $this->prepare();
        // Sloupce vstupů konektor nedodává — nejsou ani v hodnotách položky.
        $values = $this->entry('Y')['create_values'];
        $values = is_string($values) ? (array) json_decode($values, true) : (array) $values;
        $this->assertSame(['code', 'iban', 'name'], self::sorted(array_keys($values)));
        $this->assertNull($this->entry('Y')[CreateInputs::COLUMN]);

        $inputs = ['accounting_account' => $this->accountRef('221'), 'currency' => 'eur'];
        $this->approveCreate('Y', $inputs);
        $this->refresher()->refresh($this->code);
        $this->assertSame($inputs, CreateInputs::stored($this->entry('Y')));
        $this->assertSame('approved/create/-/-', $this->decisionOf('Y'));
    }

    public function testApprovalNeedsTheRequiredInput(): void
    {
        $this->prepare();
        $decisions = $this->entryDecisions();
        $map = $this->map(self::BA);
        $this->store->updateEntry((int) $this->entry('Y')['id'], ['state' => 'proposed', 'action' => 'create', 'proposed_by' => 'create']);

        try {
            $decisions->approve($this->entry('Y'), $map, self::USER);
            $this->fail('Schválení bez povinného vstupu prošlo.');
        } catch (InputsMissing $e) {
            $this->assertSame(['currency'], $e->columns);
            $this->assertSame('Doplň u položky Měna — bez toho záznam založit nejde.', $e->getMessage());
        }
        $this->assertSame('proposed', $this->entry('Y')['state']);

        // Hromadné schválení položku přeskočí a řekne kolik a proč.
        $context = new RecordActionContext(
            MapStore::MAPS,
            $this->db,
            $this->config,
            $this->dsConfig,
            'cs',
            userId: self::USER,
            isAdmin: true,
            documents: $this->documents,
            tables: $this->tables,
        );
        $record = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', MapStore::MAPS, (int) $map['id']);
        $this->assertNotNull($record);
        $result = (new ApproveCreateAction())->execute(MapStore::MAPS, $record, new RecordActionInput([]), $context);
        $this->assertSame(RecordActionResult::WARNING, $result->level);
        $this->assertStringContainsString('Přeskočeno 1 — chybí Měna.', $result->message);
        $this->assertSame('proposed', $this->entry('Y')['state']);

        // S vyplněným vstupem schválení projde; hodnota mimo nabídku ne.
        $this->store->updateEntry((int) $this->entry('Y')['id'], [CreateInputs::COLUMN => ['currency' => 'xxx']]);
        try {
            $decisions->approve($this->entry('Y'), $map, self::USER);
            $this->fail('Schválení s neplatným vstupem prošlo.');
        } catch (InputsMissing $e) {
            $this->fail('Neplatná hodnota není chybějící vstup.');
        } catch (DecisionRefused $e) {
            $this->assertSame('Hodnota pole Měna už neplatí — oprav ji u položky.', $e->getMessage());
        }
        $this->store->updateEntry((int) $this->entry('Y')['id'], [CreateInputs::COLUMN => ['currency' => 'eur']]);
        $decisions->approve($this->entry('Y'), $map, self::USER);
        $this->assertSame(['approved', ['currency' => 'eur']], [$this->entry('Y')['state'], CreateInputs::stored($this->entry('Y'))]);

        // „Nepřevádět“ i zrušení rozhodnutí vstupy mažou.
        $decisions->skip($this->entry('Y'), self::USER);
        $this->assertNull($this->entry('Y')[CreateInputs::COLUMN]);
        $this->approveCreate('Y', ['currency' => 'eur']);
        $decisions->reset($this->entry('Y'), $map, $decisions->definitionOf($map));
        $this->assertNull($this->entry('Y')[CreateInputs::COLUMN]);
    }

    public function testFormOfTheEntryChecksAndStoresInputs(): void
    {
        $this->prepare();

        // Povinný vstup chybí — chyba jde k jeho poli.
        $refused = $this->save('Y', ['action' => 'create']);
        $this->assertFalse($refused->isSuccess());
        $this->assertSame(['_input_currency' => CreateInputs::REQUIRED], self::errors($refused));

        // Hodnota mimo nabídku, odkaz na záznam, který není, a sloupec, který vstupem není.
        $refused = $this->save('Y', [
            'action' => 'create',
            '_input_currency' => 'xxx',
            '_input_accounting_account' => '@' . $this->prefix . 'NONE',
            '_input_name' => 'Jméno',
        ]);
        $this->assertSame(
            ['_input_accounting_account' => 'reference_not_found', '_input_currency' => CreateInputs::INVALID, '_input_name' => CreateInputs::UNKNOWN],
            self::sortedByKey(self::errors($refused)),
        );
        $this->assertNull($this->entry('Y')[CreateInputs::COLUMN]);

        // Platné vstupy: rozhodnutí člověka s uloženými vstupy, pole formuláře se neukládají.
        $saved = $this->save('Y', ['action' => 'create', '_input_currency' => 'eur', '_input_accounting_account' => $this->accountRef('221')]);
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $this->assertSame('approved/create/-/user', $this->decisionOf('Y'));
        $this->assertSame(['accounting_account' => $this->accountRef('221'), 'currency' => 'eur'], CreateInputs::stored($this->entry('Y')));

        // Změna jen vstupu je nové rozhodnutí; neposlané pole zůstává, prázdné nepovinný vstup maže.
        $saved = $this->save('Y', ['_input_currency' => 'usd']);
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $this->assertSame(['accounting_account' => $this->accountRef('221'), 'currency' => 'usd'], CreateInputs::stored($this->entry('Y')));
        $saved = $this->save('Y', ['_input_accounting_account' => '']);
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $this->assertSame(['currency' => 'usd'], CreateInputs::stored($this->entry('Y')));
        // Vymazat povinný vstup nejde.
        $this->assertSame(['_input_currency' => CreateInputs::REQUIRED], self::errors($this->save('Y', ['_input_currency' => ''])));

        // Jiná akce vstupy zahodí.
        $saved = $this->save('Y', ['action' => 'skip', '_input_currency' => 'eur']);
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $this->assertSame(['approved/skip/-/user', null], [$this->decisionOf('Y'), $this->entry('Y')[CreateInputs::COLUMN]]);
    }

    public function testConvertWritesInputsWithTheValuesOfTheConnector(): void
    {
        $this->prepare();
        $converter = $this->converter();
        $this->assertTrue($this->save('Y', [
            'action' => 'create',
            '_input_currency' => 'eur',
            '_input_accounting_account' => $this->accountRef('221'),
        ])->isSuccess());

        // Plán: vstupy jsou hodnoty založení — výčet skalárem, odkaz jako id.
        $diff = $this->diff();
        $this->assertSame(['toDecide' => 2, 'create' => 1], self::counts($diff));
        $values = $diff->items(AreaDiffGroup::Create)[0]->values;
        $this->assertSame(['eur', $this->accountId('221')], [$values['currency'] ?? null, $values['accounting_account'] ?? null]);

        $result = $converter->convert($this->source(), self::BA);
        $this->assertTrue($result->written && $result->isClean(), json_encode($result->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
        $created = $this->bankAccount('Y');
        $this->assertSame(['eur', $this->accountId('221'), 40], [$created['currency'] ?? null, $created['account'] ?? null, $created['state'] ?? null]);

        // Druhý běh nic nezapíše; změna vstupu je aktualizace téhož řádku.
        $this->assertSame(['toDecide' => 2, 'unchanged' => 1], self::counts($converter->convert($this->source(), self::BA)));
        $this->assertTrue($this->save('Y', ['_input_currency' => 'usd', '_input_accounting_account' => ''])->isSuccess());
        $diff = $this->diff();
        $this->assertSame(['toDecide' => 2, 'update' => 1], self::counts($diff));
        $result = $converter->convert($this->source(), self::BA);
        $this->assertTrue($result->written && $result->isClean(), json_encode($result->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
        // Vymazaný nepovinný vstup hodnotu v cíli maže.
        $this->assertSame(['id' => $created['id'], 'currency' => 'usd', 'account' => null, 'state' => 40], $this->bankAccount('Y'));

        // Smazaný cíl a Převést znovu: záznam vznikne se stejnými vstupy.
        $this->db->deleteWhere(self::BANK_ACCOUNTS, '[id] = %i', $created['id']);
        $result = $converter->convert($this->source(), self::BA);
        $this->assertSame(['toDecide' => 2, 'create' => 1], self::counts($result));
        $this->assertSame('usd', $this->bankAccount('Y')['currency'] ?? null);
    }

    public function testInputReferenceThatCannotBeResolvedIsAFinding(): void
    {
        $this->prepare();
        // Odkaz platil při rozhodnutí; účet mezitím ze zdroje dat zmizel.
        $this->approveCreate('Y', ['accounting_account' => '@' . $this->prefix . 'GONE', 'currency' => 'eur']);

        $diff = $this->diff();
        $this->assertSame(['toDecide' => 2, 'unresolved' => 1], self::counts($diff));
        $open = $diff->items(AreaDiffGroup::Unresolved)[0]->unresolved[0];
        $this->assertSame(['accounting_account', UnresolvedReference::NOT_FOUND], [$open->column, $open->reason]);

        $result = $this->converter()->convert($this->source(), self::BA);
        $this->assertSame([AreaConvertFinding::UNRESOLVED], array_map(static fn (AreaConvertFinding $finding): string => $finding->kind, $result->findings));
        $this->assertNull($this->bankAccount('Y'));
    }

    public function testApprovedCreateWithoutTheRequiredInputWaitsAndIsNotCreated(): void
    {
        $this->prepare();
        $converter = $this->converter();
        // Schválené „založit“ z doby, kdy mapa vstup neměla.
        $this->approveCreate('Y', null);

        $diff = $this->diff();
        $this->assertSame(['toDecide' => 3, 'conflict' => 1], self::counts($diff));
        $conflict = $diff->items(AreaDiffGroup::Conflict)[0];
        $this->assertSame([AreaDiffItem::REASON_INPUT_MISSING, ['currency']], [$conflict->reason, array_keys($conflict->values)]);
        $this->assertSame(AreaState::ToDecide, $converter->status($this->source())->area(self::BA)?->state);

        $result = $converter->convert($this->source(), self::BA);
        $this->assertSame(
            [[AreaConvertFinding::CONFLICT, $this->prefix . 'Y', 'Doplň u položky Měna — bez toho záznam založit nejde.']],
            array_map(static fn (AreaConvertFinding $finding): array => [$finding->kind, $finding->sourceKey, $finding->message], $result->findings),
        );
        $this->assertNull($this->bankAccount('Y'));

        // Doplněný vstup: položka je rozhodnutá a záznam vznikne.
        $this->assertTrue($this->save('Y', ['_input_currency' => 'eur'])->isSuccess());
        $result = $converter->convert($this->source(), self::BA);
        $this->assertSame(['toDecide' => 2, 'create' => 1], self::counts($result));
        $this->assertSame('eur', $this->bankAccount('Y')['currency'] ?? null);
    }

    // ── Obrazovky ───────────────────────────────────────────────────────────

    private function resolver(): ModulePathResolver
    {
        $root = dirname(__DIR__, 3);
        return new ModulePathResolver([$root . '/modules', $root . '/tests/Fixtures/modules']);
    }

    /** Formuláře zdroje dat v jazyce uživatele — jako je dává požadavek. */
    private function forms(): FormRegistry
    {
        $forms = FormLoader::load($this->dsConfig, $this->resolver());
        $forms->setLanguage('cs');
        return $forms;
    }

    private static function admin(): AuthContext
    {
        return new AuthContext(true, self::USER, 'session', null, true);
    }

    /** @return array<string, mixed> `data` odpovědi načtení formuláře položky */
    private function formMeta(string $letter): array
    {
        $response = (new FormController())->meta(
            MapStore::ENTRIES,
            (int) $this->entry($letter)['id'],
            $this->tables,
            $this->db,
            $this->forms(),
            $this->config,
            new LookupRegistry(),
            $this->resolver(),
            'cs',
            [],
            self::admin(),
            $this->documents,
        );
        $this->assertSame(200, $response->getStatus(), (string) json_encode($response->getPayload(), JSON_UNESCAPED_UNICODE));
        return $response->getPayload()['data'];
    }

    /**
     * Uložení formuláře položky přes controller.
     *
     * @param array<string, mixed> $body
     * @return array{0: int, 1: array<string, mixed>} stav a tělo odpovědi
     */
    private function formSave(string $letter, array $body): array
    {
        $request = Request::fromArray(
            'PUT',
            '/_ui/form/' . MapStore::ENTRIES . '/save',
            [],
            (string) json_encode($body),
            ['Content-Type' => 'application/json'],
        );
        $response = (new FormController())->save(
            MapStore::ENTRIES,
            (int) $this->entry($letter)['id'],
            $request,
            $this->tables,
            $this->db,
            $this->config,
            $this->forms(),
            $this->resolver(),
            new LookupRegistry(),
            'cs',
            $this->documents,
            $this->dsConfig,
            self::admin(),
        );
        return [$response->getStatus(), $response->getPayload()];
    }

    /**
     * @param array<string, mixed> $data data formuláře
     * @return array<string, mixed> jen pole vstupů
     */
    private static function inputFields(array $data): array
    {
        return self::sortedByKey(array_filter(
            $data,
            static fn (string $key): bool => str_starts_with($key, CreateInputs::FIELD_PREFIX),
            ARRAY_FILTER_USE_KEY,
        ));
    }

    /**
     * @param array<mixed> $definition definice formuláře
     * @return array<string, array<string, mixed>> pole vstupu → prvek formuláře
     */
    private static function inputElements(array $definition): array
    {
        $elements = [];
        $walk = static function (array $node) use (&$walk, &$elements): void {
            if (is_string($node['column'] ?? null) && str_starts_with($node['column'], CreateInputs::FIELD_PREFIX)) {
                $elements[$node['column']] = $node;
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($definition);
        return $elements;
    }

    private function entriesViewer(): MapEntriesViewer
    {
        $viewer = new MapEntriesViewer($this->db, MapStore::ENTRIES);
        $viewer->setConfig($this->config);
        $viewer->setDsConfig($this->dsConfig);
        $viewer->setLanguage('cs');
        $viewer->setTables($this->tables);
        return $viewer;
    }

    /** @return list<string> písmena položek mapy bankovních účtů na záložkách „S návrhem“ a „K výběru“ (`0` = na ostatních) */
    private function pendingLetters(string $pending = '1'): array
    {
        $rows = [];
        foreach ($pending === '1' ? ['proposed', 'toChoose'] : ['conflicts', 'chosen', 'skipped', 'other'] as $tab) {
            $rows = [...$rows, ...$this->entriesViewer()->selectRows(null, [
                ['id' => 'map', 'value' => (string) (int) $this->map(self::BA)['id']],
                ['id' => 'bottomTab', 'value' => $tab],
            ], 0)];
        }
        return self::sorted(array_map(fn (array $row): string => str_replace($this->prefix, '', (string) $row['source_key']), $rows));
    }

    /** @return array<string, mixed> řádek položky, jak ho čte viewer */
    private function viewerRow(string $letter): array
    {
        foreach ($this->entriesViewer()->selectRows($this->prefix . $letter, [['id' => 'map', 'value' => (string) (int) $this->map(self::BA)['id']]], 0) as $row) {
            if ((string) $row['source_key'] === $this->prefix . $letter) {
                return $row;
            }
        }
        $this->fail('Položka ' . $letter . ' ve vieweru není.');
    }

    /**
     * @param array<mixed> $detail
     * @return array<string, string> položky skupiny „Založení ve zdroji dat“
     */
    private static function createGroup(array $detail): array
    {
        $items = [];
        $walk = static function (array $node) use (&$walk, &$items): void {
            if (($node['title'] ?? null) === 'Založení ve zdroji dat' && is_array($node['items'] ?? null)) {
                $items = array_column($node['items'], 'value', 'label');
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($detail);
        return $items;
    }

    private function columnName(string $column): string
    {
        return ConvertTelling::columnName($this->tables, self::BANK_ACCOUNTS, $column);
    }

    public function testEntryFormOffersInputsAndTheControllerStoresThem(): void
    {
        $this->prepare();

        // Načtení: pole všech vstupů mapy, nevyplněná, a prvek pod cílem na každý.
        $meta = $this->formMeta('Y');
        $this->assertSame(['_input_accounting_account' => null, '_input_currency' => null], self::inputFields($meta['data']));
        $elements = self::inputElements($meta['formDefinition']);
        $this->assertSame(['_input_currency', '_input_accounting_account'], array_keys($elements));
        $currency = $elements['_input_currency'];
        $this->assertSame(
            ['select', 'Měna', true, false, 'nevyplněno', 'Vyplň u akce Založit v cíli — zdroj tuhle hodnotu nemá.'],
            [$currency['type'], $currency['label'], $currency['required'] ?? false, $currency['allow_custom'] ?? false, $currency['placeholder'] ?? null, $currency['hint'] ?? null],
        );
        $this->assertContains('eur', array_column($currency['options'], 'value'));
        $account = $elements['_input_accounting_account'];
        $this->assertSame(
            ['select', $this->columnName('accounting_account'), false, true],
            [$account['type'], $account['label'], $account['required'] ?? false, $account['allow_custom'] ?? false],
        );
        $this->assertNotSame([], $account['options']);
        $this->assertStringStartsWith('@', (string) $account['options'][0]['value']);

        // Uložení bez povinného vstupu: chyba u jeho pole, nic se nezapíše.
        [$status, $payload] = $this->formSave('Y', ['action' => 'create', '_input_accounting_account' => $this->accountRef('221')]);
        $this->assertSame(
            [422, [['_input_currency', CreateInputs::REQUIRED]]],
            [$status, array_map(static fn (array $error): array => [$error['field'], $error['code']], $payload['error']['details'] ?? [])],
        );
        $this->assertNull($this->entry('Y')[CreateInputs::COLUMN]);

        // Uložení se vstupy: sloupec položky, odpověď i další načtení nesou pole vstupů.
        $inputs = ['_input_accounting_account' => $this->accountRef('221'), '_input_currency' => 'eur'];
        [$status, $payload] = $this->formSave('Y', ['action' => 'create'] + $inputs);
        $this->assertSame(200, $status, (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame($inputs, self::inputFields($payload['data']['data']));
        $this->assertSame(['accounting_account' => $this->accountRef('221'), 'currency' => 'eur'], CreateInputs::stored($this->entry('Y')));
        $this->assertSame('approved/create/-/user', $this->decisionOf('Y'));
        $this->assertSame($inputs, self::inputFields($this->formMeta('Y')['data']));

        // Klíč s podtržítkem, který formulář nevyjmenuje, se k dokumentu nedostane.
        [$status, $payload] = $this->formSave('Y', ['_input_name' => 'Jméno', '_input_currency' => 'usd']);
        $this->assertSame(200, $status, (string) json_encode($payload, JSON_UNESCAPED_UNICODE));
        $this->assertSame(['accounting_account' => $this->accountRef('221'), 'currency' => 'usd'], CreateInputs::stored($this->entry('Y')));

        // V oblasti plněné ručně se „založit“ nenabízí — a vstupy s ním.
        (new AreaStore($this->db))->setLocked(self::BA, false, self::USER);
        $this->areaModes()->change(self::BA, AreaMode::Manual, self::USER);
        $this->assertSame([], self::inputElements($this->formMeta('Y')['formDefinition']));
    }

    public function testEntriesViewerShowsInputsAndTheFilterCountsTheMissingOnes(): void
    {
        $this->prepare();
        $toDecide = fn (): int => (int) $this->converter()->status($this->source())->area(self::BA)?->toDecide();
        $undecided = self::sorted(array_keys(array_filter(
            $this->decisions(self::BA),
            static fn (string $decision): bool => !str_starts_with($decision, 'approved/'),
        )));
        $this->assertContains('Y', $undecided);
        $this->assertSame([count($undecided), $undecided], [$toDecide(), $this->pendingLetters()]);

        // Navržené „založit“ bez povinného vstupu: řádek to říká, detail vstup vypíše slovem.
        $this->store->updateEntry((int) $this->entry('Y')['id'], ['state' => 'proposed', 'action' => 'create', 'proposed_by' => 'create']);
        $viewer = $this->entriesViewer();
        $spans = static fn (array $row): array => array_map(static fn (array $span): array => [$span['text'], $span['class'] ?? ''], $row);
        $this->assertContains(['chybí vstup', 'warning'], $spans($viewer->renderRow($this->viewerRow('Y'))['t2']));
        $this->assertContains(['chybí vstup', 'warning'], $spans($viewer->renderGridRow($this->viewerRow('Y'))['cells']['source']));
        $detail = $viewer->renderDetail((int) $this->entry('Y')['id']);
        $this->assertContains(['Chybí vstup', 'warning'], array_map(static fn (array $badge): array => [$badge['label'], $badge['style']], $detail['badges']));
        $this->assertSame(['Měna' => 'nevyplněno'], array_intersect_key(self::createGroup($detail), ['Měna' => 1, $this->columnName('accounting_account') => 1]));

        // Schválené „založit“ bez povinného vstupu (mapa vstup přidala později)
        // čeká dál — filtr ukáže právě ty položky, které počítá stav oblasti.
        $this->approveCreate('Y', null);
        $this->assertSame([count($undecided), $undecided], [$toDecide(), $this->pendingLetters()]);
        $this->assertNotContains('Y', $this->pendingLetters('0'));
        $this->assertContains(['chybí vstup', 'warning'], $spans($this->entriesViewer()->renderRow($this->viewerRow('Y'))['t2']));

        // Doplněné vstupy: položka je rozhodnutá, detail je vypíše názvem a popiskem.
        $this->approveCreate('Y', ['currency' => 'eur', 'accounting_account' => $this->accountRef('221')]);
        $rest = array_values(array_diff($undecided, ['Y']));
        $this->assertSame([count($rest), $rest], [$toDecide(), $this->pendingLetters()]);
        $this->assertContains('Y', $this->pendingLetters('0'));
        $viewer = $this->entriesViewer();
        $currencies = CreateInputs::enumOptions($this->tables[self::BANK_ACCOUNTS], 'currency', $this->config);
        $accountLabel = $this->targets()->labels(self::ACCOUNTS, [$this->accountRef('221')], 'cs')[$this->accountRef('221')];
        // Seznam i tabulka ukazují vstupy u cíle jedním textem; štítek zmizel.
        $inputsText = 'Měna: ' . $currencies['eur']['name'] . ' · ' . $this->columnName('accounting_account') . ': ' . $accountLabel;
        $t2 = $spans($viewer->renderRow($this->viewerRow('Y'))['t2']);
        $this->assertContains([$inputsText, 'muted'], $t2);
        $this->assertNotContains(['chybí vstup', 'warning'], $t2);
        $this->assertContains([$inputsText, 'muted'], $spans($viewer->renderGridRow($this->viewerRow('Y'))['cells']['target']));
        // Položka bez vstupů text nemá.
        $this->assertArrayNotHasKey('inputs_text', $this->viewerRow($rest[0]));
        $detail = $viewer->renderDetail((int) $this->entry('Y')['id']);
        $this->assertNotContains('Chybí vstup', array_column($detail['badges'], 'label'));
        $this->assertSame(
            ['Měna' => (string) $currencies['eur']['name'], $this->columnName('accounting_account') => $accountLabel],
            array_intersect_key(self::createGroup($detail), ['Měna' => 1, $this->columnName('accounting_account') => 1]),
        );

        // Vstup, jehož záznam z cíle zmizel, detail řekne.
        $this->approveCreate('Y', ['currency' => 'eur', 'accounting_account' => '@' . $this->prefix . 'NONE']);
        $this->assertSame(
            '@' . $this->prefix . 'NONE — ve zdroji dat není',
            self::createGroup($this->entriesViewer()->renderDetail((int) $this->entry('Y')['id']))[$this->columnName('accounting_account')],
        );
    }

    private function decisionOf(string $letter): string
    {
        return $this->decisions(self::BA)[$letter];
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);
        return $values;
    }

    /**
     * @param array<string, string> $values
     * @return array<string, string>
     */
    private static function sortedByKey(array $values): array
    {
        ksort($values);
        return $values;
    }
}
