<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Auth\UserIdentities;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds user-identity-list [--login=<login>] [--json]` — účty
 * poskytovatelů připojené k uživatelům zdroje dat (#44 D10). Id z výpisu
 * bere `user-identity-unlink`.
 */
class UserIdentityListCommand extends Command
{
    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('user-identity-list')
             ->setDescription('List provider accounts (identities) linked to users of the data source')
             ->addOption('login', null, InputOption::VALUE_REQUIRED, 'Only identities of the user with this login')
             ->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON');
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

        $dsConfig = $this->dsConfig ?? new DataSourceConfig($dsDir);
        $db = $this->dsConnection ?? new DataSourceConnection($dsConfig);

        $login = $input->getOption('login');
        $login = is_string($login) && $login !== '' ? $login : null;

        if ($login !== null
            && $db->fetchRow('SELECT id FROM core_system_users WHERE login = %s', $login) === null) {
            $output->writeln("<error>Error: User with login '{$login}' not found.</error>");
            return Command::FAILURE;
        }

        $identities = array_map(static fn (array $row): array => [
            'id'          => (int) $row['id'],
            'userId'      => (int) $row['user_id'],
            'login'       => $row['login'] !== null ? (string) $row['login'] : null,
            'provider'    => (string) $row['provider'],
            'issuer'      => (string) $row['issuer'],
            'subject'     => (string) $row['subject'],
            'emailAtLink' => $row['email_at_link'] !== null ? (string) $row['email_at_link'] : null,
            'linkedAt'    => self::dateTime($row['created'] ?? null),
            'lastLoginAt' => self::dateTime($row['last_login'] ?? null),
        ], (new UserIdentities($db))->listWithLogins($login));

        if ($input->getOption('json')) {
            $output->writeln((string) json_encode(
                ['identities' => $identities],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
            ));
            return Command::SUCCESS;
        }

        if ($identities === []) {
            $output->writeln('No identities linked.');
            return Command::SUCCESS;
        }

        (new Table($output))
            ->setHeaders(['ID', 'Login', 'Provider', 'Issuer', 'Subject', 'E-mail at link', 'Linked', 'Last login'])
            ->setRows(array_map(static fn (array $i): array => [
                $i['id'],
                $i['login'] ?? '(user ' . $i['userId'] . ')',
                $i['provider'],
                $i['issuer'],
                $i['subject'],
                $i['emailAtLink'] ?? '—',
                $i['linkedAt'] ?? '—',
                $i['lastLoginAt'] ?? '—',
            ], $identities))
            ->render();

        return Command::SUCCESS;
    }

    /** Čas z databáze (místní čas zdroje dat) na minuty, nebo null. */
    public static function dateTime(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i');
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        // Spojení vrací čas i ve tvaru ISO (`2026-12-01T08:15:42`).
        return substr(str_replace('T', ' ', $value), 0, 16);
    }
}
