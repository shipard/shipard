<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Pojistka odchozí pošty zdroje dat — sekce `mail.safety` v
 * `config/main.json` (#191 D32, D33, tasks/conversion-outbound-safety.md).
 *
 *   ds-mail-safety [show] [--json]   pojistka serveru, sekce zdroje dat,
 *                                    výsledek a odkud se vzal
 *   ds-mail-safety set <režim> [--redirect-to=<adresa>] [--allow=<adresa|@doména>]…
 *   ds-mail-safety unset             sekci odebere
 *
 * Jediný zápis sekce. Zdroj dat smí pojistku serveru jen zpřísnit: `off`
 * zapsat nejde (vypnutá pojistka zdroje dat je chybějící sekce) a sekce
 * platí, jen když je pojistka serveru `off` — jinak ji `show` hlásí jako
 * ignorovanou. Co pro zdroj dat platí, počítá jen
 * {@see MailSafetyConfig::forDataSource()}.
 */
class DsMailSafetyCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('ds-mail-safety')
             ->setDescription('Show or change the mail safety of the data source (config/main.json mail.safety — it can only tighten the server safety): show [--json] | set <redirect|allowlist|drop> [--redirect-to=<address>] [--allow=<address|@domain>]… | unset')
             ->addArgument('action', InputArgument::OPTIONAL, 'show | set | unset', 'show')
             ->addArgument('mode', InputArgument::OPTIONAL, 'Mode for `set`: redirect | allowlist | drop')
             ->addOption('redirect-to', null, InputOption::VALUE_REQUIRED, 'Address all mail is redirected to (redirect), or the others (allowlist)')
             ->addOption('allow', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Allowed address or @domain (allowlist; can be repeated)')
             ->addOption('json', null, InputOption::VALUE_NONE, 'show: print JSON');
    }

    protected function getDataSourceDir(): string
    {
        return (string) getcwd();
    }

    /** Pojistka serveru — nečitelný `server.json` je `drop` (fail-closed); přepsatelné v testech. */
    protected function serverSafety(): MailSafetyConfig
    {
        return MailSafetyConfig::forServer();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();
        if (!file_exists($dsDir . '/config/main.json')) {
            return $this->fail($output, 'Error: Not a Shipard data source directory');
        }

        try {
            $config = new DataSourceConfig($dsDir);
        } catch (\RuntimeException $e) {
            return $this->fail($output, 'config/main.json is unusable: ' . $e->getMessage());
        }

        $action = (string) $input->getArgument('action');
        return match ($action) {
            'show'  => $this->runShow($config, (bool) $input->getOption('json'), $output),
            'set'   => $this->runSet($dsDir, $input, $output),
            'unset' => $this->runUnset($config, $dsDir, $output),
            default => $this->fail($output, "Unknown action '{$action}'. Use: show [--json] | set <mode> [--redirect-to=…] [--allow=…]… | unset"),
        };
    }

    private function runShow(DataSourceConfig $config, bool $json, OutputInterface $output): int
    {
        $server    = $this->serverSafety();
        $section   = $config->getMailSafetySection();
        $effective = MailSafetyConfig::forDataSource($server, $config);
        $unused    = MailSafetyConfig::unusedSectionReason($server, $section);

        if ($json) {
            $output->writeln(
                (string) json_encode([
                    'server'     => $this->toArray($server),
                    'dataSource' => $section !== null ? $this->toArray($section) : null,
                    'conversion' => $config->isConversion(),
                    'effective'  => $this->toArray($effective),
                    'unused'     => $unused,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
                OutputInterface::OUTPUT_RAW,
            );
            return Command::SUCCESS;
        }

        $output->writeln(sprintf('  %-18s %s', 'Server:', $this->line($server, 'server.json')));
        $output->writeln(sprintf('  %-18s %s', 'Data source:', $section !== null
            ? $this->line($section, 'main.json')
            : 'no mail.safety in main.json'));
        $output->writeln(sprintf('  %-18s %s', 'Conversion mode:', $config->isConversion() ? 'on' : 'off'));
        $output->writeln(sprintf('  %-18s <info>%s</info> — %s', 'Effective:', $effective->summary(), $this->origin($effective)));

        $this->writeUnused($unused, $output);
        if ($section !== null && $section->source === MailSafetyConfig::SOURCE_INVALID) {
            $output->writeln('<comment>  [WARN] the mail.safety section of the data source is invalid — fix it with `ds-mail-safety set`, or remove it with `ds-mail-safety unset`</comment>');
        }
        return Command::SUCCESS;
    }

    private function runSet(string $dsDir, InputInterface $input, OutputInterface $output): int
    {
        $mode = $input->getArgument('mode');
        if (!is_string($mode) || $mode === '') {
            return $this->fail($output, 'Missing mode. Use: set <redirect|allowlist|drop> [--redirect-to=<address>] [--allow=<address|@domain>]…');
        }
        if ($mode === MailSafetyConfig::MODE_OFF) {
            return $this->fail($output, "Mode 'off' cannot be written — a data source cannot switch the mail safety off. Remove the section with: shpd-ds ds-mail-safety unset");
        }

        $raw = ['mode' => $mode];
        $redirectTo = $input->getOption('redirect-to');
        if (is_string($redirectTo)) {
            $raw['redirectTo'] = $redirectTo;
        }
        $allow = array_values((array) $input->getOption('allow'));
        if ($allow !== []) {
            $raw['allow'] = $allow;
        }

        // Týž parser, kterým se sekce čte — neplatná sekce se nezapíše.
        $parsed = MailSafetyConfig::dataSourceSection(['safety' => $raw]);
        if ($parsed === null || $parsed->source === MailSafetyConfig::SOURCE_INVALID) {
            return $this->fail($output, 'Invalid mail safety: ' . ($parsed?->problem ?? 'empty section') . ' — nothing was written.');
        }

        $section = ['mode' => $parsed->mode];
        if ($parsed->redirectTo !== null) {
            $section['redirectTo'] = $parsed->redirectTo;
        }
        if ($parsed->allow !== []) {
            $section['allow'] = $parsed->allow;
        }

        try {
            MainConfigFile::patch($dsDir, static fn (array $config): array => MainConfigPatcher::withMailSafety($config, $section));
        } catch (\RuntimeException $e) {
            return $this->fail($output, $e->getMessage());
        }

        $output->writeln('Mail safety of the data source set: <info>' . $parsed->summary() . '</info>');
        $this->writeEffective($dsDir, $output);
        return Command::SUCCESS;
    }

    private function runUnset(DataSourceConfig $config, string $dsDir, OutputInterface $output): int
    {
        if ($config->getMailSafetySection() === null) {
            $output->writeln('<comment>unchanged</comment> — the data source has no mail.safety section.');
            $this->writeEffective($dsDir, $output);
            return Command::SUCCESS;
        }

        try {
            MainConfigFile::patch($dsDir, static fn (array $raw): array => MainConfigPatcher::withMailSafety($raw, null));
        } catch (\RuntimeException $e) {
            return $this->fail($output, $e->getMessage());
        }

        $output->writeln('Mail safety section of the data source <info>removed</info>.');
        $this->writeEffective($dsDir, $output);
        return Command::SUCCESS;
    }

    /** Po zápisu: co pro zdroj dat platí teď — z nově načteného `main.json`. */
    private function writeEffective(string $dsDir, OutputInterface $output): void
    {
        $config    = new DataSourceConfig($dsDir);
        $server    = $this->serverSafety();
        $effective = MailSafetyConfig::forDataSource($server, $config);

        $output->writeln(sprintf('  Effective: %s — %s', $effective->summary(), $this->origin($effective)));
        if ($effective->source === MailSafetyConfig::SOURCE_CONVERSION) {
            $output->writeln('  The conversion mode keeps mail held (drop) until it ends (shpd-ds ds-conversion off) or the data source gets its own section.');
        }
        $this->writeUnused(MailSafetyConfig::unusedSectionReason($server, $config->getMailSafetySection()), $output);
    }

    private function writeUnused(?string $unused, OutputInterface $output): void
    {
        if ($unused === MailSafetyConfig::UNUSED_OVERRIDDEN) {
            $output->writeln('<comment>  [WARN] the mail.safety section of the data source is ignored — the server safety is not off and a data source can only tighten it</comment>');
        } elseif ($unused === MailSafetyConfig::UNUSED_OFF) {
            $output->writeln("<comment>  [WARN] the mail.safety section of the data source says 'off' and is ignored — a data source cannot switch the safety off; remove it with `ds-mail-safety unset`</comment>");
        }
    }

    private function line(MailSafetyConfig $safety, string $file): string
    {
        return match ($safety->source) {
            MailSafetyConfig::SOURCE_INVALID => "<error>{$safety->summary()} (invalid) — {$safety->problem}</error>",
            MailSafetyConfig::SOURCE_DEFAULT => "{$safety->summary()} (default, no mail.safety in {$file})",
            default                          => "{$safety->summary()} (configured in {$file})",
        };
    }

    private function origin(MailSafetyConfig $effective): string
    {
        return match (true) {
            $effective->source === MailSafetyConfig::SOURCE_CONVERSION  => 'from the conversion mode of the data source',
            $effective->scope === MailSafetyConfig::SCOPE_DATA_SOURCE
                && $effective->source === MailSafetyConfig::SOURCE_INVALID => 'the mail.safety section of the data source is invalid',
            $effective->scope === MailSafetyConfig::SCOPE_DATA_SOURCE   => 'from the mail.safety section of the data source',
            default                                                     => 'from the server',
        };
    }

    /** @return array<string, mixed> */
    private function toArray(MailSafetyConfig $safety): array
    {
        return [
            'mode'       => $safety->mode,
            'source'     => $safety->source,
            'scope'      => $safety->scope,
            'redirectTo' => $safety->redirectTo,
            'allow'      => $safety->allow,
            'problem'    => $safety->problem,
        ];
    }

    private function fail(OutputInterface $output, string $message): int
    {
        $output->writeln("<error>{$message}</error>");
        return Command::FAILURE;
    }
}
