<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Actions\ConvertAllAction;
use Shipard\Module\Imports\Core\Actions\ConvertAreaAction;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaState;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Command\ImportConvertCommand;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * **Převést** (#185 D68, D72, task U5): cílová tabulka oblasti se srovná
 * s rozhodnutími položek mapy cestou Document třídy cíle — založení
 * s původem záznamu, aktualizace a archivace se stejným id, obnova,
 * konflikt bez zápisu a vrácení celé oblasti při chybě validace.
 */
class AreaConverterTest extends ImportMapsTestCase
{
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
    private const ACC = 'accounts';
    private const KIND = 'import.testSystem';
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

    private function converter(?ConversionPlan $plan = null): AreaConverter
    {
        return new AreaConverter($this->db, $this->documents, $this->config, $this->dsConfig, $this->tables, $plan ?? $this->plan(), $this->connectors());
    }

    /** Bankovní účet k založení — měnu a číslo dává konektor testu jen účtu Y, dokument cíle je chce. */
    private function decideBankAccount(string $letter): void
    {
        $this->decide(self::BA, $letter, ['action' => 'create', 'create_values' => [
            'code' => $this->prefix . $letter,
            'name' => 'Účet ' . $letter,
            'currency' => 'czk',
            'iban' => 'CZ6508000000192000145399',
        ]]);
    }

    /** Smaže řádky cíle s původem z převodu — to, co po sobě nechá Přestavět z rozhodnutí. */
    private function dropConverted(): void
    {
        foreach ([self::ACCOUNTS, self::COST_CENTERS, self::BANK_ACCOUNTS] as $table) {
            $this->db->deleteWhere($table, '[source_kind] = %s AND [source_ref] LIKE %s', self::KIND, '%' . $this->prefix . '%');
        }
    }

    /** @return array<string, string> oblast → stav */
    private function areaStates(?ConversionPlan $plan = null): array
    {
        $states = [];
        foreach ($this->converter($plan)->status($this->source())->areas() as $area) {
            $states[$area->area->id] = $area->state->value;
        }
        return $states;
    }

    /** @return array<string, string> krok → stav */
    private function stepStates(?ConversionPlan $plan = null): array
    {
        $states = [];
        foreach ($this->converter($plan)->status($this->source())->steps as $step) {
            $states[$step->step->id] = $step->state->value;
        }
        return $states;
    }

    /** @param list<AreaConvertResult> $results */
    private static function areaIds(array $results): array
    {
        return array_map(static fn (AreaConvertResult $result): string => $result->area->id, $results);
    }

    private function convertAllAction(): ConvertAllAction
    {
        return new class ($this->connectors(), $this->plan()) extends ConvertAllAction {
            public function __construct(private readonly ImportConnectors $registry, private readonly ConversionPlan $thePlan)
            {
            }

            protected function connectors(RecordActionContext $context): ImportConnectors
            {
                return $this->registry;
            }

            protected function plan(RecordActionContext $context): ConversionPlan
            {
                return $this->thePlan;
            }
        };
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    /**
     * Odemkne kroky plánu až po číselníky: fiskální roky ručně a hotovo,
     * první převáděný rok, účty ručně a hotovo (`$chart = false` nechá
     * účetní rozvrh otevřený).
     */
    private function openSteps(bool $chart = true): void
    {
        $modes = $this->areaModes();
        $areas = new AreaStore($this->db);
        $modes->change('fiscalYears', AreaMode::Manual, self::USER);
        $areas->setLocked('fiscalYears', true, self::USER);
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', (int) $this->sourceRow($this->code)['id']);
        if ($chart) {
            $modes->change(self::ACC, AreaMode::Manual, self::USER);
            $areas->setLocked(self::ACC, true, self::USER);
        }
    }

    /** Oblast ze zdroje s obnovenou mapou. */
    private function fromSource(string ...$areaIds): void
    {
        foreach ($areaIds as $areaId) {
            $this->areaModes()->change($areaId, AreaMode::Source, self::USER);
        }
        $this->refresher()->refresh($this->code);
    }

    /** Schválí návrhy všech položek mapy, které návrh mají. */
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

    /** @param array<string, mixed> $values rozhodnutí položky zapsané napřímo */
    private function decide(string $mapId, string $key, array $values): void
    {
        $this->store->updateEntry((int) $this->entries($mapId)[$key]['id'], $values + ['state' => 'approved']);
    }

    /** Mapy zdroje zestárnou — čas obnovy má rozlišení na sekundy. */
    private function ageMaps(): void
    {
        $this->db->updateWhere(MapStore::MAPS, ['refreshed_at' => new \DateTimeImmutable('2000-01-01 00:00:00')], '[source] = %i', (int) $this->sourceRow($this->code)['id']);
    }

    /**
     * Řádky cíle tohoto testu: klíč bez prefixu → `id`, název, stav, původ.
     *
     * @return array<string, array{id: int, name: string, state: int, main: int, kind: ?string, ref: ?string}>
     */
    private function rows(string $table): array
    {
        $keyColumn = $table === self::ACCOUNTS ? 'number' : 'code';
        $like = $table === self::ACCOUNTS ? '___' . $this->prefix . '%' : $this->prefix . '_';
        $rows = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE %n LIKE %s ORDER BY [id]', $table, $keyColumn, $like) as $row) {
            $rows[str_replace($this->prefix, '', (string) $row[$keyColumn])] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'state' => (int) $row['docState'],
                'main' => (int) $row['docStateMain'],
                'kind' => $row['source_kind'] === null ? null : (string) $row['source_kind'],
                'ref' => $row['source_ref'] === null ? null : str_replace($this->prefix, '', (string) $row['source_ref']),
            ];
        }
        ksort($rows);
        return $rows;
    }

    /** @return array<string, int> nenulové počty skupin plánu převodu */
    private static function counts(AreaConvertResult $result): array
    {
        return array_filter($result->counts);
    }

    /** @return list<string> nálezy zkráceně: `druh klíč` */
    private function findings(AreaConvertResult $result): array
    {
        return array_map(
            fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . str_replace($this->prefix, '', $finding->sourceKey),
            $result->findings,
        );
    }

    public function testConvertBringsTheTargetInLineWithTheDecisions(): void
    {
        $this->loadSnapshot();
        $this->openSteps();
        $this->fromSource(self::CC);
        // Návrhy: A a B založit, C a D se v převáděném období nepoužívají.
        $this->approveProposals(self::CC);
        $converter = $this->converter();

        // Nanečisto: plán, žádný zápis.
        $plan = $converter->convert($this->source(), self::CC, dryRun: true);
        $this->assertSame([true, false, true], [$plan->dryRun, $plan->written, $plan->isClean()]);
        $this->assertSame(['create' => 2], self::counts($plan));
        $this->assertSame([], $this->rows(self::COST_CENTERS));
        $this->assertNull($this->area(self::CC)['converted_at']);

        // Převést: záznamy rovnou V pořádku, s původem položky.
        $result = $converter->convert($this->source(), self::CC);
        $this->assertSame([false, true, true], [$result->dryRun, $result->written, $result->isClean()]);
        $this->assertSame(['create' => 2], self::counts($result));
        $rows = $this->rows(self::COST_CENTERS);
        $this->assertSame(['A', 'B'], array_keys($rows));
        $this->assertSame(
            ['name' => 'Obchod', 'state' => 40, 'main' => 3, 'kind' => self::KIND, 'ref' => 'B'],
            array_diff_key($rows['B'], ['id' => true]),
        );
        $this->assertNotNull($this->area(self::CC)['converted_at']);
        $this->assertSame('ready', $converter->status($this->source())->area(self::CC)?->state->value);

        // Podruhé nic nezapíše.
        $before = $this->db->fetchAll('SELECT * FROM %n WHERE [code] LIKE %s ORDER BY [id]', self::COST_CENTERS, $this->prefix . '_');
        $again = $converter->convert($this->source(), self::CC);
        $this->assertSame([true, true, 0], [$again->written, $again->isClean(), $again->operations()]);
        $this->assertSame(['unchanged' => 2], self::counts($again));
        $this->assertEquals($before, $this->db->fetchAll('SELECT * FROM %n WHERE [code] LIKE %s ORDER BY [id]', self::COST_CENTERS, $this->prefix . '_'));

        // Další rozhodnutí: založit i D.
        $this->decide(self::CC, 'D', ['action' => 'create', 'target_ref' => null]);
        $this->assertSame(['create' => 1, 'unchanged' => 2], self::counts($converter->convert($this->source(), self::CC)));
        $ids = array_column($this->rows(self::COST_CENTERS), 'id');
        $this->assertCount(3, $ids);

        // Nový snímek: B má jiný název, D zmizelo, přibylo E. Bez obnovy map se nepřevádí.
        $this->loadSnapshot('converter-next.sql', ["'Obchod'" => "'Obchod a servis'"]);
        $this->ageMaps();
        $stale = $converter->convert($this->source(), self::CC);
        $this->assertSame([AreaRuleException::STALE, false], [$stale->refused, $stale->written]);
        $this->assertSame('Obchod', $this->rows(self::COST_CENTERS)['B']['name']);

        $this->refresher()->refresh($this->code);
        $result = $converter->convert($this->source(), self::CC);
        $this->assertTrue($result->written && $result->isClean());
        // Nové E čeká na rozhodnutí — převod ho nezastaví ani nepřevede.
        $this->assertSame(['toDecide' => 1, 'update' => 1, 'archive' => 1, 'unchanged' => 1], self::counts($result));
        $rows = $this->rows(self::COST_CENTERS);
        $this->assertSame($ids, array_column($rows, 'id'));
        $this->assertSame(['Obchod a servis', 40], [$rows['B']['name'], $rows['B']['state']]);
        $this->assertSame([70, 4, self::KIND], [$rows['D']['state'], $rows['D']['main'], $rows['D']['kind']]);
        $this->assertSame(0, $converter->convert($this->source(), self::CC)->operations());

        // Hodnota se vrátila: záznam se obnoví z archivu se stejným id, název zpět.
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
        $result = $converter->convert($this->source(), self::CC);
        $this->assertTrue($result->written && $result->isClean());
        $this->assertSame(['update' => 1, 'restore' => 1, 'unchanged' => 1], self::counts($result));
        $rows = $this->rows(self::COST_CENTERS);
        $this->assertSame($ids, array_column($rows, 'id'));
        $this->assertSame(['Obchod', 40, 3], [$rows['B']['name'], $rows['B']['state'], $rows['B']['main']]);
        $this->assertSame([40, 3], [$rows['D']['state'], $rows['D']['main']]);
        $this->assertSame(0, $converter->convert($this->source(), self::CC)->operations());

        // Záznam v koši se obnoví stejně; položka, která se už nepřevádí, se archivuje.
        $this->db->updateWhere(self::COST_CENTERS, ['docState' => 90, 'docStateMain' => 4], '[id] = %i', $rows['D']['id']);
        $this->decide(self::CC, 'A', ['action' => 'skip']);
        $result = $converter->convert($this->source(), self::CC);
        $this->assertSame(['archive' => 1, 'restore' => 1, 'unchanged' => 1], self::counts($result));
        $rows = $this->rows(self::COST_CENTERS);
        $this->assertSame([70, 40], [$rows['A']['state'], $rows['D']['state']]);
    }

    public function testConflictWritesNothingAndAFailedRowRollsTheAreaBack(): void
    {
        $this->targetCostCenter('A');   // řádek lidí se stejným kódem
        $this->loadSnapshot();
        $this->openSteps();
        $this->fromSource(self::CC);
        $this->decide(self::CC, 'A', ['action' => 'create', 'target_ref' => null]);
        $this->decide(self::CC, 'B', ['action' => 'create']);
        $this->decide(self::CC, 'C', ['action' => 'skip']);
        $this->decide(self::CC, 'D', ['action' => 'skip']);
        $converter = $this->converter();

        // Konflikt: klíč drží řádek bez původu. Nic se pro něj nezaloží, zbytek oblasti ano.
        $result = $converter->convert($this->source(), self::CC);
        $this->assertSame([true, false], [$result->written, $result->isClean()]);
        $this->assertSame(['create' => 1, 'conflict' => 1], self::counts($result));
        $this->assertSame(['conflict A'], $this->findings($result));
        $this->assertStringContainsString($this->prefix . 'A', $result->findings[0]->message);
        $rows = $this->rows(self::COST_CENTERS);
        $this->assertSame([null, 'Target cost center'], [$rows['A']['kind'], $rows['A']['name']]);
        $this->assertSame(self::KIND, $rows['B']['kind']);
        $this->assertSame(1, (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [code] = %s', self::COST_CENTERS, $this->prefix . 'A'));
        // Převést už nemá co zapsat, zbývá jen konflikt (#225 D12).
        $this->assertSame('conflict', $converter->status($this->source())->area(self::CC)?->state->value);
        $this->assertNotNull($this->area(self::CC)['converted_at']);

        // Rozhodnutí opraveno; jiná položka má hodnoty, které dokument cíle odmítne.
        $this->decide(self::CC, 'A', ['action' => 'map', 'target_ref' => '@' . $this->prefix . 'A']);
        // Kód v cíli se od klíče zdroje liší — nález jmenuje oba.
        $this->decide(self::CC, 'C', ['action' => 'create', 'create_values' => ['code' => $this->prefix . 'CX', 'name' => '']]);
        $this->decide(self::CC, 'D', ['action' => 'create']);
        $this->db->updateWhere(AreaStore::TABLE, ['converted_at' => new \DateTimeImmutable('2001-01-01 00:00:00')], '[area] = %s', self::CC);

        $result = $converter->convert($this->source(), self::CC);
        $this->assertSame([false, false, null], [$result->written, $result->isClean(), $result->refused]);
        $this->assertSame(['create' => 2, 'unchanged' => 1], self::counts($result));
        $this->assertSame(['failed C'], $this->findings($result));
        // Položku jmenuje popisek a klíč zdroje, problém sloupec názvem (ne id).
        $this->assertSame(
            "Položka „{$this->prefix}C — Zrušená pobočka“ (zdroj {$this->prefix}C, klíč v cíli {$this->prefix}CX) nejde založit: Název: Název je povinný",
            $result->findings[0]->message,
        );
        // Celá oblast se vrátila: ani platné D nevzniklo, čas převodu se nezměnil.
        $this->assertSame(['A', 'B'], array_keys($this->rows(self::COST_CENTERS)));
        $convertedAt = $this->area(self::CC)['converted_at'];
        $this->assertStringStartsWith('2001-01-01', $convertedAt instanceof \DateTimeInterface ? $convertedAt->format('Y-m-d') : (string) $convertedAt);

        // Neznámá oblast je chyba volání, ne výsledek.
        try {
            $converter->convert($this->source(), 'nope');
            $this->fail('neznámá oblast');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::UNKNOWN_AREA, $e->rule);
        }
    }

    /**
     * Cíl neexistuje (#195 D151): schválené „zmapovat“ na smazaný cíl je
     * nález plánu i převodu — Převést ho nevyřeší, oblast nevrací a zbytek
     * zapíše; cíl, který se vrátil, nález zruší bez nového rozhodnutí.
     */
    public function testEntryPointingToAMissingTargetIsAFindingThatConvertDoesNotResolve(): void
    {
        $this->targetCostCenter('A');   // řádek lidí se stejným kódem — návrh „stejný kód“
        $this->loadSnapshot();
        $this->openSteps();
        $this->fromSource(self::CC);
        $this->approveProposals(self::CC);
        $this->assertSame('approved/map/@A/sameCode', $this->decisions(self::CC)['A']);
        $converter = $this->converter();
        $this->assertSame(['create' => 1], self::counts($converter->convert($this->source(), self::CC)));
        $this->assertSame('ready', $converter->status($this->source())->area(self::CC)?->state->value);

        // Cíl zmizel: nález v plánu i při převodu, B zůstává, oblast není vyrovnaná.
        $this->db->deleteWhere(self::COST_CENTERS, '[code] = %s', $this->prefix . 'A');
        $plan = $converter->convert($this->source(), self::CC, dryRun: true);
        $this->assertSame(['unchanged' => 1, 'targetMissing' => 1], self::counts($plan));
        $this->assertSame(['targetMissing A'], $this->findings($plan));
        $result = $converter->convert($this->source(), self::CC);
        $this->assertSame([true, false, null, 0], [$result->written, $result->isClean(), $result->refused, $result->operations()]);
        $this->assertSame(['targetMissing A'], $this->findings($result));
        $this->assertStringContainsString('@' . $this->prefix . 'A', $result->findings[0]->message);
        $this->assertSame(['B'], array_keys($this->rows(self::COST_CENTERS)));
        $this->assertSame('toDecide', $converter->status($this->source())->area(self::CC)?->state->value);

        // Cíl se vrátil (jiný řádek se stejným kódem): bez nálezu, bez nového rozhodnutí.
        $this->targetCostCenter('A', 'Returned');
        $again = $converter->convert($this->source(), self::CC);
        $this->assertSame([true, ['unchanged' => 1]], [$again->isClean(), self::counts($again)]);
        $this->assertSame('ready', $converter->status($this->source())->area(self::CC)?->state->value);
    }

    public function testConvertAllGoesThroughTheUnlockedStepsOnly(): void
    {
        $this->loadSnapshot();
        $this->openSteps(chart: false);
        $this->fromSource(self::ACC, self::CC, self::BA);
        $this->approveProposals(self::ACC);
        $this->approveProposals(self::CC);
        // Účet X konektor testu nedává s měnou — dokument cíle ho odmítne
        // a oblast se vrátí celá, i s účtem Y, který založit jde.
        $this->decide(self::BA, 'X', ['action' => 'create']);
        $this->decide(self::BA, 'Y', ['action' => 'create']);
        $converter = $this->converter();

        // Číselníky čekají na účetní rozvrh: převede se jen ten.
        $plan = $converter->convertAll($this->source(), dryRun: true);
        $this->assertSame([self::ACC], array_map(static fn (AreaConvertResult $r): string => $r->area->id, $plan));
        $this->assertSame([], $this->rows(self::ACCOUNTS));
        $results = $converter->convertAll($this->source());
        $this->assertSame([self::ACC], array_map(static fn (AreaConvertResult $r): string => $r->area->id, $results));
        $this->assertTrue($results[0]->written && $results[0]->isClean());
        $accounts = $this->rows(self::ACCOUNTS);
        // V období od roku 2023 se používají čtyři účty; 395 a 799 ne.
        $this->assertSame(['221', '321', '501', '518'], array_map(strval(...), array_keys($accounts)));
        $this->assertSame([40, self::KIND, '501'], [$accounts['501']['state'], $accounts['501']['kind'], $accounts['501']['ref']]);
        $this->assertSame(
            ['5', '50', '501'],
            array_values((array) $this->db->fetchRow('SELECT [g1], [g2], [g3] FROM %n WHERE [id] = %i', self::ACCOUNTS, $accounts['501']['id'])),
        );
        $this->assertSame(AreaRuleException::STEP_LOCKED, $converter->convert($this->source(), self::CC)->refused);

        // Účty hotovo: číselníky se odemknou. Zamčená oblast se převádí dál
        // (nemá co zapsat), selhání bankovních účtů střediska nezastaví.
        (new AreaStore($this->db))->setLocked(self::ACC, true, self::USER);
        $results = $converter->convertAll($this->source());
        $this->assertSame([self::ACC, self::BA, self::CC], array_map(static fn (AreaConvertResult $r): string => $r->area->id, $results));
        [$chart, $bank, $centers] = $results;
        $this->assertSame([true, true, 0], [$chart->written, $chart->locked, $chart->operations()]);
        $this->assertSame([false, ['failed X']], [$bank->written, $this->findings($bank)]);
        $this->assertStringContainsString("(zdroj {$this->prefix}X) nejde založit: Měna: ", $bank->findings[0]->message);
        $this->assertSame([], $this->rows(self::BANK_ACCOUNTS));
        $this->assertNull($this->area(self::BA)['converted_at']);
        $this->assertTrue($centers->written && $centers->isClean());
        $this->assertSame(['A', 'B'], array_keys($this->rows(self::COST_CENTERS)));
        $this->assertSame($accounts, $this->rows(self::ACCOUNTS));
    }

    // ── Zamčený plán po Přestavět z rozhodnutí ────────────────────────────────────────

    public function testConvertAllRebuildsALockedPlanStepByStep(): void
    {
        $this->loadSnapshot();
        $this->openSteps(chart: false);
        $this->fromSource(self::ACC, self::CC, self::BA);
        $this->approveProposals(self::ACC);
        $this->approveProposals(self::CC);
        $this->decideBankAccount('X');
        $converter = $this->converter();
        $areas = new AreaStore($this->db);

        // Celý plán převedený a zamčený.
        $converter->convertAll($this->source());
        $areas->setLocked(self::ACC, true, self::USER);
        foreach ($converter->convertAll($this->source()) as $result) {
            $this->assertTrue($result->written && $result->isClean(), $result->area->id);
        }
        $areas->setLocked(self::BA, true, self::USER);
        $areas->setLocked(self::CC, true, self::USER);
        $done = [self::AREA_PARAMETERS => 'done', 'fiscalYears' => 'done', self::AREA_OWN_PERSON => 'done', self::AREA_CHART_PARAMETERS => 'done', self::ACC => 'done', self::AREA_BALANCES => 'done', self::BA => 'done', self::AREA_CASH_DESKS => 'done', self::CC => 'done', self::AREA_PERSONS => 'done', self::AREA_UNITS => 'done', self::AREA_ITEM_KINDS => 'done', self::AREA_VAT_GROUPS => 'done', self::AREA_ITEMS => 'done', self::AREA_PLACE_KINDS => 'done', self::AREA_PLACES => 'done', self::AREA_DOC_KINDS => 'done', self::AREA_NUMBER_SERIES => 'done', self::AREA_VAT_REGISTRATIONS => 'done', self::AREA_DOCUMENTS => 'undecided'];
        $this->assertSame($done, $this->areaStates());
        $this->assertTrue(self::doneUpToRecords($converter->status($this->source())));
        $before = [self::ACCOUNTS => $this->rows(self::ACCOUNTS), self::BANK_ACCOUNTS => $this->rows(self::BANK_ACCOUNTS), self::COST_CENTERS => $this->rows(self::COST_CENTERS)];
        $this->assertSame([4, 1, 2], array_map(count(...), array_values($before)));

        // Přestavět z rozhodnutí: cíl je prázdný, rozhodnutí, způsoby i zámky zůstaly.
        $this->dropConverted();
        $this->assertSame(
            [self::AREA_PARAMETERS => 'done', 'fiscalYears' => 'done', self::AREA_OWN_PERSON => 'done', self::AREA_CHART_PARAMETERS => 'done', self::ACC => 'lockedToConvert', self::AREA_BALANCES => 'done', self::BA => 'lockedToConvert', self::AREA_CASH_DESKS => 'done', self::CC => 'lockedToConvert', self::AREA_PERSONS => 'done', self::AREA_UNITS => 'done', self::AREA_ITEM_KINDS => 'done', self::AREA_VAT_GROUPS => 'done', self::AREA_ITEMS => 'done', self::AREA_PLACE_KINDS => 'done', self::AREA_PLACES => 'done', self::AREA_DOC_KINDS => 'done', self::AREA_NUMBER_SERIES => 'done', self::AREA_VAT_REGISTRATIONS => 'done', self::AREA_DOCUMENTS => 'undecided'],
            $this->areaStates(),
        );
        // Navazující krok čeká, dokud předchozí není znovu převedený.
        $this->assertSame(['setup' => 'done', 'chart' => 'lockedToConvert', 'codebooks' => 'locked', 'persons' => 'done', 'items' => 'locked', 'places' => 'done', 'docsPrep' => 'locked', 'documents' => 'locked'], $this->stepStates());
        $this->assertSame(AreaRuleException::STEP_LOCKED, $converter->convert($this->source(), self::CC)->refused);

        // Potvrzení akce řekne i to, co přijde s dalšími kroky.
        $this->assertTrue($this->convertAllAction()->available(RawRegistry::SOURCES, $this->source(), $this->context(RawRegistry::SOURCES)));
        $this->assertSame(
            'Ve zdroji dat se změní — Účty (založit 4, aktualizovat 0, archivovat 0, obnovit 0).'
            . ' Oblasti navazujících kroků se převedou, jakmile se jejich krok otevře: Bankovní účty, Střediska. Pokračovat?',
            $this->convertAllAction()->describe(RawRegistry::SOURCES, $this->source(), $this->context(RawRegistry::SOURCES))->toArray()['confirm'],
        );

        // Nanečisto se nic neodemkne — plán nese jen odemčený krok.
        $plan = $converter->convertAll($this->source(), dryRun: true);
        $this->assertSame([self::ACC], self::areaIds($plan));
        $this->assertSame([true, 4], [$plan[0]->dryRun, $plan[0]->count(AreaDiffGroup::Create)]);
        $this->assertSame([], $this->rows(self::ACCOUNTS));

        // Jedno volání postaví všechny kroky v pořadí plánu.
        $results = $converter->convertAll($this->source());
        $this->assertSame([self::ACC, self::BA, self::CC], self::areaIds($results));
        foreach ($results as $result) {
            $this->assertSame([true, true, true], [$result->written, $result->isClean(), $result->locked], $result->area->id);
        }
        $this->assertSame([4, 1, 2], array_map(static fn (AreaConvertResult $r): int => $r->count(AreaDiffGroup::Create), $results));
        $this->assertSame($done, $this->areaStates());
        $this->assertSame(['setup' => 'done', 'chart' => 'done', 'codebooks' => 'done', 'persons' => 'done', 'items' => 'done', 'places' => 'done', 'docsPrep' => 'done', 'documents' => 'undecided'], $this->stepStates());

        // Stejné klíče, názvy i původ — jen nová id.
        $strip = static fn (array $rows): array => array_map(static fn (array $row): array => array_diff_key($row, ['id' => true]), $rows);
        foreach ($before as $table => $rows) {
            $after = $this->rows($table);
            $this->assertSame($strip($rows), $strip($after), $table);
            $this->assertSame([], array_intersect(array_column($rows, 'id'), array_column($after, 'id')), $table);
        }
        // Podruhé už není co dělat.
        $this->assertSame(0, array_sum(array_map(static fn (AreaConvertResult $r): int => $r->operations(), $converter->convertAll($this->source()))));
        $this->assertFalse($this->convertAllAction()->available(RawRegistry::SOURCES, $this->source(), $this->context(RawRegistry::SOURCES)));

        // Hotovo dál zamyká rozhodnutí: způsob ani položky mapy měnit nejdou.
        try {
            $this->areaModes()->change(self::CC, AreaMode::Manual, self::USER);
            $this->fail('způsob zamčené oblasti');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::LOCKED, $e->rule);
        }
        $this->expectException(DecisionRefused::class);
        (new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors()))->skip($this->entries(self::CC)['A'], self::USER);
    }

    public function testFailedAreaKeepsTheFollowingStepLocked(): void
    {
        // Plán testu: krok 2 má dvě oblasti, krok 3 na něm stojí.
        $plan = ConversionPlan::fromArray(['steps' => [
            ['id' => 'setup', 'order' => 10, 'requires' => [], 'areas' => [['id' => 'fiscalYears', 'table' => 'economy_codebooks_fiscal_years']]],
            ['id' => 'chart', 'order' => 20, 'requires' => ['setup'], 'areas' => [
                ['id' => self::ACC, 'table' => self::ACCOUNTS],
                ['id' => self::CC, 'table' => self::COST_CENTERS, 'optional' => true],
            ]],
            ['id' => 'codebooks', 'order' => 30, 'requires' => ['chart'], 'areas' => [['id' => self::BA, 'table' => self::BANK_ACCOUNTS]]],
        ]]);
        $this->loadSnapshot();
        $this->openSteps(chart: false);
        $this->fromSource(self::ACC, self::CC, self::BA);
        $this->approveProposals(self::ACC);
        $this->approveProposals(self::CC);
        $this->decideBankAccount('X');
        // Účet 501 dokument cíle odmítne — název je povinný.
        $this->decide(self::ACC, '501', ['action' => 'create', 'create_values' => ['number' => $this->account('501'), 'name' => '']]);
        $areas = new AreaStore($this->db);
        foreach ([self::ACC, self::CC, self::BA] as $areaId) {
            $areas->setLocked($areaId, true, self::USER);
        }
        $converter = $this->converter($plan);
        $this->assertSame(['setup' => 'done', 'chart' => 'lockedToConvert', 'codebooks' => 'locked'], $this->stepStates($plan));

        // Chyba účtů střediska téhož kroku nezastaví, krok 3 se ale neodemkne.
        $results = $converter->convertAll($this->source());
        $this->assertSame([self::ACC, self::CC], self::areaIds($results));
        [$accounts, $centers] = $results;
        $this->assertSame([false, ['failed 501']], [$accounts->written, $this->findings($accounts)]);
        $this->assertSame([], $this->rows(self::ACCOUNTS));
        $this->assertTrue($centers->written && $centers->isClean());
        $this->assertSame(['A', 'B'], array_keys($this->rows(self::COST_CENTERS)));
        $this->assertSame([], $this->rows(self::BANK_ACCOUNTS));
        $this->assertSame(
            ['fiscalYears' => 'done', self::ACC => 'lockedToConvert', self::CC => 'done', self::BA => 'lockedToConvert'],
            $this->areaStates($plan),
        );
        $this->assertSame(['setup' => 'done', 'chart' => 'lockedToConvert', 'codebooks' => 'locked'], $this->stepStates($plan));

        // Opravené rozhodnutí (po odemčení by ho změnil člověk) pustí plán dál.
        $this->decide(self::ACC, '501', ['action' => 'create', 'create_values' => ['number' => $this->account('501'), 'name' => 'Spotřeba']]);
        $this->assertSame([self::ACC, self::CC, self::BA], self::areaIds($converter->convertAll($this->source())));
        $this->assertSame(['setup' => 'done', 'chart' => 'done', 'codebooks' => 'done'], $this->stepStates($plan));
    }

    // ── Akce záznamu ───────────────────────────────────────────────────────

    private function context(string $table, bool $execute = false): RecordActionContext
    {
        return new RecordActionContext(
            $table,
            $this->db,
            $this->config,
            $this->dsConfig,
            'cs',
            userId: self::USER,
            isAdmin: true,
            documents: $execute ? $this->documents : null,
            tables: $execute ? $this->tables : [],
        );
    }

    public function testConvertActionOnAnAreaShowsThePlanAndConverts(): void
    {
        $this->loadSnapshot();
        $this->openSteps();
        $this->fromSource(self::CC);
        // Stav plánu si akce pamatuje po dobu jednoho vykreslení — každý krok testu má novou.
        $action = fn (): ConvertAreaAction => new class ($this->connectors(), $this->plan()) extends ConvertAreaAction {
            public function __construct(private readonly ImportConnectors $registry, private readonly ConversionPlan $thePlan)
            {
            }

            protected function connectors(RecordActionContext $context): ImportConnectors
            {
                return $this->registry;
            }

            protected function plan(RecordActionContext $context): ConversionPlan
            {
                return $this->thePlan;
            }
        };
        $record = fn (): array => (array) $this->area(self::CC);

        // Jen návrhy: není co zapsat, akce se nenabízí.
        $this->assertFalse($action()->available(AreaStore::TABLE, $record(), $this->context(AreaStore::TABLE)));
        $this->approveProposals(self::CC);
        $this->assertTrue($action()->available(AreaStore::TABLE, $record(), $this->context(AreaStore::TABLE)));

        $descriptor = $action()->describe(AreaStore::TABLE, $record(), $this->context(AreaStore::TABLE));
        $this->assertSame(['Převést', RecordActionDescriptor::PRIMARY], [$descriptor->label, $descriptor->variant]);
        $this->assertSame('Ve zdroji dat se změní: založit 2, aktualizovat 0, archivovat 0, obnovit 0. Pokračovat?', $descriptor->toArray()['confirm']);

        $result = $action()->execute(AreaStore::TABLE, $record(), new RecordActionInput([]), $this->context(AreaStore::TABLE, true));
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertSame('Střediska: založeno 2, aktualizováno 0, archivováno 0, obnoveno 0, beze změny 0.', $result->message);
        $this->assertSame(['A', 'B'], array_keys($this->rows(self::COST_CENTERS)));

        // Srovnáno: akce se nenabízí; s dalším rozhodnutím říká tlačítko i potvrzení, co se změní (#225 D16).
        $this->assertFalse($action()->available(AreaStore::TABLE, $record(), $this->context(AreaStore::TABLE)));
        $this->decide(self::CC, 'D', ['action' => 'create', 'create_values' => ['code' => $this->prefix . 'D', 'name' => '']]);
        $again = $action()->describe(AreaStore::TABLE, $record(), $this->context(AreaStore::TABLE));
        $this->assertSame(
            ['Převést změny (1)', 'Zdroj dat se změní. Přibude 1. Pokračovat?'],
            [$again->label, $again->toArray()['confirm']],
        );

        // Vrácená oblast je chyba formuláře s nálezy.
        try {
            $action()->execute(AreaStore::TABLE, $record(), new RecordActionInput([]), $this->context(AreaStore::TABLE, true));
            $this->fail('vrácená oblast');
        } catch (RecordActionValidationException $e) {
            $error = (string) $e->fieldErrors()[RecordActionValidationException::FORM];
            $this->assertStringContainsString('nic se nezapsalo', $error);
            $this->assertStringContainsString($this->prefix . 'D', $error);
        }

        // Hotovo zamyká rozhodnutí, ne převod: zamčená oblast, jejíž cíl
        // rozhodnutím neodpovídá, se převést dá — a pak už není co dělat.
        $this->decide(self::CC, 'D', ['action' => 'create', 'create_values' => ['code' => $this->prefix . 'D', 'name' => 'Pobočka D']]);
        (new AreaStore($this->db))->setLocked(self::CC, true, self::USER);
        $this->assertSame(AreaState::LockedToConvert, $this->converter()->status($this->source())->area(self::CC)?->state);
        $this->assertTrue($action()->available(AreaStore::TABLE, $record(), $this->context(AreaStore::TABLE)));
        $result = $action()->execute(AreaStore::TABLE, $record(), new RecordActionInput([]), $this->context(AreaStore::TABLE, true));
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertSame(['A', 'B', 'D'], array_keys($this->rows(self::COST_CENTERS)));
        $this->assertSame(AreaState::Done, $this->converter()->status($this->source())->area(self::CC)?->state);
        $this->assertFalse($action()->available(AreaStore::TABLE, $record(), $this->context(AreaStore::TABLE)));
    }

    public function testConvertAllActionOnTheSource(): void
    {
        $this->loadSnapshot();
        $this->openSteps();
        $this->fromSource(self::CC, self::BA);
        $action = fn (): ConvertAllAction => $this->convertAllAction();
        $this->assertFalse($action()->available(RawRegistry::SOURCES, $this->source(), $this->context(RawRegistry::SOURCES)));

        $this->approveProposals(self::CC);
        $this->decide(self::BA, 'X', ['action' => 'create']);
        $this->assertTrue($action()->available(RawRegistry::SOURCES, $this->source(), $this->context(RawRegistry::SOURCES)));
        $descriptor = $action()->describe(RawRegistry::SOURCES, $this->source(), $this->context(RawRegistry::SOURCES));
        $this->assertSame('Převést vše', $descriptor->label);
        $this->assertSame(
            'Ve zdroji dat se změní — Bankovní účty (založit 1, aktualizovat 0, archivovat 0, obnovit 0); Střediska (založit 2, aktualizovat 0, archivovat 0, obnovit 0). Pokračovat?',
            $descriptor->toArray()['confirm'],
        );

        // Bankovní účty se vrátí, střediska převedou — výsledek je varování s oběma větami.
        $result = $action()->execute(RawRegistry::SOURCES, $this->source(), new RecordActionInput([]), $this->context(RawRegistry::SOURCES, true));
        $this->assertSame(RecordActionResult::WARNING, $result->level);
        $this->assertStringContainsString('Bankovní účty: nic se nezapsalo, převod selhal.', $result->message);
        $this->assertStringContainsString('Střediska: založeno 2', $result->message);
        $this->assertSame(['A', 'B'], array_keys($this->rows(self::COST_CENTERS)));
        $this->assertSame([], $this->rows(self::BANK_ACCOUNTS));

        // Zamčený zdroj převodu se nepřevádí.
        $this->db->updateWhere(RawRegistry::SOURCES, ['state' => 'locked'], '[id] = %i', (int) $this->source()['id']);
        $this->assertFalse($action()->available(RawRegistry::SOURCES, $this->source(), $this->context(RawRegistry::SOURCES)));
    }

    // ── Příkaz ─────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $options
     * @return array{0: int, 1: string}
     */
    private function runConvert(array $options = []): array
    {
        $command = new class ($this->dsConfig, $this->db, $this->admin) extends ImportConvertCommand {
            public ?AreaConverter $converter = null;

            protected function createConverter(DataSourceConfig $config, DataSourceConnection $db): AreaConverter
            {
                return $this->converter ?? throw new \LogicException('converter');
            }

            protected function configureLogging(DataSourceConfig $config, string $context): void
            {
            }

            protected function runtime(DataSourceConfig $config): ConfigRuntime
            {
                return ConfigRuntime::load($config->getDataSourceDir(), 'cs');
            }
        };
        $command->converter = $this->converter();
        return $this->runCommand($command, ['code' => $this->code->code()] + $options);
    }

    public function testImportConvertCommand(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->openSteps();
        $this->fromSource(self::CC);
        $this->decide(self::CC, 'B', ['action' => 'create']);
        $this->decide(self::CC, 'A', ['action' => 'map', 'target_ref' => '@' . $this->prefix . 'A']);

        // Nanečisto: plán, nic se nezapíše.
        [$exit, $display] = $this->runConvert(['--dry-run' => true]);
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('dry run', $display);
        $this->assertStringContainsString('Střediska: založit 1, aktualizovat 0, archivovat 0, obnovit 0.', $display);
        $this->assertSame(['A'], array_keys($this->rows(self::COST_CENTERS)));
        $this->assertNull($this->area(self::CC)['converted_at']);

        [$exit, $display] = $this->runConvert(['--dry-run' => true, '--json' => true, '--area' => self::CC]);
        $this->assertSame(0, $exit, $display);
        $json = json_decode($display, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([$this->code->code(), true], [$json['source'], $json['dryRun']]);
        $this->assertSame([self::CC, true, false, null, 1], [
            $json['areas'][0]['area'], $json['areas'][0]['dryRun'], $json['areas'][0]['written'], $json['areas'][0]['refused'], $json['areas'][0]['counts']['create'],
        ]);

        // Ostrý běh.
        [$exit, $display] = $this->runConvert();
        $this->assertSame(0, $exit, $display);
        $this->assertStringContainsString('Střediska: založeno 1', $display);
        $this->assertSame(['A', 'B'], array_keys($this->rows(self::COST_CENTERS)));

        // Konflikt: exit 1 a nález na výstupu.
        $this->decide(self::CC, 'A', ['action' => 'create', 'target_ref' => null]);
        [$exit, $display] = $this->runConvert(['--area' => self::CC]);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('conflict ' . $this->prefix . 'A: ', $display);

        // Selhaný zápis: zpráva položku jmenuje sama, klíč zdroje se před ni nepředřazuje.
        $this->decide(self::CC, 'D', ['action' => 'create', 'create_values' => ['code' => $this->prefix . 'D', 'name' => '']]);
        [$exit, $display] = $this->runConvert(['--area' => self::CC]);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString("failed Položka „{$this->prefix}D — ", $display);
        $this->assertStringContainsString("(zdroj {$this->prefix}D) nejde založit: Název: ", $display);
        $this->assertStringNotContainsString("failed {$this->prefix}D", $display);
        $this->decide(self::CC, 'D', ['action' => 'skip']);

        // Oblast, kterou převést nejde, a oblast mimo plán.
        [$exit, $display] = $this->runConvert(['--area' => self::BA]);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('Bankovní účty', $display);
        [$exit, $display] = $this->runConvert(['--area' => 'nope']);
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('nope', $display);

        // Zamčený zdroj převodu.
        $this->db->updateWhere(RawRegistry::SOURCES, ['state' => 'locked'], '[id] = %i', (int) $this->source()['id']);
        [$exit, $display] = $this->runConvert();
        $this->assertSame(1, $exit, $display);
        $this->assertStringContainsString('locked', $display);
    }
}
