<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\GoLive;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveHandlers;
use Shipard\Module\Imports\Core\GoLive\ConversionGoLiveHandler;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Tests\Unit\Core\DataSource\GoLiveContextFactory;

/**
 * Převod dat při přechodu do ostrého provozu (#56 D13, U12): běžící úloha
 * převodu = blok, konec akcí vázaných na režim převodu = varování.
 */
class ConversionGoLiveHandlerTest extends TestCase
{
    use GoLiveContextFactory;

    private function handler(int $running = 0): ConversionGoLiveHandler
    {
        $jobs = array_fill(0, $running, (new \ReflectionClass(Job::class))->newInstanceWithoutConstructor());
        return new class($jobs) extends ConversionGoLiveHandler {
            /** @param list<Job> $jobs */
            public function __construct(private readonly array $jobs)
            {
            }

            protected function runningJobs(GoLiveContext $context): array
            {
                return $this->jobs;
            }
        };
    }

    private function context(OperatingMode $from, bool $catalog = true): GoLiveContext
    {
        return $this->goLiveContext(
            $this->createMock(DataSourceConnection::class),
            $from,
            config: $catalog
                ? $this->catalogConfig(ConversionGoLiveHandler::TEXTS_CFG_ITEM, 'modules/imports/core/config/texts.jsonc')
                : null,
        );
    }

    public function testConversionWarnsThatResetActionsEnd(): void
    {
        $findings = $this->handler()->check($this->context(OperatingMode::Conversion));

        $this->assertSame([[
            'severity' => 'warning',
            'message' => 'S koncem režimu převodu končí Přestavět z rozhodnutí a Začít od začátku. Převést jde dál.',
            'count' => null,
            'module' => null,
        ]], GoLiveHandlers::toArrays($findings));
    }

    public function testTrialWithoutAJobSaysNothing(): void
    {
        $this->assertSame([], $this->handler()->check($this->context(OperatingMode::Trial)));
    }

    public function testRunningJobBlocksInEveryMode(): void
    {
        $trial = $this->handler(running: 1)->check($this->context(OperatingMode::Trial));
        $conversion = $this->handler(running: 2)->check($this->context(OperatingMode::Conversion));

        $this->assertSame([[
            'severity' => 'block',
            'message' => 'Běžících úloh převodu: 1. Počkej, až doběhnou, a pusť přechod znovu.',
            'count' => 1,
            'module' => null,
        ]], GoLiveHandlers::toArrays($trial));
        $this->assertSame(['block', 'warning'], array_column(GoLiveHandlers::toArrays($conversion), 'severity'));
        $this->assertSame(2, $conversion[0]->count);
    }

    public function testWithoutTheCatalogTextsFallBackToEnglish(): void
    {
        $findings = $this->handler(running: 1)->check($this->context(OperatingMode::Conversion, catalog: false));

        $this->assertSame('Conversion jobs running: 1. Wait until they finish, then run the transition again.', $findings[0]->message);
        $this->assertSame(
            'With the conversion mode ended, Rebuild from decisions and Start over are no longer available. Convert keeps working.',
            $findings[1]->message,
        );
    }

    public function testDataSourceWithoutTheJobsTableHasNoRunningJob(): void
    {
        // Skutečné čtení evidence: bez tabulky úloh (zdroj dat před ds-upgrade) není co blokovat.
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('getTableColumns')->willReturn([]);
        $db->expects($this->never())->method('fetchAll');

        $findings = (new ConversionGoLiveHandler())->check($this->goLiveContext($db, OperatingMode::Trial));

        $this->assertSame([], $findings);
    }

    public function testNothingToFinishForTheModeThatEnds(): void
    {
        $this->assertSame([], $this->handler(running: 1)->finishPrevious($this->context(OperatingMode::Conversion)));
    }
}
