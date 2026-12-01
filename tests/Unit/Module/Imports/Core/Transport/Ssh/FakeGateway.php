<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Transport\Ssh;

use Shipard\Module\Imports\Core\Transport\Ssh\GatewayClient;
use Shipard\Module\Imports\Core\Transport\Ssh\SshCommand;
use Shipard\Module\Imports\Core\Transport\Ssh\SshIdentity;

/**
 * Náhrada `ssh` pro unit testy klienta brány: skript, který přeskočí volby
 * až po `--`, zahodí alias a zbytek (požadavek) předá tělu jako `$@`. Co
 * dostal, zapíše do `calls.log`. Identita je dočasný adresář s prázdnými
 * soubory — obsah nikdo nečte.
 */
final class FakeGateway
{
    public readonly string $dir;
    public readonly SshIdentity $identity;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/shpd_fakegw_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/ssh', 0700, true);
        $this->identity = new SshIdentity($this->dir . '/ssh');
        foreach ([$this->identity->keyFile(), $this->identity->configFile(), $this->identity->knownHostsFile()] as $file) {
            file_put_contents($file, '');
        }
    }

    /**
     * @param string $body shell: `$1` je operace, `$@` celý požadavek;
     *        stdin je stdin klienta (profil baliče)
     */
    public function client(string $body): GatewayClient
    {
        return new GatewayClient(new SshCommand($this->identity, [$this->script($body)]));
    }

    /** Cesta skriptu, který se pouští místo `ssh`. */
    public function script(string $body): string
    {
        $script = $this->dir . '/fake-ssh';
        file_put_contents(
            $script,
            "#!/bin/sh\n"
            . 'echo "$*" >> ' . escapeshellarg($this->dir . '/calls.log') . "\n"
            . 'while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do shift; done' . "\n"
            . "shift\nshift\n"
            . $body . "\n",
        );
        chmod($script, 0755);
        return $script;
    }

    /** @return list<string> řádky volání — celé argv za jménem skriptu */
    public function calls(): array
    {
        $log = @file_get_contents($this->dir . '/calls.log');
        return $log === false ? [] : array_values(array_filter(explode("\n", $log)));
    }

    public function remove(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }
}
