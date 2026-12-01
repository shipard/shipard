<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Process;

use PHPUnit\Framework\TestCase;

/**
 * `PATH` procesu čte a prochází jen `Core\Process\SystemPath` (#185 D64).
 * Test čte zdroje v `src/` a `modules/<skupina>/<modul>/src/` tokenizerem
 * (komentáře se vynechají samy) a hlídá dvě věci:
 *
 *  - žádné `getenv('PATH')`, `$_SERVER['PATH']` ani `$_ENV['PATH']` — ruční
 *    hledání nástroje v requestu PHP-FPM (`clear_env`) nenajde nic;
 *  - žádný další pevný seznam cest (`…:/usr/bin…`) — výchozí cesta je jedna.
 *
 * Nástroj se hledá přes `SystemPath::findTool()`, výchozí cesta je
 * `SystemPath::DEFAULT`. Pole prostředí potomka (`$env['PATH']`) test
 * nezajímá.
 */
class SystemPathUsageTest extends TestCase
{
    /** Soubor → důvod, proč smí `PATH` procesu číst sám. */
    private const ALLOWED = [
        'src/Core/Process/SystemPath.php'      => 'jediné místo čtení PATH a výchozí cesty',
        'src/Core/Process/DetachedProcess.php' => 'obnova PATH rodiče po spawnu',
    ];

    /** Aspoň dva absolutní adresáře oddělené dvojtečkou (`/usr/bin:/bin`); regulární výraz to není. */
    private const PATH_LIST = '~^(?:/[A-Za-z0-9._-]+)+(?::(?:/[A-Za-z0-9._-]+)+)+$~';

    private const HINT ='nástroj hledej přes Shipard\\Core\\Process\\SystemPath::findTool(),'
        . ' výchozí cesta je SystemPath::DEFAULT';

    public function testProcessPathIsReadOnlyBySystemPath(): void
    {
        $files = self::sources();
        $this->assertNotEmpty($files);

        $violations = [];
        $usedExceptions = [];
        foreach ($files as $file) {
            $relative = self::relative($file);
            $found = self::usagesIn((string) file_get_contents($file));
            if ($found === []) {
                continue;
            }
            if (isset(self::ALLOWED[$relative])) {
                $usedExceptions[$relative] = true;
                continue;
            }
            foreach ($found as [$line, $what]) {
                $violations[] = sprintf('%s:%d  %s', $relative, $line, $what);
            }
        }

        $this->assertSame(
            [],
            $violations,
            'PATH procesu mimo SystemPath (' . count($violations) . ') — ' . self::HINT . ":\n" . implode("\n", $violations),
        );

        $stale = array_values(array_diff(array_keys(self::ALLOWED), array_keys($usedExceptions)));
        $this->assertSame([], $stale, 'Výjimka, která PATH nečte — smaž ji ze seznamu ALLOWED');
    }

    public function testDetectsPathReadsAndPathLists(): void
    {
        $source = <<<'PHP'
            <?php
            $a = getenv('PATH');
            $b = \getenv ( "PATH", true );
            $c = $_SERVER['PATH'] ?? '';
            $d = $_ENV["PATH"];
            $e = '/usr/local/bin:/usr/bin:/bin';
            // $f = getenv('PATH') v komentáři nevadí
            PHP;
        $this->assertSame(
            [
                [2, "getenv('PATH')"],
                [3, 'getenv("PATH")'],
                [4, "\$_SERVER['PATH']"],
                [5, '$_ENV["PATH"]'],
                [6, "'/usr/local/bin:/usr/bin:/bin'"],
            ],
            self::usagesIn($source),
        );
    }

    public function testIgnoresChildEnvironmentAndOtherVariables(): void
    {
        $source = <<<'PHP'
            <?php
            $env['PATH'] = SystemPath::DEFAULT;
            $path = $this->env['PATH'] ?? UpdateEnvironment::DEFAULT_PATH;
            $home = getenv('HOME');
            $browsers = getenv('PLAYWRIGHT_BROWSERS_PATH');
            $bin = '/usr/bin/php';
            $socket = 'unix:/run/php.sock';
            $prefix = '/^(ean|sku):/';
            $link = '/^mailto:/i';
            $object->getenv('PATH');
            PHP;
        $this->assertSame([], self::usagesIn($source));
    }

    // ---------------------------------------------------------------------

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

    /**
     * Čtení `PATH` procesu a pevné seznamy cest: [řádek, co].
     *
     * @return list<array{0: int, 1: string}>
     */
    private static function usagesIn(string $source): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $token): bool => !$token->isIgnorable(),
        ));

        $found = [];
        foreach ($tokens as $i => $token) {
            if ($token->id !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $value = substr($token->text, 1, -1);

            if ($value === 'PATH') {
                $before = $tokens[$i - 1] ?? null;
                $subject = $tokens[$i - 2] ?? null;
                $caller = $tokens[$i - 3] ?? null;
                if ($before?->text === '(' && $subject !== null
                    && in_array($subject->id, [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                    && strtolower(ltrim($subject->text, '\\')) === 'getenv'
                    && !in_array($caller?->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)
                ) {
                    $found[] = [$token->line, 'getenv(' . $token->text . ')'];
                } elseif ($before?->text === '[' && $subject?->id === T_VARIABLE
                    && in_array($subject->text, ['$_SERVER', '$_ENV'], true)
                ) {
                    $found[] = [$token->line, $subject->text . '[' . $token->text . ']'];
                }
                continue;
            }

            // Seznam cest: aspoň dva absolutní adresáře oddělené dvojtečkou.
            if (preg_match(self::PATH_LIST, $value) === 1) {
                $found[] = [$token->line, $token->text];
            }
        }
        return $found;
    }
}
