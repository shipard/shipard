<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Api\DocumentLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\RecordAction\LiveRecordAction;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionDialog;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Module\Imports\Core\Actions\ScopeAction;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeInput;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeSetup;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeWizard;
use Shipard\Module\Imports\Core\Connector\ImportConnector;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\ImportPeriod;
use Shipard\Module\Imports\Core\Maps\EntryDecisions;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Test\ImportConnector\TestSystemConnector;

/**
 * Průvodce **Co chci převést** (#225 D1, D8, task U2): pole a souhrn živého
 * dialogu pro rozepsané hodnoty, výchozí hodnoty podle toho, odkud zdroj
 * začíná, a odeslání přes `ScopeSetup`.
 *
 * Výchozí data Shipardu se v testech nepřevádějí — sdílený zdroj dat by si
 * je nechal. Převádějí se jen Osoby, které úklid testu zná.
 */
class ScopeActionTest extends ImportMapsTestCase
{
    private const USER = 7;
    private const P = ScopeWizard::AREA . 'persons';
    private const I = ScopeWizard::AREA . 'items';
    private const PL = ScopeWizard::AREA . 'places';
    private const D = ScopeWizard::AREA . 'documents';
    private const C = ScopeWizard::AREA . 'contracts';

    /** Oblasti, které testy vracejí na začátek — plán zdroje dat smí mít i kroky modulů. */
    private const WATCHED = [
        'parameters', 'ownPerson', 'fiscalYears', 'chartParameters', 'accounts', 'balances',
        'bankAccounts', 'cashDesks', 'costCenters', 'persons', 'units', 'itemKinds', 'vatGroups', 'items',
        'placeKinds', 'places', 'docKinds', 'numberSeries', 'vatRegistrations', 'documents',
    ];

    private ConfigRuntime $config;
    private DocumentRegistry $documents;

    protected function setUp(): void
    {
        parent::setUp();
        $this->config = $this->connectorConfig();
        $this->documents = DocumentLoader::load($this->dsConfig, new ModulePathResolver([dirname(__DIR__, 3) . '/modules']));
    }

    // ── Příprava ───────────────────────────────────────────────────────────

    private function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig($this->config);
    }

    /** Plán zdroje dat s krokem Smlouvy, jak ho přidává doplněk Budovy. */
    private function planWithContracts(): ConversionPlan
    {
        $steps = $this->config->cfgItem(ConversionPlan::CFG_ITEM)['steps'];
        $steps[] = [
            'id' => 'contracts',
            'name' => 'Smlouvy',
            'order' => 900,
            'requires' => ['setup'],
            'module' => 'facility.buildings',
            'areas' => [[
                'id' => 'contracts',
                'name' => 'Smlouvy',
                'kind' => 'records',
                'format' => 'shpd.buildings.contract.v1',
                'table' => 'facility_buildings_contracts',
                'scope' => ['choice' => true, 'with' => ['places'], 'description' => 'Smlouvy s místy.'],
            ]],
        ];
        return ConversionPlan::fromArray(['steps' => $steps]);
    }

    /** Konfigurace skutečného zdroje dat, která se hlásí v režimu převodu, nebo v ostrém provozu. */
    private function dsConfigOf(bool $conversion): DataSourceConfig
    {
        return new class ($this->realDsPath, $conversion) extends DataSourceConfig {
            public function __construct(string $dir, private readonly bool $conversion)
            {
                parent::__construct($dir);
            }

            public function operatingMode(): OperatingMode
            {
                return $this->conversion ? OperatingMode::Conversion : OperatingMode::Live;
            }
        };
    }

    private function action(?ConversionPlan $plan = null, ?ImportConnectors $connectors = null): ScopeAction
    {
        return new class ($connectors ?? $this->connectors(), $plan ?? $this->plan()) extends ScopeAction {
            use TestSystemActionWiring;
        };
    }

    private function context(bool $execute = false, bool $conversion = true): RecordActionContext
    {
        return new RecordActionContext(
            RawRegistry::SOURCES,
            $this->db,
            $this->config,
            $this->dsConfigOf($conversion),
            'cs',
            userId: self::USER,
            isAdmin: true,
            tables: $execute ? $this->tables : [],
        );
    }

    /** @return array<string, mixed> holý řádek zdroje, jak ho akce dostává */
    private function source(): array
    {
        $row = $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', RawRegistry::SOURCES, (int) $this->sourceRow($this->code)['id']);
        $this->assertNotNull($row);
        return $row;
    }

    /**
     * Popis dialogu pro rozepsané hodnoty, jak ho posílá endpoint.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function dialog(array $values = [], ?ConversionPlan $plan = null, ?ImportConnectors $connectors = null): array
    {
        $descriptor = $this->action($plan, $connectors)->describeFor(RawRegistry::SOURCES, $this->source(), $values, $this->context());
        return $descriptor->toArray(true)['dialog'];
    }

    /**
     * @param array<string, mixed> $dialog
     * @return array<string, array<string, mixed>> pole dialogu podle id
     */
    private static function fields(array $dialog): array
    {
        return array_column($dialog['fields'], null, 'id');
    }

    /**
     * @param array<string, mixed> $dialog
     * @return array<string, list<string>> titulek skupiny → oblasti
     */
    private static function sideGroups(array $dialog): array
    {
        $groups = [];
        foreach ($dialog['side'] ?? [] as $block) {
            foreach ($block['type'] === 'properties' ? $block['groups'] : [] as $group) {
                $groups[$group['title']] = array_column($group['items'], 'label');
            }
        }
        return $groups;
    }

    /**
     * @param array<string, mixed> $dialog
     * @return array<string, string> oblast → důvod
     */
    private static function reasons(array $dialog): array
    {
        $reasons = [];
        foreach ($dialog['side'] ?? [] as $block) {
            foreach ($block['type'] === 'properties' ? $block['groups'] : [] as $group) {
                $reasons += array_column($group['items'], 'value', 'label');
            }
        }
        return $reasons;
    }

    /**
     * @param array<string, mixed> $dialog
     * @return list<string> texty hlášek vedle polí
     */
    private static function notices(array $dialog): array
    {
        $texts = [];
        foreach ($dialog['side'] ?? [] as $block) {
            if ($block['type'] === 'notice') {
                array_push($texts, ...($block['items'] ?? [$block['text']]));
            }
        }
        return $texts;
    }

    /**
     * @param array<string, mixed> $values
     * @param string|null $confirmed jméno potvrzení z okna před odesláním (#225 D23)
     */
    private function runScope(array $values, bool $conversion = true, ?string $confirmed = null): RecordActionResult
    {
        return $this->action()->execute(
            RawRegistry::SOURCES,
            $this->source(),
            new RecordActionInput($values, [], $confirmed),
            $this->context(true, $conversion),
        );
    }

    /**
     * Snímek a převod na začátku: žádná oblast nemá způsob, zdroj nemá rozsah
     * ani rok. S `$setupDone` zůstávají Parametry a Vlastní firma hotové
     * (ručně) — krok Úvodní nastavení pak jde dokončit a navazující převést.
     */
    private function fresh(bool $setupDone = false): void
    {
        $this->loadSnapshot();
        $this->openAreas(...($setupDone ? array_diff(self::WATCHED, ['parameters', 'ownPerson']) : self::WATCHED));
    }

    /**
     * @param array<string, mixed> $dialog
     * @return string jmenný seznam vynechaných oblastí
     */
    private static function skipped(array $dialog): string
    {
        foreach ($dialog['side'] as $index => $block) {
            if ($block['type'] === 'heading' && $block['text'] === 'Vynechá se') {
                return (string) $dialog['side'][$index + 1]['text'];
            }
        }
        return '';
    }

    private function scopeSetup(): ScopeSetup
    {
        return new ScopeSetup($this->db, $this->dsConfigOf(true), $this->connectors(), $this->targets(), $this->plan(), $this->config);
    }

    /** @return array{0: mixed, 1: ?string, 2: ?string} [rozsah, první rok, začátek používaných] */
    private function stored(): array
    {
        $source = $this->source();
        $day = static fn (mixed $value): ?string => $value === null ? null : ($value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10));
        $scope = $source['scope'] ?? null;
        return [is_string($scope) ? json_decode($scope, true) : $scope, $source['first_fiscal_year'] ?? null, $day($source['usage_from'] ?? null)];
    }

    // ── Popis v detailu ────────────────────────────────────────────────────

    /** Detail nese jen zástupný dialog — skutečný popis si dialog vyžádá při otevření. */
    public function testDetailCarriesOnlyADeferredDialog(): void
    {
        $this->fresh();
        $record = $this->source();
        $action = $this->action();
        $this->assertInstanceOf(LiveRecordAction::class, $action);

        $descriptor = $action->describe(RawRegistry::SOURCES, $record, $this->context());
        $this->assertSame(['Co chci převést', RecordActionDescriptor::PRIMARY], [$descriptor->label, $descriptor->variant]);
        $dialog = $descriptor->toArray(true)['dialog'];
        $this->assertSame(['Co chceš převést?', [], RecordActionDialog::SIZE_WIDE, true, true], [
            $dialog['title'], $dialog['fields'], $dialog['size'], $dialog['live'], $dialog['deferred'],
        ]);

        // Zdroj s rozsahem: táž akce pod jménem Změnit výběr, už ne hlavní tlačítko.
        $this->runScope([self::P => true]);
        $changed = $action->describe(RawRegistry::SOURCES, $this->source(), $this->context());
        $this->assertSame(['Změnit výběr', RecordActionDescriptor::SECONDARY], [$changed->label, $changed->variant]);

        // Bez konektoru nebo aktivního snímku se akce nenabízí.
        $this->assertTrue($action->available(RawRegistry::SOURCES, $record, $this->context()));
        $this->assertFalse($this->action(null, new ImportConnectors())->available(RawRegistry::SOURCES, $record, $this->context()));
        $this->db->updateWhere(RawRegistry::SNAPSHOTS, ['state' => 'dropped'], '[source] = %i', (int) $record['id']);
        $this->assertFalse($action->available(RawRegistry::SOURCES, $record, $this->context()));
        $this->db->updateWhere(RawRegistry::SNAPSHOTS, ['state' => 'active'], '[source] = %i', (int) $record['id']);
    }

    // ── Pole a souhrn ──────────────────────────────────────────────────────

    /** Nový zdroj: žádná volba, žádné podklady ani období — a odeslat nejde. */
    public function testNewSourceStartsWithNothingChosen(): void
    {
        $this->fresh();

        $dialog = $this->dialog();
        $fields = self::fields($dialog);
        $this->assertSame([self::P, self::I, self::PL, self::D], array_keys($fields));
        foreach ($fields as $field) {
            $this->assertSame(['checkbox', false, 'Co převést'], [$field['type'], $field['default'], $field['group']]);
            $this->assertArrayNotHasKey('disabled', $field);
        }
        // Popis volby dává plán.
        $this->assertSame(['Osoby', 'Firmy a lidé s adresami a bankovními účty.'], [$fields[self::P]['label'], $fields[self::P]['hint']]);
        $this->assertTrue($dialog['submitDisabled']);
        $this->assertSame(['heading', 'hint'], array_column($dialog['side'], 'type'));
        $this->assertSame('Zatím není vybráno nic. Zaškrtni, co chceš převést.', $dialog['side'][1]['text']);

        // Smlouvy jen v plánu zdroje dat, který je má (doplněk Budovy).
        $withContracts = self::fields($this->dialog([], $this->planWithContracts()));
        $this->assertSame([self::P, self::I, self::PL, self::D, self::C], array_keys($withContracts));
        $this->assertSame('Smlouvy s místy.', $withContracts[self::C]['hint']);
        // Se smlouvami jdou místa — volba je vynucená a říká proč.
        $chosen = self::fields($this->dialog([self::C => true], $this->planWithContracts()));
        $this->assertSame([true, true, 'Potřebují to Smlouvy'], [$chosen[self::PL]['disabled'], $chosen[self::PL]['value'], $chosen[self::PL]['disabledReason']]);

        // Bez jediné volby odeslání odmítne i server.
        try {
            $this->runScope([self::P => false]);
            $this->fail('Rozsah bez volby');
        } catch (RecordActionValidationException $e) {
            $this->assertSame(['_form' => 'Zaškrtni aspoň jednu věc, kterou chceš převést.'], $e->fieldErrors());
        }
        $this->assertSame([null, null, null], $this->stored());
    }

    /** Osoby a Položky: podklady položek, používané období, souhrn po skupinách a položky bez účtu. */
    public function testPersonsAndItems(): void
    {
        $this->fresh();

        $dialog = $this->dialog([self::P => true, self::I => true]);
        $fields = self::fields($dialog);
        $this->assertSame(
            [self::P, self::I, self::PL, self::D, ScopeWizard::UNDERLAY . 'accounts', ScopeWizard::UNDERLAY . 'itemKinds', ScopeWizard::USAGE_YEAR],
            array_keys($fields),
        );
        $this->assertSame([true, true, false, false], array_column(array_slice($fields, 0, 4), 'default'));

        // Podklady: výchozí Shipardu, nebo ze starého systému — přepínačem.
        $accounts = $fields[ScopeWizard::UNDERLAY . 'accounts'];
        $this->assertSame(['select', 'Účtový rozvrh', 'Odkud vzít podklady', 'segmented', 'standard'], [
            $accounts['type'], $accounts['label'], $accounts['group'], $accounts['display'], $accounts['default'],
        ]);
        $this->assertSame(
            [['value' => 'standard', 'label' => 'Výchozí Shipardu'], ['value' => 'source', 'label' => 'Ze starého systému']],
            $accounts['options'],
        );
        $this->assertSame(['Druhy položek', 'standard'], [$fields[ScopeWizard::UNDERLAY . 'itemKinds']['label'], $fields[ScopeWizard::UNDERLAY . 'itemKinds']['default']]);

        // Období: bez dokladů jen používané, výchozí poslední rok zdroje.
        $usage = $fields[ScopeWizard::USAGE_YEAR];
        $this->assertSame(['Osoby a položky používané od roku', 'Období', '2024'], [$usage['label'], $usage['group'], $usage['default']]);
        $this->assertSame(['all', '2022', '2023', '2024'], array_column($usage['options'], 'value'));
        $this->assertSame('Všechny', $usage['options'][0]['label']);

        // Co se stane: kdo oblast naplní a proč v rozsahu je.
        $this->assertArrayNotHasKey('submitDisabled', $dialog);
        $groups = self::sideGroups($dialog);
        $this->assertSame(['Převede se ze starého systému', 'Doplní Shipard', 'Vyřešíš v průběhu převodu'], array_keys($groups));
        $this->assertContains('Osoby', $groups['Převede se ze starého systému']);
        $this->assertContains('Položky', $groups['Převede se ze starého systému']);
        $this->assertContains('Účty', $groups['Doplní Shipard']);
        $this->assertContains('Druhy položek', $groups['Doplní Shipard']);
        $reasons = self::reasons($dialog);
        $this->assertSame('vybráno', $reasons['Osoby']);
        $this->assertSame('potřebují to Položky', $reasons['Druhy položek']);
        $this->assertStringStartsWith('vždy, způsob zvolíš v kroku Úvodní nastavení', $reasons['Vlastní firma']);
        // Vynechané oblasti jmenovitě.
        $this->assertStringContainsString('Doklady', self::skipped($dialog));
        $this->assertStringNotContainsString('Osoby', self::skipped($dialog));
        // Bez dokladů jdou položky i bez účtu.
        $this->assertSame(['Účetní položky se převedou i bez účtu. Účty doplníš potom ze seznamu.'], self::notices($dialog));

        // Jiná odpověď na podklad přesune oblast mezi skupinami.
        $fromSource = self::sideGroups($this->dialog([self::P => true, self::I => true, ScopeWizard::UNDERLAY . 'accounts' => 'source']));
        $this->assertContains('Účty', $fromSource['Převede se ze starého systému']);
        $this->assertNotContains('Účty', $fromSource['Doplní Shipard']);
    }

    /** Doklady: vynucené volby, doplňky pod volbou, oba roky a číselné řady ze starého systému. */
    public function testDocumentsForceTheirChoicesAndOfferTheExtras(): void
    {
        $this->fresh();

        $dialog = $this->dialog([self::D => true]);
        $fields = self::fields($dialog);
        $extras = [ScopeWizard::AREA . 'cashDesks', ScopeWizard::AREA . 'costCenters', ScopeWizard::AREA . 'docKinds'];
        $this->assertSame([self::P, self::I, self::PL, self::D, ...$extras], array_slice(array_keys($fields), 0, 7));

        // Osoby a Položky jdou s Doklady: zapnuté, zakázané a s důvodem; vlastní volba pod nimi zůstává.
        foreach ([self::P, self::I] as $forced) {
            $this->assertSame([true, true, 'Potřebují to Doklady', false], [
                $fields[$forced]['disabled'], $fields[$forced]['value'], $fields[$forced]['disabledReason'], $fields[$forced]['default'],
            ]);
        }
        $this->assertArrayNotHasKey('disabled', $fields[self::PL]);
        // Doplňky jsou podřízené své volbě; zapnuté Pokladny a Střediska, dokud zdroj neřekne jinak.
        foreach ($extras as $extra) {
            $this->assertTrue($fields[$extra]['indent']);
        }
        $this->assertSame([true, true, false], array_map(static fn (string $id): bool => $fields[$id]['default'], $extras));

        // Podklady: číselné řady ze starého systému, ostatní výchozí.
        $this->assertSame('source', $fields[ScopeWizard::UNDERLAY . 'numberSeries']['default']);
        $this->assertSame('standard', $fields[ScopeWizard::UNDERLAY . 'accounts']['default']);

        // Oba roky poslední rok zdroje; počet dokladů od zvoleného roku.
        $documents = $fields[ScopeWizard::DOCUMENTS_YEAR];
        $this->assertSame(['Doklady převést od roku', '2024', true], [$documents['label'], $documents['default'], $documents['required']]);
        $this->assertSame(['2022', '2023', '2024'], array_column($documents['options'], 'value'));
        $this->assertSame('Rok 2023, dokladů: 3', $documents['options'][1]['label']);
        $this->assertSame('2024', $fields[ScopeWizard::USAGE_YEAR]['default']);
        $this->assertStringStartsWith('dokladů: ', $fields[self::D]['meta']);

        // Používané období nezačíná později než doklady — pozdější rok server nenabídne.
        $earlier = self::fields($this->dialog([self::D => true, ScopeWizard::DOCUMENTS_YEAR => '2023', ScopeWizard::USAGE_YEAR => '2024']));
        $this->assertSame(['all', '2022', '2023'], array_column($earlier[ScopeWizard::USAGE_YEAR]['options'], 'value'));
        $this->assertSame('2023', $earlier[ScopeWizard::USAGE_YEAR]['default']);

        // Doklady vypnuté: doplňky a rok dokladů zmizí, vynucení také.
        $without = self::fields($this->dialog([self::D => false, self::P => true]));
        $this->assertArrayNotHasKey($extras[0], $without);
        $this->assertArrayNotHasKey(ScopeWizard::DOCUMENTS_YEAR, $without);
        $this->assertArrayNotHasKey('disabled', $without[self::P]);

        // Důvod v souhrnu: s Doklady jde i to, co uživatel nevybral.
        $reasons = self::reasons($dialog);
        $this->assertSame('potřebují to Doklady', $reasons['Osoby']);
        $this->assertSame('vybráno', $reasons['Doklady']);
        $this->assertSame([], self::notices($dialog));
    }

    // ── Výchozí hodnoty ────────────────────────────────────────────────────

    /** Doplňky podle návrhu zdroje (#185 D82), je-li znám; jinak podle plánu. */
    public function testExtrasFollowTheProposalOfTheSource(): void
    {
        $this->fresh();
        $this->refresher()->refresh($this->code);
        $areas = new AreaStore($this->db);
        $proposed = AreaStore::proposedModeOf($areas->row('costCenters'));

        $fields = self::fields($this->dialog([self::D => true]));
        $this->assertSame(
            $proposed === null ? true : $proposed === AreaMode::Source,
            $fields[ScopeWizard::AREA . 'costCenters']['default'],
        );
        // Návrh „nepřevádět“ doplněk vypne, návrh „ze zdroje“ zapne i ten, který plán nepředvybírá.
        $this->db->updateWhere(AreaStore::TABLE, ['proposed_mode' => 'skip', 'proposed_reason' => 'Nepoužité.'], '[area] = %s', 'costCenters');
        $this->db->updateWhere(AreaStore::TABLE, ['proposed_mode' => 'source', 'proposed_reason' => 'Použité.'], '[area] = %s', 'docKinds');
        $fields = self::fields($this->dialog([self::D => true]));
        $this->assertFalse($fields[ScopeWizard::AREA . 'costCenters']['default']);
        $this->assertSame($areas->row('docKinds') !== null, $fields[ScopeWizard::AREA . 'docKinds']['default']);
    }

    /** Zdroj bez rozsahu s rozhodnutým způsobem: volby podle oblastí, které nejsou „nepřevádí se“, a dosavadní první rok. */
    public function testSourceWithoutAScopeKeepsWhatItConverts(): void
    {
        $this->fresh();
        $registry = new RawRegistry($this->db);
        $registry->setFirstYear((int) $this->source()['id'], '2023', '2023-01-01');
        $this->refresher()->refresh($this->code);
        $modes = $this->areaModes();
        $modes->change('places', AreaMode::Skip, self::USER);
        $modes->change('accounts', AreaMode::Source, self::USER);

        $fields = self::fields($this->dialog());
        $this->assertSame([true, true, false, true], [
            $fields[self::P]['default'], $fields[self::I]['default'], $fields[self::PL]['default'], $fields[self::D]['default'],
        ]);
        // Podklad ve skutečném způsobu, oba roky dosavadní první rok.
        $this->assertSame('source', $fields[ScopeWizard::UNDERLAY . 'accounts']['default']);
        $this->assertSame('2023', $fields[ScopeWizard::DOCUMENTS_YEAR]['default']);
        $this->assertSame('2023', $fields[ScopeWizard::USAGE_YEAR]['default']);
    }

    /** Zdroj s rozsahem: uložený rozsah, skutečné způsoby a uložená období; počty z poslední obnovy map. */
    public function testSourceWithAScopeOpensWithIt(): void
    {
        $this->fresh();
        $result = $this->runScope([
            self::P => true, self::I => true,
            ScopeWizard::UNDERLAY . 'accounts' => 'standard', ScopeWizard::UNDERLAY . 'itemKinds' => 'standard',
            ScopeWizard::USAGE_YEAR => '2023',
        ]);
        $this->assertSame(RecordActionResult::SUCCESS, $result->level);
        $this->assertStringStartsWith('Rozsah je nastavený: Osoby, Položky. Obnoveno map: ', $result->message);
        $this->assertSame([['persons', 'items'], null, '2023-01-01'], $this->stored());

        $dialog = $this->dialog();
        $fields = self::fields($dialog);
        $this->assertSame([true, true, false, false], [
            $fields[self::P]['default'], $fields[self::I]['default'], $fields[self::PL]['default'], $fields[self::D]['default'],
        ]);
        $this->assertSame('standard', $fields[ScopeWizard::UNDERLAY . 'accounts']['default']);
        $this->assertSame('2023', $fields[ScopeWizard::USAGE_YEAR]['default']);
        // Počet používaných platí pro rok, pro který ho obnova map spočítala…
        $this->assertStringStartsWith('používané: ', $fields[self::P]['meta']);
        $this->assertStringStartsWith('používané: ', $fields[self::I]['meta']);
        // …pro jiný rok pole počet nemá.
        $other = self::fields($this->dialog([ScopeWizard::USAGE_YEAR => '2022']));
        $this->assertArrayNotHasKey('meta', $other[self::P]);
        // Beze změny není co potvrzovat.
        $this->assertArrayNotHasKey('confirm', $dialog);
        $this->assertSame(['Účetní položky se převedou i bez účtu. Účty doplníš potom ze seznamu.'], self::notices($dialog));

        // Používané za celou historii.
        $this->runScope([self::P => true, self::I => true, ScopeWizard::USAGE_YEAR => ScopeWizard::USAGE_ALL]);
        $this->assertSame([['persons', 'items'], null, null], $this->stored());
        $this->assertSame(ScopeWizard::USAGE_ALL, self::fields($this->dialog())[ScopeWizard::USAGE_YEAR]['default']);
    }

    // ── Čtení zdroje ───────────────────────────────────────────────────────

    /** Popis dialogu ze surové vrstvy čte jen roky — hodnoty map ani záznamy ne. */
    public function testDescriptionReadsOnlyTheYearsOfTheSource(): void
    {
        $this->fresh();
        $this->runScope([self::D => true, ScopeWizard::DOCUMENTS_YEAR => '2023', ScopeWizard::USAGE_YEAR => '2023']);

        $calls = new \ArrayObject();
        $spy = new class (new TestSystemConnector(), $calls) implements ImportConnector {
            /** @param \ArrayObject<int, string> $calls */
            public function __construct(private readonly TestSystemConnector $inner, private readonly \ArrayObject $calls)
            {
            }

            public function fiscalYears(RawSnapshotReader $raw): array
            {
                $this->calls[] = 'fiscalYears';
                return $this->inner->fiscalYears($raw);
            }

            public function maps(): array
            {
                return $this->inner->maps();
            }

            public function sourceValues(string $mapId, RawSnapshotReader $raw, ImportPeriod $period): iterable
            {
                $this->calls[] = 'sourceValues';
                return $this->inner->sourceValues($mapId, $raw, $period);
            }
        };
        $connectors = new ImportConnectors([TestSystemConnector::KIND => $spy]);

        foreach ([[], [self::D => false, self::P => true], [self::D => true, ScopeWizard::DOCUMENTS_YEAR => '2024']] as $values) {
            $calls->exchangeArray([]);
            $this->dialog($values, null, $connectors);
            $this->assertSame(['fiscalYears'], $calls->getArrayCopy(), json_encode($values));
        }
    }

    // ── Změna rozsahu ──────────────────────────────────────────────────────

    /**
     * Změnu, která nechá převedená data, potvrzuje okno před odesláním
     * (#225 D23) — a jinou změnu kryje jiné potvrzení.
     */
    public function testChangeThatLeavesConvertedDataAsksForAConfirmation(): void
    {
        $this->fresh(setupDone: true);
        $this->scopeSetup()->apply($this->source(), new ScopeInput(
            ['persons', 'items'],
            ['accounts' => AreaMode::Standard, 'itemKinds' => AreaMode::Standard],
            usageYear: '2023',
        ), self::USER);
        $decisions = new EntryDecisions($this->db, $this->targets(), $this->config, null, $this->connectors());
        $map = $this->map('persons');
        foreach ($this->entries('persons') as $entry) {
            if ((string) $entry['state'] === 'proposed') {
                $decisions->approve($entry, $map, self::USER);
            } elseif ((string) $entry['state'] === 'unmapped') {
                $decisions->skip($entry, self::USER);
            }
        }
        $converter = new AreaConverter($this->db, $this->documents, $this->config, $this->dsConfig, $this->tables, $this->plan(), $this->connectors());
        $this->assertTrue($converter->convert($this->source(), 'persons')->written);
        (new AreaStore($this->db))->setLocked('persons', true, self::USER);
        $before = $this->stored();

        // Bez Osob: dialog říká, co se stane, a nese potvrzení před odesláním —
        // okno, ne pole na konci dlouhého dialogu.
        $values = [self::P => false, self::I => true];
        $dialog = $this->dialog($values);
        $this->assertSame(
            [],
            array_filter(array_keys(self::fields($dialog)), static fn (string $id): bool => str_starts_with($id, ScopeAction::CONFIRM)),
            'potvrzení není pole dialogu',
        );
        $confirm = $dialog['confirm'];
        $this->assertMatchesRegularExpression('/^confirm_[0-9a-f]{8}$/', $confirm['name']);
        $this->assertSame(['Změna něco zahodí', null, 'Uložit výběr'], [$confirm['title'], $confirm['text'], $confirm['submitLabel']]);
        $notices = self::notices($dialog);
        $this->assertContains('Přestane se převádět: Osoby. Schválená založení se vrátí mezi nerozhodnutá.', $notices);
        $this->assertContains('Přestanou být Hotovo: Osoby.', $notices);
        $this->assertNotSame([], array_filter($notices, static fn (string $text): bool => str_starts_with($text, 'Převedené záznamy zůstanou v oblastech: Osoby (')));
        // Okno říká totéž co hláška ve sloupci Co se stane — jeden zdroj vět.
        $this->assertCount(3, $confirm['items']);
        $this->assertSame([], array_diff($confirm['items'], $notices));

        // Bez potvrzení server změnu odmítne, řekne proč a nic nezapíše.
        $refused = 'Potvrď změnu — zahodí rozhodnutí nebo nechá převedené záznamy.';
        try {
            $this->runScope($values);
            $this->fail('Změna bez potvrzení');
        } catch (RecordActionValidationException $e) {
            $this->assertSame([RecordActionValidationException::FORM => $refused], $e->fieldErrors());
        }
        $this->assertSame($before, $this->stored());

        // Jiná změna má jiné potvrzení — to původní ji nekryje.
        $otherValues = [self::P => false, self::I => false, self::PL => true];
        $otherConfirm = $this->dialog($otherValues)['confirm'];
        $this->assertNotSame($confirm['name'], $otherConfirm['name']);
        try {
            $this->runScope($otherValues, confirmed: $confirm['name']);
            $this->fail('Změna s potvrzením jiné změny');
        } catch (RecordActionValidationException $e) {
            $this->assertSame([RecordActionValidationException::FORM => $refused], $e->fieldErrors());
        }
        $this->assertSame($before, $this->stored());

        // V ostrém provozu přestavět nejde: dialog řekne proč a odeslat nejde.
        $live = $this->action()->describeFor(RawRegistry::SOURCES, $this->source(), $values, $this->context(false, false))->toArray(true)['dialog'];
        $this->assertTrue($live['submitDisabled']);
        $this->assertStringStartsWith('Změna by v těchto oblastech nechala převedené záznamy: Osoby.', self::notices($live)[0]);

        // S potvrzením se rozsah změní.
        $this->assertSame(RecordActionResult::SUCCESS, $this->runScope($values, confirmed: $confirm['name'])->level);
        $this->assertSame(['items'], $this->stored()[0]);
        $this->assertSame(AreaMode::Skip, AreaStore::modeOf((new AreaStore($this->db))->row('persons')));
    }
}
