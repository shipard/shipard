<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Shipard\Core\Time\DataSourceTimeZone;
use Shipard\Core\Time\ResolvedTimeZone;
use Shipard\Core\Time\TimeZoneException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Časová zóna zdroje dat — `timeZone` v `config/main.json` (#179 D2).
 *
 *   ds-timezone                     show
 *   ds-timezone set <zóna> [--yes]  zapíše klíč; změna zóny s potvrzením
 *
 * V databázi je místní čas zóny zdroje dat a **změna zóny uložené časy
 * nepřevádí** — jejich význam se posune. Proto se `set` na jinou zónu ptá
 * (bez terminálu projde jen s `--yes`). Zápis téže zóny, která dosud platila
 * jako výchozí zóna země, nic neposouvá a neptá se: jen ji v `main.json`
 * zafixuje (zdroj `country` → `config`).
 *
 * Příkaz běží i se zónou, kterou nejde určit — je to cesta k nápravě
 * ({@see \Shipard\Cli\ShipardApplication::TIME_ZONE_EXEMPT}).
 */
class DsTimezoneCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('ds-timezone')
             ->setDescription('Show or change the time zone of the data source (config/main.json timeZone): show | set <IANA zone> [--yes] — stored times are not converted')
             ->addArgument('action', InputArgument::OPTIONAL, 'show | set', 'show')
             ->addArgument('zone', InputArgument::OPTIONAL, 'IANA time zone name for `set` (e.g. Europe/Prague)')
             ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Skip the confirmation of a time zone change');
    }

    protected function getDataSourceDir(): string
    {
        return getcwd();
    }

    protected function getModulePathResolver(): ModulePathResolver
    {
        $main = dirname(__DIR__, 3) . '/modules';
        try {
            $cfg = new ServerConfig();
            $cfg->load();
            return ModulePathResolver::fromServerConfig($cfg, $main);
        } catch (\Throwable) {
            return new ModulePathResolver([$main]);
        }
    }

    /** Stdin je terminál — dotaz nesmí zodpovědět přesměrovaný vstup (vzor `ds-class`). */
    protected function stdinIsTerminal(): bool
    {
        return \defined('STDIN') && @stream_isatty(STDIN);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();
        if (!file_exists($dsDir . '/config/main.json')) {
            $output->writeln('<error>Error: Not a Shipard data source directory</error>');
            return Command::FAILURE;
        }

        try {
            $config = new DataSourceConfig($dsDir);
        } catch (\RuntimeException $e) {
            return $this->fail($output, 'config/main.json is unusable: ' . $e->getMessage());
        }

        $action = (string) $input->getArgument('action');
        return match ($action) {
            'show' => $this->runShow($config, $output),
            'set' => $this->runSet($config, $dsDir, $input, $output),
            default => $this->fail($output, "Unknown action '{$action}'. Use: show | set <zone> [--yes]"),
        };
    }

    private function current(DataSourceConfig $config): ResolvedTimeZone|TimeZoneException
    {
        try {
            return DataSourceTimeZone::resolve($config, $this->getModulePathResolver());
        } catch (TimeZoneException $e) {
            return $e;
        }
    }

    private function runShow(DataSourceConfig $config, OutputInterface $output): int
    {
        $current = $this->current($config);
        if ($current instanceof TimeZoneException) {
            $output->writeln('<error>' . $current->getMessage() . '</error>');
            $output->writeln('  The API answers 503 and shpd-ds refuses commands until the time zone is valid.');
            $output->writeln('  Fix it with: shpd-ds ds-timezone set <IANA zone, e.g. Europe/Prague>');
            return Command::FAILURE;
        }

        $output->writeln(sprintf('  %-12s <info>%s</info>', 'Time zone:', $current->zone));
        $output->writeln(sprintf('  %-12s %s', 'Source:', $current->source === ResolvedTimeZone::SOURCE_CONFIG
            ? 'config (config/main.json timeZone)'
            : "country (default time zone of country '{$config->getCountry()}'; main.json has no timeZone)"));
        $output->writeln(sprintf('  %-12s %s', 'Now:', (new \DateTimeImmutable('now', new \DateTimeZone($current->zone)))->format('Y-m-d H:i:s P')));
        return Command::SUCCESS;
    }

    private function runSet(DataSourceConfig $config, string $dsDir, InputInterface $input, OutputInterface $output): int
    {
        $zone = $input->getArgument('zone');
        if (!is_string($zone) || $zone === '') {
            return $this->fail($output, 'Missing time zone. Use: shpd-ds ds-timezone set <IANA zone, e.g. Europe/Prague>');
        }
        if (!DataSourceTimeZone::isValid($zone)) {
            return $this->fail($output, "'{$zone}' is not a valid IANA time zone name (e.g. Europe/Prague, UTC; offsets and abbreviations are not accepted).");
        }

        $current = $this->current($config);
        $currentZone = $current instanceof ResolvedTimeZone ? $current->zone : null;

        if ($current instanceof ResolvedTimeZone && $currentZone === $zone && $current->source === ResolvedTimeZone::SOURCE_CONFIG) {
            $output->writeln("<comment>unchanged</comment> — the time zone is already {$zone} (config).");
            return Command::SUCCESS;
        }

        // Jiná zóna (nebo dosud žádná platná) mění význam uložených časů —
        // potvrzuje člověk u klávesnice, skript jen s výslovným --yes.
        if ($currentZone !== $zone && !$input->getOption('yes')) {
            if (!$input->isInteractive() || !$this->stdinIsTerminal()) {
                return $this->fail($output, 'Changing the time zone needs a confirmation — run the command in a terminal, or pass --yes.');
            }
            $question = new ConfirmationQuestion(sprintf(
                "Data source '%s' (%s): time zone %s → %s. Stored times are NOT converted — they are local times and their meaning shifts with the zone. Change the time zone? [y/N] ",
                $config->getName(),
                $config->getId(),
                $currentZone ?? '(invalid)',
                $zone,
            ), false);
            if (!$this->getHelper('question')->ask($input, $output, $question)) {
                $output->writeln('Aborted.');
                return Command::SUCCESS;
            }
        }

        try {
            MainConfigFile::patch($dsDir, static fn (array $raw): array => MainConfigPatcher::withTimeZone($raw, $zone));
        } catch (\RuntimeException $e) {
            return $this->fail($output, $e->getMessage());
        }

        $output->writeln("Time zone set to <info>{$zone}</info> (config).");
        if ($currentZone === $zone) {
            $output->writeln('  It was the default time zone of the country already — nothing shifts.');
        } else {
            $output->writeln('<comment>  Stored times were not converted — their meaning shifted with the zone.</comment>');
        }
        return Command::SUCCESS;
    }

    private function fail(OutputInterface $output, string $message): int
    {
        $output->writeln("<error>{$message}</error>");
        return Command::FAILURE;
    }
}
