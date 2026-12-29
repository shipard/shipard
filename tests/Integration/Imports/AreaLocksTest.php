<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Auth\CurrentUser;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\RecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Actions\ApproveCreateAction;
use Shipard\Module\Imports\Core\Actions\ApproveEntryAction;
use Shipard\Module\Imports\Core\Actions\AreaModeAction;
use Shipard\Module\Imports\Core\Actions\ConvertAreaAction;
use Shipard\Module\Imports\Core\Actions\LockAreaAction;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Actions\ResetAreaAction;
use Shipard\Module\Imports\Core\Actions\ResetEntryAction;
use Shipard\Module\Imports\Core\Actions\SkipEntryAction;
use Shipard\Module\Imports\Core\Actions\UnlockAreaAction;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaLocks;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Maps\DecisionRefused;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Overview\NextStep;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Raw\RawRegistry;

/**
 * **Hotovo** a **Odemknout** (#185 D67, task U7): celý průchod plánem
 * akcemi oblasti — způsob, rozhodnutí, Převést, Hotovo — odemykání jen
 * odzadu a položky mapy zamčené oblasti jen ke čtení (akce, služba
 * rozhodnutí, formulář přes gateway i hromadná schválení).
 */
class AreaLocksTest extends ImportMapsTestCase
{
    private const FY = 'fiscalYears';
    private const ACC = 'accounts';
    private const BA = 'bankAccounts';
    private const CC = 'costCenters';
    private const USER = 7;

    private ConfigRuntime $config;
    private DocumentRegistry $documents;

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

    private function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig($this->config);
    }

    /**
     * Nová akce — stav plánu si akce pamatuje po dobu jednoho vykreslení.
     *
     * @param class-string<RecordAction> $class
     */
    private function action(string $class): RecordAction
    {
        $args = [$this->connectors(), $this->plan()];
        return match ($class) {
            AreaModeAction::class => new class (...$args) extends AreaModeAction {
                use TestSystemActionWiring;
            },
            LockAreaAction::class => new class (...$args) extends LockAreaAction {
                use TestSystemActionWiring;
            },
            UnlockAreaAction::class => new class (...$args) extends UnlockAreaAction {
                use TestSystemActionWiring;
            },
            ConvertAreaAction::class => new class (...$args) extends ConvertAreaAction {
                use TestSystemActionWiring;
            },
            ResetEntryAction::class => new class (...$args) extends ResetEntryAction {
                use TestSystemActionWiring;
            },
            ResetAreaAction::class => new class (...$args) extends ResetAreaAction {
                use TestSystemActionWiring;
            },
            default => new $class(),
        };
    }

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

    /** @return array<string, mixed> */
    private function record(string $table, int|string $key): array
    {
        $row = $table === AreaStore::TABLE
            ? $this->area((string) $key)
            : $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', $table, (int) $key);
        $this->assertNotNull($row, "{$table} {$key}");
        return (array) $row;
    }

    /** @param class-string<RecordAction> $class */
    private function offered(string $class, string $table, int|string $key): bool
    {
        return $this->action($class)->available($table, $this->record($table, $key), $this->context($table));
    }

    /**
     * @param class-string<RecordAction> $class
     * @param array<string, mixed> $values
     */
    private function perform(string $class, string $table, int|string $key, array $values = []): RecordActionResult
    {
        return $this->action($class)->execute($table, $this->record($table, $key), new RecordActionInput($values), $this->context($table, true));
    }

    /**
     * Chyba akce jako text: chyba formuláře, jinak chyba pole.
     *
     * @param class-string<RecordAction> $class
     * @param array<string, mixed> $values
     */
    private function refusal(string $class, string $table, int|string $key, array $values = []): string
    {
        try {
            $this->perform($class, $table, $key, $values);
        } catch (RecordActionValidationException $e) {
            return implode(' ', array_map(strval(...), $e->fieldErrors()));
        }
        $this->fail($class . ' měla skončit chybou');
    }

    private function planStatus(): PlanStatus
    {
        $source = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($source);
        return PlanStatus::load(
            $this->db,
            $this->plan(),
            $this->connectors(),
            new AreaDiffReader($this->db, $this->tables, $this->config),
            $source,
            ConversionStatus::load($this->db, $this->connectors(), $source, $this->plan()),
        );
    }

    /** @return array<string, string> oblast → stav */
    private function areaStates(): array
    {
        $states = [];
        foreach ($this->planStatus()->areas() as $area) {
            $states[$area->area->id] = $area->state->value;
        }
        return $states;
    }

    /** @return array<string, string> krok → stav */
    private function stepStates(): array
    {
        $states = [];
        foreach ($this->planStatus()->steps as $step) {
            $states[$step->step->id] = $step->state->value;
        }
        return $states;
    }

    /** Snímek, první převáděný rok, obnovené mapy a řádky oblastí. */
    private function prepare(): void
    {
        $this->loadSnapshot();
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => '2023', 'convert_from' => '2023-01-01'], '[id] = %i', (int) $this->sourceRow($this->code)['id']);
        $this->refresher()->refresh($this->code);
        // Řádky oblastí zakládá provisioner při `ds-upgrade` — základ testů evidenci vyprázdnil.
        (new AreaStore($this->db))->ensure($this->plan());
    }

    private function entryId(string $mapId, string $key): int
    {
        return (int) $this->entries($mapId)[$key]['id'];
    }

    private function gateway(): TableGateway
    {
        return new TableGateway(
            MapStore::ENTRIES,
            $this->db->getDibiConnection(),
            $this->documents,
            null,
            $this->config,
            $this->dsConfig,
            tableDef: $this->tables[MapStore::ENTRIES],
        );
    }

    /** Projde plán až po hotový účetní rozvrh: roky ručně, účty ze zdroje a převedené. */
    private function finishChart(): void
    {
        $this->perform(AreaModeAction::class, AreaStore::TABLE, self::FY, ['mode' => 'manual']);
        $this->perform(LockAreaAction::class, AreaStore::TABLE, self::FY);
        $this->perform(AreaModeAction::class, AreaStore::TABLE, self::ACC, ['mode' => 'source']);
        $this->perform(ApproveCreateAction::class, MapStore::MAPS, (int) $this->map(self::ACC)['id']);
        foreach (['395', '799'] as $unused) {
            $this->perform(ApproveEntryAction::class, MapStore::ENTRIES, $this->entryId(self::ACC, $unused));
        }
        $this->perform(ConvertAreaAction::class, AreaStore::TABLE, self::ACC);
        $this->perform(LockAreaAction::class, AreaStore::TABLE, self::ACC);
    }

    // ── Průchod plánem ─────────────────────────────────────────────────────

    public function testThePlanIsWalkedAreaByAreaAndUnlockedBackwards(): void
    {
        $this->prepare();
        $areas = AreaStore::TABLE;
        $this->assertSame(
            [self::AREA_PARAMETERS => 'done', self::FY => 'undecided', self::AREA_OWN_PERSON => 'done', self::AREA_CHART_PARAMETERS => 'done', self::ACC => 'undecided', self::AREA_BALANCES => 'done', self::BA => 'undecided', self::AREA_CASH_DESKS => 'done', self::CC => 'undecided', self::AREA_PERSONS => 'done', self::AREA_UNITS => 'done', self::AREA_ITEM_KINDS => 'done', self::AREA_VAT_GROUPS => 'done', self::AREA_ITEMS => 'done', self::AREA_PLACE_KINDS => 'done', self::AREA_PLACES => 'done', self::AREA_DOC_KINDS => 'done', self::AREA_NUMBER_SERIES => 'done', self::AREA_VAT_REGISTRATIONS => 'done', self::AREA_DOCUMENTS => 'undecided'],
            $this->areaStates(),
        );
        $this->assertSame(['setup' => 'undecided', 'chart' => 'locked', 'codebooks' => 'locked', 'persons' => 'locked', 'items' => 'locked', 'places' => 'locked', 'docsPrep' => 'locked', 'documents' => 'locked'], $this->stepStates());

        // Způsob: povinná oblast se nevynechává — jde ze zdroje, nebo ručně.
        $descriptor = $this->action(AreaModeAction::class)->describe($areas, $this->record($areas, self::FY), $this->context($areas));
        $dialog = $descriptor->toArray()['dialog'];
        $this->assertSame(['Způsob', RecordActionDescriptor::PRIMARY], [$descriptor->label, $descriptor->variant]);
        $this->assertSame('Jak se plní oblast Fiskální roky', $dialog['title']);
        $this->assertSame(
            [['value' => 'source', 'label' => 'Ze zdroje'], ['value' => 'manual', 'label' => 'Ručně']],
            $dialog['fields'][0]['options'],
        );
        $this->assertStringContainsString('nabízených', $this->refusal(AreaModeAction::class, $areas, self::FY, ['mode' => 'undecided']));
        $this->assertStringContainsString('Fiskální roky', $this->refusal(AreaModeAction::class, $areas, self::FY, ['mode' => 'skip']));

        // Nerozhodnutá oblast hotová být nemůže.
        $this->assertFalse($this->offered(LockAreaAction::class, $areas, self::FY));
        $this->assertSame(
            'Oblast Fiskální roky ještě není připravená — nejdřív zvol způsob, rozhodni položky a převeď ji.',
            $this->refusal(LockAreaAction::class, $areas, self::FY),
        );

        $result = $this->perform(AreaModeAction::class, $areas, self::FY, ['mode' => 'manual']);
        $this->assertSame([RecordActionResult::SUCCESS, 'Oblast Fiskální roky se teď plní: Ručně.'], [$result->level, $result->message]);
        $this->assertTrue($this->offered(LockAreaAction::class, $areas, self::FY));
        $lock = $this->action(LockAreaAction::class)->describe($areas, $this->record($areas, self::FY), $this->context($areas));
        $this->assertSame(['Hotovo', RecordActionDescriptor::PRIMARY], [$lock->label, $lock->variant]);
        $this->assertStringContainsString('Fiskální roky', (string) $lock->toArray()['confirm']);

        // Krok účetního rozvrhu čeká na úvodní nastavení.
        $this->assertFalse($this->offered(LockAreaAction::class, $areas, self::ACC));
        // Oblast přibylá změnou rozsahu (#225 D14) z přibylých vypadne, jakmile je hotová.
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $this->registry->setScopeAdded($sourceId, [self::FY, self::AREA_DOCUMENTS]);
        $this->assertSame('Oblast Fiskální roky je hotová.', $this->perform(LockAreaAction::class, $areas, self::FY)->message);
        $this->assertSame([1, self::USER], [(int) $this->area(self::FY)['locked'], (int) $this->area(self::FY)['locked_by']]);
        $this->assertSame([self::AREA_DOCUMENTS], SourceScope::ofSource($this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, $sourceId))->added);
        $this->registry->setScopeAdded($sourceId, []);
        $this->assertSame(['setup' => 'done', 'chart' => 'undecided', 'codebooks' => 'locked', 'persons' => 'done', 'items' => 'locked', 'places' => 'done', 'docsPrep' => 'locked', 'documents' => 'locked'], $this->stepStates());
        // Zamčená oblast způsob nemění.
        $this->assertFalse($this->offered(AreaModeAction::class, $areas, self::FY));
        $this->assertStringContainsString('hotová', $this->refusal(AreaModeAction::class, $areas, self::FY, ['mode' => 'manual']));

        // Účty ze zdroje: rozhodnout → Převést → Hotovo.
        $modes = $this->action(AreaModeAction::class)->describe($areas, $this->record($areas, self::ACC), $this->context($areas))->toArray()['dialog'];
        $this->assertSame(['source', 'standard', 'manual'], array_column($modes['fields'][0]['options'], 'value'));
        // Co doplní výchozí data Shipardu (D84) — nápověda pod výběrem.
        $this->assertSame(
            [
                'standard' => 'Výchozí Shipardu: Převést doplní výchozí účtový rozvrh zvoleného druhu osnovy. Položky mapy se pak mapují na existující záznamy, nebo nepřevádějí — a položce jde schválit založení vlastního záznamu navíc k výchozím datům.',
                'ensure'   => 'Ze zdroje i s výchozími daty Shipardu doplní Převést také systémové účty, které Shipard potřebuje.',
            ],
            array_column(array_slice($modes['fields'], 1), 'text', 'id'),
        );
        $this->perform(AreaModeAction::class, $areas, self::ACC, ['mode' => 'source']);
        $this->assertSame('toDecide', $this->areaStates()[self::ACC]);
        $this->assertFalse($this->offered(LockAreaAction::class, $areas, self::ACC));

        $mapId = (int) $this->map(self::ACC)['id'];
        $this->perform(ApproveCreateAction::class, MapStore::MAPS, $mapId);
        foreach (['395', '799'] as $unused) {
            $this->perform(ApproveEntryAction::class, MapStore::ENTRIES, $this->entryId(self::ACC, $unused));
        }
        $this->assertSame('toConvert', $this->areaStates()[self::ACC]);
        $this->assertFalse($this->offered(LockAreaAction::class, $areas, self::ACC));
        $this->assertStringContainsString('ještě není připravená', $this->refusal(LockAreaAction::class, $areas, self::ACC));

        $this->assertSame(RecordActionResult::SUCCESS, $this->perform(ConvertAreaAction::class, $areas, self::ACC)->level);
        $this->assertSame('ready', $this->areaStates()[self::ACC]);
        $this->assertSame('Oblast Účty je hotová.', $this->perform(LockAreaAction::class, $areas, self::ACC)->message);
        $this->assertSame(['setup' => 'done', 'chart' => 'done', 'codebooks' => 'undecided', 'persons' => 'done', 'items' => 'done', 'places' => 'done', 'docsPrep' => 'locked', 'documents' => 'locked'], $this->stepStates());
        // Hotová oblast se nepřevádí ani podruhé nezamyká.
        $this->assertFalse($this->offered(ConvertAreaAction::class, $areas, self::ACC));
        $this->assertFalse($this->offered(LockAreaAction::class, $areas, self::ACC));
        $this->assertStringContainsString('nejdřív ji odemkni', $this->refusal(LockAreaAction::class, $areas, self::ACC));

        // Číselníky: střediska se nepřevádějí, bankovní účty ručně.
        $optional = $this->action(AreaModeAction::class)->describe($areas, $this->record($areas, self::CC), $this->context($areas))->toArray()['dialog'];
        $this->assertSame(['source', 'manual', 'skip'], array_column($optional['fields'][0]['options'], 'value'));
        $this->assertSame('Oblast Střediska se teď plní: Nepřevádí se.', $this->perform(AreaModeAction::class, $areas, self::CC, ['mode' => 'skip'])->message);
        $this->perform(AreaModeAction::class, $areas, self::BA, ['mode' => 'manual']);
        $this->assertFalse(self::doneUpToRecords($this->planStatus()));
        // Ručně plněná oblast s mapou: převod v ní nezakládá, hodnoty zdroje
        // ale potřebují rozhodnutí — zmapovat, nebo nepřevádět (D86).
        $this->assertSame('toDecide', $this->areaStates()[self::BA]);
        $this->assertFalse($this->offered(LockAreaAction::class, $areas, self::BA));
        $decisions = new EntryDecisions($this->db, $this->targets(), null, null, $this->connectors());
        foreach ($this->entries(self::BA) as $entry) {
            $decisions->skip($entry, self::USER);
        }
        $this->assertSame('ready', $this->areaStates()[self::BA]);
        // Střediska se nepřevádějí — hotová jsou bez zámku (#225 D2).
        $this->assertSame('done', $this->areaStates()[self::CC]);
        $this->assertFalse($this->offered(LockAreaAction::class, $areas, self::CC));
        $this->perform(LockAreaAction::class, $areas, self::BA);
        $this->assertSame(['setup' => 'done', 'chart' => 'done', 'codebooks' => 'done', 'persons' => 'done', 'items' => 'done', 'places' => 'done', 'docsPrep' => 'done', 'documents' => 'undecided'], $this->stepStates());
        $this->assertTrue(self::doneUpToRecords($this->planStatus()));

        // Oblast bez navazujících se odemyká sama, jako dřív.
        $alone = $this->action(UnlockAreaAction::class)->describe($areas, $this->record($areas, self::AREA_NUMBER_SERIES), $this->context($areas));
        $this->assertSame(
            ['Odemknout', 'Oblast Číselné řady se odemkne: rozhodnutí půjde znovu měnit a Převést smí přepsat její záznamy. Pokračovat?'],
            [$alone->label, $alone->toArray()['confirm']],
        );
        $this->assertSame('Oblast Číselné řady je odemčená.', $this->perform(UnlockAreaAction::class, $areas, self::AREA_NUMBER_SERIES)->message);
        $this->assertSame([0, null], [(int) $this->area(self::AREA_NUMBER_SERIES)['locked'], $this->area(self::AREA_NUMBER_SERIES)['locked_by']]);
        $this->assertSame(1, (int) $this->area(self::AREA_DOC_KINDS)['locked']);
        // Střediska se nepřevádějí — zámek nemají, takže se neodemykají a nikoho nedrží.
        $this->assertFalse($this->offered(UnlockAreaAction::class, $areas, self::CC));

        // Oblast, na které stojí hotové oblasti dalších kroků: sama odemknout nejde…
        $after = [self::BA, self::AREA_CASH_DESKS, self::AREA_UNITS, self::AREA_ITEM_KINDS, self::AREA_VAT_GROUPS, self::AREA_ITEMS, self::AREA_DOC_KINDS, self::AREA_VAT_REGISTRATIONS];
        $names = 'Bankovní účty, Pokladny, Jednotky, Druhy položek, Daňové skupiny, Položky, Druhy dokladů, Registrace DPH';
        $locks = new AreaLocks($this->db, $this->plan());
        $this->assertSame($after, array_map(static fn (PlanArea $area): string => $area->id, $locks->blockers(self::ACC)));
        try {
            $locks->unlock(self::ACC, self::USER);
            $this->fail('Účty samotné odemknout nejdou');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::DEPENDENT_LOCKED, $e->rule);
            $this->assertSame(
                "Oblast Účty nejde odemknout, dokud jsou hotové oblasti navazujících kroků — nejdřív odemkni: {$names}.",
                AreaRuleTexts::ofException($this->config, $e),
            );
        }
        $this->assertSame(1, (int) $this->area(self::ACC)['locked']);
        // …akce ji proto odemkne i s nimi (#225 D14) a potvrzení je vyjmenuje.
        $this->assertTrue($this->offered(UnlockAreaAction::class, $areas, self::ACC));
        $this->assertSame(
            "Oblast Účty se odemkne i s hotovými oblastmi navazujících kroků: {$names}. Jejich rozhodnutí půjdou zase měnit a Převést smí jejich záznamy přepsat; odemčením se nezmění žádné rozhodnutí ani data. Pokračovat?",
            $this->action(UnlockAreaAction::class)->describe($areas, $this->record($areas, self::ACC), $this->context($areas))->toArray()['confirm'],
        );
        // Osoby stojí jen na Úvodním nastavení (#225 D3): drží fiskální roky, Účty ne.
        $this->assertStringContainsString(
            'navazujících kroků: Parametry osnovy, Účty, Saldokonta, Bankovní účty, Pokladny, Osoby, Jednotky',
            (string) $this->action(UnlockAreaAction::class)->describe($areas, $this->record($areas, self::FY), $this->context($areas))->toArray()['confirm'],
        );

        // Vše, nebo nic: selže-li zápis uprostřed, nezůstane odemčená žádná oblast.
        $locked = fn (): array => array_keys(array_filter(array_map(AreaStore::isLocked(...), (new AreaStore($this->db))->rows())));
        $before = $locked();
        $written = [];
        $failAfter = 3;
        $dibi = $this->db->getDibiConnection();
        $handlers = $dibi->onEvent;
        $dibi->onEvent[] = static function (\Dibi\Event $event) use (&$written, &$failAfter): void {
            if (preg_match('~^UPDATE `' . AreaStore::TABLE . '`.*`locked`=0.*`area` = \'(\w+)\'~s', (string) $event->sql, $m) === 1) {
                $written[] = $m[1];
                if (count($written) === $failAfter) {
                    throw new \RuntimeException('zápis selhal');
                }
            }
        };
        try {
            $this->perform(UnlockAreaAction::class, $areas, self::ACC);
            $this->fail('Zápis měl selhat');
        } catch (\RuntimeException $e) {
            $this->assertSame('zápis selhal', $e->getMessage());
        }
        $this->assertCount(3, $written);
        $this->assertSame($before, $locked());

        // Odemyká se od konce plánu — pravidlo „odzadu“ platí v každém okamžiku — a oblast sama poslední.
        $written = [];
        $failAfter = 0;
        try {
            $result = $this->perform(UnlockAreaAction::class, $areas, self::ACC);
        } finally {
            $dibi->onEvent = $handlers;
        }
        $this->assertSame([RecordActionResult::SUCCESS, "Oblast Účty je odemčená a s ní oblasti navazujících kroků: {$names}."], [$result->level, $result->message]);
        $this->assertSame([...array_reverse($after), self::ACC], $written);
        $this->assertSame(array_values(array_diff($before, $after, [self::ACC])), $locked());
        // Co na Účtech nestojí, zůstává hotové; rozhodnutí ani data se nezměnila.
        $this->assertSame([1, 1], [(int) $this->area(self::FY)['locked'], (int) $this->area(self::AREA_PERSONS)['locked']]);
        $this->assertSame('ready', $this->areaStates()[self::ACC]);
        $this->assertSame(['setup' => 'done', 'chart' => 'ready', 'codebooks' => 'locked', 'persons' => 'done', 'items' => 'locked', 'places' => 'done', 'docsPrep' => 'locked', 'documents' => 'locked'], $this->stepStates());
        // Odemčená oblast se podruhé neodemyká.
        $this->assertFalse($this->offered(UnlockAreaAction::class, $areas, self::ACC));
        $this->assertSame('Oblast Účty není označená jako hotová.', $this->refusal(UnlockAreaAction::class, $areas, self::ACC));
    }

    // ── Reset oblasti a data z jiného způsobu ──────────────────────────────

    /** Počet účtů cíle, které převod založil. */
    private function convertedAccounts(): int
    {
        return (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [source_kind] = %s AND [number] LIKE %s', self::ACCOUNTS, 'import.testSystem', '___' . $this->prefix . '%');
    }

    public function testResetReturnsTheAreaAndTheDoneAreasOfTheFollowingStepsToUndecided(): void
    {
        // #185 D88.
        $this->prepare();
        $areas = AreaStore::TABLE;
        // Nerozhodnutá odemčená oblast nemá co vracet.
        $this->assertFalse($this->offered(ResetAreaAction::class, $areas, self::ACC));

        $this->finishChart();
        $this->perform(AreaModeAction::class, $areas, self::CC, ['mode' => 'skip']);
        $this->perform(AreaModeAction::class, $areas, self::BA, ['mode' => 'manual']);
        $decisions = new EntryDecisions($this->db, $this->targets(), null, null, $this->connectors());
        foreach ($this->entries(self::BA) as $entry) {
            $decisions->skip($entry, self::USER);
        }
        // Oblast, která se nepřevádí, je hotová bez zámku (#225 D2) — Hotovo se jí nenabízí.
        $this->assertSame('done', $this->areaStates()[self::CC]);
        $this->assertFalse($this->offered(LockAreaAction::class, $areas, self::CC));
        $this->perform(LockAreaAction::class, $areas, self::BA);
        $this->assertTrue(self::doneUpToRecords($this->planStatus()));
        $this->assertSame('skip', $this->map(self::CC)['policy']);
        $before = [$this->decisions(self::ACC), $this->decisions(self::BA), $this->convertedAccounts()];
        $this->assertGreaterThan(0, $before[2]);

        // Potvrzení vyjmenuje hotové oblasti navazujících kroků.
        $this->assertTrue($this->offered(ResetAreaAction::class, $areas, self::ACC));
        $reset = $this->action(ResetAreaAction::class)->describe($areas, $this->record($areas, self::ACC), $this->context($areas));
        $this->assertSame(
            ['Reset oblasti', 'Oblast Účty a hotové oblasti navazujících kroků (Bankovní účty, Pokladny, Jednotky, Druhy položek, Daňové skupiny, Položky, Druhy dokladů, Číselné řady, Registrace DPH) se vrátí na nerozhodnuto a odemknou. Rozhodnutí map ani data se nemění. Pokračovat?'],
            [$reset->label, $reset->toArray()['confirm']],
        );
        // Oblast posledního kroku se vrací sama.
        $this->assertSame(
            'Oblast Číselné řady se vrátí na nerozhodnuto a odemkne. Rozhodnutí map ani data se nemění. Pokračovat?',
            $this->action(ResetAreaAction::class)->describe($areas, $this->record($areas, self::AREA_NUMBER_SERIES), $this->context($areas))->toArray()['confirm'],
        );

        // Dokud na zdroji běží úloha, Reset se nenabízí ani neprovede.
        $jobs = JobLog::forDataSource($this->db, $this->dsConfig);
        $job = $jobs->start(Job::KIND_FETCH, (int) $this->sourceRow($this->code)['id'], Job::MODE_SNAPSHOT, Job::ORIGIN_APP, user: self::USER);
        $this->assertFalse($this->offered(ResetAreaAction::class, $areas, self::ACC));
        $this->assertSame('Na zdroji převodu běží úloha — počkej, až skončí.', $this->refusal(ResetAreaAction::class, $areas, self::ACC));
        $jobs->finish($job->id, Job::STATE_FAILED, message: 'test');
        $this->assertSame(1, (int) $this->area(self::ACC)['locked']);

        $result = $this->perform(ResetAreaAction::class, $areas, self::ACC);
        $this->assertSame([RecordActionResult::SUCCESS, 'Znovu nerozhodnuto: Účty, Bankovní účty, Pokladny, Jednotky, Druhy položek, Daňové skupiny, Položky, Druhy dokladů, Číselné řady, Registrace DPH.'], [$result->level, $result->message]);
        foreach ([self::ACC, self::BA, self::AREA_UNITS, self::AREA_ITEM_KINDS, self::AREA_VAT_GROUPS, self::AREA_ITEMS, self::AREA_DOC_KINDS, self::AREA_NUMBER_SERIES, self::AREA_VAT_REGISTRATIONS] as $area) {
            $row = $this->area($area);
            $this->assertSame(['undecided', 0, null, self::USER], [$row['mode'], (int) $row['locked'], $row['locked_by'], (int) $row['mode_by']], $area);
        }
        $states = $this->areaStates();
        // Osoby na Účetní rozvrh nečekají (#225 D3) a nezamčená oblast, která se nepřevádí, se nevrací.
        $this->assertSame(['undecided', 'undecided', 'done', 'done'], [$states[self::ACC], $states[self::BA], $states[self::CC], $states[self::AREA_PERSONS]]);
        $this->assertSame(['skip', 1], [(string) $this->area(self::CC)['mode'], (int) $this->area(self::AREA_PERSONS)['locked']]);
        // Ostatní oblasti kroku oblasti a předchozí kroky zůstávají hotové.
        $this->assertSame(['done', 'done', 'done'], [$states[self::FY], $states[self::AREA_CHART_PARAMETERS], $states[self::AREA_BALANCES]]);
        $this->assertSame(['setup' => 'done', 'chart' => 'undecided', 'codebooks' => 'locked', 'persons' => 'done', 'items' => 'locked', 'places' => 'done', 'docsPrep' => 'locked', 'documents' => 'locked'], $this->stepStates());

        // Rozhodnutí map ani data se nemění.
        $this->assertSame($before, [$this->decisions(self::ACC), $this->decisions(self::BA), $this->convertedAccounts()]);
        // Oblast, která se nepřevádí, vrací na nerozhodnuto jen její vlastní Reset — mapě se vrací politika konektoru.
        $this->assertSame('skip', $this->map(self::CC)['policy']);
        $this->assertTrue($this->offered(ResetAreaAction::class, $areas, self::CC));
        $this->assertSame('Znovu nerozhodnuto: Střediska.', $this->perform(ResetAreaAction::class, $areas, self::CC)->message);
        $this->assertSame(['undecided', 0], [(string) $this->area(self::CC)['mode'], (int) $this->area(self::CC)['locked']]);
        $this->assertNotSame('skip', $this->map(self::CC)['policy']);

        // Nerozhodnutá oblast s převedenými záznamy není „data z jiného způsobu“ — nejdřív volba způsobu.
        $this->assertFalse($this->offered(ResetAreaAction::class, $areas, self::ACC));
        $this->perform(AreaModeAction::class, $areas, self::ACC, ['mode' => 'source']);
        $this->assertSame('ready', $this->areaStates()[self::ACC]);
    }

    public function testRecordsConvertedFromTheSourceAreDataOfAnotherModeOnceTheAreaIsFilledOtherwise(): void
    {
        // #185 D89.
        $this->prepare();
        $areas = AreaStore::TABLE;
        $this->finishChart();
        // Odemyká se odzadu — hotové oblasti kroků Osoby, Položky a Příprava dokladů (základ testu) by Účty držely.
        $this->openAreas(self::AREA_CASH_DESKS, self::AREA_PERSONS, self::AREA_UNITS, self::AREA_ITEM_KINDS, self::AREA_VAT_GROUPS, self::AREA_ITEMS, self::AREA_DOC_KINDS, self::AREA_NUMBER_SERIES, self::AREA_VAT_REGISTRATIONS);
        $this->perform(UnlockAreaAction::class, $areas, self::ACC);
        $converted = $this->convertedAccounts();
        $this->assertGreaterThan(0, $converted);

        // Výchozí Shipardu (D91): schválená „založit“ zůstávají — převedené účty jsou
        // vlastní záznamy oblasti navíc k výchozím datům, ne data z jiného způsobu.
        $this->perform(AreaModeAction::class, $areas, self::ACC, ['mode' => 'standard']);
        $status = $this->planStatus();
        $this->assertSame(['ready', 0], [$status->area(self::ACC)?->state->value, $status->area(self::ACC)?->lineageRows]);

        // Ručně: schválená „založit“ se vracejí, převedené účty ale v tabulce zůstávají.
        $this->perform(AreaModeAction::class, $areas, self::ACC, ['mode' => 'manual']);
        $status = $this->planStatus();
        $this->assertSame(['mismatch', $converted], [$status->area(self::ACC)?->state->value, $status->area(self::ACC)?->lineageRows]);
        $this->assertSame(['setup' => 'done', 'chart' => 'mismatch', 'codebooks' => 'locked', 'persons' => 'undecided', 'items' => 'locked', 'places' => 'done', 'docsPrep' => 'locked', 'documents' => 'locked'], $this->stepStates());
        $this->assertSame($converted, $this->convertedAccounts());

        // Převést ani Hotovo nejdou — změnu způsobu promítne do dat až Přestavět z rozhodnutí.
        $this->assertFalse($this->offered(ConvertAreaAction::class, $areas, self::ACC));
        $this->assertFalse($this->offered(LockAreaAction::class, $areas, self::ACC));
        $sentence = 'Oblast Účty má záznamy převedené ze zdroje, ale teď se plní jinak. Změna způsobu se do dat promítne až po Přestavět z rozhodnutí.';
        $this->assertSame($sentence, $this->refusal(ConvertAreaAction::class, $areas, self::ACC));
        $this->assertSame($sentence, $this->refusal(LockAreaAction::class, $areas, self::ACC));
        $source = $this->sourceRow($this->code);
        $this->assertSame(
            NextStep::RebuildForMode,
            ConversionStatus::load($this->db, $this->connectors(), $source, $this->plan())->nextStep($status->focus()),
        );

        // Výchozí Shipardu teď stejně — řádky už nepatří schválenému „založit“;
        // zpět ze zdroje jsou to zase řádky oblasti.
        $this->perform(AreaModeAction::class, $areas, self::ACC, ['mode' => 'standard']);
        $this->assertSame('mismatch', $this->areaStates()[self::ACC]);
        $this->perform(AreaModeAction::class, $areas, self::ACC, ['mode' => 'source']);
        $this->assertSame('toDecide', $this->areaStates()[self::ACC]);

        // Po Přestavět z rozhodnutí převedené řádky v cíli nejsou — oblast se plní novým způsobem.
        $this->perform(AreaModeAction::class, $areas, self::ACC, ['mode' => 'manual']);
        $this->db->deleteWhere(self::ACCOUNTS, '[source_kind] = %s AND [number] LIKE %s', 'import.testSystem', '___' . $this->prefix . '%');
        $status = $this->planStatus();
        $this->assertSame(['toDecide', 0], [$status->area(self::ACC)?->state->value, $status->area(self::ACC)?->lineageRows]);
    }

    // ── Položky mapy zamčené oblasti ───────────────────────────────────────

    public function testEntriesOfALockedAreaAreReadOnly(): void
    {
        $this->prepare();
        $this->finishChart();
        $entries = MapStore::ENTRIES;
        $mapId = (int) $this->map(self::ACC)['id'];
        $approved = $this->entryId(self::ACC, '501');
        $before = $this->decisions(self::ACC);
        $this->assertSame('approved/create/-/create', $before['501']);

        // Akce položky se nenabízejí.
        foreach ([SkipEntryAction::class, ResetEntryAction::class] as $class) {
            $this->assertFalse($this->offered($class, $entries, $approved), $class);
        }
        // Služba rozhodnutí odmítne i volání mimo nabídku.
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        $entry = $this->record($entries, $approved);
        foreach ([
            'skip' => static fn () => $decisions->skip($entry, self::USER),
            'approve' => fn () => $decisions->approve($entry, $this->map(self::ACC), self::USER),
            'reset' => fn () => $decisions->reset($entry, $this->map(self::ACC), null),
        ] as $what => $call) {
            try {
                $call();
                $this->fail($what);
            } catch (DecisionRefused $e) {
                $this->assertStringContainsString('jdou jen číst', $e->getMessage(), $what);
            }
        }

        // Formulář přes gateway: zámek záznamu.
        $result = $this->gateway()->saveDocument(['id' => $approved, 'action' => 'skip', 'target_ref' => null]);
        $this->assertFalse($result->isSuccess());
        $errors = $result->getValidation()?->getErrors() ?? [];
        $this->assertSame([ValidationError::FIELD_FORM, 'locked'], [$errors[0]->column, $errors[0]->code]);
        $this->assertSame($before, $this->decisions(self::ACC));

        // Nový snímek smí zamčené oblasti přinést nové položky — rozhodnout je jde až po odemčení.
        $this->db->updateWhere($entries, ['state' => 'proposed', 'approved_by' => null, 'approved_at' => null], '[id] = %i', $approved);
        $this->assertFalse($this->offered(ApproveEntryAction::class, $entries, $approved));
        $this->assertFalse($this->offered(ApproveCreateAction::class, MapStore::MAPS, $mapId));
        // Na zdroji se hromadné schválení zamčené mapě vyhne — ostatní mapy schvaluje dál.
        $sourceId = (int) $this->sourceRow($this->code)['id'];
        $confirm = fn (): string => (string) $this->action(ApproveCreateAction::class)
            ->describe(RawRegistry::SOURCES, $this->record(RawRegistry::SOURCES, $sourceId), $this->context(RawRegistry::SOURCES))
            ->toArray()['confirm'];
        $this->assertStringContainsString(': 2 (Střediska: 2).', $confirm());
        // Položka 501 má v cíli řádek a schválená už není — cíl zamčené
        // oblasti rozhodnutím neodpovídá, dokud ji někdo znovu nepřevede.
        $this->assertSame('lockedToConvert', $this->areaStates()[self::ACC]);
        $this->assertTrue($this->planStatus()->area(self::ACC)?->hasNewValues());
        // Hodnota bez řádku v cíli (nepoužitý účet) zamčenou oblast z hotové nevyhodí.
        $this->db->updateWhere($entries, ['state' => 'approved', 'approved_by' => self::USER], '[id] = %i', $approved);
        $this->db->updateWhere($entries, ['state' => 'unmapped'], '[id] = %i', $this->entryId(self::ACC, '395'));
        $this->assertSame('done', $this->areaStates()[self::ACC]);
        $this->assertTrue($this->planStatus()->area(self::ACC)?->hasNewValues());
        $this->db->updateWhere($entries, ['state' => 'approved'], '[id] = %i', $this->entryId(self::ACC, '395'));
        $this->db->updateWhere($entries, ['state' => 'proposed', 'approved_by' => null, 'approved_at' => null], '[id] = %i', $approved);

        // Po odemčení jdou položky zase rozhodovat — akcí, hromadně i formulářem.
        // Odemyká se odzadu — hotové oblasti kroků Osoby, Položky a Příprava dokladů (základ testu) nejdřív.
        $this->openAreas(self::AREA_CASH_DESKS, self::AREA_PERSONS, self::AREA_UNITS, self::AREA_ITEM_KINDS, self::AREA_VAT_GROUPS, self::AREA_ITEMS, self::AREA_DOC_KINDS, self::AREA_NUMBER_SERIES, self::AREA_VAT_REGISTRATIONS);
        $this->perform(UnlockAreaAction::class, AreaStore::TABLE, self::ACC);
        $this->assertTrue($this->offered(ApproveEntryAction::class, $entries, $approved));
        $this->assertTrue($this->offered(ApproveCreateAction::class, MapStore::MAPS, $mapId));
        $this->assertStringContainsString(': 3 (Střediska: 2, Účty: 1).', $confirm());
        $this->perform(ApproveEntryAction::class, $entries, $approved);
        $this->assertTrue($this->offered(SkipEntryAction::class, $entries, $approved));
        $this->assertTrue($this->gateway()->saveDocument(['id' => $approved, 'action' => 'skip', 'target_ref' => null])->isSuccess());
        $this->assertSame('approved/skip/-/user', $this->decisions(self::ACC)['501']);
    }

    // ── Cíl neexistuje ─────────────────────────────────────────────────────

    /**
     * Schválené „zmapovat“ na cíl, který z cílové tabulky zmizel (#195 D151,
     * D152): oblast je k rozhodnutí a Hotovo nejde; zamčená je k převedení,
     * ale Převést vše ji nepočítá — člověk ji odemkne a rozhodne znovu.
     */
    public function testAnAreaWhoseEntriesPointToAMissingTargetWaitsForANewDecision(): void
    {
        $this->targetCostCenter('A');   // řádek lidí se stejným kódem — návrh „stejný kód“
        $this->prepare();
        $this->finishChart();
        $areas = AreaStore::TABLE;
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        // Bankovní účty hotové ručně — převod pak stojí jen na střediscích.
        $this->perform(AreaModeAction::class, $areas, self::BA, ['mode' => 'manual']);
        foreach ($this->entries(self::BA) as $entry) {
            $decisions->skip($entry, self::USER);
        }
        $this->perform(LockAreaAction::class, $areas, self::BA);
        $this->perform(AreaModeAction::class, $areas, self::CC, ['mode' => 'source']);
        $this->assertSame('proposed/map/@A/sameCode', $this->decisions(self::CC)['A']);
        $map = $this->map(self::CC);
        foreach ($this->entries(self::CC) as $key => $entry) {
            in_array($key, ['A', 'B'], true) ? $decisions->approve($entry, $map, self::USER) : $decisions->skip($entry, self::USER);
        }
        $this->assertSame('approved/map/@A/sameCode', $this->decisions(self::CC)['A']);
        $this->perform(ConvertAreaAction::class, $areas, self::CC);
        $this->assertSame('ready', $this->areaStates()[self::CC]);
        $this->assertTrue($this->offered(LockAreaAction::class, $areas, self::CC));

        // Cíl zmizel: nález plánu, oblast k rozhodnutí, Hotovo ani Převést nejdou.
        $this->db->deleteWhere(self::COST_CENTERS, '[code] = %s', $this->prefix . 'A');
        $status = $this->planStatus();
        $area = $status->area(self::CC);
        $this->assertSame(['toDecide', 1, 1, 1, 0, 0], [$area->state->value, $area->targetMissing(), $area->targetMissingToDecide(), $area->findings(), $area->operations(), $area->toDecide()]);
        $this->assertSame(['unchanged' => 1, 'targetMissing' => 1], array_filter($area->diff?->counts() ?? []));
        $this->assertSame(NextStep::TargetMissing, ConversionStatus::load($this->db, $this->connectors(), $this->record(RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']), $this->plan())->nextStep($status->focus()));
        $this->assertFalse($this->offered(LockAreaAction::class, $areas, self::CC));
        $this->assertStringContainsString('ještě není připravená', $this->refusal(LockAreaAction::class, $areas, self::CC));
        $this->assertFalse($this->offered(ConvertAreaAction::class, $areas, self::CC));

        // Zámek z doby, kdy cíl ještě byl: oblast je k převedení, Převést vše ji ale nepočítá — nejdřív Odemknout.
        (new AreaStore($this->db))->setLocked(self::CC, true, self::USER);
        $status = $this->planStatus();
        $this->assertSame(['lockedToConvert', 1], [$status->area(self::CC)->state->value, $status->area(self::CC)->targetMissingToDecide()]);
        $this->assertSame([], $status->lockedToConvert());
        $this->assertSame(NextStep::TargetMissingLocked, ConversionStatus::load($this->db, $this->connectors(), $this->record(RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']), $this->plan())->nextStep($status->focus()));
        $this->assertTrue($this->offered(UnlockAreaAction::class, $areas, self::CC));
        (new AreaStore($this->db))->setLocked(self::CC, false, self::USER);

        // Nové rozhodnutí: nepřevádět → oblast je připravená a Hotovo jde.
        $decisions->skip($this->entries(self::CC)['A'], self::USER);
        $this->assertSame('ready', $this->areaStates()[self::CC]);
        $this->assertTrue($this->offered(LockAreaAction::class, $areas, self::CC));
    }
}
