<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Database;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\ColumnDefinition;
use Shipard\Core\Database\SqlGenerator;
use Shipard\Core\Utils\JsoncParser;

/**
 * SQL nezná čas (#179 D4): čas a dnešek dostává dotaz parametrem z PHP —
 * `date('Y-m-d H:i:s')`, `date('Y-m-d')`, nebo čas, který volající už má.
 * PHP běží v zóně zdroje dat, session MariaDB ne nutně; funkce času v SQL
 * by byla druhé, nezávislé hodiny.
 *
 * Test čte zdroje `src/` a `modules/<skupina>/<modul>/src/` tokenizerem
 * a v řetězcových literálech (i částech interpolovaného řetězce a heredocu)
 * hledá volání SQL funkcí času. Komentáře se nepočítají — tokenizer je
 * vrací jako jiný druh tokenu.
 *
 * Výchozí hodnota sloupce funkcí času být nemůže: `SqlGenerator` řetězcový
 * default vždy uzavře do apostrofů. Test to drží a navíc hlídá, že takový
 * default žádná definice tabulky nenese.
 */
class SqlTimeFunctionsTest extends TestCase
{
    /**
     * Funkce, které jsou v SQL voláním jen se závorkou hned za jménem
     * (`NOW()`; s mezerou je MariaDB bez `IGNORE_SPACE` jako funkci nebere
     * — a „now (“ je běžný text).
     */
    private const CALLS = ['NOW', 'CURDATE', 'CURTIME', 'SYSDATE', 'UNIX_TIMESTAMP'];

    /** Funkce, které MariaDB vyhodnotí i bez závorky (`CURRENT_DATE`). */
    private const KEYWORDS = [
        'CURRENT_DATE', 'CURRENT_TIME', 'CURRENT_TIMESTAMP',
        'UTC_DATE', 'UTC_TIME', 'UTC_TIMESTAMP',
        'LOCALTIME', 'LOCALTIMESTAMP',
    ];

    private const HINT = 'čas a dnešek předej parametrem z PHP (date(\'Y-m-d H:i:s\') / date(\'Y-m-d\')), ne SQL funkcí — docs/time-zone.md';

    public function testSourcesHaveNoSqlTimeFunctions(): void
    {
        $files = self::sources();
        $this->assertNotEmpty($files);

        $violations = [];
        foreach ($files as $file) {
            foreach (self::violationsIn((string) file_get_contents($file)) as [$line, $function]) {
                $violations[] = sprintf('%s:%d  %s', self::relative($file), $line, $function);
            }
        }

        $this->assertTrue(
            $violations === [],
            'SQL funkce času ve zdrojích (' . count($violations) . ') — ' . self::HINT . ":\n" . implode("\n", $violations),
        );
    }

    public function testDetectsCallsInLiterals(): void
    {
        $source = <<<'PHP'
            <?php
            $db->query('UPDATE t SET modified = NOW() WHERE id = %i', $id);
            $db->query("SELECT * FROM t WHERE valid_to >= curdate() AND x = {$x} AND y < Now()");
            $sql = <<<SQL
                SELECT UNIX_TIMESTAMP(created), CURRENT_TIMESTAMP FROM t
                SQL;
            $db->query('SELECT utc_timestamp, LOCALTIME, SYSDATE( ), now ()');
            PHP;
        $this->assertSame(
            [
                [2, 'NOW'],
                [3, 'CURDATE'],
                [3, 'NOW'],
                [5, 'UNIX_TIMESTAMP'],
                [5, 'CURRENT_TIMESTAMP'],
                [7, 'UTC_TIMESTAMP'],
                [7, 'LOCALTIME'],
                [7, 'SYSDATE'],
            ],
            self::violationsIn($source),
        );
    }

    public function testIgnoresCommentsCodeAndOtherTexts(): void
    {
        $source = <<<'PHP'
            <?php
            // Žádné NOW() v SQL — čas parametrem.
            /** CURDATE() sem nepatří. */
            $now = $this->now();
            $at = self::now()->format('Y-m-d');
            $js = 'const t = Date.now(); const u = performance.now();';
            $text = 'Run it now (or later).';
            $column = ['id' => 'current_date_from', 'name' => 'snow(1)'];
            $db->query('UPDATE t SET modified = %s WHERE id = %i', date('Y-m-d H:i:s'), $id);
            PHP;
        $this->assertSame([], self::violationsIn($source));
    }

    public function testGeneratorQuotesStringDefault(): void
    {
        $column = ColumnDefinition::fromArray([
            'id' => 'created', 'name' => 'Created', 'type' => 'datetime', 'default' => 'CURRENT_TIMESTAMP',
        ]);
        $sql = SqlGenerator::generateAddColumn('t', $column);
        $this->assertStringContainsString("DEFAULT 'CURRENT_TIMESTAMP'", $sql, 'řetězcový default je literál, ne funkce');
        $this->assertStringNotContainsStringIgnoringCase('ON UPDATE', $sql);

        $plain = SqlGenerator::generateAddColumn('t', ColumnDefinition::fromArray([
            'id' => 'created', 'name' => 'Created', 'type' => 'datetime',
        ]));
        $this->assertSame([], self::functionsIn($plain), 'sloupec bez defaultu nedostane funkci času');
    }

    public function testTableDefinitionsHaveNoTimeFunctionDefaults(): void
    {
        $root = dirname(__DIR__, 4);
        $files = glob($root . '/modules/*/*/tables/*.jsonc') ?: [];
        $this->assertNotEmpty($files);

        $violations = [];
        foreach ($files as $file) {
            $definition = JsoncParser::parse((string) file_get_contents($file));
            $columns = is_array($definition['columns'] ?? null) ? $definition['columns'] : [];
            foreach ($columns as $column) {
                $default = is_array($column) ? ($column['default'] ?? null) : null;
                if (is_string($default) && self::functionsIn($default) !== []) {
                    $violations[] = sprintf('%s: sloupec %s, default %s', self::relative($file), $column['id'] ?? '?', $default);
                }
            }
        }
        $this->assertSame([], $violations, 'Výchozí hodnota sloupce nesmí být funkce času — ' . self::HINT);
    }

    // ── Hledání ─────────────────────────────────────────────────────────────

    /**
     * @return list<array{0: int, 1: string}> [řádek, funkce] v pořadí výskytu
     */
    private static function violationsIn(string $source): array
    {
        $violations = [];
        foreach (\PhpToken::tokenize($source) as $token) {
            if (!$token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                continue;
            }
            foreach (self::functionsIn($token->text) as [$offset, $function]) {
                $violations[] = [$token->line + substr_count($token->text, "\n", 0, $offset), $function];
            }
        }
        return $violations;
    }

    /**
     * @return list<array{0: int, 1: string}> [pozice v textu, funkce]
     */
    private static function functionsIn(string $text): array
    {
        // Před jménem nesmí být část identifikátoru ani přístup k členu
        // (`->now(`, `::now(`, `Date.now(`, `snow(`).
        $before = '(?<![A-Za-z0-9_$>.:])';
        $pattern = '/' . $before . '(?:(' . implode('|', self::CALLS) . ')\(|(' . implode('|', self::KEYWORDS) . ')(?![A-Za-z0-9_]))/i';
        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
            return [];
        }
        $found = [];
        foreach ($matches as $match) {
            $name = ($match[2][0] ?? '') !== '' ? $match[2][0] : $match[1][0];
            $found[] = [$match[0][1], strtoupper($name)];
        }
        return $found;
    }

    // ── Soubory ─────────────────────────────────────────────────────────────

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
