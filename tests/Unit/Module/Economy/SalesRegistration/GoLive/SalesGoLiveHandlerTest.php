<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\SalesRegistration\GoLive;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveHandlers;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Economy\SalesRegistration\GoLive\SalesGoLiveHandler;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleQueue;
use Shipard\Module\Economy\SalesRegistration\Queue\SaleState;
use Shipard\Tests\Unit\Core\DataSource\GoLiveContextFactory;
use Shipard\Tests\Unit\Module\Economy\SalesRegistration\Queue\MemorySaleStore;
use Shipard\Tests\Unit\Module\Economy\SalesRegistration\Queue\ScriptedSender;
use Shipard\Tests\Unit\Module\Economy\SalesRegistration\SalesRegistrationConfig;

/**
 * Fronta tržeb při přechodu do ostrého provozu (#56 D13, U12, U14, U15): co
 * s čekajícími tržbami bude podle režimu, a z převodu záchranná síť
 * a uzavření celé fronty, dokud režim ještě platí.
 */
class SalesGoLiveHandlerTest extends TestCase
{
    use GoLiveContextFactory;
    use SalesRegistrationConfig;

    private MemorySaleStore $store;
    private ScriptedSender $sender;
    private string $logFile;

    protected function setUp(): void
    {
        $this->logFile = sys_get_temp_dir() . '/salesreg-golive-' . bin2hex(random_bytes(4)) . '.log';
        ErrorLogger::setLogPath($this->logFile);
        $this->store = new MemorySaleStore();
        $this->store->registrations[1] = ['id' => 1, 'type' => 'cz.eet2', 'mode' => 'production', 'docState' => 40, 'cert_key' => 'tajné'];
        $this->sender = new ScriptedSender();
    }

    protected function tearDown(): void
    {
        ErrorLogger::setLogPath(null);
        @unlink($this->logFile);
    }

    /**
     * Handler nad frontou v paměti; záchranná síť jen zapíše, že běžela,
     * a založí tržby z `$missing` (doklady, kterým tržba chybí).
     *
     * @param list<int> $missing id tržeb, které síť založí
     */
    private function handler(array $missing = []): SalesGoLiveHandler
    {
        $queue = new SaleQueue($this->store, $this->sender, $this->salesRegistrationConfig());
        return new class($queue, $this->store, $missing) extends SalesGoLiveHandler {
            /** @var list<string> */
            public array $steps = [];

            /** @param list<int> $missing */
            public function __construct(private readonly SaleQueue $queue, private readonly MemorySaleStore $store, private readonly array $missing)
            {
            }

            protected function reconcile(GoLiveContext $context): void
            {
                $this->steps[] = 'reconcile:' . $context->now->format('Y-m-d H:i:s');
                foreach ($this->missing as $id) {
                    $this->store->addSale($id);
                }
            }

            protected function createQueue(GoLiveContext $context): SaleQueue
            {
                $this->steps[] = 'queue';
                return $this->queue;
            }
        };
    }

    public function testEmptyQueueSaysNothing(): void
    {
        $context = $this->goLiveContext($this->countingDb(0), OperatingMode::Conversion, config: $this->salesRegistrationConfig());

        $this->assertSame([], $this->handler()->check($context));
    }

    public function testCheckCountsOpenSalesAndSaysWhatHappensToThem(): void
    {
        $query = null;
        $config = $this->salesRegistrationConfig();

        $conversion = $this->handler()->check($this->goLiveContext($this->countingDb(4, $query), OperatingMode::Conversion, config: $config));
        $trial = $this->handler()->check($this->goLiveContext($this->countingDb(4), OperatingMode::Trial, config: $config));
        $emptied = $this->handler()->check($this->goLiveContext($this->countingDb(4), OperatingMode::Trial, empty: true, config: $config));

        $this->assertSame([[
            'severity' => 'info',
            'message' => 'Tržeb čekajících ve frontě: 4. V režimu převodu se nic neposílá — před jeho koncem se uzavřou jako zahozené.',
            'count' => 4,
            'module' => null,
        ]], GoLiveHandlers::toArrays($conversion));
        $this->assertSame([[
            'severity' => 'warning',
            'message' => 'Tržeb čekajících ve frontě: 4. Zkušební režim tržby nezadržuje — po přechodu se odešlou.',
            'count' => 4,
            'module' => null,
        ]], GoLiveHandlers::toArrays($trial));
        $this->assertSame('info', $emptied[0]->severity);
        $this->assertSame('Tržeb čekajících ve frontě: 4. Smažou se s daty.', $emptied[0]->message);

        $this->assertStringContainsString('economy_sales_registration_sales', (string) $query[0]);
        $this->assertSame(SaleState::OPEN, $query[1]);
    }

    public function testWithoutTheCatalogTextsFallBackToEnglish(): void
    {
        $this->assertSame(
            'Sales waiting in the queue: 2. In the conversion mode nothing is sent — they are closed as dropped before the mode ends.',
            $this->handler()->check($this->goLiveContext($this->countingDb(2), OperatingMode::Conversion))[0]->message,
        );
    }

    public function testTrialQueueIsLeftAlone(): void
    {
        $this->store->addSale(1);
        $handler = $this->handler();

        $findings = $handler->finishPrevious($this->goLiveContext($this->createMock(DataSourceConnection::class), OperatingMode::Trial));

        $this->assertSame([], $findings);
        $this->assertSame([], $handler->steps, 'zkušební režim tržby nezadržuje — fronta se nevyřizuje');
        $this->assertSame(SaleState::PENDING, $this->store->sales[1]['state']);
    }

    public function testConversionClosesTheQueueAfterTheSafetyNet(): void
    {
        // Tržba čekající z převodu a doklad, kterému tržba chybí (založí ji až síť).
        $this->store->addSale(1, ['next_attempt' => '2027-06-01 00:00:00']);
        $this->sender->script = [ScriptedSender::dropped(), ScriptedSender::dropped()];
        $handler = $this->handler(missing: [2]);

        $findings = $handler->finishPrevious($this->goLiveContext(
            $this->createMock(DataSourceConnection::class),
            OperatingMode::Conversion,
            config: $this->salesRegistrationConfig(),
        ));

        $this->assertSame([], $findings);
        // Nejdřív síť (ještě v převodu), pak fronta — jinak by tržbu dokladu založila až po přechodu.
        $this->assertSame(['reconcile:' . self::GO_LIVE_NOW, 'queue'], $handler->steps);
        $this->assertSame(SaleState::DROPPED, $this->store->sales[1]['state']);
        $this->assertSame(SaleState::DROPPED, $this->store->sales[2]['state']);
    }

    public function testUnclosedSaleBlocksTheTransition(): void
    {
        $this->store->registrations[2] = ['id' => 2, 'type' => 'cz.eet2', 'mode' => 'production', 'docState' => 80, 'cert_key' => 'tajné'];
        $this->store->addSale(1, ['registration' => 2]);

        $findings = $this->handler()->finishPrevious($this->goLiveContext(
            $this->createMock(DataSourceConnection::class),
            OperatingMode::Conversion,
            config: $this->salesRegistrationConfig(),
        ));

        $this->assertSame([[
            'severity' => 'block',
            'message' => 'Tržeb, které se v režimu převodu nepodařilo uzavřít: 1. Otevři je v agendě Evidence tržeb — poslední pokus říká proč (typicky registrace, která není V pořádku) — odstraň příčinu a pusť přechod znovu.',
            'count' => 1,
            'module' => null,
        ]], GoLiveHandlers::toArrays($findings));
    }
}
