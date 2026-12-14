<?php
declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Auth;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Utils\JsoncParser;

/**
 * Do tabulky identit uživatelů a do evidence jejich událostí zapisuje jen
 * `Core\Auth\UserIdentities` (#44 D10). Jiný zápis by připojil nebo odpojil
 * účet bez události, bez odhlášení uživatele a bez pojistky posledního
 * správce.
 *
 * Test čte zdroje `src/` a `modules/<skupina>/<modul>/src/` a hledá zápis
 * do obou tabulek: SQL `INSERT` / `UPDATE` / `DELETE` / `REPLACE` /
 * `TRUNCATE` a metody spojení `insertRow` / `updateWhere` / `deleteWhere`
 * s názvem tabulky. Čtení (`SELECT … FROM`, `JOIN`) je dovolené kdekoli.
 * Cestu mimo zdroje — generické CRUD — zavírá definice obou tabulek.
 */
class UserIdentitiesWriteTest extends TestCase
{
    private const TABLES = ['core_system_user_identities', 'core_system_user_identity_events'];

    private const ONLY_WRITER = 'src/Core/Auth/UserIdentities.php';

    private const HINT = 'identity uživatelů zapisuje jen Core\\Auth\\UserIdentities (link / unlink / touchLogin) — docs/auth.md';

    public function testOnlyTheServiceWritesIdentityTables(): void
    {
        $files = self::sources();
        $this->assertNotEmpty($files);
        $this->assertContains(self::ONLY_WRITER, array_map(self::relative(...), $files));

        $violations = [];
        foreach ($files as $file) {
            if (self::relative($file) === self::ONLY_WRITER) {
                continue;
            }
            foreach (self::writesIn((string) file_get_contents($file)) as [$line, $what]) {
                $violations[] = sprintf('%s:%d  %s', self::relative($file), $line, $what);
            }
        }

        $this->assertTrue(
            $violations === [],
            'Zápis do tabulek identit mimo službu (' . count($violations) . ') — ' . self::HINT . ":\n" . implode("\n", $violations),
        );
    }

    public function testServiceItselfIsDetectedAsWriter(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::ONLY_WRITER);

        $this->assertNotSame([], self::writesIn($source), 'hledání musí zápis služby vidět — jinak test nic nehlídá');
    }

    /**
     * Generické CRUD a automatický formulář jsou další cesta zápisu mimo
     * zdroje: `systemManaged` jim bere založení a smazání řádku, `system`
     * u každého sloupce jeho přepsání.
     */
    public function testTablesAreClosedToGenericWrites(): void
    {
        foreach (self::TABLES as $table) {
            $file = dirname(__DIR__, 4) . '/modules/core/system/tables/' . $table . '.jsonc';
            $definition = JsoncParser::parse((string) file_get_contents($file));

            $this->assertTrue($definition['systemManaged'] ?? false, "{$table}: chybí systemManaged");
            foreach ($definition['columns'] as $column) {
                if (!empty($column['primaryKey'])) {
                    continue;
                }
                $this->assertTrue(
                    $column['system'] ?? false,
                    "{$table}.{$column['id']}: sloupec musí být system — jinak ho přepíše generické CRUD",
                );
            }
        }
    }

    public function testDetectsWrites(): void
    {
        $source = <<<'PHP'
            <?php
            $db->insertRow('core_system_user_identities', $row);
            $db->deleteWhere("core_system_user_identities", 'user_id = %i', $id);
            $db->updateWhere( 'core_system_user_identity_events', $data, 'id = %i', $id);
            $db->execute('UPDATE core_system_user_identities SET last_login = %s WHERE id = %i', $now, $id);
            $db->execute('DELETE FROM `core_system_user_identities` WHERE id = %i', $id);
            $db->execute("insert into core_system_user_identity_events (user_id) VALUES (%i)", $id);
            $db->execute('UPDATE core_system_users u JOIN core_system_user_identities i ON i.user_id = u.id SET i.last_login = NULL');
            $db->execute(
                'DELETE
                 FROM core_system_user_identities WHERE user_id = %i',
                $id,
            );
            PHP;

        $this->assertSame(
            [2, 3, 4, 5, 6, 7, 8, 10],
            array_column(self::writesIn($source), 0),
        );
    }

    public function testIgnoresReadsAndOtherTables(): void
    {
        $source = <<<'PHP'
            <?php
            // DELETE FROM core_system_user_identities — jen v komentáři
            $db->fetchRow('SELECT * FROM core_system_user_identities WHERE id = %i', $id);
            $db->fetchAll('SELECT u.login FROM core_system_users u LEFT JOIN core_system_user_identities i ON i.user_id = u.id');
            $db->insertRow('core_system_users', $row);
            $db->execute('UPDATE core_system_users SET is_admin = 1 WHERE id IN (SELECT user_id FROM core_system_user_identities)');
            $keep = ['core_system_users', 'core_system_user_identities'];
            PHP;

        $this->assertSame([], self::writesIn($source));
    }

    // ── Hledání ─────────────────────────────────────────────────────────────

    /**
     * Zápisy do hlídaných tabulek ve zdroji: `[řádek, nalezený text]`,
     * nejvýš jeden na řádek. Komentáře se nepočítají.
     *
     * @return list<array{0: int, 1: string}>
     */
    private static function writesIn(string $source): array
    {
        $tables = implode('|', array_map(preg_quote(...), self::TABLES));
        $table = '`?(?:' . $tables . ')\b`?';
        $patterns = [
            // Metody spojení s názvem tabulky jako prvním argumentem.
            '/\b(?:insertRow|updateWhere|deleteWhere)\s*\(\s*[\'"](?:' . $tables . ')[\'"]/',
            // SQL: tabulka je cílem příkazu.
            '/\b(?:INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|DELETE\s+FROM|TRUNCATE\s+(?:TABLE\s+)?|UPDATE)\s+' . $table . '/i',
            // SQL: UPDATE přes JOIN — hlídaná tabulka před SET.
            '/\bUPDATE\b[^;\'"]*\bJOIN\s+' . $table . '[^;\'"]*\bSET\b/i',
        ];

        // Nad celým zdrojem bez komentářů — SQL bývá rozepsané na víc řádků.
        $code = self::withoutComments($source);
        $found = [];
        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$text, $offset]) {
                $line = substr_count($code, "\n", 0, $offset) + 1;
                $found[$line] ??= [$line, (string) preg_replace('/\s+/', ' ', trim($text))];
            }
        }
        ksort($found);
        return array_values($found);
    }

    /** Zdroj bez komentářů; řádky zůstávají na svých místech (řetězce také — SQL je v nich). */
    private static function withoutComments(string $source): string
    {
        $code = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            $code .= $token->is([T_COMMENT, T_DOC_COMMENT])
                ? str_repeat("\n", substr_count($token->text, "\n"))
                : $token->text;
        }
        return $code;
    }

    /** @return list<string> */
    private static function sources(): array
    {
        $root = dirname(__DIR__, 4);
        $files = self::phpFiles($root . '/src');
        foreach (glob($root . '/modules/*/*/src', GLOB_ONLYDIR) ?: [] as $dir) {
            array_push($files, ...self::phpFiles($dir));
        }
        sort($files);
        return $files;
    }

    /** @return list<string> */
    private static function phpFiles(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        return $files;
    }

    private static function relative(string $file): string
    {
        return substr($file, strlen(dirname(__DIR__, 4)) + 1);
    }
}
