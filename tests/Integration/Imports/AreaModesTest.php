<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Imports;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\AreasProvisioner;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Maps\MapStore;

/**
 * Evidence oblastí převodu a způsoby plnění (#185 D67, task U3): pravidla
 * způsobů nad plánem doplňku a konektorem testu, politika mapy podle
 * způsobu „nepřevádí se“ a řádky evidence z provisioneru.
 */
class AreaModesTest extends ImportMapsTestCase
{
    private const CC = 'costCenters';
    private const BA = 'bankAccounts';
    private const USER = 7;

    private const PROPOSED = [
        'A' => 'proposed/map/@A/sameCode',
        'B' => 'proposed/create/-/create',
        'C' => 'proposed/create/-/create',
        'D' => 'proposed/skip/-/unused',
    ];

    private function prepare(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();
        $this->refresher()->refresh($this->code);
    }

    private function refuse(string $areaId, AreaMode $mode): string
    {
        try {
            $this->areaModes()->change($areaId, $mode, self::USER);
        } catch (AreaRuleException $e) {
            return $e->rule;
        }
        $this->fail("Způsob {$mode->value} oblasti {$areaId} měl být odmítnut.");
    }

    public function testSkipSwitchesTheMapPolicyAndTheProposals(): void
    {
        $this->prepare();
        $this->assertSame(self::PROPOSED, $this->decisions(self::CC));

        // „Nepřevádí se“: politika mapy `skip`, mapa obnovená bez návrhů.
        $change = $this->areaModes()->change(self::CC, AreaMode::Skip, self::USER);
        $this->assertSame([AreaMode::Undecided, AreaMode::Skip], [$change->from, $change->to]);
        $this->assertSame([$this->code->code() . ':' . self::CC], $change->refreshedMaps);
        $this->assertSame('skip', (string) $this->map(self::CC)['policy']);
        $this->assertSame(array_fill_keys(['A', 'B', 'C', 'D'], 'unmapped/-/-/-'), $this->decisions(self::CC));
        // Ostatních map se změna netýká.
        $this->assertSame('block', (string) $this->map(self::BA)['policy']);

        $row = $this->area(self::CC);
        $this->assertSame(['skip', self::USER, 0], [(string) $row['mode'], (int) $row['mode_by'], (int) $row['locked']]);
        $this->assertNotNull($row['mode_at']);

        // Zpět na „ze zdroje“: výchozí politika konektoru a návrhy.
        $change = $this->areaModes()->change(self::CC, AreaMode::Source, self::USER);
        $this->assertSame([AreaMode::Skip, AreaMode::Source], [$change->from, $change->to]);
        $this->assertSame('block', (string) $this->map(self::CC)['policy']);
        $this->assertSame(self::PROPOSED, $this->decisions(self::CC));

        // Jinou politiku, kterou mapě dal člověk, mění jen „nepřevádí se“.
        $this->db->updateWhere(MapStore::MAPS, ['policy' => 'same'], '[id] = %i', (int) $this->map(self::CC)['id']);
        $change = $this->areaModes()->change(self::CC, AreaMode::Manual, self::USER);
        // „Ručně“ cíl z mapy nestaví — mapa se obnoví bez návrhů „založit“ (D86).
        $this->assertSame([$this->code->code() . ':' . self::CC], $change->refreshedMaps);
        $this->assertNotContains('proposed/create/-/create', $this->decisions(self::CC));
        $this->assertSame('same', (string) $this->map(self::CC)['policy']);
        $this->areaModes()->change(self::CC, AreaMode::Skip, self::USER);
        $this->assertSame('skip', (string) $this->map(self::CC)['policy']);
    }

    public function testMapRegisteredAfterTheModeGetsThePolicy(): void
    {
        $this->targetCostCenter('A');
        $this->loadSnapshot();

        // Způsob zvolený dřív, než obnova založila řádek mapy.
        $change = $this->areaModes()->change(self::CC, AreaMode::Skip, self::USER);
        $this->assertSame([], $change->refreshedMaps);

        $this->refresher()->refresh($this->code);
        $this->assertSame('skip', (string) $this->map(self::CC)['policy']);
        $this->assertSame(array_fill_keys(['A', 'B', 'C', 'D'], 'unmapped/-/-/-'), $this->decisions(self::CC));
        $this->assertSame('block', (string) $this->map(self::BA)['policy']);
    }

    public function testRulesOfTheModes(): void
    {
        $this->prepare();
        $modes = $this->areaModes();

        // Oblast, kterou konektor neumí (bez mapy), jde jen ručně.
        $withoutYears = $this->areaModes($this->connectorsWithoutYears());
        $this->assertSame([AreaMode::Manual], $withoutYears->available('fiscalYears'));
        $this->assertSame([AreaMode::Source, AreaMode::Manual], $modes->available('fiscalYears'));
        $this->assertSame([AreaMode::Source, AreaMode::Standard, AreaMode::Manual], $modes->available('accounts'));
        $this->assertSame([AreaMode::Source, AreaMode::Manual, AreaMode::Skip], $modes->available(self::CC));
        $this->assertSame([], $modes->available('unknownArea'));

        try {
            $withoutYears->change('fiscalYears', AreaMode::Source, self::USER);
            $this->fail('Způsob source oblasti bez mapy měl být odmítnut.');
        } catch (AreaRuleException $e) {
            $this->assertSame(AreaRuleException::NO_MAP, $e->rule);
        }
        // Účty potřebují převáděné oblasti (nerozhodnutá se počítá) — vynechat nejdou (#225 D2)…
        $this->assertSame(AreaRuleException::NEEDED_BY, $this->refuse('accounts', AreaMode::Skip));
        try {
            $modes->change('accounts', AreaMode::Skip, self::USER);
            $this->fail('Účty potřebné převáděnými oblastmi neměly jít vynechat.');
        } catch (AreaRuleException $e) {
            // Názvy oblastí jsou z plánu služby — test ho čte bez konfigurace, tedy anglicky.
            $this->assertSame('Bank accounts, Cash desks, Item kinds, Items, Document kinds, Documents', $e->params['areas'] ?? null);
            $this->assertSame(
                'Oblast Účty z převodu vynechat nejde — potřebují ji převáděné oblasti: ' . $e->params['areas'] . '.',
                AreaRuleTexts::ofException(ConfigRuntime::load($this->realDsPath, 'cs'), $e, 'Účty'),
            );
        }
        // …a oblast, která je v rozsahu vždy, nejde vynechat nikdy.
        $this->openAreas(self::AREA_OWN_PERSON);
        $this->assertSame(AreaRuleException::NOT_OPTIONAL, $this->refuse(self::AREA_OWN_PERSON, AreaMode::Skip));
        $this->assertNotContains(AreaMode::Skip, $modes->available(self::AREA_OWN_PERSON));
        (new AreaStore($this->db))->setMode(self::AREA_OWN_PERSON, AreaMode::Manual, null);
        (new AreaStore($this->db))->setLocked(self::AREA_OWN_PERSON, true, null);
        $this->assertSame(AreaRuleException::UNKNOWN_AREA, $this->refuse('unknownArea', AreaMode::Manual));
        // Odmítnutá změna řádek nezakládá.
        $this->assertNull($this->area('accounts'));

        $modes->change('fiscalYears', AreaMode::Manual, self::USER);
        $modes->change('accounts', AreaMode::Source, null);
        $this->assertSame('manual', (string) $this->area('fiscalYears')['mode']);
        $this->assertSame(['source', null], [(string) $this->area('accounts')['mode'], $this->area('accounts')['mode_by']]);

        // Zamčená oblast způsob nemění.
        $store = new AreaStore($this->db);
        $store->setLocked('accounts', true, self::USER);
        $this->assertSame([], $modes->available('accounts'));
        $this->assertSame(AreaRuleException::LOCKED, $this->refuse('accounts', AreaMode::Manual));
        $row = $this->area('accounts');
        $this->assertSame(['source', 1, self::USER], [(string) $row['mode'], (int) $row['locked'], (int) $row['locked_by']]);
        $this->assertNotNull($row['locked_at']);
        $store->setLocked('accounts', false, self::USER);
        $this->assertSame([0, null, null], [(int) $this->area('accounts')['locked'], $this->area('accounts')['locked_by'], $this->area('accounts')['locked_at']]);

        // Zamčený zdroj převodu mapu nedává.
        $this->registry->lockSource((int) $this->sourceRow($this->code)['id'], 'test');
        $this->assertSame(AreaRuleException::NO_MAP, $this->refuse(self::BA, AreaMode::Source));
    }

    public function testProvisionerAddsTheMissingAreas(): void
    {
        $context = new ModuleProvisionContext($this->db, $this->dsConfig, null);
        $areas = count(ConversionPlan::forDataSource(null, $this->dsConfig)->areas());
        $this->assertGreaterThan(0, $areas);

        // Řádek má šestnáct oblastí: Parametry, vlastní firma, registrace DPH, Parametry osnovy,
        // Saldokonta, Osoby, čtyři oblasti kroku Položky, dvě kroku Místa, Druhy dokladů, Číselné řady
        // a Pokladny (základ testu) a účty.
        $this->areaModes()->change('accounts', AreaMode::Manual, self::USER);
        $this->assertSame(
            ['conversion areas' => ['created' => $areas - 16, 'existing' => 16]],
            (new AreasProvisioner())->provision($context),
        );
        $this->assertSame(
            ['conversion areas' => ['created' => 0, 'existing' => $areas]],
            (new AreasProvisioner())->provision($context),
        );
        // Rozhodnutá oblast zůstává, ostatní začínají nerozhodnuté.
        $this->assertSame('manual', (string) $this->area('accounts')['mode']);
        $this->assertSame('undecided', (string) $this->area(self::CC)['mode']);
        $this->assertNull($this->area(self::CC)['converted_at']);
    }
}
