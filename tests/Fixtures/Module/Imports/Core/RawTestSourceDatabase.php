<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Imports\Core;

use Dibi\Connection;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DatabaseManager;

/**
 * Syntetická zdrojová databáze pro integrační testy surové vrstvy: založí
 * databázi `shpd_it_rawsrc_<náhodné>` s vlastním účtem (práva jen na ni),
 * naplní ji z `tests/Fixtures/raw/source.sql` a pro balič připraví option
 * file 0600. Admin spojení se používá jen na založení a smazání — balič běží
 * pod účtem testovací databáze, heslo admina se do souboru nikdy nezapíše.
 */
final class RawTestSourceDatabase
{
    public const SQL_FILE = __DIR__ . '/../../../raw/source.sql';
    public const PROFILE_FILE = __DIR__ . '/../../../raw/profile.json';
    /** Profil se sloupci s tajemstvím (`redactColumns`, #185 D39). */
    public const REDACT_PROFILE_FILE = __DIR__ . '/../../../raw/profile-redact.json';

    private ?Connection $connection = null;

    private function __construct(
        private readonly DatabaseManager $manager,
        public readonly string $name,
        public readonly string $user,
        private readonly string $password,
        private readonly string $optionFile,
    ) {
    }

    public static function create(ServerConfig $serverConfig, string $workDir): self
    {
        $suffix = bin2hex(random_bytes(5));
        $name = 'shpd_it_rawsrc_' . $suffix;
        $user = 'shpd_it_' . $suffix;
        $password = bin2hex(random_bytes(16));

        $manager = new DatabaseManager($serverConfig);
        $manager->createDatabase($name);
        $manager->createUser($user, $password, $name);

        $optionFile = $workDir . '/source-' . $suffix . '.cnf';
        $previous = umask(0077);
        try {
            file_put_contents($optionFile, "[client]\nuser={$user}\npassword={$password}\nhost=localhost\n");
        } finally {
            umask($previous);
        }

        $database = new self($manager, $name, $user, $password, $optionFile);
        try {
            $database->connection()->loadFile(self::SQL_FILE);
        } catch (\Throwable $e) {
            $database->drop();
            throw $e;
        }
        return $database;
    }

    /** Spojení pod účtem testovací databáze. */
    public function connection(): Connection
    {
        return $this->connection ??= new Connection([
            'driver' => 'mysqli',
            'host' => 'localhost',
            'username' => $this->user,
            'password' => $this->password,
            'database' => $this->name,
            'charset' => 'utf8mb4',
        ]);
    }

    /** Heslo účtu testovací databáze — pro registr brány, který ho čte ze stdin. */
    public function password(): string
    {
        return $this->password;
    }

    /** Option file pro balič (`--defaults-file`), práva 0600. */
    public function optionFile(): string
    {
        return $this->optionFile;
    }

    public function drop(): void
    {
        $this->connection?->disconnect();
        $this->connection = null;
        @unlink($this->optionFile);
        $this->manager->dropDatabase($this->name);
        $this->manager->dropUser($this->user);
    }
}
