<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Facility\Buildings\Import;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Core\Exchange\Records\RecordFormat;
use Shipard\Module\Facility\Buildings\ContractDocument;
use Shipard\Module\Facility\Buildings\ContractKindDocument;
use Shipard\Module\Facility\Buildings\Import\ContractImportApplier;
use Shipard\Module\Facility\Buildings\Import\ContractRecordFormat;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\ConversionPlanRules;
use Shipard\Module\Imports\Core\Areas\PlanStep;
use Shipard\Module\Imports\Core\Areas\Records\RecordFormats;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeResolver;

/**
 * Krok Smlouvy v plánu převodu a formát záznamů smlouvy (#185 D125, D126,
 * D128): deklarace doplňku projde kompilací konfigurace tak, jak ji uvidí
 * zdroj dat, a složený plán — kroky převodníku + krok doplňku — projde
 * všemi pravidly plánu. Bez doplňku krok v plánu není.
 *
 * Doplněk převodník nejmenuje a naopak; oba spojuje až tento test.
 */
class BuildingsImportPlanTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../../../..';
    private const MODULES = self::ROOT . '/modules';
    private const MODULE = self::MODULES . '/facility/buildings';

    /** @var array<int, ConfigRuntime> konfigurace zdroje dat bez doplňku (0) a s ním (1) */
    private static array $configs = [];

    /**
     * Zkompilovaná konfigurace zdroje dat s převodníkem tak, jak ji uvidí
     * zdroj dat — moduly s tranzitivními závislostmi; `$withAddon` = i se
     * zapnutým doplňkem Budovy.
     */
    private static function config(bool $withAddon): ConfigRuntime
    {
        if (isset(self::$configs[(int) $withAddon])) {
            return self::$configs[(int) $withAddon];
        }
        $tmp = sys_get_temp_dir() . '/shpd_bld_plan_' . uniqid();
        mkdir($tmp . '/config/configuration', 0755, true);
        try {
            $resolver = new ModulePathResolver([self::MODULES]);
            $errors = [];
            $modules = ModuleResolver::resolve(
                ModuleLoader::loadAllModules($resolver),
                ['install.base', 'imports.core', ...($withAddon ? ['facility.buildings'] : [])],
                $errors,
            );
            self::assertSame([], $errors);
            ConfigCompiler::compile($modules, $resolver, ['cs'], $tmp . '/config/configuration');
            return self::$configs[(int) $withAddon] = ConfigRuntime::load($tmp, 'cs');
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }

    /** @return array<string, TableDefinition> všechny tabulky stromu modulů */
    private static function tables(): array
    {
        $tables = [];
        foreach (glob(self::MODULES . '/*/*/tables/*.jsonc') ?: [] as $path) {
            $tables[basename($path, '.jsonc')] = TableDefinition::fromArray(JsoncParser::parseFile($path));
        }
        return $tables;
    }

    /** @return list<string> tabulky s registrovanou Document třídou */
    private static function documentTables(): array
    {
        $tables = [];
        foreach (ModuleLoader::loadAllModules(new ModulePathResolver([self::MODULES])) as $module) {
            foreach ($module->documentClasses as $registration) {
                $tables[] = (string) ($registration['table'] ?? '');
            }
        }
        return array_values(array_unique($tables));
    }

    public function testRecordFormatIsDeclaredUnderTheIdOfTheExchangeFormat(): void
    {
        $module = ModuleDefinition::fromArray(JsoncParser::parseFile(self::MODULE . '/module.jsonc'));

        $this->assertSame(
            [['id' => 'shpd.buildings.contract.v1', 'class' => ContractRecordFormat::class]],
            $module->importRecordFormats,
        );
        $this->assertSame('shpd.buildings.contract.v1', ContractRecordFormat::FORMAT);
        $this->assertTrue(is_subclass_of(ContractRecordFormat::class, RecordFormat::class));
        $this->assertFileExists(ContractImportApplier::schemasDir() . '/' . ContractRecordFormat::FORMAT . '.json');
        $this->assertSame(
            ['class' => ContractRecordFormat::class],
            self::config(true)->cfgItem(RecordFormats::CFG_ITEM)[ContractRecordFormat::FORMAT] ?? null,
        );
        // Rozhraní formátu, schémata a gateway bez transakce jsou z core.exchange.
        $this->assertContains('core.exchange', $module->dependencies);
    }

    public function testStepOfTheAddonJoinsThePlanOfTheConverterAndFollowsItsRules(): void
    {
        $config = self::config(true);
        $plan = ConversionPlan::fromConfig($config);

        $this->assertSame(
            [],
            ConversionPlanRules::violations($plan, self::tables(), self::documentTables(), RecordFormats::fromConfig($config)),
        );

        // Krok je poslední (order 80), nese modul a přeložený název.
        $ids = array_map(static fn (PlanStep $s): string => $s->id, $plan->steps());
        $this->assertSame('contracts', $ids[count($ids) - 1]);
        $this->assertSame('documents', $ids[count($ids) - 2]);
        $step = $plan->step('contracts');
        $this->assertSame('facility.buildings', $step?->module);
        $this->assertSame('Smlouvy', $step?->name);
        $this->assertSame(['docsPrep', 'items', 'places'], $step?->requires);
        $this->assertNotContains('documents', $step?->requires ?? [], 'na Doklady krok nečeká');

        // Druhy: volitelná oblast s tabulkou, klíčem je kód druhu.
        $kinds = $plan->area('contractKinds');
        $this->assertSame('contracts', $kinds?->step);
        $this->assertSame('Druhy smluv', $kinds?->name);
        $this->assertSame(ContractKindDocument::TABLE, $kinds?->table);
        $this->assertTrue($kinds?->optional);
        $this->assertFalse($kinds?->isRecords());
        $this->assertSame(['numberSeries', 'bankAccounts', 'places'], $kinds?->references);
        $this->assertSame('number_code', self::tables()[ContractKindDocument::TABLE]->exchangeKey);

        // Smlouvy: oblast záznamů s formátem doplňku; smlouva nepřeváděného
        // druhu se přeskočí.
        $contracts = $plan->area('contracts');
        $this->assertTrue($contracts?->isRecords());
        $this->assertSame(ContractRecordFormat::FORMAT, $contracts?->format);
        $this->assertSame(ContractDocument::TABLE, $contracts?->table);
        $this->assertSame(
            // `units` — jednotka řádku předpisu z mapy jednotek (#185 D139).
            ['persons', 'items', 'units', 'places', 'costCenters', 'bankAccounts', 'numberSeries', 'contractKinds'],
            $contracts?->references,
        );
        $this->assertSame(['contractKinds'], $contracts?->skipWhenNotConverted);
        $this->assertSame('facility.buildings.contracts', $contracts?->preview?->viewer);
    }

    /**
     * Smlouvy jsou volba rozsahu převodu (#225 D2): přivedou své druhy
     * a místa (`with`), osoby, položky s jejich podklady, řady a vlastní
     * účty — fiskální roky, saldokonta ani registrace DPH ne.
     */
    public function testContractsAreAChoiceOfTheConversionScope(): void
    {
        $plan = ConversionPlan::fromConfig(self::config(true));

        $scope = $plan->area('contracts')?->scope;
        $this->assertTrue($scope?->choice);
        $this->assertSame(['contractKinds', 'places'], $scope?->with);

        $resolved = ScopeResolver::resolve($plan, ['contracts']);
        $expected = [
            'parameters', 'ownPerson',
            'chartParameters', 'accounts', 'bankAccounts',
            'persons',
            'units', 'itemKinds', 'vatGroups', 'items',
            'placeKinds', 'places',
            'numberSeries',
            'contractKinds', 'contracts',
        ];
        $this->assertSame($expected, $resolved->inScope());
        // Osoby, Položky a Místa jdou se Smlouvami, ať je uživatel vybral, nebo ne.
        $this->assertSame(['persons', 'items', 'places'], $resolved->forced());
        // Důvod je volba, ne mezilehlá oblast: vlastní účty potřebují Smlouvy, ne jejich druhy.
        $this->assertSame(['contracts'], $resolved->area('bankAccounts')?->reasons);
        $this->assertSame(['contracts'], $resolved->area('placeKinds')?->reasons);
        foreach (['fiscalYears', 'balances', 'vatRegistrations', 'documents', 'costCenters', 'cashDesks', 'docKinds'] as $id) {
            $this->assertFalse($resolved->includes($id), $id);
        }

        // S Doklady zůstávají mimo jen jejich doplňky.
        $both = ScopeResolver::resolve($plan, ['documents', 'contracts']);
        $this->assertSame(['cashDesks', 'costCenters', 'docKinds'], $both->outOfScope());
        $this->assertSame(['documents', 'contracts'], $both->area('persons')?->reasons);

        // Druhy smluv a Místa drží Smlouvy přes `with` (druhy i přes
        // `skipWhenNotConverted`); odkaz druhu na volitelná Místa je nedrží.
        // Smlouvy nikdo nepotřebuje.
        $this->assertSame(['contracts'], ScopeResolver::neededBy($plan, 'contractKinds', []));
        $this->assertSame(['contracts'], ScopeResolver::neededBy($plan, 'places', []));
        $this->assertSame([], ScopeResolver::neededBy($plan, 'contracts', []));

        // Bez doplňku volba v plánu není.
        try {
            ScopeResolver::resolve(ConversionPlan::fromConfig(self::config(false)), ['contracts']);
            $this->fail('contracts are not in the plan without the addon');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString("'contracts'", $e->getMessage());
        }
    }

    public function testWithoutTheAddonThePlanHasNoContractsStep(): void
    {
        $config = self::config(false);
        $plan = ConversionPlan::fromConfig($config);

        $this->assertNull($plan->step('contracts'));
        $this->assertNull($plan->area('contractKinds'));
        $this->assertNull($plan->area('contracts'));
        $this->assertFalse(RecordFormats::fromConfig($config)?->has(ContractRecordFormat::FORMAT));
    }

    public function testFinishDropsPlacesThatAreNotConverted(): void
    {
        // `finish()` nečte zdroj dat — instance bez zapojení stačí.
        $format = new \ReflectionClass(ContractRecordFormat::class)->newInstanceWithoutConstructor();

        $payload = ['format' => ContractRecordFormat::FORMAT, 'contract' => ['title' => 'A'], 'places' => [12, null, 15, null], 'rows' => []];
        [$finished, $notes] = $format->finish($payload);

        $this->assertSame([12, 15], $finished['places']);
        $this->assertSame($payload['contract'], $finished['contract']);
        $this->assertSame(
            [['places.notConverted', 'places.1'], ['places.notConverted', 'places.3']],
            array_map(static fn (array $n): array => [$n['code'], $n['path']], $notes),
        );
        $this->assertNotSame('', $notes[0]['message']);

        // Bez vypuštěného místa se pokyn nemění.
        $payload['places'] = [12, 15];
        $this->assertSame([$payload, []], $format->finish($payload));
        unset($payload['places']);
        $this->assertSame([$payload, []], $format->finish($payload));
    }

    public function testLabelOfAnExistingContract(): void
    {
        $this->assertSame('KA-2025-0001 — Pronájem', ContractRecordFormat::label('KA-2025-0001', 'Pronájem'));
        $this->assertSame('Pronájem', ContractRecordFormat::label(null, 'Pronájem'), 'koncept číslo nemá');
        $this->assertSame('KA-2025-0001', ContractRecordFormat::label('KA-2025-0001', ''));
    }
}
