<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Legacy\Conversion;

use Shipard\Core\Server\ConversionRequest;
use Shipard\Core\Server\DomainsFile;
use Shipard\Core\Utils\IdGenerator;

/**
 * Příkazy propojení nového serveru se serverem starého systému (#191 D41,
 * docs/hosting.md §5.3d) — čisté složení textu z údajů hostingu, nic
 * nespouští a nic nečte. Tři bloky pro bash, každý jde vložit do terminálu
 * bez úprav a pustit opakovaně:
 *
 *   servers  nový server, jednou za dvojici serverů: klíč serveru, alias
 *            zdrojového serveru v `ssh config` a **výpis hotového příkazu
 *            pro starý server** — ten zapíše klíč do brány a vypíše hotový
 *            příkaz pro nový server, který zapíše klíč hostitele starého
 *            serveru do `known_hosts`
 *   source   starý server, za zdroj dat: registrace v bráně, povolení
 *            klientovi, kontrola
 *   target   nový server, za zdroj dat: kontrola spojení a párování
 *
 * Veřejné klíče hosting nezná (SSH identita patří doplňku importu, jádro
 * hostingu o ní neví), proto je příkazy čtou až na serveru. Klíč hostitele
 * tak přichází ze starého serveru přes přihlášení správce — bez
 * `ssh-keyscan` a porovnání otisku.
 *
 * **Do příkazu jde jen hodnota, která projde svým tvarem**; tvary nedovolí
 * mezeru, uvozovku ani znak shellu, takže se hodnoty neuvozují. Když
 * některá neprojde, příkazy nevzniknou a {@see $invalid} říká, kterou
 * opravit.
 *
 * Blok `Host` nese `HostKeyAlias`: jméno, pod kterým `ssh` hledá klíč
 * hostitele, je tak dané výslovně — řádek `known_hosts`
 * `<zdrojový server> <typ> <klíč>` nezávisí na `HostName` ani na portu
 * (bez aliasu hledá `ssh` pod `HostName`, při jiném portu než 22 jako
 * `[host]:port` a teprve pak bez portu).
 */
final readonly class ConnectionCommands
{
    /** Jméno klienta v bráně — `CLIENT_RE` skriptu brány (shodu drží test). */
    public const string CLIENT_PATTERN = '/^[a-z0-9][a-z0-9.-]{0,62}\z/';

    /** SSH identita serveru — adresář doplňku importu (shodu drží test). */
    public const string SSH_DIR = '/etc/shipard/ssh';
    public const string SSH_CONFIG_FILE = 'config';
    public const string SSH_KNOWN_HOSTS_FILE = 'known_hosts';
    public const string SSH_PUBLIC_KEY_FILE = 'id_ed25519.pub';

    /** Veřejný klíč hostitele zdrojového serveru. */
    public const string HOST_KEY_FILE = '/etc/ssh/ssh_host_ed25519_key.pub';

    /** Hodnoty, které do příkazů vstupují — id pro {@see $invalid}. */
    public const string VALUE_SERVER_FQDN = 'serverFqdn';
    public const string VALUE_DS_ID = 'dsId';
    public const string VALUE_SOURCE_SERVER = 'sourceServer';
    public const string VALUE_SOURCE_ID = 'sourceId';
    public const string VALUE_SOURCE_CODE = 'sourceCode';

    /** Oddělovač here-dokumentu s veřejným klíčem. */
    private const string KEY_DELIMITER = 'SHPD_KEY';

    /**
     * @param list<string> $invalid hodnoty mimo tvar (`VALUE_*`); neprázdný seznam = příkazy nejsou
     */
    private function __construct(
        public ?string $servers,
        public ?string $source,
        public ?string $target,
        public array $invalid,
    ) {
    }

    /**
     * @param string $serverFqdn fqdn nového serveru — malými písmeny je to jméno klienta v bráně
     * @param string $dsId       ID nového zdroje dat
     * @param string $sourceServer jméno zdrojového serveru (alias `ssh config` i `HostName`)
     * @param string $sourceId   ID zdroje dat ve starém systému
     * @param string $sourceCode kód zdroje převodu `<systém>-<sourceId>`
     * @param string $dataSourcesDir kořen zdrojů dat nového serveru — jiný jen v testu
     * @param string $sshDir     adresář SSH identity nového serveru — jiný jen v testu
     * @param string $hostKeyFile klíč hostitele starého serveru — jiný jen v testu
     *
     * @throws \InvalidArgumentException cesta mimo tvar (chyba volajícího, ne dat)
     */
    public static function compose(
        SystemGateway $gateway,
        string $serverFqdn,
        string $dsId,
        string $sourceServer,
        string $sourceId,
        string $sourceCode,
        string $dataSourcesDir = DomainsFile::DEFAULT_DATA_SOURCES_DIR,
        string $sshDir = self::SSH_DIR,
        string $hostKeyFile = self::HOST_KEY_FILE,
    ): self {
        foreach ([$dataSourcesDir, $sshDir, $hostKeyFile] as $path) {
            if (preg_match(SystemGateway::PATH_PATTERN, $path) !== 1) {
                throw new \InvalidArgumentException("Connection commands: path '{$path}' must be absolute, of letters, digits and . _ / + -");
            }
        }

        $client = strtolower($serverFqdn);
        $invalid = [];
        if (preg_match(self::CLIENT_PATTERN, $client) !== 1) {
            $invalid[] = self::VALUE_SERVER_FQDN;
        }
        // Vzor ID zdroje dat končí `$` — délka vyloučí koncový znak řádku.
        if (preg_match(IdGenerator::ID_PATTERN, $dsId) !== 1 || strlen($dsId) !== 19) {
            $invalid[] = self::VALUE_DS_ID;
        }
        if (preg_match(StartConversionAction::SOURCE_SERVER_PATTERN, $sourceServer) !== 1) {
            $invalid[] = self::VALUE_SOURCE_SERVER;
        }
        $sourceIdValid = preg_match(ConversionRequest::ID_PATTERN, $sourceId) === 1;
        if (!$sourceIdValid) {
            $invalid[] = self::VALUE_SOURCE_ID;
        }
        // Kód zdroje je `<druh>-<id>` a jeho id je ID zdroje dat ve starém
        // systému — registrace v bráně i povolení pak mluví o témže zdroji.
        if (!ConversionRequest::isSourceCode($sourceCode)
            || ($sourceIdValid && substr($sourceCode, (int) strpos($sourceCode, '-') + 1) !== $sourceId)) {
            $invalid[] = self::VALUE_SOURCE_CODE;
        }
        if ($invalid !== []) {
            return new self(null, null, null, $invalid);
        }

        $dsDir = rtrim($dataSourcesDir, '/') . '/' . $dsId;
        $sshDir = rtrim($sshDir, '/');

        return new self(
            self::serversBlock($gateway, $client, $sourceServer, $dsDir, $sshDir, $hostKeyFile),
            implode(" &&\n", [
                'sudo ' . $gateway->registerFor($sourceId),
                "sudo {$gateway->script} allow {$sourceCode} {$client}",
                "sudo {$gateway->script} check",
            ]),
            implode(" &&\n", [
                "cd {$dsDir}",
                "shpd-ds raw-remote-check {$sourceServer}",
                "shpd-ds raw-fetch {$sourceCode} --dry-run",
            ]),
            [],
        );
    }

    public function isComplete(): bool
    {
        return $this->invalid === [];
    }

    /**
     * Blok pro nový server. Poslední krok vypíše příkaz pro starý server:
     *
     *   sudo <brána> key add <klient> <<'SHPD_KEY' && shpd_host_key=$(…) && printf … "<příkaz pro nový server>"
     *   <typ> <veřejný klíč nového serveru>
     *   SHPD_KEY
     */
    private static function serversBlock(
        SystemGateway $gateway,
        string $client,
        string $alias,
        string $dsDir,
        string $sshDir,
        string $hostKeyFile,
    ): string {
        $config = $sshDir . '/' . self::SSH_CONFIG_FILE;
        $knownHosts = $sshDir . '/' . self::SSH_KNOWN_HOSTS_FILE;
        $publicKey = $sshDir . '/' . self::SSH_PUBLIC_KEY_FILE;

        // Příkaz pro nový server, jak ho vypíše starý server: řádek klíče
        // hostitele do `known_hosts`, jen když tam ještě není. `$shpd_host_key`
        // se dosadí na starém serveru (text je tam ve dvojitých uvozovkách).
        $hostLine = $alias . ' $shpd_host_key';
        $writeHostKey = "{ sudo grep -qxF '{$hostLine}' {$knownHosts} 2>/dev/null"
            . " || echo '{$hostLine}' | sudo tee -a {$knownHosts} >/dev/null; }"
            . ' && ' . self::ownedByIdentity($sshDir, $knownHosts);

        // První řádek příkazu pro starý server; klíč a oddělovač jdou za ním.
        $onSource = "sudo {$gateway->script} key add {$client} <<'" . self::KEY_DELIMITER . "'"
            . " && shpd_host_key=\$(cut -d' ' -f1,2 {$hostKeyFile})"
            . " && printf '%s\\n' \"{$writeHostKey}\"";

        // Alias jako jedno ze jmen řádku `Host` (klíčové slovo bez ohledu
        // na velikost písmen); tečka aliasu je v regulárním výrazu doslova.
        $hostPattern = '^[[:space:]]*Host[[:space:]]+([^#]*[[:space:]])?' . str_replace('.', '\.', $alias) . '([[:space:]]|$)';
        $hostBlock = '\nHost ' . $alias
            . '\n    HostName ' . $alias
            . '\n    User ' . $gateway->user
            . '\n    Port ' . $gateway->port
            . '\n    HostKeyAlias ' . $alias . '\n';

        return implode(" &&\n", [
            "cd {$dsDir}",
            'sudo shpd-ds raw-ssh-key >/dev/null',
            "{ sudo grep -qiE '{$hostPattern}' {$config} 2>/dev/null || printf '{$hostBlock}' | sudo tee -a {$config} >/dev/null; }",
            self::ownedByIdentity($sshDir, $config),
            "shpd_key=\$(sudo cut -d' ' -f1,2 {$publicKey})",
            "printf '%s\\n' " . self::quote($onSource) . ' "$shpd_key" ' . self::KEY_DELIMITER,
        ]);
    }

    /** Soubor zapsaný pod rootem dostane vlastníka a práva souboru SSH identity. */
    private static function ownedByIdentity(string $sshDir, string $file): string
    {
        return "sudo chown --reference={$sshDir} {$file} && sudo chmod 600 {$file}";
    }

    /** Text jako jedno slovo shellu v jednoduchých uvozovkách. */
    private static function quote(string $text): string
    {
        return "'" . str_replace("'", "'\\''", $text) . "'";
    }
}
