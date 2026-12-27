<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Mail\MailSafetyConfig;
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
 *   ds-conversion off        ukončí režim převodu, nic dalšího nespouští
 *
 * `show` a `on` volají totéž co `ds-mode`. `off` se chová jako dřív: jen
 * odebere režim — výchozí data Shipardu doplní až další `ds-upgrade`
 * (provisionery jsou idempotentní) a s režimem končí i jeho výchozí `drop`
 * odchozí pošty a evidence tržeb (#191 D33, D34); vlastní `mail.safety`
 * zdroje dat zůstává a příkaz ho vypíše. Nahradí ho `ds-mode live`
 * (tasks/ds-go-live.md). Každé použití vypíše, čím příkaz nahradit.
 */
class DsConversionCommand extends DsModeCommand
{
    protected function configure(): void
    {
        $this->setName('ds-conversion')
             ->setDescription('Deprecated alias of ds-mode — conversion mode of the data source: show | on [--yes] | off')
             ->addArgument('action', InputArgument::OPTIONAL, 'show | on | off', 'show')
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
                // Náhrada (`ds-mode live`) přijde až s přechodem do ostrého
                // provozu — do té doby je `off` jediná cesta z převodu.
                $output->writeln('<comment>ds-conversion is deprecated — `off` works until shpd-ds ds-mode live replaces it</comment>');
                return $this->runOff($config, $dsDir, $output);
            default:
                return $this->fail($output, "Unknown action '{$action}'. Use: show | on [--yes] | off — or the command ds-mode.");
        }
    }

    private function deprecated(OutputInterface $output, string $replacement): void
    {
        $output->writeln("<comment>ds-conversion is deprecated — use: {$replacement}</comment>");
    }

    private function runOff(DataSourceConfig $config, string $dsDir, OutputInterface $output): int
    {
        if (!$config->isConversion()) {
            $output->writeln('<comment>unchanged</comment> — the conversion mode is already off.');
            return Command::SUCCESS;
        }

        $exit = $this->writeMode(OperatingMode::Live, OperatingMode::Conversion, $dsDir, $output);
        if ($exit !== null) {
            return $exit;
        }

        $output->writeln('Conversion mode switched <info>off</info>. Nothing else was run.');
        // S režimem převodu končí i jeho pojistky ven (#191 D33, D34).
        $output->writeln('  The default hold (drop) of outbound mail and of sales registration messages ends with the conversion mode.');
        $ownSafety = (new DataSourceConfig($dsDir))->getMailSafetySection();
        if ($ownSafety !== null) {
            $output->writeln(sprintf(
                '  The data source keeps its own mail safety: <comment>%s</comment>%s (shpd-ds ds-mail-safety).',
                $ownSafety->summary(),
                $ownSafety->source === MailSafetyConfig::SOURCE_INVALID ? ' (invalid)' : '',
            ));
        }
        if ($config->hasSkipProvisioningFlag()) {
            $output->writeln('<comment>  main.json still has skipProvisioning — ds-upgrade keeps provisioning off (1:1 import).</comment>');
        } else {
            $output->writeln('  The next shpd-ds ds-upgrade adds the default data of Shipard — provisioners are idempotent and add only what is missing.');
        }
        return Command::SUCCESS;
    }
}
