<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport\Ssh;

/**
 * SSH identita serveru (#185 D55): adresář `/etc/shipard/ssh/` s klíčem,
 * konfigurací a známými hostiteli. Jedna pro celý server — na zdrojové
 * servery se s ní připojují všechny zdroje dat.
 *
 *   id_ed25519, id_ed25519.pub   klíč serveru (`shpd-ds raw-ssh-key`)
 *   config                       aliasy zdrojových serverů — píše člověk
 *   known_hosts                  ověřené klíče hostitelů — píše člověk
 *
 * Cesta adresáře jde do voleb `ssh` a do `rsync -e`, proto smí nést jen
 * bezpečné znaky (bez mezer a uvozovek).
 */
final readonly class SshIdentity
{
    public const DEFAULT_DIR = '/etc/shipard/ssh';
    public const KEY_FILE = 'id_ed25519';
    public const PUBLIC_KEY_FILE = 'id_ed25519.pub';
    public const CONFIG_FILE = 'config';
    public const KNOWN_HOSTS_FILE = 'known_hosts';

    /** Znaky, které projdou volbou `ssh -o` i rozdělením `rsync -e` beze změny. */
    public const SAFE_PATH_PATTERN = '#^/[A-Za-z0-9._/+-]*\z#';

    private string $dir;

    /** @throws \InvalidArgumentException cesta není absolutní nebo nese jiné než bezpečné znaky */
    public function __construct(string $dir = self::DEFAULT_DIR)
    {
        $dir = rtrim($dir, '/');
        if (preg_match(self::SAFE_PATH_PATTERN, $dir) !== 1) {
            throw new \InvalidArgumentException("SSH identity directory '{$dir}' must be an absolute path of letters, digits and . _ / + -");
        }
        $this->dir = $dir;
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public function keyFile(): string
    {
        return $this->dir . '/' . self::KEY_FILE;
    }

    public function publicKeyFile(): string
    {
        return $this->dir . '/' . self::PUBLIC_KEY_FILE;
    }

    public function configFile(): string
    {
        return $this->dir . '/' . self::CONFIG_FILE;
    }

    public function knownHostsFile(): string
    {
        return $this->dir . '/' . self::KNOWN_HOSTS_FILE;
    }

    /**
     * Co identitě chybí, aby se s ní šlo připojit — věty pro člověka.
     * Prázdný seznam = všechny soubory jsou na místě (jejich obsah
     * neposuzuje).
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $missing = [];
        if (!is_file($this->keyFile())) {
            $missing[] = "the key of this server {$this->keyFile()} is missing — create it with shpd-ds raw-ssh-key";
        }
        if (!is_file($this->configFile())) {
            $missing[] = "{$this->configFile()} is missing — it names the source servers (Host, HostName, User, Port)";
        }
        if (!is_file($this->knownHostsFile())) {
            $missing[] = "{$this->knownHostsFile()} is missing — it holds the verified host keys of the source servers (ssh-keyscan)";
        }
        return $missing;
    }
}
