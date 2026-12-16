<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Auth\AuthPolicy;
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
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * `shpd-ds user-identity-unlink <id> [--yes]` — odpojení účtu poskytovatele
 * od uživatele bez UI (#44 D10, D11). Stejná služba jako akce Odpojit
 * v detailu uživatele: identita zmizí, událost jde do evidence cestou `cli`
 * a uživatel je všude odhlášen. Pojistka posledního správce platí i tady —
 * break-glass zůstává `auth-emergency-login`.
 *
 * Místo id jde účet určit dvojicí `--issuer=<…> --subject=<…>` — tak ho zná
 * hosting, který id identity ve zdroji dat nevidí (#44 D14). `--via=portal`
 * zapíše do evidence, že o odpojení požádal uživatel na portálu hostingu.
 *
 * Cestou `portal` jde odpojit **jen účet hostingu** (#44 D16): issuer musí
 * být přesně issuer provideru {@see AuthPolicy::HOSTING_PROVIDER_ID}
 * z politiky zdroje dat. Zdroj dat bez tohoto provideru i jiný issuer =
 * odmítnutí `notHostingAccount` — hosting tak ve zdroji dat neodpojí účet
 * jiného poskytovatele. U výběru issuerem a subjectem běží kontrola před
 * hledáním identity (odpověď neprozradí, co ve zdroji dat je). Cesta `cli`
 * odpojuje cokoli — tu má v ruce správce zdroje dat.
 *
 * S `--json` (vyžaduje `--yes`) je stdout jediný řádek s objektem
 * `{"status": "ok"}`, `{"status": "notLinked"}` (účet připojený není — pro
 * volajícího úspěch), nebo `{"status": "refused", "reason": "lastAdmin" |
 * "notHostingAccount"}`; ostatní výpis jde na stderr. Strojové rozhraní pro
 * agenta `hosting-sync`.
 */
class UserIdentityUnlinkCommand extends Command
{
    public const string STATUS_OK = 'ok';
    public const string STATUS_NOT_LINKED = 'notLinked';
    public const string STATUS_REFUSED = 'refused';
    public const string REASON_LAST_ADMIN = 'lastAdmin';
    public const string REASON_NOT_HOSTING_ACCOUNT = 'notHostingAccount';

    /** Cesty, kterými smí odpojovat příkazová řádka. */
    private const array VIA = [UserIdentities::VIA_CLI, UserIdentities::VIA_PORTAL];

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
             ->addArgument('id', InputArgument::OPTIONAL, 'Identity ID (see user-identity-list)')
             ->addOption('issuer', null, InputOption::VALUE_REQUIRED, 'Select the account by issuer (with --subject) instead of the identity ID')
             ->addOption('subject', null, InputOption::VALUE_REQUIRED, 'Select the account by subject (with --issuer) instead of the identity ID')
             ->addOption('via', null, InputOption::VALUE_REQUIRED, 'How the unlink was requested, for the event log: cli or portal', UserIdentities::VIA_CLI)
             ->addOption('json', null, InputOption::VALUE_NONE, 'Print a single JSON object {"status", "reason"?} to stdout (requires --yes)')
             ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Do not ask for confirmation');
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

        $via = (string) $input->getOption('via');
        if (!in_array($via, self::VIA, true)) {
            $human->writeln('<error>Error: --via must be one of: ' . implode(', ', self::VIA) . '</error>');
            return Command::FAILURE;
        }
        if ($json && !(bool) $input->getOption('yes')) {
            $human->writeln('<error>Error: --json requires --yes</error>');
            return Command::FAILURE;
        }

        $rawId = $input->getArgument('id');
        $issuer = $input->getOption('issuer');
        $subject = $input->getOption('subject');
        $byAccount = $issuer !== null || $subject !== null;

        if ($byAccount && $rawId !== null) {
            $human->writeln('<error>Error: Use either the identity ID or --issuer with --subject, not both</error>');
            return Command::FAILURE;
        }
        if ($byAccount && (!is_string($issuer) || $issuer === '' || !is_string($subject) || $subject === '')) {
            $human->writeln('<error>Error: --issuer and --subject must be given together</error>');
            return Command::FAILURE;
        }
        if (!$byAccount && $rawId === null) {
            $human->writeln('<error>Error: Identity ID or --issuer with --subject is required — see shpd-ds user-identity-list</error>');
            return Command::FAILURE;
        }
        if (!$byAccount && preg_match('/^[1-9][0-9]*\z/', (string) $rawId) !== 1) {
            $human->writeln('<error>Error: Identity ID must be a positive number — see shpd-ds user-identity-list</error>');
            return Command::FAILURE;
        }

        $dsConfig = $this->dsConfig ?? new DataSourceConfig($dsDir);

        // Z portálu jen účet hostingu (D16) — dřív, než se sáhne do databáze.
        $hostingIssuer = null;
        if ($via === UserIdentities::VIA_PORTAL) {
            try {
                $hostingIssuer = $dsConfig->getAuthPolicy()->getHostingProvider()?->issuer;
            } catch (\RuntimeException $e) {
                // Rozbitá sekce auth není odpověď na požadavek — bez výsledku
                // ho agent zkusí znovu, až bude politika v pořádku.
                $human->writeln('<error>Error: Invalid auth policy: ' . $e->getMessage() . '</error>');
                return Command::FAILURE;
            }
            if ($hostingIssuer === null || ($byAccount && $issuer !== $hostingIssuer)) {
                return $this->refuseNotHostingAccount($output, $human, $json);
            }
        }

        $db = $this->dsConnection ?? new DataSourceConnection($dsConfig);
        $identities = new UserIdentities($db);

        if ($byAccount) {
            $identity = $identities->findByAccount($issuer, $subject);
            // Collation sloupců dává jen kandidáty — účet musí sedět přesně.
            if ($identity !== null
                && ((string) $identity['issuer'] !== $issuer || (string) $identity['subject'] !== $subject)) {
                $identity = null;
            }
            if ($identity === null) {
                // Účet připojený není — cíl volajícího je splněný.
                $human->writeln('This account is not linked to any user. No changes made.');
                return $this->finish($output, $json, self::STATUS_NOT_LINKED);
            }
        } else {
            $identity = $identities->find((int) $rawId);
            if ($identity === null) {
                $human->writeln("<error>Error: Identity {$rawId} not found — see shpd-ds user-identity-list</error>");
                return Command::FAILURE;
            }
            if ($hostingIssuer !== null && (string) $identity['issuer'] !== $hostingIssuer) {
                return $this->refuseNotHostingAccount($output, $human, $json);
            }
        }
        $identityId = (int) $identity['id'];

        $user = $db->fetchRow(
            'SELECT login FROM core_system_users WHERE id = %i',
            (int) $identity['user_id'],
        );
        $login = $user !== null ? (string) $user['login'] : '(user ' . (int) $identity['user_id'] . ')';

        $human->writeln('About to unlink identity:');
        $human->writeln('  User:           ' . $login);
        $human->writeln('  Provider:       ' . $identity['provider']);
        $human->writeln('  Issuer:         ' . $identity['issuer']);
        $human->writeln('  Subject:        ' . $identity['subject']);
        $human->writeln('  E-mail at link: ' . ($identity['email_at_link'] ?? '(none)'));
        $human->writeln('  Linked:         ' . (UserIdentityListCommand::dateTime($identity['created'] ?? null) ?? '(unknown)'));
        $human->writeln('  Last login:     ' . (UserIdentityListCommand::dateTime($identity['last_login'] ?? null) ?? '(never)'));
        $human->writeln('');
        $human->writeln('The user will be signed out everywhere and can no longer sign in with this account.');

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
            $identities->unlink($identityId, $via, null);
        } catch (LastAdminLoginException) {
            $human->writeln(
                "<error>Error: Cannot unlink — '{$login}' is the last active admin of this data source "
                . 'and this account is their only way to sign in. Set a password or link another account first '
                . '(break-glass: shpd-ds auth-emergency-login).</error>',
            );
            $this->finish($output, $json, self::STATUS_REFUSED, self::REASON_LAST_ADMIN);
            return Command::FAILURE;
        } catch (UserIdentityNotFoundException) {
            // Souběh: identitu mezitím odpojil někdo jiný — výsledek je stejný.
            $human->writeln("Identity {$identityId} is already unlinked. No changes made.");
            return $this->finish($output, $json, self::STATUS_NOT_LINKED);
        }

        $human->writeln("<info>Identity {$identityId} unlinked from user '{$login}'.</info>");
        return $this->finish($output, $json, self::STATUS_OK);
    }

    /** Odmítnutí cesty `portal` pro účet, který není účtem hostingu (D16). */
    private function refuseNotHostingAccount(OutputInterface $output, OutputInterface $human, bool $json): int
    {
        $human->writeln(
            '<error>Error: Refused — the portal may unlink only the hosting account (provider '
            . AuthPolicy::HOSTING_PROVIDER_ID . ' of this data source). No changes made.</error>',
        );
        $this->finish($output, $json, self::STATUS_REFUSED, self::REASON_NOT_HOSTING_ACCOUNT);

        return Command::FAILURE;
    }

    /** S `--json` vypíše výsledek na stdout; vrací úspěch. */
    private function finish(OutputInterface $output, bool $json, string $status, ?string $reason = null): int
    {
        if ($json) {
            $result = ['status' => $status];
            if ($reason !== null) {
                $result['reason'] = $reason;
            }
            $output->writeln((string) json_encode($result));
        }

        return Command::SUCCESS;
    }
}
