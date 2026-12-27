<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\DataSource;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Utils\JsoncParser;

/**
 * Texty přechodu do ostrého provozu (#56 D13): anglický fallback v PHP je
 * znak po znaku holé `name` katalogu a každý klíč katalogu kód používá —
 * jinak by se konzole (bez katalogu) a aplikace rozešly, nebo by v katalogu
 * zůstal text, který nikdo nečte.
 */
class GoLiveTextsCatalogTest extends TestCase
{
    /** @return array<string, array{string, ?string, string, string}> katalog, sekce, prefix klíčů, zdroj */
    public static function catalogs(): array
    {
        return [
            'core handlers' => ['modules/core/system/config/goLiveTexts.jsonc', 'texts', 'handler.', 'src/Core/DataSource/GoLiveHandlers.php'],
            'core state' => ['modules/core/system/config/goLiveTexts.jsonc', 'texts', 'state.', 'src/Core/DataSource/GoLive.php'],
            'core reset' => ['modules/core/system/config/goLiveTexts.jsonc', 'texts', 'reset.', 'src/Core/DataSource/GoLive.php'],
            'core checks' => ['modules/core/system/config/goLiveTexts.jsonc', 'texts', 'checks.', 'src/Core/DataSource/GoLive.php'],
            'mail' => ['modules/core/mailOutbound/config/texts.jsonc', 'texts', 'goLive.', 'modules/core/mailOutbound/src/GoLive/MailGoLiveHandler.php'],
            'sales' => ['modules/economy/salesRegistration/config/texts.jsonc', 'texts', 'goLive.', 'modules/economy/salesRegistration/src/GoLive/SalesGoLiveHandler.php'],
            'imports' => ['modules/imports/core/config/texts.jsonc', null, 'goLive.', 'modules/imports/core/src/GoLive/ConversionGoLiveHandler.php'],
            'invoicing' => ['modules/economy/periodicInvoicing/config/texts.jsonc', null, 'goLive.', 'modules/economy/periodicInvoicing/src/GoLive/InvoicingGoLiveHandler.php'],
        ];
    }

    public function testEveryKeyOfTheCoreCatalogIsCovered(): void
    {
        $catalog = JsoncParser::parseFile(dirname(__DIR__, 4) . '/modules/core/system/config/goLiveTexts.jsonc');
        foreach (array_keys($catalog['texts']) as $key) {
            $this->assertMatchesRegularExpression('/^(handler|state|reset|checks)\\./', $key, "klíč {$key} nehlídá žádný řádek catalogs()");
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('catalogs')]
    public function testFallbackInPhpIsTheBareNameOfTheCatalog(string $catalogFile, ?string $section, string $prefix, string $sourceFile): void
    {
        $root = dirname(__DIR__, 4) . '/';
        $catalog = JsoncParser::parseFile($root . $catalogFile);
        $defs = $section !== null ? $catalog[$section] : $catalog;
        $source = (string) file_get_contents($root . $sourceFile);

        $keys = array_values(array_filter(array_keys($defs), static fn (string $key): bool => str_starts_with($key, $prefix)));
        $this->assertNotEmpty($keys);

        foreach ($keys as $key) {
            $def = $defs[$key];
            $this->assertSame($def['name'], $def['name:en'], "{$catalogFile}: {$key} — holé name je anglická varianta");
            $this->assertNotSame($def['name'], $def['name:cs'], "{$catalogFile}: {$key} — chybí český text");
            $this->assertStringContainsString("'{$key}'", $source, "{$sourceFile} klíč {$key} nepoužívá");
            $this->assertStringContainsString("'{$def['name']}'", $source, "{$sourceFile}: fallback klíče {$key} se liší od katalogu");
        }
    }
}
