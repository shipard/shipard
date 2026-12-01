<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport\Ssh;

/**
 * Sestavení volání `ssh` na zdrojový server (#185 D55, task U5) — vždy
 * argv, nikdy shell:
 *
 *   ssh -F <dir>/config -o BatchMode=yes -o StrictHostKeyChecking=yes
 *       -o IdentitiesOnly=yes -o IdentityFile=<dir>/id_ed25519
 *       -o UserKnownHostsFile=<dir>/known_hosts -o UpdateHostKeys=no
 *       -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o ConnectTimeout=20
 *       -- <alias> <operace…>
 *
 * Volby z příkazové řádky mají přednost před `config`, takže je ruční
 * konfigurace nepovolí: bez dotazů (`BatchMode`), jen ověřený hostitel
 * (`StrictHostKeyChecking`), jen klíč serveru (`IdentitiesOnly`).
 * `UpdateHostKeys=no` — `ssh` soubor známých hostitelů nikdy nepřepisuje
 * (pod rootem by mu změnilo vlastníka).
 *
 * Alias je jméno z `config`; jde do argv, proto má pevný tvar a před ním
 * je `--`. Prefix místo `ssh` je šev pro testy bez sshd.
 */
final readonly class SshCommand
{
    public const ALIAS_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}\z/';

    /** @var list<string> */
    private array $prefix;

    /**
     * @param list<string> $prefix co se pouští místo `ssh` (program a jeho úvodní argumenty)
     * @throws \InvalidArgumentException prefix je prázdný nebo nese jiné než bezpečné znaky
     */
    public function __construct(
        private SshIdentity $identity,
        array $prefix = ['ssh'],
    ) {
        if ($prefix === []) {
            throw new \InvalidArgumentException('The ssh command must not be empty');
        }
        foreach ($prefix as $word) {
            // Jde i do `rsync -e`, který řetězec dělí na mezerách.
            if (!is_string($word) || preg_match('#^[A-Za-z0-9._/+=-]+\z#', $word) !== 1) {
                throw new \InvalidArgumentException('The ssh command may hold only letters, digits and . _ / + = -');
            }
        }
        $this->prefix = array_values($prefix);
    }

    public static function isAlias(string $alias): bool
    {
        return preg_match(self::ALIAS_PATTERN, $alias) === 1;
    }

    public function identity(): SshIdentity
    {
        return $this->identity;
    }

    /**
     * Program a volby až po `--` včetně — bez aliasu.
     *
     * @return list<string>
     */
    public function base(): array
    {
        return [
            ...$this->prefix,
            '-F', $this->identity->configFile(),
            '-o', 'BatchMode=yes',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'IdentitiesOnly=yes',
            '-o', 'IdentityFile=' . $this->identity->keyFile(),
            '-o', 'UserKnownHostsFile=' . $this->identity->knownHostsFile(),
            '-o', 'UpdateHostKeys=no',
            '-o', 'ServerAliveInterval=30',
            '-o', 'ServerAliveCountMax=4',
            '-o', 'ConnectTimeout=20',
            '--',
        ];
    }

    /**
     * Celé volání operace na zdrojovém serveru.
     *
     * @param list<string> $operation slova požadavku (`hello`, `pack <kód>`…)
     * @return list<string>
     * @throws \InvalidArgumentException neplatný alias nebo slovo požadavku
     */
    public function argv(string $alias, array $operation): array
    {
        self::requireAlias($alias);
        foreach ($operation as $word) {
            // `ssh` slova spojí mezerou do jednoho příkazu — slovo proto
            // nesmí nést nic, co by se na druhé straně rozdělilo jinak.
            if (!is_string($word) || preg_match('/^[A-Za-z0-9._-]+\z/', $word) !== 1) {
                throw new \InvalidArgumentException('A word of the gateway request may hold only letters, digits and . _ -');
            }
        }
        if ($operation === []) {
            throw new \InvalidArgumentException('The gateway request must not be empty');
        }
        return [...$this->base(), $alias, ...array_values($operation)];
    }

    /**
     * Hodnota pro `rsync -e`: volání bez aliasu jako jeden řetězec.
     * `rsync` ho dělí na mezerách a za něj přidá hostitele a příkaz —
     * žádné slovo proto mezeru nenese (hlídá konstruktor a {@see SshIdentity}).
     */
    public function remoteShell(): string
    {
        return implode(' ', $this->base());
    }

    /** @throws \InvalidArgumentException */
    public static function requireAlias(string $alias): void
    {
        if (!self::isAlias($alias)) {
            throw new \InvalidArgumentException(
                "Remote alias '{$alias}' is not valid: expected a name from the ssh config — letters, digits and . _ -, starting with a letter or digit",
            );
        }
    }
}
