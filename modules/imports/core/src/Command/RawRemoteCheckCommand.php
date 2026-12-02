<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Module\Imports\Core\Transport\Ssh\GatewayClient;
use Shipard\Module\Imports\Core\Transport\Ssh\SshCommand;
use Shipard\Module\Imports\Core\Transport\Ssh\SshIdentity;
use Shipard\Module\Imports\Core\Transport\TransportFailed;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds raw-remote-check <alias>` — zavolá `hello` na bráně zdrojového
 * serveru (#185 D52, D55, task U5) a vypíše verze, jméno, pod kterým brána
 * tento server zná, a zdroje, které má povolené. Pomůcka při nastavování
 * SSH identity, ještě před párováním; nic nemění. Exit 0 / 1.
 */
class RawRemoteCheckCommand extends RawCommand
{
    protected function configure(): void
    {
        $this->setName('raw-remote-check')
             ->setDescription('Check the connection to the gateway of a source server: versions, the name of this server there and the sources it may read')
             ->addArgument('alias', InputArgument::REQUIRED, 'Name of the source server in /etc/shipard/ssh/config');
    }

    /** Šev pro testy: klient brány nad SSH identitou serveru. */
    protected function gateway(): GatewayClient
    {
        return new GatewayClient(new SshCommand(new SshIdentity()));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->dataSource($output);
        if ($config === null) {
            return Command::FAILURE;
        }
        $alias = (string) $input->getArgument('alias');
        if (!SshCommand::isAlias($alias)) {
            return $this->fail($output, 'The alias must be a name from the ssh config: letters, digits and . _ -, starting with a letter or digit');
        }

        $gateway = $this->gateway();
        $missing = $gateway->ssh()->identity()->missing();
        if ($missing !== []) {
            $output->writeln('<error>Error: The SSH identity of this server is not complete:</error>');
            foreach ($missing as $problem) {
                $output->writeln('  - ' . OutputFormatter::escape($problem));
            }
            return Command::FAILURE;
        }

        try {
            $hello = $gateway->hello($alias);
        } catch (TransportFailed $e) {
            return $this->fail($output, OutputFormatter::escape(ucfirst($e->getMessage())));
        }

        $raw = OutputInterface::OUTPUT_RAW;
        $output->writeln("Gateway on {$alias}:", $raw);
        $output->writeln("  Protocol: {$hello->protocol}", $raw);
        $output->writeln("  Gateway:  {$hello->gateway}", $raw);
        foreach ($hello->packers as $engine => $version) {
            $output->writeln("  Packer:   {$engine} " . ($version ?? 'missing or not answering'), $raw);
        }
        $output->writeln("  Client:   {$hello->client} (the name of this server on the source server)", $raw);
        $output->writeln('');

        if ($hello->sources === []) {
            $output->writeln("No source is allowed for this server — on the source server: shpd-raw-export allow <source code> {$hello->client}", $raw);
        } else {
            $output->writeln('Sources this server may read:');
            foreach ($hello->sources as $source) {
                $notes = [];
                if ($source['synthetic']) {
                    $notes[] = 'synthetic';
                }
                $notes[] = $source['hasAttachments'] ? 'with attachments' : 'no attachments';
                if ($source['configFiles'] !== []) {
                    $notes[] = 'config files: ' . implode(', ', $source['configFiles']);
                }
                $output->writeln(
                    "  {$source['code']}" . ($source['name'] === null ? '' : " — {$source['name']}") . ' (' . implode(', ', $notes) . ')',
                    $raw,
                );
            }
        }

        if (!$hello->speaksProtocol()) {
            $output->writeln('');
            return $this->fail($output, OutputFormatter::escape(
                "The gateway speaks protocol '{$hello->protocol}', this server needs '" . GatewayClient::PROTOCOL . "' — update the gateway on the source server.",
            ));
        }
        return Command::SUCCESS;
    }
}
