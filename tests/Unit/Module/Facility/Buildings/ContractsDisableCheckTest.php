<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Facility\Buildings;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Core\Module\ModuleDisableChecks;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Facility\Buildings\ContractDocument;
use Shipard\Module\Facility\Buildings\ContractInvoicingSource;
use Shipard\Module\Facility\Buildings\ContractsDisableCheck;

/**
 * Kontrola před vypnutím doplňku Budovy (#178 D10, U5): smlouvy V pořádku
 * s nastavenou fakturací = varování s počtem.
 */
class ContractsDisableCheckTest extends TestCase
{
    use BuildingsConfig;

    /** @var list<mixed> */
    private array $query = [];

    private function context(int $count, ?ConfigRuntime $config, string $language = 'cs'): ModuleDisableCheckContext
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturnCallback(function (mixed ...$args) use ($count): int {
            $this->query = $args;
            return $count;
        });
        return new ModuleDisableCheckContext($db, $this->createMock(DataSourceConfig::class), $config, $language);
    }

    private function czechConfig(): ConfigRuntime
    {
        return $this->buildingsConfig([
            'facility.buildings.viewerLabels' => self::czech('facility/buildings/config/viewerLabels.jsonc'),
        ]);
    }

    public function testNoInvoicedContractMeansNoFindings(): void
    {
        $this->assertSame([], (new ContractsDisableCheck())->check($this->context(0, $this->czechConfig())));
    }

    public function testInvoicedContractsAreAWarningWithTheCount(): void
    {
        $findings = (new ContractsDisableCheck())->check($this->context(4, $this->czechConfig()));

        $this->assertSame([[
            'severity' => 'warning',
            'message' => 'Smluv s nastavenou periodickou fakturací: 4. Jejich faktury se přestanou vystavovat.',
            'count' => 4,
            'module' => null,
        ]], ModuleDisableChecks::toArrays($findings));
    }

    public function testConditionIsTheOneTheInvoicingSourceUses(): void
    {
        (new ContractsDisableCheck())->check($this->context(1, null));

        // Stejná podmínka jako výběr smluv k fakturaci — jedno místo.
        $this->assertSame(
            'SELECT COUNT(*) FROM [' . ContractDocument::TABLE . '] WHERE ' . ContractInvoicingSource::INVOICED_WHERE,
            $this->query[0],
        );
        $this->assertSame(ContractDocument::STATE_CONFIRMED, $this->query[1]);
        $this->assertSame(
            '[docState] = %i AND [inv_from] IS NOT NULL AND [inv_periodicity] IS NOT NULL',
            ContractInvoicingSource::INVOICED_WHERE,
        );
    }

    public function testEnglishFallbackMatchesTheCatalog(): void
    {
        $findings = (new ContractsDisableCheck())->check($this->context(2, null, 'en'));
        $this->assertSame(
            'Contracts with periodic invoicing set up: 2. Their invoices will no longer be issued.',
            $findings[0]->message,
        );

        $catalog = JsoncParser::parseFile(self::modulesDir() . '/facility/buildings/config/viewerLabels.jsonc');
        $text = $catalog['disableCheck.invoicedContracts'];
        $this->assertSame('Contracts with periodic invoicing set up: {count}. Their invoices will no longer be issued.', $text['name']);
        $this->assertSame($text['name'], $text['name:en']);
        $this->assertStringContainsString('{count}', $text['name:cs']);
    }
}
