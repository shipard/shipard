<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Pos;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Utils\JsoncParser;

/**
 * Katalog `economy.pos.texts` proti voláním `Texts::t()` ve zdrojích
 * doplňku: každý klíč existuje, anglický fallback v PHP se shoduje s holým
 * `name` znak po znaku, každý text má češtinu i angličtinu se stejnými
 * parametry a žádný klíč katalogu není nepoužitý.
 */
class PosTextsTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../../../modules/economy/pos';

    /** @return array<string, array<string, string>> */
    private function catalog(): array
    {
        return JsoncParser::parseFile(self::MODULE . '/config/texts.jsonc')['texts'];
    }

    public function testEveryCallMatchesTheCatalog(): void
    {
        $catalog = $this->catalog();
        $calls = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::MODULE . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all("/->t\\(\\s*'([^']+)',\\s*'((?:[^'\\\\]|\\\\.)*)'/s", $source, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $calls[$match[1]][] = ['file' => $file->getFilename(), 'fallback' => stripcslashes($match[2])];
            }
            $this->assertSame(
                preg_match_all('/->t\(/', $source),
                count($matches),
                $file->getFilename() . ': Texts::t() volat s literálním klíčem i anglickým fallbackem',
            );
        }

        $this->assertNotEmpty($calls);
        foreach ($calls as $key => $uses) {
            $this->assertArrayHasKey($key, $catalog, "klíč {$key} ({$uses[0]['file']}) v katalogu chybí");
            foreach ($uses as $use) {
                $this->assertSame($catalog[$key]['name'], $use['fallback'], "{$key} ({$use['file']}): fallback se liší od holého name");
            }
        }
        $this->assertSame([], array_values(array_diff(array_keys($catalog), array_keys($calls))), 'nepoužité klíče katalogu');
    }

    public function testEveryTextHasCzechAndEnglishWithTheSameParameters(): void
    {
        foreach ($this->catalog() as $key => $text) {
            $this->assertSame($text['name'], $text['name:en'] ?? null, "{$key}: holé name je anglická varianta");
            $this->assertNotSame('', trim((string) ($text['name:cs'] ?? '')), "{$key}: chybí čeština");

            preg_match_all('/\{(\w+)\}/', $text['name'], $english);
            preg_match_all('/\{(\w+)\}/', $text['name:cs'], $czech);
            sort($english[1]);
            sort($czech[1]);
            $this->assertSame($english[1], $czech[1], "{$key}: parametry češtiny a angličtiny se liší");
        }
    }
}
