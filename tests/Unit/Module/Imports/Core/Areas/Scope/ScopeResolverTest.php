<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas\Scope;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeResolver;

/**
 * Výpočet rozsahu převodu (#225 D2, task U2) nad skutečným plánem
 * převodníku: co s sebou volba přivede, proč a které volby jdou s jinou.
 * Krok doplňku (Smlouvy) zkouší test doplňku.
 */
class ScopeResolverTest extends TestCase
{
    /** V rozsahu vždy. */
    private const ALWAYS = ['parameters', 'ownPerson'];
    /** Položky a jejich podklady. */
    private const ITEMS = ['chartParameters', 'accounts', 'units', 'itemKinds', 'vatGroups', 'items'];

    private static function plan(): ConversionPlan
    {
        return ConversionPlan::fromConfig(null);
    }

    /** @return list<string> id oblastí plánu v jeho pořadí */
    private static function all(): array
    {
        return array_map(static fn (PlanArea $area): string => $area->id, self::plan()->areas());
    }

    /**
     * @param list<string> $ids
     * @return list<string> tytéž oblasti v pořadí plánu
     */
    private static function ordered(array $ids): array
    {
        return array_values(array_filter(self::all(), static fn (string $id): bool => in_array($id, $ids, true)));
    }

    public function testWithoutAChoiceOnlyTheAreasAlwaysInTheScopeAreConverted(): void
    {
        $scope = ScopeResolver::resolve(self::plan(), []);

        $this->assertSame(self::ALWAYS, $scope->inScope());
        $this->assertSame([], $scope->choices);
        $this->assertSame([], $scope->forced());
        foreach (self::ALWAYS as $id) {
            $area = $scope->area($id);
            $this->assertNotNull($area);
            $this->assertTrue($area->always, $id);
            $this->assertSame([], $area->reasons, $id);
            $this->assertFalse($area->chosen, $id);
        }
        // Každá oblast plánu má ve výsledku řádek.
        $this->assertSame(self::all(), array_map(static fn ($area): string => $area->id, $scope->areas()));
        $this->assertSame(array_values(array_diff(self::all(), self::ALWAYS)), $scope->outOfScope());
    }

    public function testPersonsBringNothingElse(): void
    {
        $scope = ScopeResolver::resolve(self::plan(), ['persons']);

        $this->assertSame(self::ordered([...self::ALWAYS, 'persons']), $scope->inScope());
        $this->assertSame(['persons'], $scope->area('persons')?->reasons);
        $this->assertTrue($scope->area('persons')?->chosen);
        $this->assertFalse($scope->area('persons')?->forced);
        $this->assertFalse($scope->includes('accounts'));
        $this->assertFalse($scope->includes('nonsense'));
    }

    public function testItemsBringTheirUnderlays(): void
    {
        $scope = ScopeResolver::resolve(self::plan(), ['items']);

        $this->assertSame(self::ordered([...self::ALWAYS, ...self::ITEMS]), $scope->inScope());
        // Parametry osnovy jdou s Účty (`with`), i když na ně nic neodkazuje.
        $this->assertSame(['items'], $scope->area('chartParameters')?->reasons);
        $this->assertSame(['items'], $scope->area('accounts')?->reasons);
        // Saldokonta ani fiskální roky bez Dokladů ne.
        $this->assertFalse($scope->includes('balances'));
        $this->assertFalse($scope->includes('fiscalYears'));
        $this->assertFalse($scope->includes('persons'));
    }

    public function testPlacesBringTheirKinds(): void
    {
        $scope = ScopeResolver::resolve(self::plan(), ['places']);

        $this->assertSame(self::ordered([...self::ALWAYS, 'placeKinds', 'places']), $scope->inScope());
    }

    public function testDocumentsBringEverythingButPlacesAndExtras(): void
    {
        $scope = ScopeResolver::resolve(self::plan(), ['documents']);

        $left = ['placeKinds', 'places', 'cashDesks', 'costCenters', 'docKinds'];
        $this->assertSame(self::ordered($left), $scope->outOfScope());
        $this->assertSame(array_values(array_diff(self::all(), $left)), $scope->inScope());
        // Osoby a Položky jdou s Doklady, ať je uživatel vybral, nebo ne.
        $this->assertSame(['persons', 'items'], $scope->forced());
        $this->assertFalse($scope->area('persons')?->chosen);
        $this->assertSame(['documents'], $scope->area('persons')?->reasons);
        // Důvod je volba, ne mezilehlá oblast: účty potřebují Doklady, ne Položky.
        $this->assertSame(['documents'], $scope->area('accounts')?->reasons);
        $this->assertSame(['documents'], $scope->area('bankAccounts')?->reasons);
        // `with`: fiskální roky a saldokonta, na které doklad neodkazuje.
        $this->assertTrue($scope->includes('fiscalYears'));
        $this->assertTrue($scope->includes('balances'));
        // Oblast, která je v rozsahu vždy, důvod mít smí.
        $this->assertSame(['documents'], $scope->area('ownPerson')?->reasons);
        $this->assertTrue($scope->area('ownPerson')?->always);
    }

    public function testReasonsNameEveryChoiceInTheOrderOfThePlan(): void
    {
        $scope = ScopeResolver::resolve(self::plan(), ['documents', 'items', 'persons']);

        $this->assertSame(['persons', 'items', 'documents'], $scope->choices);
        $this->assertSame(['items', 'documents'], $scope->area('accounts')?->reasons);
        $this->assertSame(['persons', 'documents'], $scope->area('persons')?->reasons);
        // Vybraná volba, kterou potřebuje jiná volba, je vynucená také.
        $this->assertTrue($scope->area('persons')?->chosen);
        $this->assertTrue($scope->area('persons')?->forced);
        $this->assertFalse($scope->area('documents')?->forced);
    }

    public function testExtraComesOnlyWithItsChoice(): void
    {
        $scope = ScopeResolver::resolve(self::plan(), ['documents', 'costCenters', 'docKinds']);

        $this->assertTrue($scope->includes('costCenters'));
        $this->assertTrue($scope->area('costCenters')?->chosen);
        $this->assertSame(['costCenters'], $scope->area('costCenters')?->reasons);
        $this->assertFalse($scope->area('costCenters')?->forced);
        $this->assertFalse($scope->includes('cashDesks'));
        // Doplněk má vlastní důvod — účty potřebují i Druhy dokladů.
        $this->assertSame(['docKinds', 'documents'], $scope->area('accounts')?->reasons);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'costCenters'");
        ScopeResolver::resolve(self::plan(), ['persons', 'costCenters']);
    }

    public function testOnlyChoicesAndExtrasOfThePlanMayBeChosen(): void
    {
        foreach (['nonsense', 'accounts', 'parameters', 'fiscalYears'] as $id) {
            try {
                ScopeResolver::resolve(self::plan(), [$id]);
                $this->fail("{$id} is not a choice");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("'{$id}'", $e->getMessage());
            }
        }
    }

    /** Jedno pravidlo potřeby: `with`, nevolitelné odkazy a `skipWhenNotConverted`. */
    public function testAreaNeedsItsWithAndTheReferencesThatCannotStayEmpty(): void
    {
        $plan = ConversionPlan::fromArray(['steps' => [
            ['id' => 'first', 'order' => 10, 'areas' => [
                ['id' => 'settings', 'kind' => 'settings', 'parameters' => ['economy.homeCurrency']],
                ['id' => 'base', 'table' => 't_base', 'scope' => ['with' => ['settings']]],
                ['id' => 'loose', 'table' => 't_loose', 'optional' => true],
                ['id' => 'series', 'table' => 't_series', 'optional' => true],
                ['id' => 'middle', 'table' => 't_middle', 'references' => ['base', 'loose']],
            ]],
            ['id' => 'second', 'order' => 20, 'requires' => ['first'], 'areas' => [
                ['id' => 'records', 'kind' => 'records', 'table' => 't_records', 'format' => 'f',
                    'references' => ['middle', 'loose', 'series'], 'skipWhenNotConverted' => ['series'],
                    'requiredReferences' => ['loose'], 'scope' => ['choice' => true]],
            ]],
        ]]);
        $records = $plan->area('records');
        $this->assertNotNull($records);

        // Volitelná oblast jen ze `skipWhenNotConverted`; `requiredReferences` ji nepřivede (D144).
        $this->assertSame(['middle', 'series'], ScopeResolver::needs($plan, $records));
        $this->assertSame(['settings'], ScopeResolver::needs($plan, $plan->area('base')));

        // Řetěz se dopočítá do ustálení: záznamy → middle → base → settings.
        $scope = ScopeResolver::resolve($plan, ['records']);
        $this->assertSame(['settings', 'base', 'series', 'middle', 'records'], $scope->inScope());
        $this->assertSame(['loose'], $scope->outOfScope());
        $this->assertSame(['records'], $scope->area('settings')?->reasons);
    }

    /** Kdo oblast potřebuje — nad skutečnými způsoby, nerozhodnutá se počítá (#225 D2, U4). */
    public function testNeededByFollowsTheModesOfTheAreas(): void
    {
        $plan = self::plan();

        // Bez evidence jsou všechny oblasti nerozhodnuté — účty potřebuje každý, kdo na ně odkazuje.
        $this->assertSame(
            ['bankAccounts', 'cashDesks', 'itemKinds', 'items', 'docKinds', 'documents'],
            ScopeResolver::neededBy($plan, 'accounts', []),
        );
        // Bez Dokladů a číselníků zbudou Položky a jejich druhy.
        $modes = array_fill_keys(['bankAccounts', 'cashDesks', 'docKinds', 'documents'], AreaMode::Skip);
        $this->assertSame(['itemKinds', 'items'], ScopeResolver::neededBy($plan, 'accounts', $modes));
        $this->assertSame([], ScopeResolver::neededBy($plan, 'accounts', $modes + ['itemKinds' => AreaMode::Skip, 'items' => AreaMode::Skip]));

        // Parametry osnovy drží Účty (`with`), fiskální roky a saldokonta Doklady.
        $this->assertSame(['accounts'], ScopeResolver::neededBy($plan, 'chartParameters', []));
        $this->assertSame(['documents'], ScopeResolver::neededBy($plan, 'fiscalYears', ['documents' => AreaMode::Source]));
        $this->assertSame([], ScopeResolver::neededBy($plan, 'fiscalYears', ['documents' => AreaMode::Skip]));
        $this->assertSame(['documents'], ScopeResolver::neededBy($plan, 'balances', []));

        // Volby: Osoby drží Doklady a Registrace DPH, Doklady nedrží nikdo.
        $this->assertSame(['vatRegistrations', 'documents'], ScopeResolver::neededBy($plan, 'persons', []));
        $this->assertSame([], ScopeResolver::neededBy($plan, 'documents', []));
        // Volitelnou oblast nepotřebuje nikdo — odkaz do ní smí zůstat prázdný.
        $this->assertSame([], ScopeResolver::neededBy($plan, 'costCenters', []));
        // Oblast se nepočítá sama sobě a oblast mimo plán nikdo nepotřebuje.
        $this->assertSame([], ScopeResolver::neededBy($plan, 'nonsense', []));
    }
}
