<?php

declare(strict_types=1);

namespace Shipard\Core\Database;

use Dibi\Connection;
use Shipard\Core\Config\ServerConfig;

class DatabaseManager
{
    private Connection $connection;

    public function __construct(private readonly ServerConfig $config)
    {
        $this->connection = new Connection([
            'driver'   => 'mysqli',
            'host'     => $config->getHost(),
            'port'     => $config->getPort(),
            'username' => $config->getAdminUser(),
            'password' => $config->getAdminPassword(),
            'charset'  => 'utf8mb4',
        ]);
    }

    public function createDatabase(string $dbName): void
    {
        $this->connection->query(
            'CREATE DATABASE %n CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci',
            $dbName
        );
    }

    public function createUser(string $user, string $password, string $dbName): void
    {
        $this->connection->query(
            "CREATE USER %s@'localhost' IDENTIFIED BY %s",
            $user,
            $password
        );

        $this->connection->query(
            "GRANT ALL PRIVILEGES ON %n.* TO %s@'localhost'",
            $dbName,
            $user
        );

        $this->connection->query('FLUSH PRIVILEGES');
    }

    /** Databáze existuje — pro výstup „already gone“ při opakovaném běhu `ds-delete`. */
    public function databaseExists(string $dbName): bool
    {
        return $this->connection->query(
            'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = %s',
            $dbName
        )->fetch() !== null;
    }

    /** DB uživatel zdroje dat (`<user>@localhost`) existuje. */
    public function userExists(string $user): bool
    {
        return $this->connection->query(
            "SELECT User FROM mysql.user WHERE User = %s AND Host = 'localhost'",
            $user
        )->fetch() !== null;
    }

    /**
     * Granty účtů na databázi v `mysql.db` — `DROP DATABASE` je neodebere
     * (#103 D68). Název se hledá surový i s escapovanými podtržítky
     * (`a\_b`: tak ho ukládá phpMyAdmin i ruční GRANT s escapem; názvy
     * databází zdrojů dat podtržítka mají vždy). `db` se vrací přesně
     * tak, jak je uložený — REVOKE musí použít stejný tvar.
     *
     * @return list<array{user: string, host: string, db: string, grantOption: bool}>
     */
    public function listDatabaseGrants(string $dbName): array
    {
        $rows = $this->connection->query(
            'SELECT User, Host, Db, Grant_priv FROM mysql.db WHERE Db = %s OR Db = %s ORDER BY User, Host',
            $dbName,
            str_replace('_', '\\_', $dbName)
        )->fetchAll();
        $grants = [];
        foreach ($rows as $row) {
            $grants[] = [
                'user'        => (string) $row['User'],
                'host'        => (string) $row['Host'],
                'db'          => (string) $row['Db'],
                'grantOption' => strtoupper((string) $row['Grant_priv']) === 'Y',
            ];
        }
        return $grants;
    }

    /**
     * Odebere účtu všechna práva na databázi; `$dbAsStored` ve tvaru
     * z {@see listDatabaseGrants()}. Prázdný host = role (MariaDB) bez `@host`.
     */
    public function revokeDatabasePrivileges(string $dbAsStored, string $user, string $host, bool $grantOption): void
    {
        $statements = ['REVOKE ALL PRIVILEGES ON %n.*'];
        if ($grantOption) {
            $statements[] = 'REVOKE GRANT OPTION ON %n.*';
        }
        foreach ($statements as $statement) {
            if ($host === '') {
                $this->connection->query($statement . ' FROM %n', $dbAsStored, $user);
            } else {
                $this->connection->query($statement . ' FROM %s@%s', $dbAsStored, $user, $host);
            }
        }
        $this->connection->query('FLUSH PRIVILEGES');
    }

    public function dropDatabase(string $dbName): void
    {
        $this->connection->query('DROP DATABASE IF EXISTS %n', $dbName);
    }

    public function dropUser(string $user): void
    {
        $this->connection->query("DROP USER IF EXISTS %s@'localhost'", $user);
        $this->connection->query('FLUSH PRIVILEGES');
    }

    // ── Surové databáze vedle zdroje dat (#185 D18) ────────────────────────

    /** Práva, která smí {@see grantDatabasePrivileges()} udělit. */
    public const GRANTABLE = ['ALL PRIVILEGES', 'SELECT'];

    /**
     * Databáze, jejichž název začíná `$prefix` (doslova — `_` a `%` v prefixu
     * nejsou zástupné znaky).
     *
     * @return list<string>
     */
    public function listDatabasesLike(string $prefix): array
    {
        $rows = $this->connection->query(
            'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE %like~ ORDER BY SCHEMA_NAME',
            $prefix
        )->fetchAll();
        return array_map(static fn ($row): string => (string) $row['SCHEMA_NAME'], $rows);
    }

    /**
     * Databáze, jejichž název obsahuje `$infix` (doslova) — jedním dotazem
     * pro všechny zdroje dat serveru.
     *
     * @return list<string>
     */
    public function listDatabasesContaining(string $infix): array
    {
        $rows = $this->connection->query(
            'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE %~like~ ORDER BY SCHEMA_NAME',
            $infix
        )->fetchAll();
        return array_map(static fn ($row): string => (string) $row['SCHEMA_NAME'], $rows);
    }

    /**
     * Účty `<user>@localhost`, jejichž jméno začíná `$prefix` (doslova).
     *
     * @return list<string>
     */
    public function listUsersLike(string $prefix): array
    {
        $rows = $this->connection->query(
            "SELECT User FROM mysql.user WHERE User LIKE %like~ AND Host = 'localhost' ORDER BY User",
            $prefix
        )->fetchAll();
        return array_map(static fn ($row): string => (string) $row['User'], $rows);
    }

    /** Založí účet `<user>@localhost` bez jakýchkoli práv. */
    public function createLoginUser(string $user, #[\SensitiveParameter] string $password): void
    {
        $this->connection->query(
            "CREATE USER %s@'localhost' IDENTIFIED BY %s",
            $user,
            $password
        );
    }

    /**
     * Udělí účtu práva na jednu databázi. Název databáze jde do `GRANT`
     * s escapovanými zástupnými znaky (`a\_b`) — bez escapu je `_` v názvu
     * zástupný znak a grant by platil i pro jiné databáze stejné délky.
     * {@see listDatabaseGrants()} čte oba tvary. Prázdný host = role.
     *
     * @param list<string> $privileges hodnoty z {@see GRANTABLE}
     */
    public function grantDatabasePrivileges(string $dbName, string $user, string $host, array $privileges): void
    {
        if ($privileges === [] || array_diff($privileges, self::GRANTABLE) !== []) {
            throw new \InvalidArgumentException('Unsupported privileges: ' . implode(', ', $privileges));
        }
        $statement = 'GRANT ' . implode(', ', $privileges) . ' ON %n.*';
        $pattern = self::escapeGrantPattern($dbName);
        if ($host === '') {
            $this->connection->query($statement . ' TO %n', $pattern, $user);
        } else {
            $this->connection->query($statement . ' TO %s@%s', $pattern, $user, $host);
        }
        $this->connection->query('FLUSH PRIVILEGES');
    }

    /** Název databáze jako doslovný vzor pro `GRANT` (`_` → `\_`, `%` → `\%`). */
    public static function escapeGrantPattern(string $dbName): string
    {
        return addcslashes($dbName, '\\_%');
    }

    /**
     * Smaže databázi i s granty všech účtů na ni — `DROP DATABASE` sám
     * řádky v `mysql.db` nechává. Opakovatelné (databáze už nemusí existovat).
     */
    public function dropDatabaseWithGrants(string $dbName): void
    {
        foreach ($this->listDatabaseGrants($dbName) as $grant) {
            $this->revokeDatabasePrivileges($grant['db'], $grant['user'], $grant['host'], $grant['grantOption']);
        }
        $this->dropDatabase($dbName);
    }

    /**
     * Tabulky databáze — jen `BASE TABLE`, bez pohledů.
     *
     * @return list<string>
     */
    public function listTables(string $dbName): array
    {
        $rows = $this->connection->query(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
            $dbName
        )->fetchAll();
        return array_map(static fn ($row): string => (string) $row['TABLE_NAME'], $rows);
    }

    /** Přesný počet řádků tabulky (`COUNT(*)`, ne odhad z `information_schema`). */
    public function countRows(string $dbName, string $table): int
    {
        return (int) $this->connection->query('SELECT COUNT(*) FROM %n.%n', $dbName, $table)->fetchSingle();
    }

    /**
     * Sloupce všech tabulek databáze v pořadí definice. `type` je
     * `DATA_TYPE` z `information_schema` (malými písmeny), `length`
     * `CHARACTER_MAXIMUM_LENGTH` (jen u textových a binárních typů).
     *
     * @return array<string, list<array{name: string, type: string, nullable: bool, length: ?int}>>
     */
    public function listColumns(string $dbName): array
    {
        $rows = $this->connection->query(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS dt, IS_NULLABLE AS n, CHARACTER_MAXIMUM_LENGTH AS len'
            . ' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s ORDER BY TABLE_NAME, ORDINAL_POSITION',
            $dbName
        )->fetchAll();
        $columns = [];
        foreach ($rows as $row) {
            $columns[(string) $row['t']][] = [
                'name'     => (string) $row['c'],
                'type'     => strtolower((string) $row['dt']),
                'nullable' => strtoupper((string) $row['n']) === 'YES',
                'length'   => $row['len'] === null ? null : (int) $row['len'],
            ];
        }
        return $columns;
    }

    /**
     * Vyprázdní textový nebo binární sloupec ve všech řádcích, které v něm
     * něco nesou, a vrátí jejich počet. Hodnota je `NULL`, když ho sloupec
     * připouští, jinak `$empty`. Řádky, které už prázdné jsou, se nemění.
     *
     * `$empty` je prázdná hodnota sloupce v bajtech: prázdný řetězec,
     * u `binary(n)` n nulových bajtů (kratší hodnotu server doplní nulami,
     * takže prázdný řetězec tam uložit nejde). Porovnává se po bajtech.
     */
    public function clearColumn(string $dbName, string $table, string $column, bool $nullable, string $empty = ''): int
    {
        if ($nullable) {
            $this->connection->query(
                'UPDATE %n.%n SET %n = NULL WHERE %n IS NOT NULL AND %n <> %bin',
                $dbName, $table, $column, $column, $column, $empty
            );
        } else {
            $this->connection->query(
                'UPDATE %n.%n SET %n = %bin WHERE %n <> %bin',
                $dbName, $table, $column, $empty, $column, $empty
            );
        }
        return $this->connection->getAffectedRows();
    }

    /** Počet řádků, kde sloupec není `NULL` ani prázdný (viz {@see clearColumn()}). */
    public function countFilled(string $dbName, string $table, string $column, string $empty = ''): int
    {
        return (int) $this->connection->query(
            'SELECT COUNT(*) FROM %n.%n WHERE %n IS NOT NULL AND %n <> %bin',
            $dbName, $table, $column, $column, $empty
        )->fetchSingle();
    }

    /** Velikost dat a indexů databáze v bajtech podle `information_schema`. */
    public function databaseBytes(string $dbName): int
    {
        return (int) $this->connection->query(
            'SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s',
            $dbName
        )->fetchSingle();
    }

    public function generatePassword(): string
    {
        $charset = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*()_+-=[]{}|';
        $length = 32;
        $charsetLength = strlen($charset);
        $password = '';

        for ($i = 0; $i < $length; $i++) {
            $password .= $charset[random_int(0, $charsetLength - 1)];
        }

        return $password;
    }
}
