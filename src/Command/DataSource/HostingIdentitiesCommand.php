<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Auth\UserIdentities;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Server\HostingSyncRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Snímek identit hostingu ve zdroji dat (#44 D12) — kdo se sem přihlašuje
 * Shipard účtem a s jakou rolí. Jen čte.
 *
 * Provider hostingu je položka `auth.providers` s id
 * {@see HostingSyncRunner::PROVIDER_ID}; snímek nese jeho issuer a účty
 * aktivních ne-systémových uživatelů s tímto issuerem. Role je `admin`
 * u správce zdroje dat, jinak `member`. **Nic dalšího ven nejde** — login,
 * jméno ani e-mail uživatele zdroje dat hosting nedostane (D1).
 *
 * S `--json` je stdout jediný řádek s objektem
 * `{"issuer": "…"|null, "users": [{"sub": "12", "role": "admin"}]}` (chyby
 * jdou na stderr) — strojové rozhraní pro agenta `hosting-sync`. Zdroj dat
 * bez provideru hostingu dává `{"issuer": null, "users": []}`.
 */
class HostingIdentitiesCommand extends Command
{
    public const string ROLE_ADMIN = 'admin';
    public const string ROLE_MEMBER = 'member';

    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('hosting-identities')
             ->setDescription('Snapshot of hosting accounts linked to users (issuer, subject, role) for the hosting portal')
             ->addOption('json', null, InputOption::VALUE_NONE, 'Print a single JSON object {"issuer", "users"} to stdout');
    }

    protected function getDataSourceDir(): string
    {
        return getcwd();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = (bool) $input->getOption('json');
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $human = $json ? $err : $output;

        $dsDir = $this->getDataSourceDir();

        if ($this->dsConfig === null && !file_exists($dsDir . '/config/main.json')) {
            $human->writeln('<error>Error: Not a Shipard data source directory</error>');
            return Command::FAILURE;
        }

        $dsConfig = $this->dsConfig ?? new DataSourceConfig($dsDir);

        try {
            $provider = $dsConfig->getAuthPolicy()->getProvider(HostingSyncRunner::PROVIDER_ID);
        } catch (\RuntimeException $e) {
            // Rozbitá sekce auth není „zdroj dat bez Shipard účtu“ — snímek
            // by smazal vazby na portálu. Raději žádný výstup.
            $human->writeln('<error>Error: Invalid auth policy: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $issuer = null;
        $users = [];
        if ($provider !== null) {
            $issuer = $provider->issuer;
            $db = $this->dsConnection ?? new DataSourceConnection($dsConfig);
            foreach ((new UserIdentities($db))->snapshotForIssuer($issuer) as $identity) {
                $users[] = [
                    'sub'  => $identity['subject'],
                    'role' => $identity['isAdmin'] ? self::ROLE_ADMIN : self::ROLE_MEMBER,
                ];
            }
        }

        if ($json) {
            $output->writeln((string) json_encode(
                ['issuer' => $issuer, 'users' => $users],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));
            return Command::SUCCESS;
        }

        if ($issuer === null) {
            $output->writeln('No hosting provider (' . HostingSyncRunner::PROVIDER_ID . ') in the auth policy.');
            return Command::SUCCESS;
        }

        $output->writeln('Issuer: ' . $issuer);
        $output->writeln('Users:  ' . count($users));
        foreach ($users as $user) {
            $output->writeln(sprintf('  %s  %s', str_pad($user['role'], 6), $user['sub']));
        }

        return Command::SUCCESS;
    }
}
