<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Module\Imports\Core\Ui\Page\PageActions;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeSetup;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeInput;
use Shipard\Core\Page\PageContext;
use Shipard\Module\Imports\Core\Areas\AreaDiffReader;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanShare;
use Shipard\Module\Imports\Core\Areas\PlanStatus;
use Shipard\Module\Imports\Core\Areas\SettingsDiffReader;
use Shipard\Module\Imports\Core\Areas\Standard\StandardReader;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Maps\MapStore;
use Shipard\Module\Imports\Core\Overview\ConversionStatus;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Ui\ConversionPage;

/**
 * Stránka Převod dat (#185 D95–D99, `tasks/import-conversion-page.md`):
 * hlavička, „Další krok“ s hlavní akcí, karty kroků a po rozbalení oblasti
 * s akcemi a náhledy — nad skutečným stavem plánu a se skutečnými akcemi
 * záznamu doplňku. Co stránka vrátí, prochází kontraktem stránek.
 */
class ConversionPageTest extends ImportMapsTestCase
{
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
    private const AC = 'accounts';
    private const FY = 'fiscalYears';
    private const USER = 7;

    use ConversionPageHarness;

    private function sourceId(): int
    {
        return (int) $this->sourceRow($this->code)['id'];
    }

    private function context(): PageContext
    {
        return $this->pageContext();
    }

    private function page(): ConversionPage
    {
        return $this->conversionPage();
    }

    /** @return array<string, mixed> stránka, jak ji dostane klient */
    private function build(?JobLog $jobs = null, ?ImportConnectors $connectors = null): array
    {
        return $this->buildPage($jobs, $connectors);
    }

    /** @return list<array<string, mixed>> položky těla karty kroku */
    private function items(string $cardId): array
    {
        return array_values($this->pageItems($cardId));
    }

    /**
     * @param array<string, mixed> $page
     * @return array<string, array<string, mixed>> karty podle id
     */
    private static function cards(array $page): array
    {
        return array_column($page['cards'], null, 'id');
    }

    private function ensureAreas(): void
    {
        (new AreaStore($this->db))->ensure(ConversionPlan::fromConfig($this->pageConfig()));
    }

    private function setMode(string $areaId, AreaMode $mode): void
    {
        $this->areaModes()->change($areaId, $mode, self::USER);
    }

    private function lockArea(string $areaId): void
    {
        (new AreaStore($this->db))->setLocked($areaId, true, self::USER);
    }

    private function chooseYear(string $year, string $from): void
    {
        $this->db->updateWhere(RawRegistry::SOURCES, ['first_fiscal_year' => $year, 'convert_from' => $from], '[id] = %i', $this->sourceId());
    }

    /** @param array<string, mixed> $values */
    private function updateEntries(string $mapId, array $values): void
    {
        foreach ($this->entries($mapId) as $entry) {
            $this->store->updateEntry((int) $entry['id'], $values);
        }
    }

    private function jobLog(string $clock = 'now'): JobLog
    {
        return new JobLog(
            $this->db,
            static fn (string $code): bool => false,
            static fn (): \DateTimeImmutable => new \DateTimeImmutable($clock),
        );
    }

    /**
     * @param array<string, mixed> $page
     * @return list<string> id akcí stránky — první je hlavní tlačítko
     */
    private static function actionIds(array $page): array
    {
        return array_column($page['actions'] ?? [], 'id');
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, array<string, mixed>> položky podle id oblasti
     */
    private static function byId(array $items): array
    {
        return array_column($items, null, 'id');
    }

    // ── Bez otevřeného zdroje ──────────────────────────────────────────────

    public function testPageWithoutAnOpenSourceShowsOnlyANotice(): void
    {
        if ($this->registry->sources() !== []) {
            $this->markTestSkipped('Zdroj dat má zdroje převodu z dřívějška.');
        }

        // Zdroj převodu ještě není.
        $page = $this->build();
        $this->assertSame('Převod dat', $page['title']);
        $this->assertSame([], $page['cards'] ?? []);
        $this->assertSame('info', $page['notices'][0]['tone']);
        $this->assertStringContainsString('shpd-ds raw-source set', $page['notices'][0]['text']);
        $this->assertSame(
            [['openSources', 'Zdroje převodu', 'open_viewer', ['viewerId' => 'imports.core.sources']]],
            array_map(static fn (array $action): array => [$action['id'], $action['label'], $action['kind'], $action['target']], $page['actions']),
        );
        $this->assertNull($this->page()->cardBody($this->context(), 'setup'));

        // Převod je ukončený: zdroj je zamčený.
        $this->loadSnapshot();
        $this->lockSource($this->code);
        $page = $this->build();
        $this->assertSame($this->code->code(), $page['subtitle']);
        $this->assertSame([['label' => 'Zdroj zamčený', 'style' => 'archive']], $page['badges']);
        $this->assertSame('success', $page['notices'][0]['tone']);
        $this->assertStringStartsWith('Převod je ukončený', $page['notices'][0]['text']);
        $this->assertSame([], $page['cards'] ?? []);

        // Víc otevřených zdrojů z dřívějška (před D75): není jasné, ze kterého se převádí.
        // Druhý otevřený zdroj dnes vzniknout nemůže — první je na dobu jeho založení zamčený.
        $second = $this->newSource();
        $this->registry->createSource($second, null);
        try {
            $this->reopenSource($this->code);
            $page = $this->build();
            $this->assertSame('warning', $page['notices'][0]['tone']);
            $this->assertStringContainsString('(2)', $page['notices'][0]['text']);
            $this->assertSame([], $page['cards'] ?? []);
        } finally {
            $this->db->deleteWhere(RawRegistry::SOURCES, '[code] = %s', $second->code());
        }
    }

    // ── Další krok, hlavní akce a karty ────────────────────────────────────

    public function testPageFollowsTheConversion(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();

        // Bez rozsahu a prvního roku: průvodce Co chci převést je hlavní akce stránky i karty.
        $page = $this->build();
        $this->assertMatchesRegularExpression('/^' . preg_quote($this->code->code(), '/') . ' · snímek \d{2}\.\d{2}\.\d{4} \d{2}:\d{2}$/', $page['subtitle']);
        $this->assertSame(['info', 'Další krok: vyber, co chceš převést'], [$page['notices'][0]['tone'], $page['notices'][0]['title']]);
        $this->assertCount(1, $page['notices']);
        $this->assertSame(['imports.core.scope', 'primary', 'record_action'], [$page['actions'][0]['id'], $page['actions'][0]['variant'], $page['actions'][0]['kind']]);
        $this->assertSame(['table' => RawRegistry::SOURCES, 'recordId' => $this->sourceId()], $page['actions'][0]['target']);
        // Ostatní akce zdroje jsou v menu, poslední vede do detailu zdroje.
        $last = $page['actions'][count($page['actions']) - 1];
        $this->assertSame(['openSource', 'open_viewer', ['viewerId' => 'imports.core.sources', 'recordId' => $this->sourceId()]], [$last['id'], $last['kind'], $last['target']]);
        $this->assertNotContains('primary', array_column(array_slice($page['actions'], 1), 'variant'));
        $this->assertArrayNotHasKey('refreshSeconds', array_filter($page, static fn (mixed $value): bool => $value !== null));

        $cards = self::cards($page);
        $this->assertSame(['setup', 'chart', 'codebooks', 'persons', 'items', 'places', 'docsPrep', 'documents'], array_keys($cards));
        $this->assertSame(
            ['1 · Úvodní nastavení', '2 · Účetní rozvrh', '3 · Číselníky', '4 · Osoby', '5 · Položky', '6 · Místa', '7 · Příprava dokladů', '8 · Doklady'],
            array_column($page['cards'], 'title'),
        );
        $this->assertSame('Zatím není vybráno, co se převádí — Co chci převést', $cards['setup']['subtitle']);
        $this->assertSame('imports.core.scope', $cards['setup']['action']['id']);
        $this->assertTrue($cards['setup']['open']);
        $this->assertSame([['label' => 'Nerozhodnuto', 'style' => 'concept']], $cards['setup']['badges']);
        // Čekající kroky: ztlumené, bez akce, se jmény kroků, na které čekají.
        foreach (['chart' => 'Čeká na: Úvodní nastavení', 'codebooks' => 'Čeká na: Účetní rozvrh', 'persons' => 'Čeká na: Úvodní nastavení', 'items' => 'Čeká na: Účetní rozvrh'] as $id => $label) {
            $this->assertTrue($cards[$id]['muted'], $id);
            $this->assertSame($label, $cards[$id]['badges'][0]['label']);
            $this->assertArrayNotHasKey('action', array_filter($cards[$id], static fn (mixed $value): bool => $value !== null));
            $this->assertEmpty($cards[$id]['open'] ?? false);
        }
        foreach ($page['cards'] as $card) {
            $this->assertTrue($card['lazy'], 'tělo karty se čte až po rozbalení');
        }

        // Rok je zvolený, mapy neexistují: stojí se před plánem — karty neradí.
        $this->chooseYear('2023', '2023-01-01');
        $page = $this->build();
        $this->assertStringEndsWith(' · období 01.01.2023 → ' . (new \DateTimeImmutable((string) $this->activeSnapshot($this->code)['snapshot_at']))->format('d.m.Y'), $page['subtitle']);
        $this->assertSame('Další krok: obnovit mapy', $page['notices'][0]['title']);
        $this->assertSame('imports.core.refreshMaps', $page['actions'][0]['id']);
        $setup = self::cards($page)['setup'];
        $this->assertEmpty($setup['subtitle'] ?? null);
        $this->assertEmpty($setup['action'] ?? null);
        // Zdroj bez vybraného rozsahu vypadá jako dřív — jen průvodce se jmenuje Změnit výběr.
        $this->assertSame('Změnit výběr', PageActions::find($page['actions'], PageActions::SCOPE)['label'] ?? null);
        $this->assertStringNotContainsString('převádí se', $page['subtitle']);
        $this->assertCount(8, $page['cards']);

        // Po obnově: úvodní nastavení umí zdroj dodat — převzít ho je hlavní akce stránky i karty.
        $this->refresher()->refresh($this->code);
        $this->ensureAreas();
        $page = $this->build();
        $this->assertSame('Další krok: Úvodní nastavení — převzít ze zdroje', $page['notices'][0]['title']);
        $this->assertStringContainsString('(1). Spusť akci Převzít úvodní nastavení ze zdroje', $page['notices'][0]['text']);
        $this->assertSame(['imports.core.takeSetupFromSource', 'Převzít úvodní nastavení ze zdroje'], [$page['actions'][0]['id'], $page['actions'][0]['label']]);
        $setup = self::cards($page)['setup'];
        $this->assertSame('Fiskální roky: zdroj umí úvodní nastavení dodat — převzít ze zdroje', $setup['subtitle']);
        $this->assertSame('imports.core.takeSetupFromSource', $setup['action']['id']);

        // Oblast ze zdroje s plánem zápisů: Převést u ní — hlavní akce nese název oblasti.
        $this->setMode(self::FY, AreaMode::Source);
        $page = $this->build();
        $this->assertSame('Další krok: Úvodní nastavení — Fiskální roky: Převést', $page['notices'][0]['title']);
        $this->assertSame(['imports.core.convert', 'Fiskální roky: Převést', 'primary'], [$page['actions'][0]['id'], $page['actions'][0]['label'], $page['actions'][0]['variant']]);
        $this->assertSame(['table' => AreaStore::TABLE, 'recordId' => (int) $this->area(self::FY)['id']], $page['actions'][0]['target']);
        $this->assertNotNull($page['actions'][0]['confirm'], 'Převést se potvrzuje s plánem zápisů');
        $setup = self::cards($page)['setup'];
        $this->assertSame('Fiskální roky: záznamy neodpovídají rozhodnutím — Převést', $setup['subtitle']);
        $this->assertSame(['imports.core.convert', 'Převést'], [$setup['action']['id'], $setup['action']['label']]);
        $this->assertSame([['label' => 'K převedení', 'style' => 'edit']], $setup['badges']);

        // Ručně plněná oblast je rovnou připravená; hotový krok otevře další a nese, kdo ho dokončil.
        $this->setMode(self::FY, AreaMode::Manual);
        $page = $this->build();
        $this->assertSame('Další krok: Úvodní nastavení — Fiskální roky: označit Hotovo', $page['notices'][0]['title']);
        $this->assertSame(['imports.core.lock', 'Fiskální roky: Hotovo'], [$page['actions'][0]['id'], $page['actions'][0]['label']]);
        $this->lockArea(self::FY);
        $page = $this->build();
        $this->assertSame('Další krok: Účetní rozvrh — Účty: zvolit způsob', $page['notices'][0]['title']);
        $this->assertSame(['imports.core.mode', 'Účty: Způsob'], [$page['actions'][0]['id'], $page['actions'][0]['label']]);
        $cards = self::cards($page);
        $this->assertSame(['success', [['label' => 'Hotovo', 'style' => 'done']]], [$cards['setup']['tone'], $cards['setup']['badges']]);
        $this->assertMatchesRegularExpression('/^Dokončeno \d{2}\.\d{2}\.\d{4} \d{2}:\d{2}/', $cards['setup']['subtitle']);
        $this->assertEmpty($cards['setup']['action'] ?? null);
        $this->assertEmpty($cards['setup']['open'] ?? false);
        $this->assertTrue($cards['chart']['open']);
        $this->assertEmpty($cards['chart']['muted'] ?? false);
        $this->assertSame('Účty: zvolit způsob', $cards['chart']['subtitle']);
        $this->assertSame('Čeká na: Účetní rozvrh', $cards['codebooks']['badges'][0]['label']);

        // Účty ze zdroje: položky mapy mají návrhy — hlavní akce je schválí jedním tlačítkem (#225 D11).
        $this->setMode(self::AC, AreaMode::Source);
        $page = $this->build();
        $this->assertSame('Další krok: Účetní rozvrh — Účty: schválit návrhy (6)', $page['notices'][0]['title']);
        $this->assertSame(['imports.core.approveProposed', 'Účty: Schválit návrhy (6)', 'record_action', 'primary'], [
            $page['actions'][0]['id'], $page['actions'][0]['label'], $page['actions'][0]['kind'], $page['actions'][0]['variant'],
        ]);
        // Potvrzení rozepíše, co se stane.
        $this->assertSame('Založit: 4. Nepřevádět, protože se od roku 2023 nepoužily: 2.', $page['actions'][0]['confirm']);
        $this->assertSame('Účty: schválit návrhy (6)', self::cards($page)['chart']['subtitle']);
        $this->assertSame(AreaStore::TABLE, $page['actions'][0]['target']['table']);

        // Bez návrhu zbývají položky k výběru — hlavní akce je ukáže na záložce „K výběru“.
        $this->updateEntries(self::AC, ['state' => 'unmapped', 'action' => null, 'proposed_by' => null, 'target_ref' => null]);
        $page = $this->build();
        $this->assertSame('Další krok: Účetní rozvrh — Účty: rozhodnout položky bez návrhu (6)', $page['notices'][0]['title']);
        $this->assertSame(['chooseTargets', 'open_viewer', 'primary'], [$page['actions'][0]['id'], $page['actions'][0]['kind'], $page['actions'][0]['variant']]);
        $this->assertSame(
            ['viewerId' => 'imports.core.mapEntries', 'filters' => ['map' => (string) $this->map(self::AC)['id']], 'tab' => 'toChoose'],
            $page['actions'][0]['target'],
        );
        $this->assertSame('Účty: položky bez návrhu (6) — vyber cíl', self::cards($page)['chart']['subtitle']);

        // Nic k zápisu = připraveno; hotové kroky otevřou Číselníky a Osoby souběžně.
        $this->updateEntries(self::AC, ['state' => 'approved', 'action' => 'skip', 'proposed_by' => 'user']);
        $this->assertSame('Další krok: Účetní rozvrh — Účty: označit Hotovo', $this->build()['notices'][0]['title']);
        $this->lockArea(self::AC);
        $page = $this->build();
        $this->assertSame('Další krok: Číselníky — Bankovní účty: zvolit způsob', $page['notices'][0]['title']);
        $cards = self::cards($page);
        $this->assertSame(['success', 'success'], [$cards['setup']['tone'], $cards['chart']['tone']]);
        $this->assertTrue($cards['codebooks']['open']);
        // Osoby jsou v testu hotové předem; krok se otevřel spolu s Číselníky.
        $this->assertEmpty($cards['persons']['muted'] ?? false);

        // Nerozhodnutá oblast s návrhem zdroje (D82): rada návrh zmíní.
        $this->setMode(self::BA, AreaMode::Manual);
        $this->lockArea(self::BA);
        $page = $this->build();
        $this->assertSame('Další krok: Číselníky — Střediska: zvolit způsob', $page['notices'][0]['title']);
        $this->assertSame(
            'O způsobu plnění oblasti zatím nikdo nerozhodl. Spusť akci Způsob — zdroj navrhuje: Ze zdroje.'
            . ' Důvod: Doklady se střediskem v převáděném období: 5.',
            $page['notices'][0]['text'],
        );
        $this->assertSame('Střediska: zvolit způsob — zdroj navrhuje: Ze zdroje', self::cards($page)['codebooks']['subtitle']);

        // Kroky s mapami hotové: jsou sbalené a bez akce, převod vede ke kroku Doklady.
        $this->setMode(self::CC, AreaMode::Skip);
        $this->lockArea(self::CC);
        $page = $this->build();
        $this->assertSame(['info', 'Další krok: Doklady — Doklady: zvolit způsob'], [$page['notices'][0]['tone'], $page['notices'][0]['title']]);
        foreach (array_slice($page['cards'], 0, 6) as $card) {
            $this->assertSame('success', $card['tone']);
            $this->assertEmpty($card['action'] ?? null);
            $this->assertEmpty($card['open'] ?? false);
        }
        // Oblast záznamů se plní jen ze zdroje, nebo se nepřevádí (#225 D2) — jiný způsob dialog nenabízí.
        $documents = self::cards($page)['documents'];
        $this->assertSame(['8 · Doklady', 'Doklady: zvolit způsob', 'neutral', true], [$documents['title'], $documents['subtitle'], $documents['tone'], $documents['open']]);
        $this->assertSame('imports.core.mode', $page['actions'][0]['id']);
        $this->assertSame(['source', 'skip'], array_column($page['actions'][0]['dialog']['fields'][0]['options'], 'value'));

        // Obnova map starší než aktivní snímek: zase se stojí před plánem.
        $this->db->updateWhere(MapStore::MAPS, ['refreshed_at' => new \DateTimeImmutable('2000-01-01 00:00:00')], '[source] = %i', $this->sourceId());
        $page = $this->build();
        $this->assertSame('Další krok: obnovit mapy', $page['notices'][0]['title']);
        $this->assertSame('imports.core.refreshMaps', $page['actions'][0]['id']);
    }

    // ── Oblasti kroku ──────────────────────────────────────────────────────

    // ── Rozsah převodu ─────────────────────────────────────────────────────

    /** Stránka zdroje s vybraným rozsahem ukazuje jen to, co se převádí (#225 D2). */
    public function testPageFollowsTheChosenScope(): void
    {
        $this->loadSnapshot();
        $this->openAreas(
            'fiscalYears', 'chartParameters', 'accounts', 'balances', 'bankAccounts', 'cashDesks', 'costCenters', 'persons', 'units',
            'itemKinds', 'vatGroups', 'items', 'placeKinds', 'places', 'docKinds', 'numberSeries', 'vatRegistrations', 'documents',
        );
        $config = $this->pageConfig();
        $plan = ConversionPlan::fromConfig($config);
        $setup = new ScopeSetup($this->db, $this->dsConfig, $this->connectors(), $this->targets(), $plan, $config);
        $setup->apply($this->sourceRow($this->code), new ScopeInput(
            ['persons', 'items'],
            ['accounts' => AreaMode::Standard, 'itemKinds' => AreaMode::Standard],
            usageYear: '2023',
        ), self::USER);

        $page = $this->build();
        // Hlavička říká, co se převádí, od kdy jsou osoby a položky používané a odkud je rozvrh.
        $this->assertStringEndsWith(
            ' · převádí se: Osoby, Položky · používané od roku 2023, s výchozím účtovým rozvrhem Shipardu',
            $page['subtitle'],
        );
        $this->assertStringNotContainsString('období', $page['subtitle']);
        $this->assertSame('Změnit výběr', PageActions::find($page['actions'], PageActions::SCOPE)['label'] ?? null);

        // Kroky jen z vynechaných oblastí chybí a čísla jdou bez mezer; za kroky je karta účtů
        // položek (Položky se převádějí bez Dokladů, #225 D9) a poslední Mimo rozsah.
        $this->assertSame(
            ['1 · Úvodní nastavení', '2 · Účetní rozvrh', '3 · Osoby', '4 · Položky', 'Doplnit účty položek', 'Mimo rozsah'],
            array_column($page['cards'], 'title'),
        );
        // Karta účtů není krok plánu: čeká na převod Položek, je tlumená a číslo nemá.
        $accounts = self::cards($page)['itemAccounts'];
        $this->assertSame(
            [true, false, [['label' => 'Čeká na: Položky', 'style' => 'neutral']]],
            [$accounts['muted'], $accounts['lazy'], $accounts['badges']],
        );
        $out = self::cards($page)[ConversionPage::CARD_OUT_OF_SCOPE];
        $this->assertSame([true, false, false], [$out['muted'], $out['open'], $out['lazy']]);
        $this->assertEmpty($out['action'] ?? null);
        $blocks = $out['content']['blocks'];
        $this->assertSame(['text', 'actions'], array_column($blocks, 'type'));
        $this->assertStringStartsWith('Nepřevádí se: Fiskální roky, ', $blocks[0]['text']);
        foreach (['Střediska', 'Místa', 'Číselné řady', 'Doklady'] as $name) {
            $this->assertStringContainsString($name, $blocks[0]['text']);
        }
        $this->assertStringNotContainsString('Osoby', $blocks[0]['text']);
        $this->assertSame(
            [PageActions::SCOPE, 'Přidat do převodu', 'record_action', ['table' => RawRegistry::SOURCES, 'recordId' => $this->sourceId()]],
            [$blocks[1]['items'][0]['id'], $blocks[1]['items'][0]['label'], $blocks[1]['items'][0]['kind'], $blocks[1]['items'][0]['target']],
        );
        $this->assertTrue($blocks[1]['items'][0]['dialog']['live'], 'tentýž průvodce');

        // V kartě kroku nejsou ani jednotlivé vynechané oblasti.
        $this->assertSame(['parameters', 'ownPerson'], array_keys($this->pageItems('setup')));
        $this->assertSame(['chartParameters', 'accounts'], array_keys($this->pageItems('chart')));
        $this->assertSame(['units', 'itemKinds', 'vatGroups', 'items'], array_keys($this->pageItems('items')));

        // Oblast mimo rozsah, kterou někdo přepnul na jiný způsob, je ve svém kroku zpět — je na ní co dělat.
        $this->setMode(self::CC, AreaMode::Manual);
        $page = $this->build();
        $this->assertSame(
            ['1 · Úvodní nastavení', '2 · Účetní rozvrh', '3 · Číselníky', '4 · Osoby', '5 · Položky', 'Doplnit účty položek', 'Mimo rozsah'],
            array_column($page['cards'], 'title'),
        );
        $this->assertSame([self::CC], array_keys($this->pageItems('codebooks')));
        $this->assertStringNotContainsString('Střediska', self::cards($page)[ConversionPage::CARD_OUT_OF_SCOPE]['content']['blocks'][0]['text']);

        // Kdo průvodce spustit nesmí, vidí v kartě jen seznam.
        $plain = self::cards($this->buildPage(admin: false))[ConversionPage::CARD_OUT_OF_SCOPE];
        $this->assertSame(['text'], array_column($plain['content']['blocks'], 'type'));
    }

    public function testCardBodyShowsTheAreasWithActionsAndPreviews(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->chooseYear('2023', '2023-01-01');
        $this->refresher()->refresh($this->code);
        $this->ensureAreas();

        $this->assertNull($this->page()->cardBody($this->context(), 'unknown'));

        $items = self::byId($this->items('setup'));
        $this->assertSame(['parameters', 'fiscalYears', 'ownPerson'], array_keys($items));

        // Nerozhodnutá oblast: Způsob je hlavní akce, název vede do detailu oblasti.
        $years = $items[self::FY];
        $this->assertSame('Fiskální roky', $years['title']);
        $this->assertEmpty($years['meta'] ?? null, 'nerozhodnutý způsob říká štítek');
        $this->assertSame([['label' => 'Nerozhodnuto', 'style' => 'concept']], $years['badges']);
        $this->assertSame(
            ['kind' => 'open_viewer', 'target' => ['viewerId' => 'imports.core.areas', 'recordId' => (int) $this->area(self::FY)['id']]],
            ['kind' => $years['link']['kind'], 'target' => $years['link']['target']],
        );
        $this->assertSame(['imports.core.mode', 'primary'], [$years['action']['id'], $years['action']['variant']]);
        $this->assertSame(['openEntries', 'openArea'], array_column($years['actions'], 'id'));
        // Náhled: úvodní věta a tabulka toho, co v cíli je.
        $this->assertSame('composite', $years['content']['type']);
        $this->assertSame(['text', 'table'], array_column($years['content']['blocks'], 'type'));
        $this->assertStringContainsString('Oblast zatím nemá způsob.', $years['content']['blocks'][0]['text']);

        // Hotová oblast: bez hlavní akce, v menu Odemknout a Reset oblasti.
        $parameters = $items[self::AREA_PARAMETERS];
        $this->assertSame([['label' => 'Hotovo', 'style' => 'done']], $parameters['badges']);
        $this->assertEmpty($parameters['action'] ?? null);
        $this->assertSame(['imports.core.unlock', 'imports.core.resetArea', 'openArea'], array_column($parameters['actions'], 'id'));
        // V menu žádná akce hlavní variantu nenese.
        $this->assertSame(['secondary', 'secondary', 'secondary'], array_column($parameters['actions'], 'variant'));
        $this->assertStringStartsWith('Ručně', $parameters['meta']);

        // Čekající krok oblasti jen ukazuje — s náhledem, bez akcí.
        $chart = self::byId($this->items('chart'));
        $this->assertSame([self::AREA_CHART_PARAMETERS, self::AC, self::AREA_BALANCES], array_keys($chart));
        foreach ($chart as $item) {
            $this->assertEmpty($item['action'] ?? null);
            $this->assertSame([], $item['actions'] ?? []);
        }
        // Účty jsou strom osnovy (D101).
        $this->assertSame(['text', 'tree'], array_column($chart[self::AC]['content']['blocks'], 'type'));

        // Oblast ze zdroje s plánem zápisů: Převést, počty a způsob v řádku pod názvem.
        $this->setMode(self::FY, AreaMode::Source);
        $years = self::byId($this->items('setup'))[self::FY];
        $this->assertSame('imports.core.convert', $years['action']['id']);
        $this->assertSame('Ze zdroje · K rozhodnutí: 0 • k zápisu: 36 • nálezy: 0', $years['meta']);
        $this->assertSame([['label' => 'K převedení', 'style' => 'edit']], $years['badges']);
        $this->assertSame(['imports.core.mode', 'imports.core.resetArea', 'openEntries', 'openArea'], array_column($years['actions'], 'id'));
        $this->assertStringContainsString('Převést založí 2', $years['content']['blocks'][0]['text']);

        // Oblast, která stojí na rozhodnutí položek: hlavní akce je ukáže.
        $this->setMode(self::FY, AreaMode::Manual);
        $this->lockArea(self::FY);
        $this->setMode(self::AC, AreaMode::Source);
        $accounts = self::byId($this->items('chart'))[self::AC];
        $this->assertSame(
            ['imports.core.approveProposed', 'Schválit návrhy (6)', 'primary'],
            [$accounts['action']['id'], $accounts['action']['label'], $accounts['action']['variant']],
        );
        // Oblast na rozhodnutí čeká — vedlejší tlačítko „i bez nich“ nemá.
        $this->assertEmpty($accounts['secondary'] ?? null);
        $this->assertSame('Ze zdroje · K rozhodnutí: 6 • k zápisu: 0 • nálezy: 0', $accounts['meta']);
        $this->assertContains('imports.core.mode', array_column($accounts['actions'], 'id'));
        // Položky jdou dál otevřít z menu; hlavní akce se v něm neopakuje.
        $this->assertContains('decideEntries', array_column($accounts['actions'], 'id'));
        $this->assertNotContains('imports.core.approveProposed', array_column($accounts['actions'], 'id'));
    }

    // ── Hotové oblasti k převedení (D72) ───────────────────────────────────

    public function testDoneAreasToConvertAreAdvised(): void
    {
        $this->loadSnapshot();
        $this->chooseYear('2023', '2023-01-01');
        $this->refresher()->refresh($this->code);
        $this->ensureAreas();
        $this->setMode(self::FY, AreaMode::Manual);
        $this->lockArea(self::FY);
        $this->setMode(self::AC, AreaMode::Source);
        $this->updateEntries(self::AC, ['state' => 'approved']);
        $this->lockArea(self::AC);

        // Jedna taková oblast: Převést u ní — Další krok to říká sám, druhá hláška není.
        $page = $this->build();
        $this->assertSame('Další krok: Účetní rozvrh — Účty: Převést', $page['notices'][0]['title']);
        $this->assertStringContainsString('Oblast je označená jako hotová, ale její záznamy neodpovídají rozhodnutím.', $page['notices'][0]['text']);
        $this->assertCount(1, $page['notices']);
        $this->assertSame(['imports.core.convert', 'Účty: Převést'], [$page['actions'][0]['id'], $page['actions'][0]['label']]);
        $chart = self::cards($page)['chart'];
        $this->assertSame([['label' => 'Hotovo, k převedení', 'style' => 'warning']], $chart['badges']);
        $this->assertSame([['label' => 'Hotovo, k převedení', 'style' => 'warning']], self::byId($this->items('chart'))[self::AC]['badges']);

        // Víc takových oblastí — i v kroku, který na převod předchozího čeká: Převést vše.
        $this->setMode(self::BA, AreaMode::Source);
        $this->updateEntries(self::BA, ['state' => 'approved', 'action' => 'create', 'proposed_by' => 'user']);
        $this->lockArea(self::BA);
        $page = $this->build();
        $this->assertSame(['info', 'Další krok: Převést vše (oblastí: 2)'], [$page['notices'][0]['tone'], $page['notices'][0]['title']]);
        $this->assertCount(1, $page['notices']);
        $this->assertSame(['imports.core.convertAll', 'primary'], [$page['actions'][0]['id'], $page['actions'][0]['variant']]);

        // Mapy mezitím zastaraly: nejdřív Obnovit mapy — co je k převedení, se bez nich neví.
        $this->db->updateWhere(MapStore::MAPS, ['refreshed_at' => new \DateTimeImmutable('2000-01-01 00:00:00')], '[source] = %i', $this->sourceId());
        $page = $this->build();
        $this->assertSame('Další krok: obnovit mapy', $page['notices'][0]['title']);
        $this->assertCount(1, $page['notices']);
    }

    // ── Úlohy ──────────────────────────────────────────────────────────────

    public function testRunningJobRefreshesThePageAndItsFailureIsTheNextStep(): void
    {
        $this->loadSnapshot();
        $this->chooseYear('2024', '2024-01-01');
        $jobs = $this->jobLog();

        $this->assertEmpty($this->build($jobs)['refreshSeconds'] ?? null);

        // Běžící úloha: stránka se obnovuje sama, karty neradí.
        $running = $jobs->start(Job::KIND_FETCH, $this->sourceId(), Job::MODE_SNAPSHOT, Job::ORIGIN_CLI, osUser: 'jana', taken: true);
        $page = $this->build($jobs);
        $this->assertSame(ConversionPage::REFRESH_SECONDS, $page['refreshSeconds']);
        $this->assertSame(['info', 'Běží úloha: Načtení snímku'], [$page['notices'][0]['tone'], $page['notices'][0]['title']]);
        $this->assertStringContainsString('(fáze: spouští se)', $page['notices'][0]['text']);
        $this->assertSame('openSource', $page['actions'][0]['id'], 'běžící úloha hlavní akci nemá');
        foreach ($page['cards'] as $card) {
            $this->assertEmpty($card['action'] ?? null);
        }
        $jobs->phase($running->id, Job::PHASE_PACKAGE);
        $this->assertStringContainsString('(fáze: balení a stahování balíku)', $this->build($jobs)['notices'][0]['text']);

        // Selhané načtení: varování s hláškou úlohy; zdroj není napojený, akci načtení tedy stránka nenabízí.
        $jobs->finish($running->id, Job::STATE_FAILED, message: "The transport cannot run:\n- the source is not allowed", outputTail: 'tail');
        $page = $this->build($jobs);
        $this->assertEmpty($page['refreshSeconds'] ?? null);
        $this->assertSame(['warning', 'Další krok: načíst snímek znovu'], [$page['notices'][0]['tone'], $page['notices'][0]['title']]);
        $this->assertSame(
            'Poslední načtení snímku selhalo: The transport cannot run: - the source is not allowed Spusť znovu akci Načíst nový snímek.',
            $page['notices'][0]['text'],
        );
        $this->assertNotContains('imports.core.fetchSnapshot', self::actionIds($page));

        // Nedokončená přestavba má přednost; přerušená úloha je totéž co selhaná.
        $restart = $jobs->start(Job::KIND_REBUILD, $this->sourceId(), Job::MODE_ALL, Job::ORIGIN_CLI, osUser: 'jana', taken: true);
        $page = $this->build($jobs);
        $this->assertSame('Běží úloha: Přestavba z rozhodnutí', $page['notices'][0]['title']);
        $page = $this->build($this->jobLog('+1 hour'));
        $this->assertSame(['warning', 'Další krok: spustit Přestavět z rozhodnutí ještě jednou'], [$page['notices'][0]['tone'], $page['notices'][0]['title']]);
        $this->assertEmpty($page['refreshSeconds'] ?? null);
        $jobs->finish($restart->id, Job::STATE_DONE, message: 'done');
    }

    // ── Sdílený stav plánu ─────────────────────────────────────────────────

    public function testActionsAskedByThePageReadItsPlanStatus(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->chooseYear('2023', '2023-01-01');
        $this->refresher()->refresh($this->code);
        $this->ensureAreas();
        $this->setMode(self::FY, AreaMode::Source);

        $source = $this->sourceRow($this->code);
        $areaId = (int) $this->area(self::FY)['id'];
        // Nový registr akcí na každé čtení — jako v požadavku.
        $ask = fn (): array => array_column(
            $this->context()->recordActions(AreaStore::TABLE, (array) $this->area(self::FY), $areaId),
            'id',
        );
        $share = fn (PlanStatus $status, array $source): array => PlanShare::during($this->db, $source, $status, $this->tables, $ask);

        // Sdílený stav dává tytéž akce jako stav, který si akce načtou samy.
        $own = $ask();
        $this->assertContains('imports.core.convert', $own);
        $converting = $this->planStatus($source);
        $this->assertSame($own, $share($converting, $source));

        // Akce čtou stav, který jim čtení dalo — ne evidenci: po změně způsobu
        // Převést nabízí jen čtení se starým stavem.
        $this->setMode(self::FY, AreaMode::Manual);
        $this->assertNotContains('imports.core.convert', $ask());
        $this->assertContains('imports.core.convert', $share($converting, $source));
        // Jiný zdroj převodu sdílený stav nedostane a po čtení sdílení končí.
        $this->assertNotContains('imports.core.convert', $share($converting, ['id' => 0] + $source));
        $this->assertNotContains('imports.core.convert', $ask());

        // Stránka sdílí svůj stav: tělo karty nabízí totéž, co akce samy.
        $item = self::byId($this->items('setup'))[self::FY];
        $offered = array_values(array_filter(
            [$item['action']['id'] ?? null, ...array_column($item['actions'] ?? [], 'id')],
            static fn (?string $id): bool => $id !== null && str_starts_with($id, 'imports.core.'),
        ));
        $own = $ask();
        sort($offered);
        sort($own);
        $this->assertSame($own, $offered);
    }

    /** @param array<string, mixed> $source */
    private function planStatus(array $source): PlanStatus
    {
        $config = $this->pageConfig();
        $connectors = ImportConnectors::fromConfig($config);
        return PlanStatus::load(
            $this->db,
            ConversionPlan::forDataSource($config, $this->dsConfig),
            $connectors,
            new AreaDiffReader($this->db, $this->tables, $config),
            $source,
            ConversionStatus::load($this->db, $connectors, $source, ConversionPlan::forDataSource($config, $this->dsConfig)),
            new SettingsDiffReader($this->db, $this->dsConfig, $connectors, $config),
            new StandardReader($this->db, $this->dsConfig, null),
        );
    }

    // ── Co převod blokuje ──────────────────────────────────────────────────

    public function testBlockingStepsComeFirst(): void
    {
        $this->loadSnapshot();
        $snapshotId = (int) $this->activeSnapshot($this->code)['id'];

        // Druh zdroje bez konektoru ve zdroji dat.
        $page = $this->build(connectors: new ImportConnectors());
        $this->assertSame(['warning', 'Další krok: zapnout konektor'], [$page['notices'][0]['tone'], $page['notices'][0]['title']]);
        $this->assertStringContainsString('testSystem', $page['notices'][0]['text']);
        $this->assertCount(8, $page['cards']);

        // Bez aktivního snímku a bez napojení: snímek načte jen správce serveru.
        $this->db->updateWhere(RawRegistry::SNAPSHOTS, ['state' => 'dropped'], '[id] = %i', $snapshotId);
        try {
            $page = $this->build();
            $this->assertSame(['warning', 'Další krok: načíst snímek'], [$page['notices'][0]['tone'], $page['notices'][0]['title']]);
            $this->assertStringContainsString('shpd-ds raw-source set', $page['notices'][0]['text']);
            $this->assertSame($this->code->code(), $page['subtitle'], 'bez snímku jen kód zdroje');
            $this->assertSame('openSource', $page['actions'][0]['id']);
            // Karty drží i bez snímku — a jejich těla také.
            $this->assertCount(8, $page['cards']);
            $this->assertNotSame([], $this->items('setup'));
        } finally {
            $this->db->updateWhere(RawRegistry::SNAPSHOTS, ['state' => 'active'], '[id] = %i', $snapshotId);
        }
    }
}
