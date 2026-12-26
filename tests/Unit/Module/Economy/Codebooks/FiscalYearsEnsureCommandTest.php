<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Codebooks;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ProvisioningMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Codebooks\Command\FiscalYearsEnsureCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `fiscal-years-ensure` (tasks/fiscal-years-ensure.md R1, R2): rok
 * k dnešku i následující, vynechání vždy úspěchem. Pravidlo let hlídá
 * FiscalYearsProvisionerTest, podmínku FiscalYearsProvisioningTest.
 */
class FiscalYearsEnsureCommandTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $years = [];

    /** @var list<array<string, mixed>> */
    private array $insertedYears = [];

    private const array DECIDED = ['economy.fiscalYearStartMonth' => 1, 'economy.homeCurrency' => 'czk'];

    /**
     * @param array<string, mixed> $settings
     * @param list<array<string, mixed>> $years existující roky
     */
    private function tester(
        array $settings = self::DECIDED,
        ProvisioningMode $mode = ProvisioningMode::Standard,
        array $years = [],
    ): CommandTester {
        $this->years = $years;
        $this->insertedYears = [];

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturnCallback(
            static fn (mixed ...$args): mixed => array_key_exists((string) ($args[1] ?? ''), $settings)
                ? json_encode($settings[(string) $args[1]])
                : null,
        );
        $db->method('fetchRow')->willReturnCallback(function (string $sql, mixed ...$params): ?array {
            foreach ($this->years as $row) {
                if (str_contains($sql, 'date_begin = ') && $row['date_begin'] === $params[0]) {
                    return $row;
                }
                if (str_contains($sql, 'date_begin <= ')
                    && $row['date_begin'] <= $params[0] && $row['date_end'] >= $params[1]
                ) {
                    return $row;
                }
            }
            return null;
        });
        $db->method('insertRow')->willReturnCallback(function (string $table, array $data): int {
            if ($table === 'economy_codebooks_fiscal_years') {
                $this->years[] = $data;
                $this->insertedYears[] = $data;
            }
            return count($this->years);
        });

        $dsConfig = $this->createMock(DataSourceConfig::class);
        $dsConfig->method('provisioningMode')->willReturn($mode);

        return new CommandTester(new FiscalYearsEnsureCommand(
            $dsConfig,
            $db,
            $this->createMock(ConfigRuntime::class),
        ));
    }

    public function testCreatesCurrentAndNextYearInOneRun(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--date' => '2026-12-26']));
        $this->assertStringContainsString('Fiscal years: 2 created, 0 already present', $tester->getDisplay());
        $this->assertSame(['2026-01-01', '2027-01-01'], array_column($this->insertedYears, 'date_begin'));
        $this->assertSame(['czk', 'czk'], array_column($this->insertedYears, 'currency'));
    }

    public function testDataSourceWithCurrentYearOnlyGetsTheNextOne(): void
    {
        $tester = $this->tester(years: [['date_begin' => '2026-01-01', 'date_end' => '2026-12-31']]);

        $this->assertSame(Command::SUCCESS, $tester->execute(['--date' => '2026-12-26']));
        $this->assertStringContainsString('Fiscal years: 1 created, 1 already present', $tester->getDisplay());
        $this->assertSame(['2027-01-01'], array_column($this->insertedYears, 'date_begin'));
    }

    public function testSecondRunWritesNothing(): void
    {
        $tester = $this->tester(years: [
            ['date_begin' => '2026-01-01', 'date_end' => '2026-12-31'],
            ['date_begin' => '2027-01-01', 'date_end' => '2027-12-31'],
        ]);

        $this->assertSame(Command::SUCCESS, $tester->execute(['--date' => '2026-12-26']));
        $this->assertStringContainsString('Fiscal years: 0 created, 2 already present', $tester->getDisplay());
        $this->assertSame([], $this->insertedYears);
    }

    public function testDefaultDateIsToday(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertSame(
            [date('Y') . '-01-01', ((int) date('Y') + 1) . '-01-01'],
            array_column($this->insertedYears, 'date_begin'),
        );
    }

    public function testUndecidedSettingsSucceedWithoutWriting(): void
    {
        $tester = $this->tester(settings: ['economy.fiscalYearStartMonth' => 1]);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('nothing to do — economy.homeCurrency not decided yet', $tester->getDisplay());
        $this->assertSame([], $this->insertedYears);
    }

    public function testConversionModeIsSkipped(): void
    {
        $tester = $this->tester(mode: ProvisioningMode::Conversion);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('conversion mode', $tester->getDisplay());
        $this->assertSame([], $this->insertedYears);
    }

    public function testDisabledProvisioningIsSkipped(): void
    {
        $tester = $this->tester(mode: ProvisioningMode::LegacyImport);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('provisioning is disabled', $tester->getDisplay());
        $this->assertSame([], $this->insertedYears);
    }

    public function testOverlappingYearIsReportedAndTheCommandSucceeds(): void
    {
        $tester = $this->tester(years: [['date_begin' => '2026-07-01', 'date_end' => '2027-06-30']]);

        $this->assertSame(Command::SUCCESS, $tester->execute(['--date' => '2026-12-26']));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Fiscal years: 0 created, 0 already present', $display);
        $this->assertStringContainsString('Fiscal year 2026 (2026-01-01 – 2026-12-31) not created', $display);
        $this->assertSame([], $this->insertedYears);
    }

    public function testInvalidDateChangesNothing(): void
    {
        foreach (['26.12.2026', '2026-13-01', '2026-02-30', 'tomorrow'] as $date) {
            $tester = $this->tester();

            $this->assertSame(Command::INVALID, $tester->execute(['--date' => $date]), "--date={$date}");
            $this->assertStringContainsString('--date must be YYYY-MM-DD', $tester->getDisplay());
            $this->assertSame([], $this->insertedYears);
        }
    }

    public function testRefusesADirectoryThatIsNotADataSource(): void
    {
        $command = new class extends FiscalYearsEnsureCommand {
            protected function getDataSourceDir(): string
            {
                return sys_get_temp_dir() . '/shpd-fiscal-no-such-ds';
            }
        };

        $tester = new CommandTester($command);

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('Not a Shipard data source directory', $tester->getDisplay());
    }
}
