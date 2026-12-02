<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\SourceLimitReached;
use Shipard\Module\Imports\Core\Raw\SourceState;
use Shipard\Module\Imports\Core\Transport\ImportSourceSettings;
use Shipard\Module\Imports\Core\Transport\PairingResolver;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds raw-source list|set|unset` — párování zdroje převodu se vzdáleným
 * zdrojem (#185 D54, task U4). Párování žije v sekci `importSources`
 * v `main.json` a **zapisuje ho jen tento příkaz**; aplikace ho jen čte.
 *
 *  - `list [--json]` — spárované zdroje: druh přenosu, nastavení, nabídka
 *    konektoru a stav zdroje převodu; k tomu zdroje evidence bez párování.
 *  - `set <kód> --transport=<druh> [--setting=<klíč>=<hodnota>]…` — ověří
 *    párování proti nabídce konektoru a registru přenosů (D51) a zapíše ho.
 *    Zdroj převodu, který v evidenci chybí, založí.
 *  - `unset <kód>` — odebere párování. Evidence ani surová vrstva se nemění.
 */
class RawSourceCommand extends RawCommand
{
    private const ACTIONS = ['list', 'set', 'unset'];

    protected function configure(): void
    {
        $this->setName('raw-source')
             ->setDescription('Pair an import source with its remote source for the automatic transfer of snapshots (list | set | unset)')
             ->addArgument('action', InputArgument::REQUIRED, 'list | set | unset')
             ->addArgument('code', InputArgument::OPTIONAL, 'Source code <kind>-<id> (set, unset)')
             ->addOption('transport', null, InputOption::VALUE_REQUIRED, 'Transport type offered by the connector (set)')
             ->addOption('setting', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Setting of the transport as <key>=<value>; may repeat (set)')
             ->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON (list)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->dataSource($output);
        if ($config === null) {
            return Command::FAILURE;
        }
        $action = (string) $input->getArgument('action');
        if (!in_array($action, self::ACTIONS, true)) {
            return $this->fail($output, "Unknown action '{$action}' — expected list, set or unset");
        }
        $this->configureLogging($config, 'cli: raw-source');

        if ($action === 'list') {
            return $this->list($config, $input, $output);
        }

        $argument = $input->getArgument('code');
        if (!is_string($argument) || $argument === '') {
            return $this->fail($output, "raw-source {$action} expects the source code <kind>-<id>");
        }
        $code = $this->sourceCode($argument, $output);
        if ($code === null) {
            return Command::FAILURE;
        }
        return $action === 'set'
            ? $this->set($config, $code, $input, $output)
            : $this->unset($config, $code, $output);
    }

    // ── list ───────────────────────────────────────────────────────────────

    private function list(DataSourceConfig $config, InputInterface $input, OutputInterface $output): int
    {
        try {
            $resolver = $this->pairingResolver($config);
        } catch (\RuntimeException | \LogicException $e) {
            return $this->fail($output, $e->getMessage());
        }
        $settings = ImportSourceSettings::fromConfig($config);
        $registry = $this->registry($config);

        $registered = [];
        foreach ($registry->sources() as $row) {
            $registered[(string) $row['code']] = $row;
        }

        $sources = [];
        foreach ($settings->all() as $key => $pairing) {
            $resolved = $resolver->check($pairing->source, $pairing->transport, $pairing->settings);
            $sources[$key] = [
                'code' => $key,
                'transport' => $pairing->transport,
                'settings' => (object) $pairing->settings,
                'offers' => $resolver->offeredTypes($pairing->source->kind),
                'source' => $this->sourceState($config, $registered[$key] ?? null),
                'problems' => $resolved->problems,
            ];
        }
        // Zdroje evidence bez párování — načítají se ručně.
        foreach ($registered as $key => $row) {
            if (isset($sources[$key]) || isset($settings->problems()[$key])) {
                continue;
            }
            $sources[$key] = [
                'code' => $key,
                'transport' => null,
                'settings' => (object) [],
                'offers' => $resolver->offeredTypes((string) $row['source_kind']),
                'source' => $this->sourceState($config, $row),
                'problems' => [],
            ];
        }
        ksort($sources);
        $sources = array_values($sources);
        $invalid = $settings->problems();

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(
                ['sources' => $sources, 'invalid' => (object) $invalid],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE,
            ));
            return Command::SUCCESS;
        }

        if ($sources === [] && $invalid === []) {
            $output->writeln('No import source is paired and none is registered — pair one with shpd-ds raw-source set <code> --transport=<type>.');
            return Command::SUCCESS;
        }
        foreach ($sources as $index => $source) {
            if ($index > 0) {
                $output->writeln('');
            }
            $output->writeln("<info>{$source['code']}</info>");
            if ($source['transport'] === null) {
                $output->writeln('  Transport: not paired — snapshots are loaded by hand (shpd-ds raw-load)');
            } else {
                $output->writeln("  Transport: {$source['transport']}");
                foreach ((array) $source['settings'] as $name => $value) {
                    $output->writeln("    {$name} = {$value}", OutputInterface::OUTPUT_RAW);
                }
            }
            $output->writeln('  Connector: ' . match (true) {
                $source['offers'] === null => 'missing in this data source',
                $source['offers'] === [] => 'offers no transport (manual loading only)',
                default => 'offers ' . implode(', ', $source['offers']),
            });
            $state = $source['source'];
            $output->writeln('  Source:    ' . ($state === null
                ? 'not registered yet'
                : $state['state'] . ($state['activeSnapshot'] === null ? ', no active snapshot' : ', active snapshot ' . $state['activeSnapshot'])));
            foreach ($source['problems'] as $problem) {
                $output->writeln('  <error>Problem: ' . OutputFormatter::escape($problem) . '</error>');
            }
        }
        foreach ($invalid as $key => $problems) {
            $output->writeln('');
            $output->writeln('<error>Invalid item of importSources in config/main.json' . ($key === '' ? '' : " '" . OutputFormatter::escape((string) $key) . "'") . ':</error>');
            foreach ($problems as $problem) {
                $output->writeln('  - ' . $problem, OutputInterface::OUTPUT_RAW);
            }
        }
        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed>|null $row řádek zdroje převodu
     * @return array{state: string, activeSnapshot: ?int}|null
     */
    private function sourceState(DataSourceConfig $config, ?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $active = $this->registry($config)->activeSnapshot((int) $row['id']);
        return ['state' => (string) $row['state'], 'activeSnapshot' => $active === null ? null : (int) $active['id']];
    }

    // ── set ────────────────────────────────────────────────────────────────

    private function set(DataSourceConfig $config, SourceCode $code, InputInterface $input, OutputInterface $output): int
    {
        $transport = $input->getOption('transport');
        if (!is_string($transport) || $transport === '') {
            return $this->fail($output, 'raw-source set expects --transport=<type>');
        }

        $settings = [];
        foreach ((array) $input->getOption('setting') as $raw) {
            $raw = (string) $raw;
            $separator = strpos($raw, '=');
            if ($separator === false || $separator === 0) {
                return $this->fail($output, OutputFormatter::escape("--setting expects <key>=<value>, got '{$raw}'"));
            }
            $name = substr($raw, 0, $separator);
            $value = substr($raw, $separator + 1);
            if (array_key_exists($name, $settings)) {
                return $this->fail($output, OutputFormatter::escape("--setting '{$name}' is given twice"));
            }
            $problem = ImportSourceSettings::settingProblem($name, $value);
            if ($problem !== null) {
                return $this->fail($output, OutputFormatter::escape('--setting: ' . $problem));
            }
            $settings[$name] = $value;
        }

        try {
            $resolved = $this->pairingResolver($config)->check($code, $transport, $settings);
        } catch (\RuntimeException | \LogicException $e) {
            return $this->fail($output, $e->getMessage());
        }
        if ($resolved->problems !== []) {
            $output->writeln('<error>Error: ' . OutputFormatter::escape("Source {$code} cannot be paired over '{$transport}':") . '</error>');
            foreach ($resolved->problems as $problem) {
                $output->writeln('  - ' . $problem, OutputInterface::OUTPUT_RAW);
            }
            return Command::FAILURE;
        }

        $registry = $this->registry($config);
        $source = $registry->findSource($code);
        if ($source !== null && (string) $source['state'] === SourceState::Locked->value) {
            return $this->fail($output, "Source {$code} is locked — it accepts no further snapshot, so there is nothing to pair.");
        }
        if ($source === null) {
            // Párování by zdroj převodu založilo — vedle jiného otevřeného
            // nevznikne (#185 D75); `main.json` se proto ani nezapíše.
            try {
                $registry->refuseSecondOpenSource($code);
            } catch (SourceLimitReached $e) {
                return $this->fail($output, $e->getMessage());
            }
        }

        try {
            MainConfigFile::patch(
                $config->getDataSourceDir(),
                static fn (array $main): array => ImportSourceSettings::withPairing($main, $code, $transport, $settings),
                $this->fileOwnership(),
            );
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return $this->fail($output, 'Cannot write config/main.json: ' . $e->getMessage());
        }

        // Zdroj převodu je v přehledu převodu vidět už před prvním snímkem.
        $created = false;
        if ($source === null) {
            $registry->createSource($code, null);
            $created = true;
        }

        ErrorLogger::info('raw source paired', ['source' => $code->code(), 'transport' => $transport, 'settings' => array_keys($settings)]);
        $output->writeln("<info>Source {$code} is paired over {$transport}.</info>");
        foreach ($settings as $name => $value) {
            $output->writeln("  {$name} = {$value}", OutputInterface::OUTPUT_RAW);
        }
        if ($created) {
            $output->writeln('The import source was registered — it has no snapshot yet.');
        }
        $output->writeln("Check the connection: shpd-ds raw-fetch {$code} --dry-run");
        return Command::SUCCESS;
    }

    // ── unset ──────────────────────────────────────────────────────────────

    private function unset(DataSourceConfig $config, SourceCode $code, OutputInterface $output): int
    {
        $section = $config->section(ImportSourceSettings::SECTION);
        if (!is_array($section) || !array_key_exists($code->code(), $section)) {
            $output->writeln("Source {$code} is not paired. No changes made.");
            return Command::SUCCESS;
        }
        try {
            MainConfigFile::patch(
                $config->getDataSourceDir(),
                static fn (array $main): array => ImportSourceSettings::withoutPairing($main, $code),
                $this->fileOwnership(),
            );
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return $this->fail($output, 'Cannot write config/main.json: ' . $e->getMessage());
        }

        ErrorLogger::info('raw source unpaired', ['source' => $code->code()]);
        $output->writeln("<info>Source {$code} is no longer paired.</info> Its snapshots, attachments and maps are unchanged.");
        return Command::SUCCESS;
    }
}
