<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Process\CapturedProcess;
use Shipard\Core\Server\FileOwnership;
use Shipard\Module\Imports\Core\Transport\Ssh\SshIdentity;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds raw-ssh-key` — SSH klíč serveru pro automatický přenos snímků
 * (#185 D55, task U5). Když klíč v `/etc/shipard/ssh/` chybí, vyrobí ho
 * (`ssh-keygen -t ed25519`, bez hesla, vlastník zdroje dat = shipard-user).
 * Vždy vypíše veřejný klíč a návod pro zdrojový server. **Existující klíč
 * nikdy nepřepíše.**
 *
 * Klíč je jeden pro celý server; příkaz je v `shpd-ds` jen proto, že
 * příkazy doplňku vidí zdroj dat, který ho má zapnutý. `config`
 * a `known_hosts` vedle klíče píše člověk (`docs/raw-layer.md` kap. 13).
 */
class RawSshKeyCommand extends RawCommand
{
    protected function configure(): void
    {
        $this->setName('raw-ssh-key')
             ->setDescription('Show the SSH public key of this server for the source servers of snapshots; create the key when it is missing (never overwrites)');
    }

    // ── Seamy pro testy ────────────────────────────────────────────────────

    protected function identity(): SshIdentity
    {
        return new SshIdentity();
    }

    protected function hostName(): string
    {
        return (string) gethostname();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->dataSource($output);
        if ($config === null) {
            return Command::FAILURE;
        }
        $this->configureLogging($config, 'cli: raw-ssh-key');

        $identity = $this->identity();
        // Vlastníkem identity je shipard-user — ten, komu patří zdroj dat.
        $reference = FileOwnership::dataSourceReference($config->getDataSourceDir());
        $host = (string) preg_replace('/[^A-Za-z0-9.-]/', '', $this->hostName());
        $host = $host === '' ? 'server' : $host;

        $created = false;
        if (!is_file($identity->keyFile())) {
            if (file_exists($identity->publicKeyFile())) {
                return $this->fail($output, "{$identity->publicKeyFile()} exists without its private key — nothing is overwritten; remove the file by hand and run the command again.");
            }
            try {
                $this->generate($identity, $reference, $host);
            } catch (\RuntimeException $e) {
                return $this->fail($output, OutputFormatter::escape($e->getMessage()));
            }
            $created = true;
            ErrorLogger::info('raw ssh key created', ['file' => $identity->keyFile()]);
        }

        $publicKey = is_file($identity->publicKeyFile()) ? trim((string) @file_get_contents($identity->publicKeyFile())) : '';
        if ($publicKey === '') {
            return $this->fail($output, "The public key {$identity->publicKeyFile()} is missing or cannot be read — restore it with: ssh-keygen -y -f {$identity->keyFile()} > {$identity->publicKeyFile()}");
        }

        $client = preg_match('/^[a-z0-9][a-z0-9.-]{0,62}\z/', strtolower($host)) === 1 ? strtolower($host) : '<client>';
        $output->writeln($created
            ? "<info>Created the SSH key of this server in {$identity->dir()}/.</info>"
            : "The SSH key of this server exists in {$identity->dir()}/ — left as it is.");
        $output->writeln('');
        $output->writeln('Public key:');
        $output->writeln('');
        $output->writeln($publicKey, OutputInterface::OUTPUT_RAW);
        $output->writeln('');
        $output->writeln('On the source server (as root, next to the gateway shpd-raw-export.py):');
        $output->writeln("  ./shpd-raw-export.py key add {$client}      # the public key above on stdin", OutputInterface::OUTPUT_RAW);
        $output->writeln("  ./shpd-raw-export.py allow <source code> {$client}", OutputInterface::OUTPUT_RAW);
        $output->writeln('');
        $output->writeln('On this server:');
        $missing = array_values(array_filter(
            $identity->missing(),
            static fn (string $problem): bool => !str_contains($problem, 'raw-ssh-key'),
        ));
        foreach ($missing as $problem) {
            $output->writeln('  <comment>' . OutputFormatter::escape($problem) . '</comment>');
        }
        $output->writeln("  Name the source server in {$identity->configFile()} and verify its host key into {$identity->knownHostsFile()}");
        $output->writeln('  (docs/raw-layer.md, chapter 13), then check the connection: shpd-ds raw-remote-check <alias>', OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }

    /**
     * Adresář 0700 a pár klíčů s vlastníkem zdroje dat. Nepovede-li se
     * nastavit vlastníka, vyrobené soubory zmizí — klíč, který by
     * shipard-user nepřečetl, se nenechává.
     *
     * @throws \RuntimeException
     */
    private function generate(SshIdentity $identity, string $reference, string $host): void
    {
        $ownership = $this->fileOwnership();
        $dir = $identity->dir();
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0700) && !is_dir($dir)) {
                throw new \RuntimeException("Cannot create {$dir} — run the command as root: sudo shpd-ds raw-ssh-key");
            }
            @chmod($dir, 0700);
            try {
                $ownership->matchTo($dir, $reference);
            } catch (\RuntimeException $e) {
                @rmdir($dir);
                throw $e;
            }
        }

        $result = CapturedProcess::run(
            ['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'shipard@' . $host, '-f', $identity->keyFile()],
            null,
            60.0,
        );
        if ($result['exitCode'] !== 0) {
            @unlink($identity->keyFile());
            @unlink($identity->publicKeyFile());
            $detail = trim($result['stderr']);
            throw new \RuntimeException(
                'ssh-keygen failed' . ($detail === '' ? '' : ': ' . $detail)
                . (is_writable($dir) ? '' : " — {$dir} is not writable, run the command as root: sudo shpd-ds raw-ssh-key"),
            );
        }

        try {
            foreach ([[$identity->keyFile(), 0600], [$identity->publicKeyFile(), 0644]] as [$file, $mode]) {
                if (!@chmod($file, $mode)) {
                    throw new \RuntimeException("Cannot set the mode of {$file}");
                }
                $ownership->matchTo($file, $reference);
            }
        } catch (\RuntimeException $e) {
            @unlink($identity->keyFile());
            @unlink($identity->publicKeyFile());
            throw $e;
        }
    }
}
