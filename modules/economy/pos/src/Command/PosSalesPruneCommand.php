<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Command;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Economy\Pos\Sale\SaleStore;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Úklid opuštěných prodejů kasy (#222 U18): rozpracované prodeje beze změny
 * 7 dní. Na dokončené nesahá — o těch rozhodne task s úhradou. Spouští se
 * jednou denně z cronu; když není co mazat, nic nevypíše.
 */
class PosSalesPruneCommand extends Command
{
    /** Kolik dní beze změny rozpracovaný prodej přežije. */
    public const int RETENTION_DAYS = 7;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock místní čas zdroje dat; výchozí hodiny procesu `shpd-ds` */
    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
        private readonly ?\Closure $clock = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('pos-sales-prune')
             ->setDescription('Remove abandoned point of sale sales in progress')
             ->addOption(
                 'days',
                 null,
                 InputOption::VALUE_REQUIRED,
                 'Remove sales in progress unchanged for this many days',
                 (string) self::RETENTION_DAYS,
             );
    }

    protected function getDataSourceDir(): string
    {
        return (string) getcwd();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();
        if ($this->dsConnection === null && $this->dsConfig === null && !file_exists($dsDir . '/config/main.json')) {
            $output->writeln('<error>Error: Not a Shipard data source directory</error>');
            return Command::FAILURE;
        }

        $raw = (string) $input->getOption('days');
        if (preg_match('/^[1-9][0-9]{0,4}$/D', $raw) !== 1) {
            $output->writeln('<error>Error: --days must be a positive integer</error>');
            return Command::FAILURE;
        }
        $days = (int) $raw;

        $db = $this->dsConnection ?? new DataSourceConnection($this->dsConfig ?? new DataSourceConfig($dsDir));
        // `shpd-ds` běží v zóně zdroje dat, hodiny procesu jsou jeho místní čas (#179).
        $now = $this->clock !== null ? ($this->clock)() : new \DateTimeImmutable();
        $removed = (new SaleStore($db))->prune($now->modify('-' . $days . ' days'));

        if ($removed > 0 || $output->isVerbose()) {
            $output->writeln("Removed {$removed} sales in progress unchanged for {$days} days.");
        }
        return Command::SUCCESS;
    }
}
