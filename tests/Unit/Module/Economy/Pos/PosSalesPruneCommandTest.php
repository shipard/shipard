<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Pos\Command\PosSalesPruneCommand;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `pos-sales-prune` (#222 U18): rozpracované prodeje beze změny 7 dní,
 * tichý běh bez práce. Že úklid nesahá na dokončené prodeje, hlídá
 * podmínka `SaleStore::prune()` (SaleStoreTest) a integrační test.
 */
class PosSalesPruneCommandTest extends TestCase
{
    /** @var list<list<mixed>> */
    private array $calls = [];

    private function tester(int $removed): CommandTester
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('execute')->willReturnCallback(function (mixed ...$args): void {
            $this->calls[] = $args;
        });
        $db->method('getAffectedRows')->willReturn($removed);
        $clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-24 03:00:00', new \DateTimeZone('Europe/Prague'));

        return new CommandTester(new PosSalesPruneCommand(dsConnection: $db, clock: $clock));
    }

    public function testRemovesSalesInProgressUnchangedForSevenDays(): void
    {
        $tester = $this->tester(2);

        $this->assertSame(0, $tester->execute([]));
        $this->assertStringContainsString('Removed 2 sales in progress unchanged for 7 days.', $tester->getDisplay());
        $this->assertCount(1, $this->calls);
        $this->assertSame('open', $this->calls[0][2]);
        $this->assertSame('2026-12-17 03:00:00', $this->calls[0][3]->format('Y-m-d H:i:s'));
    }

    public function testStaysQuietWhenThereIsNothingToRemove(): void
    {
        $tester = $this->tester(0);
        $this->assertSame(0, $tester->execute([]));
        $this->assertSame('', $tester->getDisplay(), 'denní cron log nezaplňuje');

        $tester = $this->tester(0);
        $tester->execute([], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        $this->assertStringContainsString('Removed 0 sales in progress unchanged for 7 days.', $tester->getDisplay());
    }

    public function testDaysOption(): void
    {
        $this->assertSame(0, $this->tester(1)->execute(['--days' => '30']));
        $this->assertSame('2026-11-24 03:00:00', $this->calls[0][3]->format('Y-m-d H:i:s'));
    }

    public function testInvalidDaysChangeNothing(): void
    {
        foreach (['0', '-1', 'abc', '1.5', ''] as $days) {
            $tester = $this->tester(5);
            $this->assertSame(1, $tester->execute(['--days' => $days]), "--days={$days}");
            $this->assertStringContainsString('--days must be a positive integer', $tester->getDisplay());
        }
        $this->assertSame([], $this->calls);
    }

    public function testRefusesADirectoryThatIsNotADataSource(): void
    {
        $command = new class extends PosSalesPruneCommand {
            protected function getDataSourceDir(): string
            {
                return sys_get_temp_dir() . '/shpd-pos-no-such-ds';
            }
        };
        $tester = new CommandTester($command);

        $this->assertSame(1, $tester->execute([]));
        $this->assertStringContainsString('Not a Shipard data source directory', $tester->getDisplay());
    }
}
