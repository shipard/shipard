<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Viewer\PeriodFilter;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Module\Docs\Core\DocsHeadsViewer;
use Shipard\Module\Docs\InvoicesIn\ReceivedInvoicesViewer;
use Shipard\Tests\Fixtures\Reports\FakeFiscalPeriodProvider;

/**
 * Filtry dokladů (#213 U13): Období (fiskální rok / čtvrtletí / měsíc
 * hlavičky, výchozí Vše) a Partner (lookup nad osobami, hodnota = id) —
 * definice, podmínky dotazu a popisek hodnoty pro tlačítko filtru.
 */
class DocsHeadsViewerFiltersTest extends TestCase
{
    /** @var list<mixed> argumenty posledního fetchAll */
    private array $captured = [];

    public function testOffersPeriodAndPartnerInTheBar(): void
    {
        $filters = $this->viewer()->getFilters();

        $this->assertSame([DocsHeadsViewer::FILTER_PERIOD, DocsHeadsViewer::FILTER_PARTNER], array_column($filters, 'id'));

        [$period, $partner] = $filters;
        $this->assertSame(PeriodFilter::TYPE, $period['type']);
        $this->assertSame(ViewerFilter::PLACEMENT_BAR, $period['placement']);
        $this->assertSame(['month', 'quarter', 'year'], $period['granularities']);
        $this->assertSame([7, 5], array_column($period['fiscalYears'], 'id'));
        $this->assertArrayNotHasKey('default', $period, 'nově zaváděné období má výchozí Vše');

        $this->assertSame('lookup', $partner['type']);
        $this->assertSame(ViewerFilter::PLACEMENT_BAR, $partner['placement']);
        $this->assertSame('base_persons_persons', $partner['lookup']['table']);
    }

    public function testHiddenSourceFilterFollowsWhenConfigured(): void
    {
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnMap([
            ['docs.core.sourceKinds', ['manual' => ['name' => 'Ručně pořízeno']]],
        ]);
        $viewer = $this->viewer();
        $viewer->setConfig($config);

        $filters = $viewer->getFilters();
        $this->assertSame(
            [DocsHeadsViewer::FILTER_PERIOD, DocsHeadsViewer::FILTER_PARTNER, DocsHeadsViewer::FILTER_SOURCE_KIND],
            array_column($filters, 'id'),
        );
        $this->assertSame(ViewerFilter::PLACEMENT_HIDDEN, $filters[2]['placement']);
    }

    public function testScopedViewersInheritTheFilters(): void
    {
        $viewer = new ReceivedInvoicesViewer($this->db(), 'docs_core_heads');
        $viewer->setFiscalPeriodProvider($this->periods());

        $this->assertSame(
            [DocsHeadsViewer::FILTER_PERIOD, DocsHeadsViewer::FILTER_PARTNER],
            array_column($viewer->getFilters(), 'id'),
        );
    }

    public function testWholeYearFiltersByTheYearOfTheHead(): void
    {
        $this->viewer()->selectRows(null, [['id' => 'fiscal_year', 'value' => '7']], 0);

        $this->assertStringContainsString('h.`fiscal_year` = %i', $this->sql());
        $this->assertStringNotContainsString('fiscal_month', $this->sql());
        $this->assertContains(7, $this->captured);
    }

    public function testQuarterFiltersByItsRegularMonths(): void
    {
        $this->viewer()->selectRows(null, [['id' => 'fiscal_year', 'value' => '7:4-6']], 0);

        $this->assertStringContainsString('h.`fiscal_month` IN %in', $this->sql());
        $this->assertStringNotContainsString('h.`fiscal_year` =', $this->sql());
        $this->assertContains([704, 705, 706], $this->captured);
    }

    public function testMonthFiltersByThatMonth(): void
    {
        $this->viewer()->selectRows(null, [['id' => 'fiscal_year', 'value' => '5:11-11']], 0);

        $this->assertStringContainsString('h.`fiscal_month` IN %in', $this->sql());
        $this->assertContains([511], $this->captured);
    }

    #[DataProvider('noPeriodValues')]
    public function testAllAndInvalidPeriodAddNoCondition(mixed $value): void
    {
        $filters = $value === null ? [] : [['id' => 'fiscal_year', 'value' => $value]];
        $this->viewer()->selectRows(null, $filters, 0);

        $this->assertStringNotContainsString('fiscal_year', $this->sql());
        $this->assertStringNotContainsString('fiscal_month', $this->sql());
    }

    /** @return array<string, array{mixed}> */
    public static function noPeriodValues(): array
    {
        return [
            'bez filtru'            => [null],
            'Vše'                   => [''],
            'cizí rok'              => ['99'],
            'obrácený interval'     => ['7:6-4'],
            'měsíc mimo rok'        => ['7:13-13'],
            'pololetí není povolené' => ['7:1-6'],
            'nesmysl'               => ['abc'],
        ];
    }

    public function testPartnerFiltersByThePersonOfTheHead(): void
    {
        $this->viewer()->selectRows(null, [['id' => 'partner', 'value' => '42']], 0);

        $this->assertStringContainsString('h.`partner` = %i', $this->sql());
        $this->assertContains(42, $this->captured);
    }

    #[DataProvider('noPartnerValues')]
    public function testInvalidPartnerAddsNoCondition(mixed $value): void
    {
        $this->viewer()->selectRows(null, [['id' => 'partner', 'value' => $value]], 0);

        $this->assertStringNotContainsString('h.`partner` =', $this->sql());
    }

    /** @return array<string, array{mixed}> */
    public static function noPartnerValues(): array
    {
        return [
            'prázdná'   => [''],
            'nula'      => ['0'],
            'záporná'   => ['-3'],
            'text'      => ['Acme'],
            'výraz'     => ['42 OR 1=1'],
            'pole'      => [['42']],
        ];
    }

    public function testFiltersCombineWithTheHiddenSourceFromALink(): void
    {
        $this->viewer()->selectRows('acme', [
            ['id' => 'viewGroup', 'value' => 'all'],
            ['id' => 'fiscal_year', 'value' => '7:1-3'],
            ['id' => 'partner', 'value' => '42'],
            ['id' => 'source_kind', 'value' => 'workOrder'],
        ], 0);

        $sql = $this->sql();
        $this->assertStringContainsString('h.`fiscal_month` IN %in', $sql);
        $this->assertStringContainsString('h.`partner` = %i', $sql);
        $this->assertStringContainsString('h.`source_kind` = %s', $sql);
        $this->assertContains([701, 702, 703], $this->captured);
        $this->assertContains(42, $this->captured);
        $this->assertContains('workOrder', $this->captured);
    }

    public function testPartnerLabelIsThePersonName(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->once())->method('fetchRow')
            ->with($this->stringContains('base_persons_persons'), 42)
            ->willReturn(['full_name' => 'Acme s.r.o.']);
        $viewer = new DocsHeadsViewer($db, 'docs_core_heads');
        $viewer->setFiscalPeriodProvider($this->periods());

        $this->assertSame(['partner' => 'Acme s.r.o.'], $viewer->filterValueLabels(['partner' => '42']));
    }

    public function testUnknownPartnerHasNoLabel(): void
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturn(null);
        $viewer = new DocsHeadsViewer($db, 'docs_core_heads');
        $viewer->setFiscalPeriodProvider($this->periods());

        $this->assertSame([], $viewer->filterValueLabels(['partner' => '42']));
        $this->assertSame([], $viewer->filterValueLabels(['partner' => 'Acme']), 'neplatná hodnota se v databázi nehledá');
    }

    private function viewer(): DocsHeadsViewer
    {
        $viewer = new DocsHeadsViewer($this->db(), 'docs_core_heads');
        $viewer->setFiscalPeriodProvider($this->periods());
        return $viewer;
    }

    private function db(): DataSourceConnection
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchAll')->willReturnCallback(function (...$args): array {
            $this->captured = $args;
            return [];
        });
        return $db;
    }

    private function periods(): FakeFiscalPeriodProvider
    {
        return new FakeFiscalPeriodProvider([
            ['id' => 7, 'name' => '2026'],
            ['id' => 5, 'name' => '2025'],
        ]);
    }

    private function sql(): string
    {
        return (string) ($this->captured[0] ?? '');
    }
}
