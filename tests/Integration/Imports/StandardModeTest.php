<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Economy\Accounting\AccountProvisioning;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Actions\ResolveConflictAction;
use Shipard\Module\Imports\Core\Actions\ConvertAreaAction;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaReset;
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
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Ui\AreasViewer;
use Shipard\Module\Imports\Core\Ui\MapEntriesViewer;
use Shipard\Module\Imports\Core\Ui\MapEntryForm;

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
    use ConversionPageHarness;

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
        $this->config = $this->connectorConfig();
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
        // Plniče testu: klíče výchozích dat rozhodují, která „založit“ vstup do způsobu vrací (D91).
        $this->areaModes(null, $this->standardFills ??= $this->fills())->change($areaId, $mode, self::USER);
        $this->refresher()->refresh($this->code);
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

        // Zamčená oblast, které systémový účet zmizel (Přestavět z rozhodnutí), není hotová, dokud ho Převést nedoplní.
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
        // Oblast s nálezem není převedená — ani podruhé; Převést už nemá co zapsat (#225 D19).
        $this->assertSame(AreaState::Findings, $this->state(self::ACC));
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
        // Cíl tu staví výchozí data — „založit“ se nenavrhuje (D91).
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
        $this->assertSame(AreaState::Findings, $this->state(self::ACC));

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
        // „stejný kód“, ostatní zůstávají bez návrhu — „založit“ se tu nenavrhuje (D91).
        $this->assertSame('proposed/map/@501/sameCode', $this->decisions(self::ACC)['501']);
        $this->assertSame('unmapped/-/-/-', $this->decisions(self::ACC)['518']);
        // Hodnoty zdroje teď čekají na rozhodnutí: zmapovat, nepřevádět, nebo založit vlastní záznam.
        $this->assertSame(AreaState::ToDecide, $this->state(self::ACC));
        $this->approveProposals(self::ACC);
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        foreach ($this->entries(self::ACC) as $entry) {
            if ((string) $entry['state'] !== 'approved') {
                $decisions->skip($entry, self::USER);
            }
        }
        $this->assertSame(AreaState::Ready, $this->state(self::ACC));

        // Druhý běh nic.
        $again = $this->convert(self::ACC);
        $this->assertSame([0, true], [$again->operations(), $again->isClean()]);

        // Zamčeno a po Přestavět z rozhodnutí (rozvrh je prázdný) se oblast postaví znovu.
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);
        $this->assertSame(AreaState::Done, $this->state(self::ACC));
        $this->db->deleteWhere(self::ACCOUNTS, '[number] LIKE %s', '___' . $this->prefix . '%');
        $this->assertSame(AreaState::LockedToConvert, $this->state(self::ACC));
        $this->assertSame(4, $this->convert(self::ACC)->standardRows);
        $this->assertSame(AreaState::Done, $this->state(self::ACC));
    }

    // ── Vlastní záznamy k výchozím datům (D91) ──────────────────────────────

    /** Rozhodne položku mapy účtů jako formulář položky: akce a případně cíl. */
    private function decide(string $number, string $action, ?string $target = null): DocumentResult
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
            ['id' => (int) $this->entries(self::ACC)[$number]['id'], 'action' => $action] + ($target === null ? [] : ['target_ref' => $target]),
        );
    }

    /** Schválí návrhy a zbylé nerozhodnuté položky mapy účtů nepřevádí. */
    private function decideTheRest(): void
    {
        $this->approveProposals(self::ACC);
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        foreach ($this->entries(self::ACC) as $entry) {
            if ((string) $entry['state'] !== 'approved') {
                $decisions->skip($entry, self::USER);
            }
        }
    }

    public function testOwnRecordIsCreatedOnTopOfTheDefaultsAndIsBuiltAgainAfterTheRestart(): void
    {
        $this->prepare('default', null);
        $this->mode(self::ACC, AreaMode::Standard);
        $this->assertTrue($this->convert(self::ACC)->written);
        $this->assertSame(['211' => null, '261' => null, '501' => null, '799' => null], $this->accounts());
        $this->assertSame(AreaState::ToDecide, $this->state(self::ACC));

        // Účet, který výchozí osnova nemá, dostane „založit“ — vlastní záznam navíc.
        $saved = $this->decide('518', 'create');
        $this->assertTrue($saved->isSuccess(), (string) $saved->getErrorMessage());
        $this->assertStringStartsWith('approved/create/', $this->decisions(self::ACC)['518']);
        $this->decideTheRest();
        $this->assertSame(AreaState::ToConvert, $this->state(self::ACC));

        $plan = $this->convert(self::ACC, dryRun: true);
        $this->assertSame([1, 0, 0, []], [$plan->count(AreaDiffGroup::Create), $plan->standardRows, $plan->parametersSet, self::findings($plan)]);
        $result = $this->convert(self::ACC);
        $this->assertTrue($result->written && $result->isClean(), implode(' | ', self::findings($result)));
        $this->assertSame([1, 0], [$result->count(AreaDiffGroup::Create), $result->standardRows]);
        // Vlastní účet má původ záznamu, výchozí řádky ne (D71).
        $built = ['211' => null, '261' => null, '501' => null, '518' => 'import.testSystem', '799' => null];
        $this->assertSame($built, $this->accounts());
        $status = $this->converter()->status($this->source())->area(self::ACC);
        $this->assertSame([AreaState::Ready, 0], [$status?->state, $status?->lineageRows], 'řádek schváleného „založit“ nejsou data z jiného způsobu');

        // Druhý běh nic nezapíše.
        $again = $this->convert(self::ACC);
        $this->assertSame([0, true], [$again->operations(), $again->isClean()]);

        // Hotovo; po Přestavět z rozhodnutí (rozvrh je prázdný) Převést postaví výchozí data i vlastní účet.
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);
        $this->assertSame(AreaState::Done, $this->state(self::ACC));
        $this->db->deleteWhere(self::ACCOUNTS, '[number] LIKE %s', '___' . $this->prefix . '%');
        $this->assertSame(AreaState::LockedToConvert, $this->state(self::ACC));
        $rebuilt = $this->convert(self::ACC);
        $this->assertTrue($rebuilt->written && $rebuilt->isClean(), implode(' | ', self::findings($rebuilt)));
        $this->assertSame([1, 4], [$rebuilt->count(AreaDiffGroup::Create), $rebuilt->standardRows]);
        $this->assertSame($built, $this->accounts());
        $this->assertSame(AreaState::Done, $this->state(self::ACC));

        // Vlastní účet, kterému chybí jen on sám (smazaný řádek), drží zamčenou oblast otevřenou k převodu.
        $this->db->deleteWhere(self::ACCOUNTS, '[number] = %s', $this->account('518'));
        $this->assertSame(AreaState::LockedToConvert, $this->state(self::ACC));
        $this->assertSame([1, 0], [$this->convert(self::ACC)->count(AreaDiffGroup::Create), $this->convert(self::ACC)->standardRows]);
        $this->assertSame(AreaState::Done, $this->state(self::ACC));
    }

    /**
     * Přestavba ve způsobu „výchozí Shipardu“ (#195 D151–D153): schválené
     * „stejný kód“ na výchozí data přestavbu přežije. Po resetu je cíl
     * prázdný, ale jde **nejdřív Převést, pak rozhodovat**: dokud chybí
     * výchozí řádky, nález „cíl neexistuje“ k rozhodování nevede, obnova
     * map schválení ve způsobu výchozí Shipardu nevrací a Převést výchozí
     * řádky doplní bez nálezu.
     */
    public function testApprovedSameCodeOnTheDefaultsSurvivesTheRestart(): void
    {
        $this->prepare('default', null);
        $this->mode(self::ACC, AreaMode::Standard);
        $this->assertTrue($this->convert(self::ACC)->written);
        $this->assertSame('proposed/map/@501/sameCode', $this->decisions(self::ACC)['501']);
        $this->decideTheRest();
        $this->assertSame('approved/map/@501/sameCode', $this->decisions(self::ACC)['501']);
        $this->assertTrue($this->convert(self::ACC)->isClean());
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);
        $this->assertSame(AreaState::Done, $this->state(self::ACC));

        // Reset: rozvrh je prázdný — cíl schváleného „stejný kód“ zmizel spolu s výchozími řádky.
        $this->db->deleteWhere(self::ACCOUNTS, '[number] LIKE %s', '___' . $this->prefix . '%');
        $status = $this->converter()->status($this->source());
        $area = $status->area(self::ACC);
        $this->assertSame([AreaState::LockedToConvert, 1, 0], [$area?->state, $area?->findings(), $area?->targetMissingToDecide()], 'dokud chybí výchozí řádky, položka bez cíle k rozhodování nevede');
        $this->assertSame([self::ACC], array_map(static fn ($locked): string => $locked->area->id, $status->lockedToConvert()), 'Převést vše oblast počítá — Převést ji doplní');

        // Obnova map ve způsobu „výchozí Shipardu“ schválení nevrací.
        $this->assertSame(0, $this->refresher()->refresh($this->code)->revertedSameCode());
        $this->assertSame('approved/map/@501/sameCode', $this->decisions(self::ACC)['501']);

        // Převést doplní výchozí řádky: cíl je zpět, nález zmizel, schválení zůstalo.
        $rebuilt = $this->convert(self::ACC);
        $this->assertTrue($rebuilt->written && $rebuilt->isClean(), implode(' | ', self::findings($rebuilt)));
        $this->assertSame(4, $rebuilt->standardRows);
        $this->assertSame('approved/map/@501/sameCode', $this->decisions(self::ACC)['501']);
        $this->assertSame(AreaState::Done, $this->state(self::ACC));
    }

    public function testCreateOnAKeyOfTheDefaultsIsAConflictAndTheDefaultRowStays(): void
    {
        $this->prepare('default', null);
        $this->mode(self::ACC, AreaMode::Standard);
        $this->assertTrue($this->convert(self::ACC)->written);
        $name = fn (): mixed => $this->db->fetchSingle('SELECT [name] FROM %n WHERE [number] = %s', self::ACCOUNTS, $this->account('501'));
        $this->assertSame('Výchozí spotřeba materiálu', $name());

        // Člověk dá „založit“ účtu, který výchozí data mají — po Převést je to konflikt.
        $this->assertTrue($this->decide('501', 'create')->isSuccess());
        $this->decideTheRest();
        $conflict = ['conflict ' . $this->account('501')];
        $this->assertSame($conflict, self::findings($this->convert(self::ACC, dryRun: true)));
        $result = $this->convert(self::ACC);
        $this->assertSame($conflict, self::findings($result));
        $this->assertStringContainsString('Akce Vyřešit konflikt u položky nabídne, co s tím.', $result->findings[0]->message);
        $this->assertSame(0, $result->count(AreaDiffGroup::Create));
        // Výchozí řádek se nemění a původ nedostane; oblast s konfliktem není vyrovnaná.
        $this->assertSame(['Výchozí spotřeba materiálu', null], [$name(), $this->accounts()['501']]);
        $this->assertSame(AreaState::Conflict, $this->state(self::ACC));

        // Účet pod jiným číslem založit nejde (`renameKey: false`, #225 D12): akce nabízí jen sloučit a nepřevádět.
        $action = new class ($this->connectors(), $this->plan()) extends ResolveConflictAction {
            use TestSystemActionWiring;
        };
        $context = new RecordActionContext(MapStore::ENTRIES, $this->db, $this->config, $this->dsConfig, 'cs', userId: self::USER, isAdmin: true, tables: $this->tables);
        $entry = $this->entries(self::ACC)['501'];
        $this->assertTrue($action->available(MapStore::ENTRIES, $entry, $context));
        $dialog = $action->describe(MapStore::ENTRIES, $entry, $context)->toArray()['dialog'];
        $fields = array_column($dialog['fields'], null, 'id');
        // Účet, který číslo drží, jde z okna prohlédnout — oblast Účty jmenuje v plánu viewer.
        $holder = (int) $this->db->fetchSingle('SELECT [id] FROM %n WHERE [number] = %s', self::ACCOUNTS, $this->account('501'));
        $this->assertSame(
            ['kind' => 'open_detail', 'target' => ['viewerId' => 'economy.accounting.accounts', 'recordId' => $holder]],
            $dialog['side'][0]['rows'][0]['_action'],
        );
        $this->assertSame(
            [ResolveConflictAction::MERGE, ResolveConflictAction::SKIP],
            array_column($fields[ResolveConflictAction::FIELD_RESOLUTION]['options'], 'value'),
        );
        $this->assertArrayNotHasKey(ResolveConflictAction::FIELD_KEY, $fields);
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, $this->plan(), $this->connectors());
        try {
            $decisions->renameKey($entry, $this->map(self::ACC), $this->account('501') . '-2', self::USER);
            $this->fail('Účet nejde založit pod jiným číslem.');
        } catch (DecisionRefused $e) {
            $this->assertStringContainsString('pod jiným', $e->getMessage());
        }

        // Zmapování na výchozí řádek konflikt řeší.
        $this->assertTrue($this->decide('501', 'map', '@' . $this->account('501'))->isSuccess());
        $this->assertSame(AreaState::Ready, $this->state(self::ACC));
    }

    public function testEnteringTheModeReturnsOnlyTheCreatesTheDefaultsHave(): void
    {
        // Ze zdroje: schválená „založit“ všech použitých účtů (501, 518, 321, 221).
        $this->prepare('default', null);
        $this->mode(self::ACC, AreaMode::Source);
        $this->approveProposals(self::ACC);
        $creates = fn (): array => array_map(strval(...), array_keys(array_filter(
            $this->decisions(self::ACC),
            static fn (string $decision): bool => str_starts_with($decision, 'approved/create/'),
        )));
        $this->assertSame(['221', '321', '501', '518'], $creates());

        // Výchozí Shipardu: na návrh se vrací jen „založit“ s klíčem výchozí osnovy (501).
        $change = $this->areaModes(null, $this->standardFills ??= $this->fills())->change(self::ACC, AreaMode::Standard, self::USER);
        $this->assertSame([$this->code->code() . ':' . self::ACC], $change->refreshedMaps);
        $this->assertSame(['221', '321', '518'], $creates());
        $this->assertSame('unmapped/-/-/-', $this->decisions(self::ACC)['501']);
        // Obnova map tu „založit“ nenavrhne — ani vrácené položce.
        $this->refresher()->refresh($this->code);
        $this->assertSame('unmapped/-/-/-', $this->decisions(self::ACC)['501']);

        // Po Resetu oblasti a novém vstupu vlastní „založit“ zůstávají.
        $modes = $this->areaModes(null, $this->standardFills);
        (new AreaReset($this->db, $this->plan(), $modes))->reset(self::ACC, self::USER);
        $this->assertSame(AreaMode::Undecided, AreaStore::modeOf($this->area(self::ACC)));
        $modes->change(self::ACC, AreaMode::Standard, self::USER);
        $this->assertSame(['221', '321', '518'], $creates());

        // Bez druhu osnovy plnič klíče nezná — nevrací se nic, kolizi ukáže až Převést.
        $this->mode(self::ACC, AreaMode::Source);
        $this->approveProposals(self::ACC);
        $this->assertSame(['221', '321', '501', '518'], $creates());
        (new SettingsStore($this->db))->set(self::KIND, null);
        $this->mode(self::ACC, AreaMode::Standard);
        $this->assertSame(['221', '321', '501', '518'], $creates());

        // Ručně se vracejí všechna (D86).
        $this->mode(self::ACC, AreaMode::Manual);
        $this->assertSame([], $creates());
    }

    public function testRowsOfApprovedCreatesAreNotDataOfAnotherMode(): void
    {
        // #185 D89, D91: vlastní účet převedený ve způsobu „výchozí Shipardu“.
        $this->prepare('default', null);
        $this->mode(self::ACC, AreaMode::Standard);
        $this->convert(self::ACC);
        $this->assertTrue($this->decide('518', 'create')->isSuccess());
        $this->decideTheRest();
        $this->assertTrue($this->convert(self::ACC)->isClean());
        $this->assertSame(AreaState::Ready, $this->state(self::ACC));

        // Zrušené „založit“: řádek s původem zůstává a oblasti už nepatří — srovná ho Přestavět z rozhodnutí.
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        $decisions->skip($this->entries(self::ACC)['518'], self::USER);
        $status = $this->converter()->status($this->source())->area(self::ACC);
        $this->assertSame([AreaState::Mismatch, 1, null], [$status?->state, $status?->lineageRows, $status?->diff]);
        $this->assertSame('import.testSystem', $this->accounts()['518']);
        $refused = $this->convert(self::ACC);
        $this->assertFalse($refused->written);
        $this->assertNotNull($refused->refused);

        // Vrácené „založit“ řádek zase oblasti přiřadí.
        $this->assertTrue($this->decide('518', 'create')->isSuccess());
        $this->assertSame(AreaState::Ready, $this->state(self::ACC));

        // Ve způsobu „ručně“ jsou daty z jiného způsobu všechny řádky s původem.
        $this->mode(self::ACC, AreaMode::Manual);
        $status = $this->converter()->status($this->source())->area(self::ACC);
        $this->assertSame([AreaState::Mismatch, 1], [$status?->state, $status?->lineageRows]);
    }

    // ── Rozhodnout položky (D91) ────────────────────────────────────────────

    /**
     * Položky mapy účtů na záložkách „S návrhem“ a „K výběru“ agendy Položky
     * map (`0` = na ostatních záložkách) — bez vybraného rozsahu právě ty,
     * které čekají na rozhodnutí.
     *
     * @return list<string> čísla účtů bez prefixu testu
     */
    private function pendingEntries(string $pending = '1'): array
    {
        $viewer = new MapEntriesViewer($this->db, MapStore::ENTRIES);
        $viewer->setConfig($this->config);
        $viewer->setDsConfig($this->dsConfig);
        $viewer->setLanguage('cs');
        $viewer->setTables($this->tables);
        $rows = [];
        foreach ($pending === '1' ? ['proposed', 'toChoose'] : ['conflicts', 'chosen', 'skipped', 'other'] as $tab) {
            $rows = [...$rows, ...$viewer->selectRows(null, [
                ['id' => 'map', 'value' => (string) (int) $this->map(self::ACC)['id']],
                ['id' => 'bottomTab', 'value' => $tab],
            ], 0)];
        }
        $keys = array_map(fn (array $row): string => str_replace($this->prefix, '', (string) $row['source_key']), $rows);
        sort($keys);
        return $keys;
    }

    /** Kolik položek mapy účtů počítá stav oblasti jako „k rozhodnutí“. */
    private function countedToDecide(): int
    {
        $status = $this->converter()->status($this->source())->area(self::ACC);
        return (int) $status?->toDecide() + (int) $status?->mapPending;
    }

    /**
     * @param array<string, mixed> $detail
     * @return list<array{0: string, 1: string, 2: string}> akce detailu: id, popisek, varianta (jen akce vieweru)
     */
    private static function viewerActions(array $detail): array
    {
        return array_values(array_map(
            static fn (array $action): array => [(string) $action['id'], (string) $action['label'], (string) ($action['variant'] ?? '')],
            array_filter($detail['actions'] ?? [], static fn (array $action): bool => ($action['kind'] ?? '') === 'open_viewer'),
        ));
    }

    public function testDecideEntriesShowsExactlyTheEntriesTheAreaCounts(): void
    {
        $this->prepare('default', null);
        $all = ['221', '321', '395', '501', '518', '799'];

        // Ze zdroje: na schválení čekají všechny návrhy.
        $this->mode(self::ACC, AreaMode::Source);
        $filters = ['map' => (string) (int) $this->map(self::ACC)['id']];
        $this->assertSame([6, $all], [$this->countedToDecide(), $this->pendingEntries()]);
        $this->assertSame([], $this->pendingEntries('0'));
        $detail = $this->areaDetail(self::ACC);
        $this->assertSame(
            [['decideEntries', 'Rozhodnout položky (6)', 'primary'], ['openEntries', 'Otevřít položky', 'secondary']],
            self::viewerActions($detail),
        );
        $this->assertSame(['viewerId' => 'imports.core.mapEntries', 'filters' => $filters], $detail['actions'][0]['target']);
        // Další krok na stránce Převod dat míří rovnou na položky — hlavní akce nese název oblasti.
        $page = $this->page();
        $this->assertSame(
            ['decideEntries', 'Účty: Rozhodnout položky (6)', 'primary', ['viewerId' => 'imports.core.mapEntries', 'filters' => $filters]],
            [$page['actions'][0]['id'], $page['actions'][0]['label'], $page['actions'][0]['variant'], $page['actions'][0]['target']],
        );
        $step = $page['notices'][0];
        $this->assertSame(
            ['Další krok: Účetní rozvrh — Účty: rozhodnout položky (6)', 'Položky mapy oblasti čekají na rozhodnutí. Tlačítko Rozhodnout položky je ukáže — schval návrhy, nebo vyber cíl či Nepřevádět.'],
            [$step['title'], $step['text']],
        );

        // Rozhodnuto: akce Rozhodnout položky není, další krok je Převést.
        $this->approveProposals(self::ACC);
        $this->assertSame([0, []], [$this->countedToDecide(), $this->pendingEntries()]);
        $this->assertSame($all, $this->pendingEntries('0'));
        $this->assertSame([['openEntries', 'Otevřít položky', 'secondary']], self::viewerActions($this->areaDetail(self::ACC)));
        $page = $this->page();
        $this->assertSame('Další krok: Účetní rozvrh — Účty: Převést', $page['notices'][0]['title']);
        $this->assertNotContains('decideEntries', array_column($page['actions'], 'id'));

        // Ručně: schválená „založit“ se vrátila; i „založit“ schválené mimo změnu způsobu tu čeká (D86).
        $this->mode(self::ACC, AreaMode::Manual);
        $this->store->updateEntry((int) $this->entries(self::ACC)['518']['id'], ['state' => 'approved', 'action' => 'create']);
        $manual = ['221', '321', '501', '518'];
        $this->assertSame([4, $manual], [$this->countedToDecide(), $this->pendingEntries()]);
        $this->assertSame(['395', '799'], $this->pendingEntries('0'));
        $this->assertSame('Rozhodnout položky (4)', self::viewerActions($this->areaDetail(self::ACC))[0][1]);

        // Výchozí Shipardu: schválené „založit“ je rozhodnuté (D91). Dokud chybí výchozí
        // řádky, oblast stojí na Převést — Rozhodnout položky není hlavní akcí.
        $this->mode(self::ACC, AreaMode::Standard);
        $standard = ['221', '321', '501'];
        $this->assertSame([AreaState::ToConvert, 3, $standard], [$this->state(self::ACC), $this->countedToDecide(), $this->pendingEntries()]);
        $this->assertSame(['decideEntries', 'Rozhodnout položky (3)', 'secondary'], self::viewerActions($this->areaDetail(self::ACC))[0]);
        $this->assertSame('Další krok: Účetní rozvrh — Účty: Převést', $this->page()['notices'][0]['title']);
        // Po doplnění výchozích řádků oblast stojí na rozhodnutí.
        $this->convert(self::ACC);
        $this->assertSame([AreaState::ToDecide, 3, $standard], [$this->state(self::ACC), $this->countedToDecide(), $this->pendingEntries()]);
        $this->assertSame(['decideEntries', 'Rozhodnout položky (3)', 'primary'], self::viewerActions($this->areaDetail(self::ACC))[0]);

        // Zamčená oblast: nové hodnoty snímku jdou jen číst — akce není hlavní.
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);
        $this->assertSame(['decideEntries', 'Rozhodnout položky (3)', 'secondary'], self::viewerActions($this->areaDetail(self::ACC))[0]);
    }

    public function testEntryFormOffersCreateAndTellsTheKeysOfTheDefaults(): void
    {
        $this->prepare('default', null);
        $this->mode(self::ACC, AreaMode::Standard);
        $this->convert(self::ACC);

        $fills = $this->standardFills ??= $this->fills();
        $form = function (string $number) use ($fills): array {
            $form = new class (MapStore::ENTRIES, $this->connectors(), $fills) extends MapEntryForm {
                public function __construct(string $table, private readonly ImportConnectors $registry, private readonly StandardFills $fills)
                {
                    parent::__construct($table);
                }

                protected function connectors(): ImportConnectors
                {
                    return $this->registry;
                }

                protected function standardFills(): ?StandardFills
                {
                    return $this->fills;
                }
            };
            $form->setConfig($this->config);
            $form->setDb($this->db);
            $form->setDsConfig($this->dsConfig);
            $form->setTableDef($this->tables[MapStore::ENTRIES]);
            $form->setTables($this->tables);
            $form->setLanguage('cs');
            $elements = [];
            $tabs = $form->buildFormDefinition($this->entries(self::ACC)[$number], false)->toArray()['tabs'];
            array_walk_recursive(
                $tabs,
                static function (mixed $value, mixed $key) use (&$elements): void {
                    if (is_string($value)) {
                        $elements[] = $value;
                    }
                },
            );
            return $elements;
        };
        $hint = 'Výchozí data tento klíč mají — zmapuj ho.';

        // Účet mimo výchozí osnovu: „založit“ v nabídce, bez nápovědy.
        $own = $form('518');
        $this->assertContains('create', $own);
        $this->assertNotContains($hint, $own);
        // Účet, který výchozí osnova má: „založit“ jde vybrat, formulář ale radí zmapovat.
        $default = $form('501');
        $this->assertContains('create', $default);
        $this->assertContains($hint, $default);

        // Ručně se „založit“ nenabízí vůbec.
        $this->mode(self::ACC, AreaMode::Manual);
        $manual = $form('518');
        $this->assertNotContains('create', $manual);
        $this->assertNotContains($hint, $manual);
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

    // ── Zobrazení ───────────────────────────────────────────────────────────

    /** @return array<string, mixed> detail oblasti, jak ho staví viewer nad plniči testu */
    private function areaDetail(string $areaId): array
    {
        $viewer = new class ($this->db, AreaStore::TABLE, $this->connectors(), $this->standardFills ??= $this->fills()) extends AreasViewer {
            public function __construct($db, string $table, private readonly ImportConnectors $registry, private readonly StandardFills $fills)
            {
                parent::__construct($db, $table);
            }

            protected function connectors(): ImportConnectors
            {
                return $this->registry;
            }

            protected function standardFills(): ?StandardFills
            {
                return $this->fills;
            }
        };
        $viewer->setConfig($this->config);
        $viewer->setDsConfig($this->dsConfig);
        $viewer->setLanguage('cs');
        $viewer->setTables($this->tables);
        return $viewer->renderDetail((int) $this->area($areaId)['id']);
    }

    /** @return array<string, mixed> stránka Převod dat nad konektorem a plniči testu */
    private function page(): array
    {
        return $this->buildPage(null, $this->connectors(), true, $this->standardFills ??= $this->fills());
    }

    /**
     * @param array<string, mixed> $detail
     * @return list<array<string, mixed>> bloky tabu (obsah `composite`, jinak jediný blok)
     */
    private static function blocks(array $detail, string $tabId): array
    {
        foreach ($detail['tabs'] as $tab) {
            if ($tab['id'] === $tabId) {
                return $tab['content']['type'] === 'composite' ? $tab['content']['blocks'] : [$tab['content']];
            }
        }
        return [];
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @return list<string> texty upozornění
     */
    private static function notices(array $blocks): array
    {
        return array_values(array_map(
            static fn (array $block): string => (string) $block['text'],
            array_filter($blocks, static fn (array $block): bool => $block['type'] === 'notice'),
        ));
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @return list<array<string, mixed>> řádky tabulky, která následuje za nadpisem nebo nápovědou s daným textem
     */
    private static function tableAfter(array $blocks, string $text): array
    {
        foreach ($blocks as $index => $block) {
            if (in_array($block['type'], ['heading', 'hint'], true) && $block['text'] === $text) {
                return $blocks[$index + 1]['rows'] ?? [];
            }
        }
        return [];
    }

    public function testAreaDetailAndStepsShowTheDefaultsAndTheModeParameters(): void
    {
        $this->prepare(null, null);
        $this->openAreas(self::AREA_BALANCES);
        (new AreaStore($this->db))->ensure($this->plan());
        // Oblast, kterou zdroj neplní: rada, čím ji plnit.
        $this->assertSame(
            ['Tuhle oblast zdroj převodu neplní — zvol výchozí data Shipardu, nebo ji plň ručně.'],
            self::notices(self::blocks($this->areaDetail(self::AREA_BALANCES), 'overview')),
        );

        $this->mode(self::ACC, AreaMode::Standard);
        $detail = $this->areaDetail(self::ACC);
        $pending = count($this->entries(self::ACC));
        // Přehled: výchozí data doplnit nejdou celá a položky mapy počkají na Převést.
        $this->assertSame(
            [
                "Položky mapy čekají na rozhodnutí ({$pending}) — nejdřív spusť Převést: návrhy, na co je zmapovat, přijdou s výchozími řádky. Pak je ukáže akce Rozhodnout položky.",
                'Oblast má nálezy (1), které Převést nevyřeší — dokud trvají, nejde označit Hotovo. Podívej se do plánu převodu.',
            ],
            self::notices(self::blocks($detail, 'overview')),
        );
        // Plán převodu: co plniče doplní (u malého počtu i klíče) a parametr způsobu.
        $plan = self::blocks($detail, 'plan');
        $this->assertSame(
            [
                ['fill' => 'Výchozí účtový rozvrh', 'missing' => '—', 'note' => 'Výchozí osnovu nejde doplnit — druh osnovy není rozhodnutý. Nejdřív ho rozhodni v oblasti Parametry osnovy.'],
                ['fill' => 'Systémové účty', 'missing' => '2', 'note' => $this->account('261') . ', ' . $this->account('799')],
            ],
            self::tableAfter($plan, 'Výchozí data Shipardu'),
        );
        $this->assertSame(
            [['parameter' => 'Doplňovat výchozí osnovu', 'proposal' => 'Ano', 'current' => 'nerozhodnuto', 'group' => 'Nastavit']],
            self::tableAfter($plan, 'Parametry, které nastavuje způsob oblasti'),
        );

        // Stránka Převod dat: způsob, stav a počty oblasti v jejím řádku — výchozí řádky
        // a parametr způsobu se počítají do zápisů.
        $item = $this->pageItems('chart', $this->connectors(), $this->standardFills)[self::ACC];
        $this->assertSame(
            ["Výchozí Shipardu · K rozhodnutí: {$pending} • k zápisu: 3 • nálezy: 1", [['label' => 'K převedení', 'style' => 'edit']]],
            [$item['meta'], $item['badges']],
        );

        // Po doplnění čekají položky mapy na rozhodnutí — zmapovat, nepřevádět, nebo založit navíc (D91).
        (new SettingsStore($this->db))->set(self::KIND, 'default');
        $this->convert(self::ACC);
        $detail = $this->areaDetail(self::ACC);
        $this->assertSame(
            ["Položky mapy čekají na rozhodnutí ({$pending}) — každou položku zmapuj na existující záznam, nepřeváděj, nebo jí schval založení vlastního záznamu navíc k výchozím datům. Akce Rozhodnout položky je ukáže."],
            self::notices(self::blocks($detail, 'overview')),
        );
        $this->assertSame(['0', '0'], array_column(self::tableAfter(self::blocks($detail, 'plan'), 'Výchozí data Shipardu'), 'missing'));
        $this->assertSame(
            [['parameter' => 'Doplňovat výchozí osnovu', 'proposal' => 'Ano', 'current' => 'Ano', 'group' => 'Beze změny']],
            self::tableAfter(self::blocks($detail, 'plan'), 'Parametry, které nastavuje způsob oblasti'),
        );
    }

    public function testDataOfAnotherModeAreToldInTheDetailAndAsTheNextStep(): void
    {
        // #185 D89, D91: účty převedené ze zdroje, pak způsob „výchozí Shipardu“ — daty
        // z jiného způsobu je jen účet, jehož klíč mají výchozí data (501): jeho „založit“
        // se vstupem do způsobu vrátilo. Ostatní převedené účty jsou vlastní záznamy.
        $this->prepare('default', null);
        $this->mode(self::ACC, AreaMode::Source);
        $this->approveProposals(self::ACC);
        $this->assertTrue($this->convert(self::ACC)->written);
        $this->assertGreaterThan(1, count(array_filter($this->accounts())));
        $converted = 1;

        $this->mode(self::ACC, AreaMode::Standard);
        $this->assertSame(AreaState::Mismatch, $this->state(self::ACC));
        $this->assertStringNotContainsString('/create/', $this->decisions(self::ACC)['501']);
        $this->assertStringStartsWith('approved/create/', $this->decisions(self::ACC)['518']);
        $detail = $this->areaDetail(self::ACC);
        $this->assertSame('Data z jiného způsobu', $detail['badges'][0]['label'] ?? null);
        $this->assertSame(
            ["Oblast má záznamy převedené ze zdroje ({$converted}), ale teď se plní jinak. Změna způsobu se do dat promítne až akcí Přestavět z rozhodnutí na zdroji převodu — nebo oblasti vrať způsob Ze zdroje."],
            self::notices(self::blocks($detail, 'overview')),
        );

        $page = $this->page();
        $this->assertSame(['warning', 'Další krok: Účetní rozvrh — Účty: Přestavět z rozhodnutí'], [$page['notices'][0]['tone'], $page['notices'][0]['title']]);
        // Jedinou takovou oblast řeší Další krok sám — druhá hláška stránky není.
        $this->assertSame(
            ['Oblast má záznamy převedené ze zdroje, ale teď se plní jinak. Změna způsobu se do dat promítne až akcí Přestavět z rozhodnutí — nebo oblasti vrať způsob Ze zdroje.'],
            array_column($page['notices'], 'text'),
        );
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
