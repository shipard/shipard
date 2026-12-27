<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\PeriodicInvoicing\GoLive;

use Dibi\Connection;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveHandlers;
use Shipard\Module\Economy\PeriodicInvoicing\Contributor\InvoiceContributorRegistry;
use Shipard\Module\Economy\PeriodicInvoicing\GoLive\InvoicingGoLiveHandler;
use Shipard\Module\Economy\PeriodicInvoicing\InvoicingRunService;
use Shipard\Tests\Unit\Core\DataSource\GoLiveContextFactory;
use Shipard\Tests\Unit\Module\Economy\PeriodicInvoicing\FakeApplier;
use Shipard\Tests\Unit\Module\Economy\PeriodicInvoicing\FakeInvoiceBuilder;
use Shipard\Tests\Unit\Module\Economy\PeriodicInvoicing\FakeInvoicingSource;
use Shipard\Tests\Unit\Module\Economy\PeriodicInvoicing\FakePeriodRepository;
use Shipard\Tests\Unit\Module\Economy\PeriodicInvoicing\TestableInvoicingRunService;

/**
 * Periodická fakturace při přechodu do ostrého provozu (#56 D13, U12):
 * varování, kolik dokladů vystaví první denní běh — stejný výpočet jako
 * `periodic-invoicing-run --dry-run`, bez zápisu.
 */
class InvoicingGoLiveHandlerTest extends TestCase
{
    use GoLiveContextFactory;

    private const KIND = ['id' => 4, 'type' => 'periodic', 'inv_doc_type' => 'invno', 'inv_number_series' => 1, 'inv_timing' => 'start'];

    /** Zakázka s měsíční fakturací od `$from`. */
    private function workOrder(string $from): array
    {
        return [
            'id' => 6, 'number' => 'S260001', 'title' => 'Nájem', 'customer' => 2, 'currency' => 'czk', 'kind' => 4,
            'type' => 'periodic', 'docState' => 40, 'date_start' => $from, 'date_end' => null,
            'inv_periodicity' => 'month', 'inv_from' => $from, 'inv_doc_text' => null, 'cost_center' => null,
            'payment_reference' => null, 'inv_doc_type' => null, 'inv_number_series' => null, 'inv_due_days' => null,
            'inv_timing' => null, 'inv_vat_mode' => null, 'inv_payment_method' => null, 'inv_bank_account' => null,
        ];
    }

    /** @param list<array<string, mixed>> $workOrders */
    private function service(array $workOrders): TestableInvoicingRunService
    {
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(static fn (string $id): mixed => match ($id) {
            'world.base.documentLanguages' => ['cs' => [], 'en' => []],
            'world.base.countries' => ['cz' => ['languages' => ['cs']]],
            default => null,
        });
        $db = $this->createMock(Connection::class);
        $db->method('fetchSingle')->willReturn(0);
        $source = new FakeInvoicingSource();
        $service = new TestableInvoicingRunService(
            $db,
            $config,
            [$source],
            [$source->id() => new FakePeriodRepository($db, $source->periodsTable(), $source->periodsRecordColumn())],
            new FakeInvoiceBuilder($db, $config, 'cz'),
            new FakeApplier(),
            InvoiceContributorRegistry::empty(),
        );
        $service->workOrders = $workOrders;
        $service->kinds = [4 => self::KIND];
        $service->rows = [['id' => 1, 'description' => 'Nájem', 'quantity' => 1, 'unit_price' => 12000, 'valid_from' => null, 'valid_to' => null]];
        return $service;
    }

    private function handler(?InvoicingRunService $service): InvoicingGoLiveHandler
    {
        return new class($service) extends InvoicingGoLiveHandler {
            public int $servicesCreated = 0;

            public function __construct(private readonly ?InvoicingRunService $service)
            {
            }

            protected function createService(GoLiveContext $context): InvoicingRunService
            {
                $this->servicesCreated++;
                return $this->service ?? throw new \LogicException('no service expected');
            }
        };
    }

    private function context(OperatingMode $from = OperatingMode::Conversion, bool $empty = false, bool $catalog = true): GoLiveContext
    {
        return $this->goLiveContext(
            $this->createMock(DataSourceConnection::class),
            $from,
            $empty,
            $catalog
                ? $this->catalogConfig(InvoicingGoLiveHandler::TEXTS_CFG_ITEM, 'modules/economy/periodicInvoicing/config/texts.jsonc')
                : null,
        );
    }

    public function testDuePeriodsAreAWarningWithTheCountOfTheDryRun(): void
    {
        // Kontext říká 4. 1. 2027: splatné jsou listopad, prosinec a leden.
        $service = $this->service([$this->workOrder('2026-11-01')]);

        $findings = $this->handler($service)->check($this->context());

        $this->assertSame([[
            'severity' => 'warning',
            'message' => 'Splatných období periodické fakturace: 3. Se zapnutými periodickými úlohami za každé z nich první denní běh vystaví koncept dokladu (náhled: shpd-ds periodic-invoicing-run --dry-run).',
            'count' => 3,
            'module' => null,
        ]], GoLiveHandlers::toArrays($findings));
        // Jen výpočet: žádné období, žádný doklad, žádná transakce.
        $this->assertSame([], $service->fakeRepo->periods);
        $this->assertSame(0, $service->fakeApplier->applied);
        $this->assertSame([], $service->transactions);
    }

    public function testNothingDueSaysNothing(): void
    {
        $this->assertSame([], $this->handler($this->service([]))->check($this->context()));
        $this->assertSame([], $this->handler($this->service([$this->workOrder('2027-02-01')]))->check($this->context(OperatingMode::Trial)));
    }

    public function testEmptiedDataSourceIsNotEvenComputed(): void
    {
        $handler = $this->handler(null);

        $this->assertSame([], $handler->check($this->context(OperatingMode::Trial, empty: true)));
        $this->assertSame(0, $handler->servicesCreated, 'předpisy zmizí s daty');
    }

    public function testWithoutTheCatalogTextFallsBackToEnglish(): void
    {
        $findings = $this->handler($this->service([$this->workOrder('2027-01-01')]))->check($this->context(catalog: false));

        $this->assertSame(
            'Periods due for periodic invoicing: 1. With periodic jobs switched on, the first daily run issues a draft document for each of them (preview: shpd-ds periodic-invoicing-run --dry-run).',
            $findings[0]->message,
        );
    }

    public function testWithoutTheDocumentRegistryTheCheckFailsClosed(): void
    {
        // Skutečný wiring: bez registru dokumentů výpočet nejde — výjimka, ze které běh handlerů udělá blok.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('document registry');

        (new InvoicingGoLiveHandler())->check($this->context());
    }

    public function testNothingToFinishForTheModeThatEnds(): void
    {
        $this->assertSame([], $this->handler(null)->finishPrevious($this->context()));
    }
}
