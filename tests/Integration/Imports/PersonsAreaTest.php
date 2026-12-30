<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Core\Exchange\Person\PersonApplier;
use Shipard\Module\Imports\Core\Areas\AreaConvertFinding;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaDiffItem;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * Krok a oblast **Osoby** (#185 D92–D94, tasks/import-persons.md U5):
 * partneři zdroje vznikají týmž převodem osoby jako vlastní firma — osoba
 * V pořádku s adresami a bankovními účty jako závislými záznamy a původem.
 * Mapa osob a mapa vlastní firmy sdílejí cílovou tabulku a každá oblast
 * bere za své jen řádky ze své mapy (D79). Návrh „založit“ dostane osoba
 * použitá v převáděném období, ostatní „nepoužito“; osobu, kterou konektor
 * založit neumí (kód delší než 10 znaků), musí rozhodnout člověk.
 */
class PersonsAreaTest extends ImportMapsTestCase
{
    private const AREA = self::AREA_PERSONS;
    private const OWN = self::AREA_OWN_PERSON;
    private const FY = 'fiscalYears';
    private const ACC = 'accounts';
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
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

    private function converter(): AreaConverter
    {
        return new AreaConverter($this->db, $this->documents, $this->config, $this->dsConfig, $this->tables, ConversionPlan::fromConfig($this->config), $this->connectors());
    }

    /** @return array<string, mixed> holý řádek zdroje převodu */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    private function planStatus(): PlanStatus
    {
        return $this->converter()->status($this->source());
    }

    private function state(string $area = self::AREA): string
    {
        return (string) $this->planStatus()->area($area)?->state->value;
    }

    /** @return array<string, string> krok → stav */
    private function stepStates(): array
    {
        $steps = [];
        foreach ($this->planStatus()->steps as $step) {
            $steps[$step->step->id] = $step->state->value;
        }
        return $steps;
    }

    /**
     * Krok Osoby otevřený nad prvním snímkem: roky a účty ručně a hotové,
     * období od roku 2023, oblast osob ze zdroje a mapy obnovené.
     */
    private function prepare(): void
    {
        $this->loadSnapshot();
        $modes = $this->areaModes();
        $areas = new AreaStore($this->db);
        foreach ([self::FY, self::ACC] as $area) {
            $modes->change($area, AreaMode::Manual, self::USER);
            $areas->setLocked($area, true, self::USER);
        }
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', (int) $this->sourceRow($this->code)['id']);
        $this->openAreas(self::AREA);
        $this->areaModes()->change(self::AREA, AreaMode::Source, self::USER);
        $this->refresher()->refresh($this->code);
    }

    /** Schválí návrhy mapy a osobu, kterou založit nejde, nepřevádí. */
    private function decide(string $mapId = self::AREA): void
    {
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        $map = $this->map($mapId);
        foreach ($this->entries($mapId) as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $decisions->approve($entry, $map, self::USER);
            } elseif ((string) $entry['state'] === 'unmapped') {
                $decisions->skip($entry, self::USER);
            }
        }
    }

    /** @return array<string, mixed>|null osoba fixtury v cíli (`<prefix>A`) */
    private function person(string $letter): ?array
    {
        return $this->db->fetchRow('SELECT * FROM %n WHERE [person_id] = %s', self::PERSONS, $this->prefix . $letter);
    }

    /** @return list<string> kódy osob fixtury v cíli s původem z převodu, bez prefixu */
    private function converted(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT [person_id] FROM %n WHERE [source_kind] = %s AND [person_id] LIKE %s ORDER BY [person_id]',
            self::PERSONS, self::KIND, $this->prefix . '%',
        );
        return array_map(fn (array $row): string => str_replace($this->prefix, '', (string) $row['person_id']), $rows);
    }

    /**
     * Závislé řádky osoby podle klíče ve zdroji bez prefixu (`A-1`, `A-BA1`).
     *
     * @return array<string, array<string, mixed>>
     */
    private function children(string $table, int $personId): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT * FROM %n WHERE [person] = %i ORDER BY [id]', $table, $personId) as $row) {
            $rows[$row['source_ref'] === null ? '#' . $row['id'] : str_replace($this->prefix, '', (string) $row['source_ref'])] = $row;
        }
        return $rows;
    }

    /** @return array<string, int> nenulové počty skupin plánu převodu */
    private static function counts(AreaConvertResult $result): array
    {
        return array_filter($result->counts);
    }

    /** @return list<string> nálezy zkráceně: `druh klíč` bez prefixu testu */
    private function findings(AreaConvertResult $result): array
    {
        return array_map(
            fn (AreaConvertFinding $finding): string => $finding->kind . ' ' . str_replace($this->prefix, '', $finding->sourceKey),
            $result->findings,
        );
    }

    /** Osoba, kterou si zdroj dat založil sám — bez původu. */
    private function manualPerson(string $letter, bool $own = false): int
    {
        return $this->db->insertRow(self::PERSONS, [
            'person_id' => $this->prefix . $letter,
            'person_type' => 2,
            'full_name' => 'Ručně založená osoba',
            'last_name' => 'Ručně založená osoba',
            'first_name' => '',
            'is_own' => $own ? 1 : 0,
            'docState' => 40,
            'docStateMain' => 3,
        ]);
    }

    // ── Mapa a návrhy ──────────────────────────────────────────────────────

    public function testUsedPersonsAreProposedToCreateAndTheOthersAsUnused(): void
    {
        $this->prepare();

        // Mapa osob nenese vlastní firmu — tu má mapa vlastní firmy (D79, D93).
        $this->assertSame(['O'], array_keys($this->entries(self::OWN)));
        // A a B jsou partnery dokladů od roku 2023, C jen dřív, D nikdy;
        // LONG je použitá, ale konektor ji založit neumí — bez návrhu.
        $this->assertSame(
            [
                'A' => 'proposed/create/-/create',
                'B' => 'proposed/create/-/create',
                'C' => 'proposed/skip/-/unused',
                'D' => 'proposed/skip/-/unused',
                'LONG' => 'unmapped/-/-/-',
            ],
            $this->decisions(self::AREA),
        );
        $entries = $this->entries(self::AREA);
        $this->assertEquals(
            ['count' => 3, 'countTotal' => 3, 'firstUse' => '2023-02-14', 'lastUse' => '2024-04-01', 'lastUseTotal' => '2024-04-01'],
            $entries['A']['stats'],
        );
        $this->assertEquals(['count' => 0, 'countTotal' => 2, 'lastUseTotal' => '2022-06-20'], $entries['C']['stats']);
        $this->assertSame([1, 1, 0, 0, 1], array_map('intval', array_column($entries, 'used_in_period')));
        // Osoba se stejným kódem v cíli není kandidát — shoda kódu neříká, že jde o tutéž osobu.
        $this->assertSame($this->prefix . 'A', $entries['A']['create_values']['person_id']);
        $this->assertSame(
            [self::ADDRESSES => 1, self::PERSON_BANK_ACCOUNTS => 2],
            array_map(count(...), $entries['A']['create_children']),
        );
        $this->assertSame(
            [null, null, 'Kód osoby je delší než 10 znaků.'],
            [$entries['LONG']['create_values'], $entries['LONG']['create_children'], $entries['LONG']['create_blocked']],
        );

        // Návrh není rozhodnutí: na schválení čekají všechny položky. Návrhy se
        // schvalují hromadně, osobu bez návrhu rozhodne člověk.
        $status = $this->planStatus()->area(self::AREA);
        $this->assertSame(['toDecide', 5], [$status?->state->value, $status?->toDecide()]);
        $this->decide();
        $this->assertSame('toConvert', $this->state());
    }

    /** Krok Osoby se otevírá hned po Úvodním nastavení — na Účetní rozvrh nečeká (#225 D3). */
    public function testPersonsStepOpensRightAfterTheSetup(): void
    {
        $this->loadSnapshot();
        $this->openAreas(self::AREA);
        $modes = $this->areaModes();
        $areas = new AreaStore($this->db);
        $this->assertSame(
            ['setup' => 'undecided', 'chart' => 'locked', 'codebooks' => 'locked', 'persons' => 'locked', 'items' => 'locked', 'places' => 'locked', 'docsPrep' => 'locked', 'documents' => 'locked'],
            $this->stepStates(),
        );
        $modes->change(self::FY, AreaMode::Manual, self::USER);
        $areas->setLocked(self::FY, true, self::USER);
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', (int) $this->sourceRow($this->code)['id']);
        $this->assertSame(['chart' => 'undecided', 'codebooks' => 'locked', 'persons' => 'undecided'], array_slice($this->stepStates(), 1, 3));

        // Hotový rozvrh otevře i číselníky; převod stojí na prvním otevřeném kroku.
        $modes->change(self::ACC, AreaMode::Manual, self::USER);
        $areas->setLocked(self::ACC, true, self::USER);
        $this->assertSame(
            ['setup' => 'done', 'chart' => 'done', 'codebooks' => 'undecided', 'persons' => 'undecided', 'items' => 'done', 'places' => 'done', 'docsPrep' => 'locked', 'documents' => 'locked'],
            $this->stepStates(),
        );
        $this->assertSame(['Číselníky', self::BA], [$this->planStatus()->focus()?->stepName, $this->planStatus()->focus()?->areaId]);

        // Osoby na číselníky nečekají — jdou rozhodnout a převést hned.
        $modes->change(self::AREA, AreaMode::Source, self::USER);
        $this->refresher()->refresh($this->code);
        $this->decide();
        $result = $this->converter()->convert($this->source(), self::AREA);
        $this->assertSame([true, true], [$result->written, $result->isClean()], json_encode($this->findings($result)) ?: '');
        (new AreaLocks($this->db, ConversionPlan::fromConfig($this->config)))->lock($this->planStatus(), self::AREA, self::USER);
        $this->assertSame(['codebooks' => 'undecided', 'persons' => 'done'], array_slice($this->stepStates(), 2, 2));
        $this->assertFalse(self::doneUpToRecords($this->planStatus()));

        // Hotové číselníky: převod stojí na osobách, dokud nejsou hotové i ony.
        $areas->setLocked(self::AREA, false, self::USER);
        $modes->change(self::BA, AreaMode::Manual, self::USER);
        foreach ($this->entries(self::BA) as $entry) {
            (new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors()))->skip($entry, self::USER);
        }
        $modes->change(self::CC, AreaMode::Skip, self::USER);
        $areas->setLocked(self::BA, true, self::USER);
        $areas->setLocked(self::CC, true, self::USER);
        $this->assertSame(['codebooks' => 'done', 'persons' => 'ready'], array_slice($this->stepStates(), 2, 2));
        $this->assertSame(['Osoby', self::AREA], [$this->planStatus()->focus()?->stepName, $this->planStatus()->focus()?->areaId]);
        $areas->setLocked(self::AREA, true, self::USER);
        $this->assertTrue(self::doneUpToRecords($this->planStatus()));
    }

    // ── Převést ────────────────────────────────────────────────────────────

    public function testConvertCreatesThePersonsWithAddressesAndBankAccounts(): void
    {
        $this->prepare();
        $this->decide();
        $converter = $this->converter();

        $plan = $converter->convert($this->source(), self::AREA, dryRun: true);
        // Dvě osoby, dvě sídla a tři bankovní účty.
        $this->assertSame(['create' => 2, 'childCreate' => 5], self::counts($plan));
        $this->assertTrue($plan->isClean());
        $this->assertSame([], $this->converted());

        $result = $converter->convert($this->source(), self::AREA);
        $this->assertSame([true, true], [$result->written, $result->isClean()], json_encode($this->findings($result)) ?: '');
        $this->assertSame(['create' => 2, 'childCreate' => 5], self::counts($result));
        $this->assertSame(['A', 'B'], $this->converted());

        // Osoba rovnou V pořádku, s původem a bez příznaku vlastní firmy.
        $a = $this->person('A');
        $this->assertSame(
            [self::KIND, $this->prefix . 'A', 40, 0, 2, "Odběratel {$this->prefix} s.r.o.", '90704118', 'CZ90704118'],
            [$a['source_kind'], $a['source_ref'], (int) $a['docState'], (int) $a['is_own'], (int) $a['person_type'], $a['full_name'], $a['company_id'], $a['vat_id']],
        );
        $addresses = $this->children(self::ADDRESSES, (int) $a['id']);
        $this->assertSame(['A-1'], array_keys($addresses));
        $this->assertSame([self::KIND, 40, 'Hlavní 1', '11000'], [$addresses['A-1']['source_kind'], (int) $addresses['A-1']['docState'], $addresses['A-1']['street'], $addresses['A-1']['zip']]);

        // Bankovní účty cestou dokumentu účtu osoby, s vlastním původem pod osobou V pořádku.
        $accounts = $this->children(self::PERSON_BANK_ACCOUNTS, (int) $a['id']);
        $this->assertSame(['A-BA1', 'A-BA2'], array_keys($accounts));
        $this->assertSame(
            [[self::KIND, 40, '2000145399/0800', null, 1], [self::KIND, 40, '', 'DE89370400440532013000', 2]],
            array_map(
                static fn (array $row): array => [$row['source_kind'], (int) $row['docState'], (string) $row['account_number'], $row['iban'], (int) $row['order_pos']],
                array_values($accounts),
            ),
        );

        // Partner s neplatným IČO, DIČ, PSČ a číslem účtu se uloží — dokument cíle
        // u partnera jen varuje (chyba je to jen u vlastní firmy).
        $b = $this->person('B');
        $this->assertSame([40, '12345678', 'CZ12345678'], [(int) $b['docState'], $b['company_id'], $b['vat_id']]);
        $this->assertSame('6020', $this->children(self::ADDRESSES, (int) $b['id'])['B-1']['zip']);
        $this->assertSame('123456/0100', $this->children(self::PERSON_BANK_ACCOUNTS, (int) $b['id'])['B-BA1']['account_number']);

        // Oblast je převedená; druhý běh nic nezapíše.
        $this->assertSame('ready', $this->state());
        $snapshot = fn (): array => [
            $this->person('A'), $this->person('B'),
            $this->children(self::ADDRESSES, (int) $a['id']), $this->children(self::PERSON_BANK_ACCOUNTS, (int) $a['id']),
            $this->children(self::ADDRESSES, (int) $b['id']), $this->children(self::PERSON_BANK_ACCOUNTS, (int) $b['id']),
        ];
        $before = $snapshot();
        $again = $converter->convert($this->source(), self::AREA);
        $this->assertSame([true, true, 0], [$again->written, $again->isClean(), $again->operations()]);
        $this->assertSame(['unchanged' => 2], self::counts($again));
        $this->assertEquals($before, $snapshot());
    }

    public function testNewSnapshotUpdatesTheChangedAccountAndTheVanishedOneIsAFinding(): void
    {
        $this->prepare();
        $this->decide();
        $converter = $this->converter();
        $converter->convert($this->source(), self::AREA);
        $personId = (int) $this->person('A')['id'];
        $before = $this->children(self::PERSON_BANK_ACCOUNTS, $personId);

        // Druhý snímek: první účet má jiné číslo, druhý zmizel.
        $this->loadSnapshot('converter-next.sql');
        $this->refresher()->refresh($this->code);
        $this->assertSame('toConvert', $this->state());

        $result = $converter->convert($this->source(), self::AREA);
        $this->assertTrue($result->written);
        $this->assertSame(['unchanged' => 2, 'childUpdate' => 1, 'childGone' => 1], self::counts($result));
        $this->assertSame(['childGone A'], $this->findings($result));
        $this->assertStringContainsString(
            'Závislý záznam ' . $this->prefix . 'A-BA2 (Bankovní účty) ve zdroji už není. Převod ho nemaže',
            $result->findings[0]->message,
        );

        // Změněný účet má stejné id, zmizelý zůstal.
        $after = $this->children(self::PERSON_BANK_ACCOUNTS, $personId);
        $this->assertSame(['A-BA1', 'A-BA2'], array_keys($after));
        $this->assertSame([(int) $before['A-BA1']['id'], '35-2000145399/0800'], [(int) $after['A-BA1']['id'], $after['A-BA1']['account_number']]);
        $this->assertSame('findings', $this->state());

        // Člověk zmizelý účet dá do koše — oblast je srovnaná a jde označit Hotovo; řádek zůstává.
        $gone = (int) $after['A-BA2']['id'];
        $this->db->updateWhere(self::PERSON_BANK_ACCOUNTS, ['docState' => 90, 'docStateMain' => 5], '[id] = %i', $gone);
        $this->assertSame('ready', $this->state());
        $again = $converter->convert($this->source(), self::AREA);
        $this->assertSame([true, 0, []], [$again->isClean(), $again->operations(), $this->findings($again)]);
        $this->assertSame(90, (int) $this->children(self::PERSON_BANK_ACCOUNTS, $personId)['A-BA2']['docState']);

        // Vrácený z koše je zase nález.
        $this->db->updateWhere(self::PERSON_BANK_ACCOUNTS, ['docState' => 40, 'docStateMain' => 3], '[id] = %i', $gone);
        $this->assertSame('findings', $this->state());
        $this->db->updateWhere(self::PERSON_BANK_ACCOUNTS, ['docState' => 90, 'docStateMain' => 5], '[id] = %i', $gone);
        $this->assertSame('ready', $this->state());
    }

    // ── Dvě oblasti nad jednou tabulkou ────────────────────────────────────

    /** Vlastní firma a osoby sdílejí tabulku — každá oblast vidí jen řádky ze své mapy (D79). */
    public function testPersonsAndTheOwnCompanyEachSeeOnlyTheirRows(): void
    {
        $this->releaseOwnPerson();
        $this->prepare();
        $this->openAreas(self::OWN);
        $this->areaModes()->change(self::OWN, AreaMode::Source, self::USER);
        $this->refresher()->refresh($this->code);
        $this->decide();
        $this->decide(self::OWN);
        $converter = $this->converter();

        $own = $converter->convert($this->source(), self::OWN);
        $this->assertSame(['create' => 1, 'childCreate' => 3], self::counts($own));
        // Krok Osoby stojí na hotovém úvodním nastavení.
        (new AreaStore($this->db))->setLocked(self::OWN, true, self::USER);
        // Osoby vlastní firmu v cíli nevidí — ani jako řádek navíc, ani jako obsazený klíč.
        $plan = $converter->convert($this->source(), self::AREA, dryRun: true);
        $this->assertSame(['create' => 2, 'childCreate' => 5], self::counts($plan));
        $persons = $converter->convert($this->source(), self::AREA);
        $this->assertSame([true, true], [$persons->written, $persons->isClean()], json_encode($this->findings($persons)) ?: '');
        $this->assertSame(['A', 'B', 'O'], $this->converted());

        // Obě oblasti jsou vyrovnané: vlastní firmě osoby nepřibyly a další Převést osob nic nezapíše.
        $this->assertSame(['done', 'ready'], [$this->state(self::OWN), $this->state(self::AREA)]);
        $this->assertSame(0, $this->planStatus()->area(self::OWN)?->operations());
        $this->assertSame(['unchanged' => 2], self::counts($converter->convert($this->source(), self::AREA)));
        $this->assertSame([1, 0, 0], [(int) $this->person('O')['is_own'], (int) $this->person('A')['is_own'], (int) $this->person('B')['is_own']]);
    }

    /**
     * Původ se zapisuje jen při založení (D92): osoba převedená převodem
     * a pak aktualizovaná výměnným formátem s jiným druhem zdroje zůstává
     * oblasti osob.
     */
    public function testPersonUpdatedThroughTheExchangeFormatStaysInTheArea(): void
    {
        $this->prepare();
        $this->decide();
        $converter = $this->converter();
        $converter->convert($this->source(), self::AREA);
        $a = $this->person('A');

        $applier = PersonApplier::create($this->db->getDibiConnection(), $this->config, $this->dsConfig, $this->documents, $this->tables);
        $result = $applier->apply([
            'format' => 'shpd.persons.person',
            'formatVersion' => '1.0',
            'source' => ['kind' => 'import.ares', 'registryRef' => '90704118'],
            'personType' => 'company',
            'country' => 'cz',
            'companyId' => '90704118',
            'vatId' => 'CZ90704118',
            'name' => ['fullName' => "Odběratel {$this->prefix} s.r.o."],
            'contact' => ['web' => 'https://example.test'],
            'applyOptions' => ['mergeStrategy' => 'updateHeader', 'targetDocState' => 40],
            '_resolve' => ['header' => ['userAction' => 'useExisting:' . (int) $a['id']]],
        ]);
        $this->assertTrue($result->success, ($result->errorCode ?? '') . ': ' . ($result->errorMessage ?? '') . ' ' . json_encode($result->canonical['_resolve']['issues'] ?? []));
        $this->assertSame((int) $a['id'], $result->savedId);

        // Aktualizace proběhla, původ zůstal převodu.
        $after = $this->person('A');
        $this->assertSame('example.test', $after['web']);
        $this->assertSame([self::KIND, $this->prefix . 'A'], [$after['source_kind'], $after['source_ref']]);

        // Plán převodu oblasti se nezměnil — řádek je dál její.
        $this->assertSame('ready', $this->state());
        $again = $converter->convert($this->source(), self::AREA);
        $this->assertSame([0, ['unchanged' => 2]], [$again->operations(), self::counts($again)]);
    }

    // ── Konflikty a blokovaná osoba ────────────────────────────────────────

    /** Kód osoby, který v cíli drží vlastní firma nebo ručně založená osoba, je konflikt. */
    public function testCodeHeldByAnotherPersonIsAConflict(): void
    {
        $this->releaseOwnPerson();
        $manualId = $this->manualPerson('A');
        $ownId = $this->manualPerson('B', own: true);
        $this->prepare();
        // Shoda kódu návrh nemění — mapa osob kandidáta „stejný kód“ nemá.
        $this->assertSame('proposed/create/-/create', $this->decisions(self::AREA)['A']);
        $this->decide();
        $converter = $this->converter();

        $result = $converter->convert($this->source(), self::AREA);

        $this->assertSame(['conflict' => 2], self::counts($result));
        $this->assertSame(['conflict A', 'conflict B'], $this->findings($result));
        $status = $this->planStatus()->area(self::AREA);
        $this->assertSame(
            [AreaDiffItem::REASON_KEY_TAKEN, AreaDiffItem::REASON_KEY_TAKEN],
            array_map(static fn (AreaDiffItem $item): ?string => $item->reason, $status?->diff?->items(AreaDiffGroup::Conflict) ?? []),
        );
        // Řádky lidí převod nepřepsal a nic vedle nich nezaložil.
        $this->assertSame([], $this->converted());
        $this->assertSame(
            [['Ručně založená osoba', null, 0], ['Ručně založená osoba', null, 1]],
            array_map(
                fn (int $id): array => array_values((array) $this->db->fetchRow('SELECT [full_name], [source_kind], [is_own] FROM %n WHERE [id] = %i', self::PERSONS, $id)),
                [$manualId, $ownId],
            ),
        );
        $this->assertSame('conflict', $this->state());

        // Člověk osobu přiřadí ručně — zmapovaná položka nic nezakládá.
        foreach (['A', 'B'] as $letter) {
            $this->store->updateEntry((int) $this->entries(self::AREA)[$letter]['id'], ['state' => 'approved', 'action' => 'map', 'target_ref' => '@' . $this->prefix . $letter]);
        }
        $this->assertSame('ready', $this->state());
        $this->assertSame(0, $converter->convert($this->source(), self::AREA)->operations());
    }

    /** Osoba, kterou konektor založit neumí, je nález a oblast nejde označit za hotovou. */
    public function testBlockedPersonIsAFindingAndTheAreaCannotBeLocked(): void
    {
        $this->prepare();
        $this->decide();
        // Rozhodnutí „založit“ zapsané napřímo — akce ho u blokované položky nenabídne.
        $this->store->updateEntry((int) $this->entries(self::AREA)['LONG']['id'], ['state' => 'approved', 'action' => 'create', 'target_ref' => null]);
        $converter = $this->converter();

        $result = $converter->convert($this->source(), self::AREA);
        $this->assertTrue($result->written);
        $this->assertSame(['create' => 2, 'childCreate' => 5, 'blocked' => 1], self::counts($result));
        $this->assertSame(['blocked LONG'], $this->findings($result));
        $this->assertSame('Záznam nejde založit: Kód osoby je delší než 10 znaků.', $result->findings[0]->message);
        $this->assertSame(['A', 'B'], $this->converted());

        // Co šlo, je zapsané — zbývá osoba, kterou převést nejde (#225 D19).
        $this->assertSame('findings', $this->state());
        try {
            (new AreaLocks($this->db, ConversionPlan::fromConfig($this->config)))->lock($this->planStatus(), self::AREA, self::USER);
            $this->fail('Oblast s blokovanou osobou nemá jít označit za hotovou.');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::NOT_READY, $e->rule);
        }

        // Nepřevádět — oblast je vyrovnaná.
        (new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors()))->skip($this->entries(self::AREA)['LONG'], self::USER);
        $this->assertSame('ready', $this->state());
    }
}
