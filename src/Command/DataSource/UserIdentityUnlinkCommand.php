<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Auth\LastAdminLoginException;
use Shipard\Core\Auth\UserIdentities;
use Shipard\Core\Auth\UserIdentityNotFoundException;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * `shpd-ds user-identity-unlink <id> [--yes]` — odpojení účtu poskytovatele
 * od uživatele bez UI (#44 D10, D11). Stejná služba jako akce Odpojit
 * v detailu uživatele: identita zmizí, událost jde do evidence cestou `cli`
 * a uživatel je všude odhlášen. Pojistka posledního správce platí i tady —
 * break-glass zůstává `auth-emergency-login`.
 */
class UserIdentityUnlinkCommand extends Command
{
    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('user-identity-unlink')
             ->setDescription('Unlink a provider account (identity) from a user — signs the user out everywhere')
             ->addArgument('id', InputArgument::REQUIRED, 'Identity ID (see user-identity-list)')
             ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation');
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

        $rawId = (string) $input->getArgument('id');
        if (preg_match('/^[1-9][0-9]*\z/', $rawId) !== 1) {
            $output->writeln('<error>Error: Identity ID must be a positive number — see shpd-ds user-identity-list</error>');
            return Command::FAILURE;
        }
        $identityId = (int) $rawId;

        $dsConfig = $this->dsConfig ?? new DataSourceConfig($dsDir);
        $db = $this->dsConnection ?? new DataSourceConnection($dsConfig);
        $identities = new UserIdentities($db);

        $identity = $identities->find($identityId);
        if ($identity === null) {
            $output->writeln("<error>Error: Identity {$identityId} not found — see shpd-ds user-identity-list</error>");
            return Command::FAILURE;
        }

        $user = $db->fetchRow(
            'SELECT login FROM core_system_users WHERE id = %i',
            (int) $identity['user_id'],
        );
        $login = $user !== null ? (string) $user['login'] : '(user ' . (int) $identity['user_id'] . ')';

        $output->writeln('About to unlink identity:');
        $output->writeln('  User:           ' . $login);
        $output->writeln('  Provider:       ' . $identity['provider']);
        $output->writeln('  Issuer:         ' . $identity['issuer']);
        $output->writeln('  Subject:        ' . $identity['subject']);
        $output->writeln('  E-mail at link: ' . ($identity['email_at_link'] ?? '(none)'));
        $output->writeln('  Linked:         ' . (UserIdentityListCommand::dateTime($identity['created'] ?? null) ?? '(unknown)'));
        $output->writeln('  Last login:     ' . (UserIdentityListCommand::dateTime($identity['last_login'] ?? null) ?? '(never)'));
        $output->writeln('');
        $output->writeln('The user will be signed out everywhere and can no longer sign in with this account.');

        if (!(bool) $input->getOption('yes')) {
            // Neinteraktivně bez --yes se nic nemění — dotaz vrátí výchozí „ne“.
            /** @var QuestionHelper $helper */
            $helper = $this->getHelper('question');
            if (!$helper->ask($input, $output, new ConfirmationQuestion('Proceed? [y/N]: ', false))) {
                $output->writeln('Aborted. No changes made.');
                return Command::SUCCESS;
            }
        }

        try {
            // Odpojení z příkazové řádky nemá uživatele (`actor_user_id` NULL).
            $identities->unlink($identityId, UserIdentities::VIA_CLI, null);
        } catch (LastAdminLoginException) {
            $output->writeln(
                "<error>Error: Cannot unlink — '{$login}' is the last active admin of this data source "
                . 'and this account is their only way to sign in. Set a password or link another account first '
                . '(break-glass: shpd-ds auth-emergency-login).</error>',
            );
            return Command::FAILURE;
        } catch (UserIdentityNotFoundException) {
            // Souběh: identitu mezitím odpojil někdo jiný — výsledek je stejný.
            $output->writeln("Identity {$identityId} is already unlinked. No changes made.");
            return Command::SUCCESS;
        }

        $output->writeln("<info>Identity {$identityId} unlinked from user '{$login}'.</info>");
        return Command::SUCCESS;
    }
}
