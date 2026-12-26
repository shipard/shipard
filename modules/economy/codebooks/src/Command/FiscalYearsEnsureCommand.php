<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Codebooks\Command;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Economy\Codebooks\FiscalYearsProvisioning;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Denní úloha (tasks/fiscal-years-ensure.md): zajistí fiskální rok k dnešku
 * i rok následující — týmž pravidlem a za týchž podmínek jako `ds-upgrade`
 * ({@see FiscalYearsProvisioning}). Bez ní by zdroj dat, který vznikl po
 * posledním nasazení, měl jen běžný rok a první doklad v novém roce by se
 * nezaúčtoval (`fiscal_period_missing`).
 *
 * Vynechání (režim převodu, vypnuté zakládání výchozích dat, nerozhodnutý
 * první měsíc nebo domácí měna) i rok, který nejde založit pro překryv,
 * končí úspěchem — není to chyba úlohy. Doklad uložený dřív, než rok
 * vznikl, se sám nepřeúčtuje.
 *
 * Úloha cronu slotu `daily` — `cronJobs` v module.jsonc modulu.
 */
class FiscalYearsEnsureCommand extends Command
{
    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
        private readonly ?ConfigRuntime $config = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('fiscal-years-ensure')
            ->setDescription('Zajistí fiskální rok k dnešku i rok následující — denní cron')
            ->addOption('date', null, InputOption::VALUE_REQUIRED, 'Reference date YYYY-MM-DD (default today)');
    }

    protected function getDataSourceDir(): string
    {
        return (string) getcwd();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();
        if ($this->dsConfig === null && !file_exists($dsDir . '/config/main.json')) {
            $output->writeln('<error>Error: Not a Shipard data source directory</error>');
            return Command::FAILURE;
        }

        $dateRaw = $input->getOption('date');
        $today = null;
        if (is_string($dateRaw) && $dateRaw !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateRaw);
            if ($parsed === false || $parsed->format('Y-m-d') !== $dateRaw) {
                $output->writeln('<error>--date must be YYYY-MM-DD</error>');
                return Command::INVALID;
            }
            $today = $parsed;
        }

        $dsConfig     = $this->dsConfig ?? new DataSourceConfig($dsDir);
        $dsConnection = $this->dsConnection ?? new DataSourceConnection($dsConfig);

        $decision = FiscalYearsProvisioning::decide($dsConfig->provisioningMode(), new SettingsStore($dsConnection));
        if (!$decision->allowed()) {
            $output->writeln('Fiscal years: nothing to do — ' . match ($decision->skip) {
                FiscalYearsProvisioning::SKIP_CONVERSION => 'the data source is in the conversion mode',
                FiscalYearsProvisioning::SKIP_PROVISIONING_DISABLED => 'provisioning is disabled (skipProvisioning)',
                default => implode(', ', $decision->missingKeys) . ' not decided yet',
            });
            return Command::SUCCESS;
        }

        $config = $this->config;
        if ($config === null) {
            if (!is_file($dsDir . '/config/configuration/compiled.cs.json')) {
                $output->writeln('Fiscal years: nothing to do — config not compiled yet');
                return Command::SUCCESS;
            }
            $config = ConfigRuntime::load($dsDir, 'cs');
        }

        // `shpd-ds` běží v zóně zdroje dat — „dnes“ je jeho místní den (#179).
        $result = $decision->provisioner($dsConnection, $config)->provision($today);

        $output->writeln(sprintf(
            'Fiscal years: %d created, %d already present',
            $result['fiscalYears']['created'],
            $result['fiscalYears']['existing'],
        ));
        foreach ($result['overlapping'] as $year) {
            $output->writeln(sprintf(
                '<comment>Fiscal year %s (%s – %s) not created — it overlaps an existing fiscal year '
                . 'with different boundaries.</comment>',
                $year['name'],
                $year['dateBegin'],
                $year['dateEnd'],
            ));
        }
        return Command::SUCCESS;
    }
}
