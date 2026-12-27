<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Config\OperatingMode;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * **Zastaralý alias** příkazu `ds-mode` (#56 D11, U5) — zůstává jedno
 * vydání. Režim převodu je od #56 jedna z hodnot režimu zdroje dat
 * (`operatingMode` v `main.json`, {@see DsModeCommand}).
 *
 *   ds-conversion            = ds-mode
 *   ds-conversion on [--yes] = ds-mode conversion [--yes]
 *   ds-conversion off        chyba — režim převodu končí jen `ds-mode live`
 *
 * `show` a `on` volají totéž co `ds-mode` a vypíšou, čím příkaz nahradit.
 * **`off` nic nemění a končí chybou** (#56 D13, U10): pouhé odebrání režimu
 * nechalo ve frontě zprávy a tržby z doby převodu a první zapnutí cronu je
 * poslalo skutečným příjemcům. Konec převodu je přechod do ostrého provozu —
 * `ds-mode live` fronty nejdřív uzavře pod pojistkou převodu.
 */
class DsConversionCommand extends DsModeCommand
{
    protected function configure(): void
    {
        $this->setName('ds-conversion')
             ->setDescription('Deprecated alias of ds-mode — conversion mode of the data source: show | on [--yes]; off no longer works, the conversion mode ends with shpd-ds ds-mode live')
             ->addArgument('action', InputArgument::OPTIONAL, 'show | on', 'show')
             ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Skip the confirmation of `on` on a production server');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();
        $config = $this->loadConfig($dsDir, $output);
        if ($config === null) {
            return Command::FAILURE;
        }

        $action = (string) $input->getArgument('action');
        switch ($action) {
            case 'show':
                $this->deprecated($output, 'shpd-ds ds-mode');
                return $this->runShow($config, $output);
            case 'on':
                $this->deprecated($output, 'shpd-ds ds-mode conversion');
                return $this->runSwitch(OperatingMode::Conversion, $config, $dsDir, $input, $output);
            case 'off':
                // Jen odebrat režim nestačí: fronty z doby převodu by po
                // zapnutí cronu odešly ven (#56 D13).
                return $this->fail($output, 'ds-conversion off no longer ends the conversion mode — nothing was changed. Take the data source into live operation with: shpd-ds ds-mode live (try it first with --dry-run)');
            default:
                return $this->fail($output, "Unknown action '{$action}'. Use: show | on [--yes] — or the command ds-mode.");
        }
    }

    private function deprecated(OutputInterface $output, string $replacement): void
    {
        $output->writeln("<comment>ds-conversion is deprecated — use: {$replacement}</comment>");
    }
}
