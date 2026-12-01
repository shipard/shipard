<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw\Load;

use Shipard\Core\Process\StreamedProcess;
use Shipard\Core\Process\SystemPath;
use Shipard\Core\Server\FileOwnership;

/**
 * Nahraje dump `database.sql.gz` do surové databáze klientem
 * `mariadb` / `mysql` (#185 task U5 krok 5). Dump se rozbaluje proudem
 * a jde do stdin klienta — do paměti ani na disk se celý nerozbalí.
 *
 * Bezpečnost nahrání cizího dumpu:
 *  - klient běží pod **dočasným účtem** s právy jen na surovou databázi,
 *    takže `USE` nebo `CREATE DATABASE` v dumpu nic jiného nezasáhne;
 *  - přihlašovací údaje jdou jen přes dočasný option file 0600 v privátním
 *    `tmp/` zdroje dat a klient čte **jen ten** (`--defaults-file`) — cizí
 *    `~/.my.cnf` nemůže podstrčit jiný účet;
 *  - `--binary-mode` vypíná příkazy klienta ve vstupu (`system`, `source`,
 *    `\!`) — dump nemůže nic spustit na serveru;
 *  - bez `--force`: první chyba nahrávání ukončí.
 *
 * SQL mód si nese hlavička dumpu, takže projdou i nulová data starších
 * zdrojů (`0000-00-00`).
 */
class DumpImporter
{
    private const READ_CHUNK = 1 << 20;
    private const MARKER_OVERLAP = 512;
    private const FILE_PREFIX = 'raw-load-';
    private const STALE_AFTER_SECONDS = 86400;

    public function __construct(
        private readonly string $dataSourceDir,
        private readonly ?FileOwnership $ownership = null,
    ) {
    }

    /**
     * @param callable(string $table): void|null $onTable volá se, když proud dojde k další tabulce
     * @throws \RuntimeException když klient chybí, nejde spustit nebo skončí chybou
     */
    public function import(
        string $dumpPath,
        string $database,
        string $user,
        #[\SensitiveParameter] string $password,
        ?callable $onTable = null,
    ): void {
        $client = $this->clientBinary();
        $optionFile = $this->writeOptionFile($user, $password);
        try {
            $gz = @gzopen($dumpPath, 'rb');
            if ($gz === false) {
                throw new \RuntimeException("Cannot read the dump {$dumpPath}");
            }
            try {
                $result = StreamedProcess::run(
                    $this->clientArgv($client, $optionFile, $user, $database),
                    $this->reader($gz, $onTable),
                );
            } finally {
                gzclose($gz);
            }
        } finally {
            @unlink($optionFile);
        }

        if ($result['exitCode'] === null) {
            throw new \RuntimeException("Cannot start the database client {$client}");
        }
        if ($result['exitCode'] !== 0 || !$result['inputComplete']) {
            $detail = $result['stderr'] !== '' ? $result['stderr'] : 'no error output';
            throw new \RuntimeException("The database client failed (exit {$result['exitCode']}): {$detail}");
        }
    }

    /**
     * @return list<string>
     */
    protected function clientArgv(string $client, string $optionFile, string $user, string $database): array
    {
        // `--defaults-file` musí být první přepínač. Jméno účtu jde i do
        // argumentu (není tajné) — má přednost před čímkoli z konfigurace.
        $argv = [
            $client,
            '--defaults-file=' . $optionFile,
            '--user=' . $user,
            '--binary-mode',
            '--max-allowed-packet=1G',
            '--default-character-set=utf8mb4',
        ];
        // Účet je `@localhost` — spojení jde přes socket jako spojení zdroje dat.
        $socket = (string) ini_get('mysqli.default_socket');
        if ($socket !== '') {
            $argv[] = '--socket=' . $socket;
        }
        $argv[] = '--database=' . $database;
        return $argv;
    }

    /**
     * Klient databáze z `PATH`; proces bez `PATH` hledá v systémové cestě
     * ({@see SystemPath::findTool()}). Šev pro testy.
     */
    protected function clientBinary(): string
    {
        foreach (['mariadb', 'mysql'] as $name) {
            $client = SystemPath::findTool($name);
            if ($client !== null) {
                return $client;
            }
        }
        throw new \RuntimeException('Database client not found — install mariadb-client (mariadb or mysql in PATH)');
    }

    /**
     * Čtení dumpu po blocích; cestou hlásí značky tabulek. Značka může ležet
     * na hranici bloku, proto se hledá s přesahem.
     *
     * @param resource $gz
     * @return callable(): ?string
     */
    private function reader($gz, ?callable $onTable): callable
    {
        $carry = '';
        $reported = [];
        return static function () use ($gz, $onTable, &$carry, &$reported): ?string {
            if (gzeof($gz)) {
                return null;
            }
            $chunk = gzread($gz, self::READ_CHUNK);
            if ($chunk === false) {
                throw new \RuntimeException('The dump is not a readable gzip stream');
            }
            if ($chunk === '') {
                return null;
            }
            if ($onTable !== null) {
                if (preg_match_all('/^-- Table structure for table `((?:[^`]|``)+)`/m', $carry . $chunk, $matches) > 0) {
                    foreach ($matches[1] as $table) {
                        $table = str_replace('``', '`', $table);
                        if (!isset($reported[$table])) {
                            $reported[$table] = true;
                            $onTable($table);
                        }
                    }
                }
                $carry = substr($chunk, -self::MARKER_OVERLAP);
            }
            return $chunk;
        };
    }

    private function writeOptionFile(string $user, #[\SensitiveParameter] string $password): string
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $user) !== 1 || preg_match('/^[A-Za-z0-9]+$/', $password) !== 1) {
            throw new \RuntimeException('Loader account name or password is not safe for an option file');
        }

        $dir = $this->privateTempDir();
        $path = $dir . '/' . self::FILE_PREFIX . bin2hex(random_bytes(12)) . '.cnf';
        $previousUmask = umask(0077);
        try {
            // `x` = soubor nesmí existovat; s umask 0077 vzniká rovnou 0600.
            $handle = @fopen($path, 'x');
        } finally {
            umask($previousUmask);
        }
        if ($handle === false) {
            throw new \RuntimeException("Cannot create private temporary file {$path}");
        }
        $content = "[client]\nuser={$user}\npassword={$password}\nhost=localhost\n";
        try {
            @chmod($path, 0600);
            if (fwrite($handle, $content) !== strlen($content)) {
                throw new \RuntimeException("Cannot write private temporary file {$path}");
            }
        } finally {
            fclose($handle);
        }
        return $path;
    }

    /** Privátní `tmp/` zdroje dat (0700, vlastník zdroje dat). */
    private function privateTempDir(): string
    {
        $dir = rtrim($this->dataSourceDir, '/') . '/tmp';
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0700) && !is_dir($dir)) {
                throw new \RuntimeException("Cannot create private temporary directory {$dir}");
            }
            @chmod($dir, 0700);
            ($this->ownership ?? new FileOwnership())->matchTo($dir, FileOwnership::dataSourceReference($this->dataSourceDir));
        }
        if ((fileperms($dir) & 0077) !== 0) {
            throw new \RuntimeException("Private temporary directory {$dir} is accessible to group or others — run fix-permissions");
        }

        // Úklid po procesu, který skončil natvrdo — jen vlastní soubory, jen staré.
        $limit = time() - self::STALE_AFTER_SECONDS;
        foreach (glob($dir . '/' . self::FILE_PREFIX . '*.cnf') ?: [] as $file) {
            $modified = @filemtime($file);
            if (is_file($file) && $modified !== false && $modified < $limit) {
                @unlink($file);
            }
        }
        return $dir;
    }
}
