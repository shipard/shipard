<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Command;

use Shipard\Api\DocumentLoader;
use Shipard\Api\TableLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Core\Server\FileOwnership;
use Shipard\Module\Hosting\Legacy\LegacyKeys;
use Shipard\Module\Hosting\Legacy\LegacySystems;
use Shipard\Module\Hosting\Legacy\MailKeys\MailKeyService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds hosting-legacy-mail-keys generate [--system] | export --output
 * [--system] [--all] | confirm <potvrzení>… | status [--json]` (#191 D23,
 * D25; `docs/hosting.md` §5.3c → Poštovní klíče). Logika je
 * v {@see MailKeyService}, příkaz čte argumenty, píše soubor a vypisuje.
 *
 * Hodnota klíče nejde do výpisu nikdy; soubor hashů má práva 0600 a leží-li
 * v adresáři zdroje dat, dostane jeho vlastníka. Exit 1 = chyba; u `status`
 * i řádek, jehož poštu by router odmítl.
 */
class HostingLegacyMailKeysCommand extends Command
{
    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('hosting-legacy-mail-keys')
             ->setDescription('Mail keys of legacy data sources: generate, export hashes, confirm deployment, status')
             ->addArgument('action', InputArgument::REQUIRED, 'generate | export | confirm | status')
             ->addArgument('files', InputArgument::IS_ARRAY, 'confirm: receipt files (' . MailKeyService::RECEIPT_FORMAT . ')')
             ->addOption('system', null, InputOption::VALUE_REQUIRED, 'generate / export: only this system')
             ->addOption('output', null, InputOption::VALUE_REQUIRED, 'export: path of the hashes file (written 0600)')
             ->addOption('all', null, InputOption::VALUE_NONE, 'export: all keys, not only the ones not deployed yet')
             ->addOption('json', null, InputOption::VALUE_NONE, 'status: print as JSON');
    }

    protected function getDataSourceDir(): string
    {
        return (string) getcwd();
    }

    protected function buildResolver(): ModulePathResolver
    {
        try {
            $sc = new ServerConfig();
            $sc->load();
            return ModulePathResolver::fromServerConfig($sc, dirname(__DIR__, 5) . '/modules');
        } catch (\Throwable) {
            return new ModulePathResolver([dirname(__DIR__, 5) . '/modules']);
        }
    }

    /**
     * Služba klíčů — testy podstrčí vlastní.
     *
     * @return MailKeyService|string služba, nebo chyba
     */
    protected function services(): MailKeyService|string
    {
        $dsDir = $this->getDataSourceDir();
        if ($this->dsConfig === null && !file_exists($dsDir . '/config/main.json')) {
            return 'Not a Shipard data source directory';
        }
        $dsConfig = $this->dsConfig ?? new DataSourceConfig($dsDir);
        $connection = $this->dsConnection ?? new DataSourceConnection($dsConfig);
        if (!in_array(LegacyKeys::TABLE, $connection->getAllTableNames(), true)) {
            return 'hosting.legacy is not active — table ' . LegacyKeys::TABLE . ' does not exist (enable the addon and run ds-upgrade).';
        }

        $language = $dsConfig->getDefaultLanguage();
        $config = ConfigRuntime::load($dsDir, $language);
        $resolver = $this->buildResolver();
        $tables = TableLoader::load($dsConfig, $resolver, $language);
        $definition = $tables[LegacyKeys::TABLE] ?? null;
        if ($definition === null) {
            return 'Table definition ' . LegacyKeys::TABLE . ' not found.';
        }
        $gateway = new TableGateway(
            LegacyKeys::TABLE,
            $connection->getDibiConnection(),
            DocumentLoader::load($dsConfig, $resolver),
            $definition->childTables,
            $config,
            $dsConfig,
            null,
            $definition->docStates,
            $definition,
        );
        return new MailKeyService($connection, $gateway, DsSecretCipher::forConfig($dsConfig), LegacySystems::fromConfig($config));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');
        if (!in_array($action, ['generate', 'export', 'confirm', 'status'], true)) {
            return $this->fail($output, "unknown action '{$action}' — use generate, export, confirm or status");
        }
        $service = $this->services();
        if (is_string($service)) {
            return $this->fail($output, $service);
        }
        $system = $input->getOption('system');
        $system = is_string($system) && $system !== '' ? $system : null;

        try {
            return match ($action) {
                'generate' => $this->generate($service, $system, $output),
                'export' => $this->export($service, $system, (bool) $input->getOption('all'), $input->getOption('output'), $output),
                'confirm' => $this->confirm($service, (array) $input->getArgument('files'), $output),
                default => $this->status($service, (bool) $input->getOption('json'), $output),
            };
        } catch (\RuntimeException $e) {
            return $this->fail($output, $e->getMessage());
        }
    }

    private function generate(MailKeyService $service, ?string $system, OutputInterface $output): int
    {
        $result = $service->generate($system);
        $output->writeln(sprintf('Generated mail keys: %d', count($result['generated'])));
        if ($result['generated'] !== []) {
            $output->writeln('Data sources: ' . implode(', ', $result['generated']));
            $output->writeln('Next: export the hashes (export --output=<file>) and deploy them on the legacy servers.');
        }
        return Command::SUCCESS;
    }

    private function export(MailKeyService $service, ?string $system, bool $all, mixed $outputPath, OutputInterface $output): int
    {
        if (!is_string($outputPath) || $outputPath === '') {
            return $this->fail($output, 'export needs --output=<file>');
        }
        $payload = $service->export($system, $all, $this->now());
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->writeFile($outputPath, $json . "\n", $this->getDataSourceDir());
        $output->writeln(sprintf('Exported %d key hash(es) of system %s to %s', count($payload['keys']), $payload['system'], $outputPath));
        return Command::SUCCESS;
    }

    /** @param list<string> $files */
    private function confirm(MailKeyService $service, array $files, OutputInterface $output): int
    {
        if ($files === []) {
            return $this->fail($output, 'confirm needs at least one receipt file');
        }
        $failed = false;
        foreach ($files as $file) {
            $raw = is_file($file) ? @file_get_contents($file) : false;
            if ($raw === false) {
                $output->writeln("<error>{$file}: cannot read</error>");
                $failed = true;
                continue;
            }
            try {
                $receipt = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                $output->writeln("<error>{$file}: not valid JSON — {$e->getMessage()}</error>");
                $failed = true;
                continue;
            }
            $result = $service->confirm($receipt, $this->now());
            $output->writeln(sprintf('%s: system %s, server %s', $file, $result['system'], $result['server'] !== '' ? $result['server'] : '?'));
            foreach ($result['errors'] as $error) {
                $output->writeln("<error>  {$error}</error>");
                $failed = true;
            }
            $output->writeln(sprintf(
                '  confirmed %d, already confirmed %d, mismatched %d, unknown %d, not on server %d',
                count($result['confirmed']),
                count($result['alreadyConfirmed']),
                count($result['mismatched']),
                count($result['unknown']),
                $result['notHere'],
            ));
            if ($result['mismatched'] !== []) {
                $output->writeln('<comment>  Hash does not match the current key: ' . implode(', ', $result['mismatched']) . '</comment>');
            }
            if ($result['unknown'] !== []) {
                $output->writeln('<comment>  Unknown sourceId: ' . implode(', ', $result['unknown']) . '</comment>');
            }
        }
        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    private function status(MailKeyService $service, bool $json, OutputInterface $output): int
    {
        $status = $service->status();
        if ($json) {
            $output->writeln((string) json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $c = $status['counts'];
            $output->writeln(sprintf('Ready for the router: %d', $c['ready']));
            $output->writeln(sprintf('Blocking: concept %d, without key %d, key not deployed %d', $c['concept'], $c['noKey'], $c['notDeployed']));
            foreach ($status['blocking'] as $row) {
                $output->writeln(sprintf('  %-14s %s/%s', $row['reason'], $row['system'], $row['sourceId']));
            }
            if ($status['blocking'] === []) {
                $output->writeln('<info>Every live legacy data source would be routed.</info>');
            }
        }
        return $status['blocking'] === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /** Čas hostingu (test přepíše). */
    protected function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }

    /**
     * Soubor hashů: dočasný soubor vedle cíle, 0600, vlastník zdroje dat,
     * leží-li cíl v jeho adresáři, atomický `rename`.
     */
    protected function writeFile(string $path, string $content, string $dsDir): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            throw new \RuntimeException("Directory {$dir} does not exist.");
        }
        $tmp = $dir . '/.' . basename($path) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $content) === false) {
            throw new \RuntimeException("Cannot write {$tmp}.");
        }
        try {
            chmod($tmp, 0600);
            $realDs = realpath($dsDir);
            $realDir = realpath($dir);
            if ($realDs !== false && $realDir !== false && str_starts_with($realDir . '/', rtrim($realDs, '/') . '/')) {
                (new FileOwnership())->matchTo($tmp, FileOwnership::dataSourceReference($realDs));
            }
            if (!rename($tmp, $path)) {
                throw new \RuntimeException("Cannot move {$tmp} to {$path}.");
            }
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e instanceof \RuntimeException ? $e : new \RuntimeException($e->getMessage(), 0, $e);
        }
    }

    private function fail(OutputInterface $output, string $message): int
    {
        $output->writeln("<error>Error: {$message}</error>");
        return Command::FAILURE;
    }
}
