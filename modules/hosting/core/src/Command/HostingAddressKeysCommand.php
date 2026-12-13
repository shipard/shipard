<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\Command;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyAudit;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyAuditResult;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyOwners;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyRegistry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds hosting-address-keys check [--json] | rebuild [--dry-run]`
 * (#191 D29, docs/hosting.md §5.3c): registr adresních klíčů proti
 * tabulkám vlastníků z konfigurace zdroje dat. `check` vypíše rozdíly
 * a skončí 1, když nějaký je; `rebuild` doplní chybějící a smaže osiřelé
 * (kolize dvou vlastníků jen vypíše a nic nezapíše). Logika je
 * v {@see AddressKeyAudit}.
 */
class HostingAddressKeysCommand extends Command
{
    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('hosting-address-keys')
             ->setDescription('Check or rebuild the hosting address key registry against its owners')
             ->addArgument('action', InputArgument::REQUIRED, 'check | rebuild')
             ->addOption('json', null, InputOption::VALUE_NONE, 'Output the check result as JSON')
             ->addOption('dry-run', null, InputOption::VALUE_NONE, 'rebuild: only print what would change');
    }

    protected function getDataSourceDir(): string
    {
        return getcwd();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();
        if ($this->dsConfig === null && !file_exists($dsDir . '/config/main.json')) {
            $output->writeln('<error>Error: Not a Shipard data source directory</error>');
            return Command::FAILURE;
        }
        $action = (string) $input->getArgument('action');
        if (!in_array($action, ['check', 'rebuild'], true)) {
            $output->writeln("<error>Error: unknown action '{$action}' — use check or rebuild</error>");
            return Command::FAILURE;
        }

        $dsConfig = $this->dsConfig ?? new DataSourceConfig($dsDir);
        $db = $this->dsConnection ?? new DataSourceConnection($dsConfig);
        $audit = new AddressKeyAudit($db, $this->createOwners($dsConfig), new AddressKeyRegistry($db));

        try {
            $result = $audit->check();
        } catch (\RuntimeException $e) {
            $output->writeln('<error>Error: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if ($action === 'check') {
            if ((bool) $input->getOption('json')) {
                $output->writeln((string) json_encode($result->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            } else {
                $this->printResult($output, $result);
            }
            return $result->isClean() ? Command::SUCCESS : Command::FAILURE;
        }

        $this->printResult($output, $result);
        if ($result->isClean()) {
            $output->writeln('<info>Nothing to rebuild.</info>');
            return Command::SUCCESS;
        }
        if ($result->conflicts !== []) {
            $output->writeln('<error>Conflicts between owners — nothing written. Resolve them in the owner tables first.</error>');
            return Command::FAILURE;
        }
        $dryRun = (bool) $input->getOption('dry-run');
        $summary = $audit->rebuild($result, $dryRun);
        $output->writeln(sprintf(
            '%s deleted %d, created %d, kind updated %d',
            $dryRun ? '<comment>Dry run:</comment> would have' : '<info>Rebuilt:</info>',
            $summary['deleted'],
            $summary['created'],
            $summary['updated'],
        ));
        return Command::SUCCESS;
    }

    /** Vlastníci z konfigurace zdroje dat (přepsatelné v testech). */
    protected function createOwners(DataSourceConfig $dsConfig): AddressKeyOwners
    {
        return AddressKeyOwners::fromConfig(
            ConfigRuntime::load($dsConfig->getDataSourceDir(), $dsConfig->getDefaultLanguage()),
        );
    }

    private function printResult(OutputInterface $output, AddressKeyAuditResult $result): void
    {
        $output->writeln(sprintf('Expected keys: %d', $result->expected));
        if ($result->isClean()) {
            $output->writeln('<info>Registry matches its owners.</info>');
            return;
        }
        foreach ($result->missing as $e) {
            $output->writeln(sprintf('  <comment>missing</comment>     %s (%s) — %s row %d', $e['key'], $e['kind'], $e['owner'], $e['owner_id']));
        }
        foreach ($result->orphaned as $r) {
            $output->writeln(sprintf('  <comment>orphaned</comment>    %s (%s) — %s row %d', $r['key'], $r['kind'], $r['owner'], $r['owner_id']));
        }
        foreach ($result->wrongOwner as $w) {
            $output->writeln(sprintf(
                '  <comment>wrong owner</comment> %s — held by %s row %d, expected %s row %d',
                $w['row']['key'],
                $w['row']['owner'],
                $w['row']['owner_id'],
                $w['expected']['owner'],
                $w['expected']['owner_id'],
            ));
        }
        foreach ($result->wrongKind as $w) {
            $output->writeln(sprintf('  <comment>wrong kind</comment>  %s — %s, expected %s', $w['row']['key'], $w['row']['kind'], $w['expected']['kind']));
        }
        foreach ($result->conflicts as $c) {
            $holders = array_map(static fn (array $h): string => "{$h['owner']} row {$h['owner_id']}", $c['holders']);
            $output->writeln(sprintf('  <error>conflict</error>    %s — wanted by %s', $c['key'], implode(' and ', $holders)));
        }
    }
}
