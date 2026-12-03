<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Economy\Accounting\AccountProvisioning;
use Shipard\Module\Imports\Core\Actions\ConvertAreaAction;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Standard\AccountChartFill;
use Shipard\Module\Imports\Core\Areas\Standard\BalancesFill;
use Shipard\Module\Imports\Core\Areas\Standard\StandardContext;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFill;
use Shipard\Module\Imports\Core\Areas\Standard\StandardFills;
use Shipard\Module\Imports\Core\Areas\Standard\StandardMissing;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * **Výchozí data Shipardu** v převodu (#185 D84–D88, task U3): oblast Účty
 * doplní systémové účty v obou způsobech a nastaví doplňování výchozí
 * osnovy podle způsobu, způsob „výchozí Shipardu“ doplní výchozí osnovu
 * a saldokonta bez původu záznamu.
 *
 * Sdílený zdroj dat testů výchozí osnovu, systémové účty i saldokonta má.
 * Plniče proto běží nad vlastním seedem s prefixem testu (osnova,
 * saldokonta) a systémové účty zastupuje plnič se dvěma účty testu —
 * skutečné seznamy kryjí unit testy provisionerů a plničů.
 */
class StandardModeTest extends ImportMapsTestCase
{
    private const ACC = 'accounts';
    private const USER = 7;
    private const KIND = 'economy.accountChart';
    private const SEED = 'economy.accountChartSeed';
    private const BALANCES = 'economy_accbal_balances';
    private const BALANCE_ACCOUNTS = 'economy_accbal_balance_accounts';

    private ConfigRuntime $config;
    private DocumentRegistry $documents;
    /** @var list<string> dočasné seed soubory */
    private array $seedFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->tables[self::BALANCES])) {
            $this->markTestSkipped('Zdroj dat nemá saldokonta (economy.accbal).');
        }
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
    }

    protected function onTearDown(): void
    {
        foreach ($this->seedFiles as $file) {
            @unlink($file);
        }
        if (isset($this->prefix)) {
            $ids = array_map(
                static fn (array $row): int => (int) $row['id'],
                $this->db->fetchAll('SELECT [id] FROM %n WHERE [code] LIKE %s', self::BALANCES, $this->prefix . '%'),
            );
            if ($ids !== []) {
                $this->db->deleteWhere(self::BALANCE_ACCOUNTS, '[balance] IN %in', $ids);
                $this->db->deleteWhere(self::BALANCES, '[id] IN %in', $ids);
            }
        }
        parent::onTearDown();
    }

    // ── fixture ─────────────────────────────────────────────────────────────

    /** Plniče nad daty testu: osnova 501 / 211 / 261, systémové účty 261 / 799, jedna skupina saldokont. */
    private function fills(): StandardFills
    {
        $chart = $this->seedFile([
            ['number' => $this->account('501'), 'name' => 'Výchozí spotřeba materiálu'],
            ['number' => $this->account('211'), 'name' => 'Výchozí pokladna'],
            ['number' => $this->account('261'), 'name' => 'Výchozí peníze na cestě'],
        ]);
        $balances = $this->seedFile([[
            'code' => $this->prefix . 'G',
            'name' => 'Výchozí skupina testu',
            'accounts' => [
                ['account_number' => '311', 'acc_side' => 0, 'amounts_sign' => 1, 'bal_side' => 0],
                ['account_number' => '311', 'acc_side' => 1, 'amounts_sign' => 1, 'bal_side' => 1],
            ],
        ]]);
        $system = new class ([$this->account('261'), $this->account('799')]) implements StandardFill {
            /** @param list<string> $numbers */
            public function __construct(private readonly array $numbers)
            {
            }

            public function missing(StandardContext $context): StandardMissing
            {
                return StandardMissing::ofKeys(AccountProvisioning::missingNumbers($context->db, $this->numbers));
            }

            public function fill(StandardContext $context): int
            {
                $missing = AccountProvisioning::missingNumbers($context->db, $this->numbers);
                foreach ($missing as $number) {
                    AccountProvisioning::insert($context->db, $number, 'Systémový účet testu', null);
                }
                return count($missing);
            }
        };
        return StandardFills::default()
            ->with(StandardFills::ACCOUNT_CHART, new AccountChartFill($chart))
            ->with(StandardFills::SYSTEM_ACCOUNTS, $system)
            ->with(StandardFills::BALANCES, new BalancesFill($balances));
    }

    /** @param list<array<string, mixed>> $entries */
    private function seedFile(array $entries): string
    {
        $file = sys_get_temp_dir() . '/shpd_standard_' . $this->prefix . '_' . count($this->seedFiles) . '.jsonc';
        file_put_contents($file, (string) json_encode($entries));
        return $this->seedFiles[] = $file;
    }

    private function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig($this->config);
    }

    private function converter(): AreaConverter
    {
        return new AreaConverter(
            $this->db,
            $this->documents,
            $this->config,
            $this->dsConfig,
            $this->tables,
            $this->plan(),
            $this->connectors(),
            null,
            $this->standardFills ??= $this->fills(),
        );
    }

    private ?StandardFills $standardFills = null;

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    /** Snímek, hotové Úvodní nastavení a otevřený krok Účetní rozvrh s danými parametry osnovy. */
    private function prepare(?string $kind, ?bool $seed): void
    {
        $this->loadSnapshot();
        $this->areaModes()->change('fiscalYears', AreaMode::Manual, self::USER);
        (new AreaStore($this->db))->setLocked('fiscalYears', true, self::USER);
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', (int) $this->sourceRow($this->code)['id']);
        $settings = new SettingsStore($this->db);
        $settings->set(self::KIND, $kind);
        $settings->set(self::SEED, $seed);
    }

    private function mode(string $areaId, AreaMode $mode): void
    {
        $this->areaModes()->change($areaId, $mode, self::USER);
        $this->refresher()->refresh($this->code);
    }

    private function approveProposals(string $mapId): void
    {
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config);
        $map = $this->map($mapId);
        foreach ($this->entries($mapId) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $decisions->approve($entry, $map, self::USER);
            }
        }
    }

    private function state(string $areaId): ?AreaState
    {
        return $this->converter()->status($this->source())->area($areaId)?->state;
    }

    private function convert(string $areaId, bool $dryRun = false): AreaConvertResult
    {
        return $this->converter()->convert($this->source(), $areaId, $dryRun);
    }

    private function setting(string $key): mixed
    {
        return (new SettingsStore($this->db))->get($key);
    }

    /**
     * Účty testu v cíli: číslo bez prefixu → původ záznamu (`null` = řádek bez původu).
     *
     * @return array<string, ?string>
     */
    private function accounts(): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT [number], [source_kind] FROM %n WHERE [number] LIKE %s ORDER BY [number]', self::ACCOUNTS, '___' . $this->prefix . '%') as $row) {
            $rows[str_replace($this->prefix, '', (string) $row['number'])] = $row['source_kind'] === null ? null : (string) $row['source_kind'];
        }
        return $rows;
    }

    /** @return list<string> nálezy zkráceně: `druh klíč` */
    private static function findings(AreaConvertResult $result): array
    {
        return array_map(static fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . $finding->sourceKey, $result->findings);
    }

    // ── Účty ze zdroje ──────────────────────────────────────────────────────

    public function testAccountsFromTheSourceGetTheSystemAccountsAndSwitchTheDefaultChartOff(): void
    {
        $this->prepare('default', null);
        $this->mode(self::ACC, AreaMode::Source);
        $this->approveProposals(self::ACC);
        $this->assertSame(AreaState::ToConvert, $this->state(self::ACC));

        // Suchý běh: co se založí podle mapy, co doplní výchozí data a který parametr se nastaví.
        $plan = $this->convert(self::ACC, dryRun: true);
        $fromSource = array_keys(array_filter($this->decisions(self::ACC), static fn (string $decision): bool => str_starts_with($decision, 'approved/create/')));
        $this->assertNotSame([], $fromSource);
        $this->assertNotContains('799', $fromSource, 'nepoužitý účet zdroje se nezakládá');
        $this->assertSame([2, 1, []], [$plan->standardRows, $plan->parametersSet, self::findings($plan)]);
        $this->assertSame([], $this->accounts(), 'suchý běh nic nezapsal');
        $this->assertNull($this->setting(self::SEED));

        $result = $this->convert(self::ACC);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame([2, 1], [$result->standardRows, $result->parametersSet]);
        $this->assertFalse($this->setting(self::SEED), 'převedený rozvrh se výchozí osnovou nedoplňuje');
        $accounts = $this->accounts();
        // Systémové účty nemají původ — patří lidem (D71); účty ze zdroje ho mají.
        $this->assertSame(['261' => null, '799' => null], array_intersect_key($accounts, ['261' => 1, '799' => 1]));
        foreach ($fromSource as $number) {
            $this->assertSame('import.testSystem', $accounts[$number] ?? 'chybí', (string) $number);
        }
        $this->assertCount(count($fromSource) + 2, $accounts);
        $this->assertSame(AreaState::Ready, $this->state(self::ACC));

        // Druhý běh nic nezapíše.
        $again = $this->convert(self::ACC);
        $this->assertSame([0, 0, 0, true], [$again->operations(), $again->standardRows, $again->parametersSet, $again->isClean()]);
        $this->assertSame($accounts, $this->accounts());

        // Zamčená oblast, které systémový účet zmizel (Začít znovu), není hotová, dokud ho Převést nedoplní.
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);
        $this->assertSame(AreaState::Done, $this->state(self::ACC));
        $this->db->deleteWhere(self::ACCOUNTS, '[number] = %s', $this->account('261'));
        $this->assertSame(AreaState::LockedToConvert, $this->state(self::ACC));
        $this->assertSame(1, $this->convert(self::ACC)->standardRows);
        $this->assertSame(AreaState::Done, $this->state(self::ACC));
    }

    public function testParameterDecidedOtherwiseIsAFindingAndIsNeverOverwritten(): void
    {
        // Zdroj dat už výchozí osnovu doplňuje — způsob „ze zdroje“ potřebuje opak.
        $this->prepare('default', true);
        $this->mode(self::ACC, AreaMode::Source);
        $this->approveProposals(self::ACC);

        $this->assertSame(['conflict ' . self::SEED], self::findings($this->convert(self::ACC, dryRun: true)));
        $result = $this->convert(self::ACC);
        $this->assertTrue($result->written);
        $this->assertSame(['conflict ' . self::SEED], self::findings($result));
        $this->assertStringContainsString('způsob oblasti potřebuje false', $result->findings[0]->message);
        $this->assertSame([2, 0], [$result->standardRows, $result->parametersSet]);
        $this->assertTrue($this->setting(self::SEED), 'rozhodnutý parametr se nepřepisuje');
        // Oblast s nálezem není převedená — ani podruhé.
        $this->assertSame(AreaState::ToConvert, $this->state(self::ACC));
        $this->assertSame(['conflict ' . self::SEED], self::findings($this->convert(self::ACC)));

        // Člověk parametr změní v Nastavení — oblast je vyrovnaná.
        (new SettingsStore($this->db))->set(self::SEED, false);
        $this->assertSame(AreaState::Ready, $this->state(self::ACC));
    }

    // ── Účty výchozí osnovou ────────────────────────────────────────────────

    public function testAccountsFilledWithTheDefaultChartNeedTheChartKind(): void
    {
        $this->prepare(null, null);
        $this->mode(self::ACC, AreaMode::Standard);
        $this->assertSame(AreaState::ToConvert, $this->state(self::ACC));
        // Převod tu cíl nestaví — „založit“ se nenavrhuje (D86).
        $this->assertSame([], array_filter($this->decisions(self::ACC), static fn (string $decision): bool => str_contains($decision, '/create/')));

        // Bez druhu osnovy: systémové účty a parametr ano, osnova ne — s nálezem.
        $plan = $this->convert(self::ACC, dryRun: true);
        $this->assertSame([2, 1, ['blocked accountChart']], [$plan->standardRows, $plan->parametersSet, self::findings($plan)]);
        $result = $this->convert(self::ACC);
        $this->assertTrue($result->written);
        $this->assertSame([2, 1, ['blocked accountChart']], [$result->standardRows, $result->parametersSet, self::findings($result)]);
        $this->assertStringContainsString('druh osnovy není rozhodnutý', $result->findings[0]->message);
        $this->assertSame(['261' => null, '799' => null], $this->accounts());
        $this->assertTrue($this->setting(self::SEED), 'výchozí osnova se doplňuje i při dalších ds-upgrade');
        $this->assertSame(AreaState::ToConvert, $this->state(self::ACC));

        // S druhem se osnova doplní; účet, který už v rozvrhu je (261), se nepřepíše.
        (new SettingsStore($this->db))->set(self::KIND, 'default');
        $this->assertSame(2, $this->convert(self::ACC, dryRun: true)->standardRows);
        $result = $this->convert(self::ACC);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame([2, 0], [$result->standardRows, $result->parametersSet]);
        $this->assertSame(['211' => null, '261' => null, '501' => null, '799' => null], $this->accounts());
        $this->assertSame(
            'Systémový účet testu',
            $this->db->fetchSingle('SELECT [name] FROM %n WHERE [number] = %s', self::ACCOUNTS, $this->account('261')),
        );

        // Po doplnění se mapa obnovila: účet zdroje se stejným číslem má návrh
        // „stejný kód“, ostatní zůstávají bez návrhu — „založit“ tu není (D86).
        $this->assertSame('proposed/map/@501/sameCode', $this->decisions(self::ACC)['501']);
        $this->assertSame('unmapped/-/-/-', $this->decisions(self::ACC)['518']);
        // Hodnoty zdroje teď čekají na rozhodnutí: zmapovat, nebo nepřevádět.
        $this->assertSame(AreaState::ToDecide, $this->state(self::ACC));
        $this->approveProposals(self::ACC);
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config);
        foreach ($this->entries(self::ACC) as $entry) {
            if ((string) $entry['state'] !== 'approved') {
                $decisions->skip($entry, self::USER);
            }
        }
        $this->assertSame(AreaState::Ready, $this->state(self::ACC));

        // Druhý běh nic.
        $again = $this->convert(self::ACC);
        $this->assertSame([0, true], [$again->operations(), $again->isClean()]);

        // Zamčeno a po Začít znovu (rozvrh je prázdný) se oblast postaví znovu.
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);
        $this->assertSame(AreaState::Done, $this->state(self::ACC));
        $this->db->deleteWhere(self::ACCOUNTS, '[number] LIKE %s', '___' . $this->prefix . '%');
        $this->assertSame(AreaState::LockedToConvert, $this->state(self::ACC));
        $this->assertSame(4, $this->convert(self::ACC)->standardRows);
        $this->assertSame(AreaState::Done, $this->state(self::ACC));
    }

    // ── Saldokonta ──────────────────────────────────────────────────────────

    public function testBalancesAreFilledByTheConvertAction(): void
    {
        $this->prepare('default', false);
        $this->openAreas(self::AREA_BALANCES);
        // Oblast, kterou zdroj neplní, nabízí jen výchozí data a ručně.
        $this->assertSame([AreaMode::Standard, AreaMode::Manual], $this->areaModes()->available(self::AREA_BALANCES));
        $this->areaModes()->change(self::AREA_BALANCES, AreaMode::Standard, self::USER);
        $this->assertSame(AreaState::ToConvert, $this->state(self::AREA_BALANCES));

        $fills = $this->standardFills ??= $this->fills();
        $action = fn (): ConvertAreaAction => new class ($this->connectors(), $this->plan(), $fills) extends ConvertAreaAction {
            public function __construct(
                private readonly ImportConnectors $registry,
                private readonly ConversionPlan $thePlan,
                private readonly StandardFills $fills,
            ) {
            }

            protected function connectors(RecordActionContext $context): ImportConnectors
            {
                return $this->registry;
            }

            protected function plan(RecordActionContext $context): ConversionPlan
            {
                return $this->thePlan;
            }

            protected function standardFills(RecordActionContext $context): ?StandardFills
            {
                return $this->fills;
            }
        };
        $context = fn (bool $execute = false): RecordActionContext => new RecordActionContext(
            AreaStore::TABLE,
            $this->db,
            $this->config,
            $this->dsConfig,
            'cs',
            userId: self::USER,
            isAdmin: true,
            documents: $execute ? $this->documents : null,
            tables: $execute ? $this->tables : [],
        );
        $record = fn (): array => (array) $this->area(self::AREA_BALANCES);

        $this->assertTrue($action()->available(AreaStore::TABLE, $record(), $context()));
        $this->assertSame(
            'Ve zdroji dat se změní: výchozí řádky k doplnění: 1. Pokračovat?',
            $action()->describe(AreaStore::TABLE, $record(), $context())->toArray()['confirm'],
        );
        $result = $action()->execute(AreaStore::TABLE, $record(), new RecordActionInput([]), $context(true));
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertSame('Saldokonta: Doplněno výchozích řádků: 1.', $result->message);

        // Skupina i její řádky jsou v cíli — bez původu záznamu.
        $group = $this->db->fetchRow('SELECT * FROM %n WHERE [code] = %s', self::BALANCES, $this->prefix . 'G');
        $this->assertNotNull($group);
        $this->assertNull($group['source_kind'] ?? null);
        $this->assertSame(2, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [balance] = %i', self::BALANCE_ACCOUNTS, (int) $group['id']));

        $this->assertSame(AreaState::Ready, $this->state(self::AREA_BALANCES));
        $this->assertFalse($action()->available(AreaStore::TABLE, $record(), $context()));
    }

    public function testConvertAllFillsTheDefaultsOfTheWholeStep(): void
    {
        $this->prepare('default', null);
        $this->openAreas(self::AREA_BALANCES);
        $this->mode(self::ACC, AreaMode::Standard);
        $this->areaModes()->change(self::AREA_BALANCES, AreaMode::Standard, self::USER);

        $results = [];
        foreach ($this->converter()->convertAll($this->source()) as $result) {
            $this->assertTrue($result->written && $result->isClean(), $result->area->id . ': ' . implode(' | ', self::findings($result)));
            $results[$result->area->id] = [$result->standardRows, $result->parametersSet];
        }
        // Osnova 501 / 211 / 261 a systémový 799 (261 chtějí oba plniče — jeden řádek), jedna skupina saldokont.
        $this->assertSame([self::ACC => [4, 1], self::AREA_BALANCES => [1, 0]], array_intersect_key($results, [self::ACC => 1, self::AREA_BALANCES => 1]));
        // Účty mají mapu — po doplnění osnovy čekají hodnoty zdroje na rozhodnutí (D86).
        $this->assertSame(AreaState::ToDecide, $this->state(self::ACC));
        $this->assertSame(AreaState::Ready, $this->state(self::AREA_BALANCES));
        $this->assertTrue($this->setting(self::SEED));
    }
}
