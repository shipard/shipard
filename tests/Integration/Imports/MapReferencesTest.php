<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaDiff;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\UnresolvedReference;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Ui\MapEntriesViewer;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;

/**
 * Odkazy v hodnotách konektoru v převodu (#185 D102–D104, D107): bankovní
 * účet nese účet v účetnictví odkazem do mapy účtů — id vzniká až při čtení
 * plánu převodu, změna rozhodnutí v mapě účtů je aktualizace řádku
 * a odkaz, který vyřešit nejde, je nález.
 *
 * Odkaz do volitelné oblasti, která se nepřevádí, je prázdná hodnota, ne
 * nález (D159) — test ho ukazuje na plánu, ve kterém jsou účty volitelné.
 *
 * Odkaz dodává konektor testu: účet Y (s měnou a IBAN) odkazuje na účet 221,
 * účet Z na účet 799, který se v převáděném období nepoužívá.
 */
class MapReferencesTest extends ImportMapsTestCase
{
    private const BA = 'bankAccounts';
    private const ACC = 'accounts';
    private const USER = 7;

    private ConfigRuntime $config;
    private DocumentRegistry $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = $this->connectorConfig();
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
    }

    private function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig($this->config);
    }

    private function converter(): AreaConverter
    {
        return new AreaConverter($this->db, $this->documents, $this->config, $this->dsConfig, $this->tables, $this->plan(), $this->connectors());
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    /**
     * Snímek, úvodní nastavení hotové, účty a bankovní účty ze zdroje
     * s obnovenými mapami; návrhy mapy účtů schválené (501, 518, 321 a 221
     * založit, 395 a 799 se v převáděném období nepoužívají).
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

        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        $map = $this->map(self::ACC);
        foreach ($this->entries(self::ACC) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $decisions->approve($entry, $map, self::USER);
            }
        }
    }

    /** Rozhodnutí položky mapy účtů zapsané napřímo — i v zamčené oblasti. */
    private function decideAccount(string $account, string $action, ?string $target = null): void
    {
        $this->store->updateEntry((int) $this->entries(self::ACC)[$account]['id'], [
            'state' => 'approved',
            'action' => $action,
            'target_ref' => $target === null ? null : '@' . $target,
        ]);
    }

    /** Schválené „založit“ bankovního účtu — hodnoty i odkaz na účet jsou od konektoru. */
    private function createBankAccount(string $letter): void
    {
        $entry = $this->entries(self::BA)[$letter];
        $values = $entry['create_values'];
        $this->assertArrayHasKey('accounting_account', is_string($values) ? (array) json_decode($values, true) : (array) $values);
        $this->store->updateEntry((int) $entry['id'], ['state' => 'approved', 'action' => 'create']);
    }

    /** @return array<string, string> skupina „Založení ve zdroji dat“ detailu položky mapy bankovních účtů */
    private function createGroup(string $letter): array
    {
        $viewer = new MapEntriesViewer($this->db, MapStore::ENTRIES);
        $viewer->setConfig($this->config);
        $viewer->setDsConfig($this->dsConfig);
        $viewer->setLanguage('cs');
        $viewer->setTables($this->tables);
        $detail = $viewer->renderDetail((int) $this->entries(self::BA)[$letter]['id']);
        foreach ($detail['tabs'][0]['content']['groups'] ?? [] as $group) {
            if ($group['title'] === 'Založení ve zdroji dat') {
                return array_column($group['items'], 'value', 'label');
            }
        }
        return [];
    }

    private function accountId(string $number): int
    {
        return (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [number] = %s AND [docState] = 40', self::ACCOUNTS, $number);
    }

    /** @return array{id: int, account: ?int, state: int}|null bankovní účet v cíli */
    private function bankAccount(string $letter): ?array
    {
        $row = $this->db->fetchRow('SELECT [id], [accounting_account], [docState] FROM %n WHERE [code] = %s', self::BANK_ACCOUNTS, $this->prefix . $letter);
        return $row === null ? null : [
            'id' => (int) $row['id'],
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

    /**
     * @param list<AreaConvertResult> $results
     * @return AreaConvertResult výsledek oblasti Bankovní účty
     */
    private function ofBankAccounts(array $results): AreaConvertResult
    {
        foreach ($results as $result) {
            if ($result->area->id === self::BA) {
                return $result;
            }
        }
        $this->fail('Převést vše oblast Bankovní účty nepřevedlo.');
    }

    /** @return array<string, int> nenulové počty skupin plánu převodu */
    private static function counts(AreaConvertResult|AreaDiff $plan): array
    {
        return array_filter($plan instanceof AreaDiff ? $plan->counts() : $plan->counts);
    }

    public function testReferenceBecomesTheIdOfTheConvertedRecord(): void
    {
        $this->prepare();
        $this->createBankAccount('Y');
        $converter = $this->converter();

        // Účet 221 se teprve založí — bankovní účet na něj čeká.
        $diff = $this->diff();
        $this->assertSame(['toDecide' => 2, 'unresolved' => 1], self::counts($diff));
        $open = $diff->items(AreaDiffGroup::Unresolved)[0]->unresolved[0];
        $this->assertSame(
            ['accounting_account', UnresolvedReference::NOT_CREATED, self::ACCOUNTS, self::ACC],
            [$open->column, $open->reason, $open->table, $open->area],
        );

        // Převést vše jde po krocích: účty, pak bankovní účty s id účtu.
        $converter->convert($this->source(), self::ACC);
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);
        $this->assertSame(['toDecide' => 2, 'create' => 1], self::counts($this->diff()));
        $result = $converter->convert($this->source(), self::BA);
        $this->assertTrue($result->written && $result->isClean(), json_encode($result->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
        $account = $this->accountId($this->account('221'));
        $this->assertGreaterThan(0, $account);
        $this->assertSame($account, $this->bankAccount('Y')['account'] ?? null);

        // Druhý běh nic nezapíše.
        $again = $converter->convert($this->source(), self::BA);
        $this->assertSame(['toDecide' => 2, 'unchanged' => 1], self::counts($again));
        $this->assertTrue($again->isClean());
    }

    public function testChangedDecisionOfTheReferencedMapUpdatesTheRow(): void
    {
        $this->prepare();
        $this->createBankAccount('Y');
        $converter = $this->converter();
        $converter->convertAll($this->source());
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);
        $converter->convertAll($this->source());
        $row = $this->bankAccount('Y');
        $this->assertSame($this->accountId($this->account('221')), $row['account'] ?? null);

        // Účet 221 se nově mapuje na jiný účet zdroje dat.
        $other = $this->account('221') . '9';
        $this->targetAccount($other);
        $this->decideAccount('221', 'map', $other);
        $this->assertSame(['toDecide' => 2, 'update' => 1], self::counts($this->diff()));
        $this->assertSame(['accounting_account' => $this->accountId($other)], $this->diff()->items(AreaDiffGroup::Update)[0]->values);

        $result = $this->ofBankAccounts($converter->convertAll($this->source()));
        $this->assertTrue($result->written && $result->isClean(), json_encode($result->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertSame(['id' => $row['id'], 'account' => $this->accountId($other), 'state' => 40], $this->bankAccount('Y'));
    }

    public function testUnresolvedReferenceIsAFindingUntilTheReferencedMapIsDecided(): void
    {
        $this->prepare();
        $this->createBankAccount('Y');
        $converter = $this->converter();
        $converter->convertAll($this->source());
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);
        $converter->convertAll($this->source());
        $before = $this->bankAccount('Y');
        $this->assertNotNull($before);

        // Účet 221 se nepřevádí — bankovní účet nemá na co odkázat.
        $this->decideAccount('221', 'skip');
        $result = $this->ofBankAccounts($converter->convertAll($this->source()));
        $this->assertSame(['toDecide' => 2, 'unresolved' => 1], self::counts($result));
        $this->assertSame(
            [[AreaConvertFinding::UNRESOLVED, $this->prefix . 'Y']],
            array_map(static fn (AreaConvertFinding $finding): array => [$finding->kind, $finding->sourceKey], $result->findings),
        );
        $this->assertSame(
            'Záznam nejde zapsat — Účet: ' . $this->account('221') . ' — Bankovní účet se podle mapy Účty nepřevádí.',
            $result->findings[0]->message,
        );
        // Řádek, který v cíli je, zůstává, jak je — a oblast není vyrovnaná.
        $this->assertSame($before, $this->bankAccount('Y'));
        $status = $converter->status($this->source())->area(self::BA);
        $this->assertSame([1, false], [$status?->findings(), $status?->diff?->isSettled()]);

        // Rozhodnutí v odkazované mapě nález vyřeší — odkazující mapa se nemění.
        $other = $this->account('221') . '9';
        $this->targetAccount($other);
        $this->decideAccount('221', 'map', $other);
        $result = $this->ofBankAccounts($converter->convertAll($this->source()));
        $this->assertTrue($result->isClean(), json_encode($result->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertSame($this->accountId($other), $this->bankAccount('Y')['account'] ?? null);
        $this->assertTrue($converter->status($this->source())->area(self::BA)?->diff?->isSettled());
    }

    /** Konfigurace, ve které je oblast Účty volitelná — jinak beze změny. */
    private function withOptionalAccounts(): ConfigRuntime
    {
        $items = (new \ReflectionProperty(ConfigRuntime::class, 'items'))->getValue($this->config);
        foreach ($items[ConversionPlan::CFG_ITEM]['steps'] as $s => $step) {
            foreach ($step['areas'] as $a => $area) {
                if ($area['id'] === self::ACC) {
                    $items[ConversionPlan::CFG_ITEM]['steps'][$s]['areas'][$a]['optional'] = true;
                }
            }
        }
        return ConfigRuntimeFactory::fromItems($items);
    }

    public function testReferenceToAnOptionalAreaThatIsNotConvertedIsAnEmptyValue(): void
    {
        $this->config = $this->withOptionalAccounts();
        $this->assertTrue($this->plan()->area(self::ACC)?->optional);
        $this->prepare();
        $this->createBankAccount('Y');
        $converter = $this->converter();
        $converter->convertAll($this->source());
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);
        $converter->convertAll($this->source());
        $before = $this->bankAccount('Y');
        $this->assertSame($this->accountId($this->account('221')), $before['account'] ?? null);

        // Účet 221 se nepřevádí — účty jsou volitelné, bankovní účet zůstane bez účtu.
        $this->decideAccount('221', 'skip');
        $this->assertSame(['toDecide' => 2, 'update' => 1], self::counts($this->diff()));
        $this->assertSame(['accounting_account' => null], $this->diff()->items(AreaDiffGroup::Update)[0]->values);
        $result = $this->ofBankAccounts($converter->convertAll($this->source()));
        $this->assertTrue($result->written && $result->isClean(), json_encode($result->toArray(), JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertSame(['id' => $before['id'] ?? 0, 'account' => null, 'state' => 40], $this->bankAccount('Y'));
        $this->assertTrue($converter->status($this->source())->area(self::BA)?->diff?->isSettled());
        $this->assertSame(
            $this->account('221') . ' — nepřevádí se, hodnota zůstane prázdná',
            $this->createGroup('Y')['Účet'] ?? null,
        );

        // Jiný výsledek než „nepřevádí se“ zůstává nálezem i u volitelné oblasti.
        $this->store->updateEntry((int) $this->entries(self::ACC)['221']['id'], ['state' => 'proposed', 'action' => 'create']);
        $open = $this->diff()->items(AreaDiffGroup::Unresolved)[0]->unresolved[0];
        $this->assertSame(UnresolvedReference::UNDECIDED, $open->reason);
    }

    public function testDetailOfTheEntryTellsTheReferenceInWords(): void
    {
        $this->prepare();
        $label = 'Účet';

        // Položka bez odkazu řádek nemá; odkaz na položku, která se teprve založí.
        $this->assertArrayNotHasKey($label, $this->createGroup('X'));
        $this->assertSame($this->account('221') . ' (založí se)', $this->createGroup('Y')[$label] ?? null);
        // Účet 799 se v převáděném období nepoužívá — schválený návrh „Nepřevádět“.
        $this->assertSame($this->account('799') . ' — Nikdy nepoužitý se podle mapy Účty nepřevádí', $this->createGroup('Z')[$label] ?? null);

        // Po převodu účtů číslo a název účtu v cíli.
        $this->converter()->convert($this->source(), self::ACC);
        $this->assertSame($this->account('221') . ' — Bankovní účet', $this->createGroup('Y')[$label] ?? null);

        // „Zmapovat“ ukazuje cíl položky v odkazované mapě.
        $other = $this->account('221') . '9';
        $this->targetAccount($other);
        $this->decideAccount('221', 'map', $other);
        $this->assertStringStartsWith($other . ' — ', (string) ($this->createGroup('Y')[$label] ?? ''));
    }

    /** Sloupec, který tabulka ve zdroji dat nemá, se z hodnot vynechá — i s odkazem. */
    public function testColumnTheTableDoesNotHaveIsLeftOutWithItsReference(): void
    {
        $this->prepare();
        $this->createBankAccount('Z');

        $read = fn (array $tables): AreaDiff => (new AreaDiffReader($this->db, $tables, $this->config))
            ->read($this->map(self::BA), 'testSystem', $this->plan()->area(self::BA));

        // S rozšířením modulu banky: účet 799 se nepřevádí — nález.
        $this->assertSame(['toDecide' => 2, 'unresolved' => 1], self::counts($read($this->tables)));

        // Bez něj sloupec není: záznam se založí bez účtu.
        $root = dirname(__DIR__, 3);
        $base = TableDefinition::fromArray(JsoncParser::parseFile($root . '/modules/economy/codebooks/tables/' . self::BANK_ACCOUNTS . '.jsonc'));
        $diff = $read([self::BANK_ACCOUNTS => $base] + $this->tables);
        $this->assertSame(['toDecide' => 2, 'create' => 1], self::counts($diff));
        $this->assertSame(['code', 'name'], array_keys($diff->items(AreaDiffGroup::Create)[0]->values));
    }
}
