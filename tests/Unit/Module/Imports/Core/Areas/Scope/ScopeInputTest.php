<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Areas\Scope;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeInput;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeRefused;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeTexts;

/**
 * Vstup nastavení rozsahu převodu (#225 D8, task U9): volby, odpovědi na
 * podklady a obě období — a věty, kterými služba změnu odmítá.
 */
class ScopeInputTest extends TestCase
{
    public function testInputKeepsTheChoicesAndTheAnswers(): void
    {
        $input = new ScopeInput(['persons', 'items', 'persons'], ['accounts' => AreaMode::Standard], '2025', '2024');
        $this->assertSame(['persons', 'items'], $input->choices);
        $this->assertSame(['accounts' => AreaMode::Standard], $input->underlays);
        $this->assertSame(['2025', '2024', false, true], [$input->documentsYear, $input->usageYear, $input->wholeHistory, $input->givesUsage()]);

        // Bez odpovědi zůstává dosavadní období; celá historie odpověď je.
        $this->assertFalse((new ScopeInput([]))->givesUsage());
        $this->assertTrue((new ScopeInput([], wholeHistory: true))->givesUsage());

        $changed = $input->withDocumentsYear('2023');
        $this->assertSame(['2023', '2024', ['persons', 'items']], [$changed->documentsYear, $changed->usageYear, $changed->choices]);
    }

    public function testInputOfASourceCarriesItsScope(): void
    {
        $input = ScopeInput::ofSource(['scope' => '["persons","documents"]', 'usage_from' => '2024-01-01']);
        $this->assertSame([['persons', 'documents'], [], null, null, false], [$input->choices, $input->underlays, $input->documentsYear, $input->usageYear, $input->wholeHistory]);

        $this->expectException(\LogicException::class);
        ScopeInput::ofSource(['scope' => null]);
    }

    /** @return iterable<string, array{0: \Closure(): ScopeInput, 1: string}> */
    public static function invalidInputs(): iterable
    {
        yield 'volba není id' => [static fn () => new ScopeInput(['']), 'must be a list of area ids'];
        yield 'podklad bez volby' => [static fn () => new ScopeInput([], ['persons' => AreaMode::Source]), "Area 'persons' is not an underlay"];
        yield 'podklad ručně' => [static fn () => new ScopeInput([], ['accounts' => AreaMode::Manual]), "The underlay 'accounts' is taken from the source or from the defaults"];
        yield 'rok i celá historie' => [static fn () => new ScopeInput([], usageYear: '2024', wholeHistory: true), 'not both'];
    }

    #[DataProvider('invalidInputs')]
    public function testInvalidInputIsRefused(\Closure $make, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $make();
    }

    public function testRefusalsAreToldInASentence(): void
    {
        // Bez konfigurace anglicky; parametry se dosazují.
        $this->assertSame(
            'The source does not have the fiscal year 1999.',
            ScopeTexts::refused(null, new ScopeRefused(ScopeRefused::YEAR_UNKNOWN, 'x', ['year' => '1999'])),
        );
        $this->assertSame(
            'The scope cannot be set: Area \'accounts\' is not a choice of the conversion scope.',
            ScopeTexts::refused(null, new ScopeRefused(ScopeRefused::INVALID_CHOICES, 'x', ['detail' => "Area 'accounts' is not a choice of the conversion scope."])),
        );
        $this->assertStringContainsString(
            'Persons, Items',
            ScopeTexts::refused(null, new ScopeRefused(ScopeRefused::KEEPS_CONVERTED_DATA, 'x', ['areas' => 'Persons, Items'])),
        );
        foreach ([
            ScopeRefused::JOB_RUNNING, ScopeRefused::NO_CONNECTOR, ScopeRefused::NO_SNAPSHOT,
            ScopeRefused::DOCUMENTS_YEAR_MISSING, ScopeRefused::USAGE_TOO_LATE,
        ] as $reason) {
            $this->assertNotSame('', ScopeTexts::refused(null, new ScopeRefused($reason, 'x')), $reason);
        }
    }
}
