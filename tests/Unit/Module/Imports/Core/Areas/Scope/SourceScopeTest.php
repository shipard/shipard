<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas\Scope;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;

/**
 * Rozsah převodu na řádku zdroje (#225 D6, task U3): `scope = NULL` je
 * „nikdo nevybral“ a zdroj se chová jako dřív.
 */
class SourceScopeTest extends TestCase
{
    public function testSourceWithoutAScopeBehavesAsTheWholePlan(): void
    {
        foreach ([[], ['scope' => null], ['scope' => ''], ['scope' => 'nonsense'], ['scope' => '{"a":1}'], ['scope' => '[1]'], ['scope' => ['']]] as $source) {
            $scope = SourceScope::ofSource($source + ['convert_from' => '2023-01-01', 'usage_from' => '2020-01-01']);
            $this->assertNull($scope->choices, json_encode($source) ?: '');
            $this->assertFalse($scope->isChosen());
            $this->assertTrue($scope->has('anything'));
            $this->assertTrue($scope->hasDocuments());
            // Používané období začíná prvním rokem; `usage_from` se nečte.
            $this->assertSame(['2023-01-01', '2023-01-01'], [$scope->usageStart(), $scope->recordsStart()]);
            $this->assertTrue($scope->isSet());
        }
        // Úvodní nastavení je bez vybraného rozsahu hotové prvním rokem — jako dřív.
        $this->assertFalse(SourceScope::ofSource([])->isSet());
        $this->assertFalse(SourceScope::ofSource(['convert_from' => null, 'usage_from' => '2020-01-01'])->isSet());
    }

    public function testChosenScopeIsReadFromJsonAndFromAList(): void
    {
        $scope = SourceScope::ofSource(['scope' => '["persons","items","persons"]', 'usage_from' => new \DateTimeImmutable('2021-01-01 00:00:00')]);
        $this->assertSame(['persons', 'items'], $scope->choices);
        $this->assertTrue($scope->isChosen());
        $this->assertSame([true, false, false], [$scope->has('persons'), $scope->has('documents'), $scope->hasDocuments()]);
        $this->assertSame(['2021-01-01', '2021-01-01', null], [$scope->usageStart(), $scope->recordsStart(), $scope->convertFrom]);
        // Bez dokladů je úvodní nastavení hotové výběrem rozsahu.
        $this->assertTrue($scope->isSet());

        $this->assertSame(['documents'], SourceScope::ofSource(['scope' => ['documents']])->choices);
        // Prázdný rozsah je vybraný.
        $empty = SourceScope::ofSource(['scope' => '[]']);
        $this->assertSame([[], true, false, true], [$empty->choices, $empty->isChosen(), $empty->hasDocuments(), $empty->isSet()]);

        $this->assertSame('["persons","items"]', SourceScope::encode(['persons', 'items', 'persons']));
        $this->assertSame(['persons', 'items'], SourceScope::decode(SourceScope::encode(['persons', 'items'])));
        $this->assertSame('[]', SourceScope::encode([]));
    }

    public function testWithDocumentsTheSetupNeedsTheFirstYear(): void
    {
        $scope = SourceScope::ofSource(['scope' => '["documents"]', 'usage_from' => '2021-01-01']);
        $this->assertTrue($scope->hasDocuments());
        $this->assertFalse($scope->isSet());
        // Bez prvního roku běží období záznamů za celou historii.
        $this->assertSame(['2021-01-01', null], [$scope->usageStart(), $scope->recordsStart()]);

        $scope = SourceScope::ofSource(['scope' => '["documents"]', 'usage_from' => null, 'convert_from' => '2024-01-01']);
        $this->assertTrue($scope->isSet());
        $this->assertSame([null, '2024-01-01'], [$scope->usageStart(), $scope->recordsStart()]);
    }

    /** Používané období nesmí začínat později než období dokladů. */
    public function testUsageMustNotStartLaterThanTheDocuments(): void
    {
        $this->assertTrue(SourceScope::usageStartsTooLate('2024-01-01', '2023-01-01'));
        $this->assertFalse(SourceScope::usageStartsTooLate('2023-01-01', '2023-01-01'));
        $this->assertFalse(SourceScope::usageStartsTooLate('2020-01-01', '2023-01-01'));
        // Celá historie a nezvolený první rok se nerozcházejí nikdy.
        $this->assertFalse(SourceScope::usageStartsTooLate(null, '2023-01-01'));
        $this->assertFalse(SourceScope::usageStartsTooLate('2024-01-01', null));
    }
}
