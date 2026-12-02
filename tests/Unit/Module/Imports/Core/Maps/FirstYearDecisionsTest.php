<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Maps;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Connector\SourceFiscalYear;
use Shipard\Module\Imports\Core\Maps\EntryAction;
use Shipard\Module\Imports\Core\Maps\EntryProposer;
use Shipard\Module\Imports\Core\Maps\EntryState;
use Shipard\Module\Imports\Core\Maps\FirstYearDecisions;
use Shipard\Module\Imports\Core\Maps\ProposalRules;

/**
 * Rozhodnutí položek fiskálních roků z prvního převáděného roku (#185
 * etapa 3b, tasks/import-area-children.md U5).
 */
class FirstYearDecisionsTest extends TestCase
{
    /** @return list<SourceFiscalYear> */
    private static function years(): array
    {
        return [
            new SourceFiscalYear('2022', 'Rok 2022', '2022-01-01', '2022-12-31'),
            new SourceFiscalYear('2023', 'Rok 2023', '2023-01-01', '2023-12-31'),
            // Hospodářský rok, který začíná den před koncem roku 2023.
            new SourceFiscalYear('2023H', 'Hospodářský rok', '2023-12-31', '2024-06-30'),
            new SourceFiscalYear('2024', 'Rok 2024', '2024-01-01', '2025-06-30'),
        ];
    }

    /** @return array{string, ?string, ?string} stav, akce, navrhovatel */
    private static function decide(string $key, ?string $convertFrom): array
    {
        $proposal = FirstYearDecisions::decide($key, self::years(), $convertFrom);
        return [$proposal->state->value, $proposal->action?->value, $proposal->proposedBy?->value];
    }

    public function testYearsFromTheFirstDayOfThePeriodAreCreatedAndEarlierOnesSkipped(): void
    {
        $this->assertSame(['approved', 'skip', 'firstYear'], self::decide('2022', '2023-01-01'));
        $this->assertSame(['approved', 'create', 'firstYear'], self::decide('2023', '2023-01-01'));
        $this->assertSame(['approved', 'create', 'firstYear'], self::decide('2024', '2023-01-01'));
    }

    public function testTheBoundaryIsTheDay(): void
    {
        // Rok, který začíná přesně prvním dnem období, se převádí; o den dřív ne.
        $this->assertSame('create', self::decide('2023H', '2023-12-31')[1]);
        $this->assertSame('skip', self::decide('2023H', '2024-01-01')[1]);
        // Čas v hodnotě začátku období hranici nemění.
        $this->assertSame('create', self::decide('2023H', '2023-12-31 00:00:00')[1]);
    }

    public function testKeyUnknownToTheConnectorIsSkipped(): void
    {
        $this->assertSame(['approved', 'skip', 'firstYear'], self::decide('1999', '2023-01-01'));
        $this->assertSame(['approved', 'skip', 'firstYear'], self::decide('', '2023-01-01'));
    }

    public function testWithoutTheFirstYearNothingIsDecided(): void
    {
        foreach ([null, ''] as $convertFrom) {
            $proposal = FirstYearDecisions::decide('2023', self::years(), $convertFrom);
            $this->assertSame([EntryState::Unmapped, null, null], [$proposal->state, $proposal->action, $proposal->proposedBy]);
        }
    }

    public function testDecisionClearsTheTracesOfAnEarlierHumanDecision(): void
    {
        $columns = FirstYearDecisions::decide('2023', self::years(), '2023-01-01')->columns();

        $this->assertSame(
            [
                'state' => 'approved', 'action' => EntryAction::Create->value, 'target_ref' => null, 'proposed_by' => 'firstYear',
                'reason' => null, 'approved_by' => null, 'approved_at' => null,
            ],
            $columns,
        );
    }

    public function testFirstYearIsNotAHeuristicProposal(): void
    {
        // Obnova ho návrhem heuristiky nepřepíše — přepočítává ho vlastní pravidlo.
        $this->assertFalse(EntryProposer::FirstYear->isHeuristic());
        $this->assertTrue(ProposalRules::isDecided(['state' => 'approved', 'proposed_by' => 'firstYear']));
        $this->assertTrue(ProposalRules::isDecided(['state' => 'unmapped', 'proposed_by' => 'firstYear']));
    }
}
