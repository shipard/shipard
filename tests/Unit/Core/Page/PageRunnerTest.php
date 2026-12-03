<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Page;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Page\PageContext;
use Shipard\Core\Page\PageDeclaration;
use Shipard\Core\Page\PageRegistry;
use Shipard\Core\Page\PageRunner;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;
use Shipard\Tests\Fixtures\Core\Page\NeedsArgumentsPage;
use Shipard\Tests\Fixtures\Core\Page\StaticPage;

/**
 * Izolace sestavení stránky (#194 D5): stránka i tělo karty projdou
 * kontraktem, selhání třídy se zaloguje a nahradí hláškou z katalogu jádra
 * `core.system.pageTexts` v jazyce požadavku.
 */
final class PageRunnerTest extends TestCase
{
    private string $logPath;

    protected function setUp(): void
    {
        $this->logPath = sys_get_temp_dir() . '/shpd_page_runner_' . uniqid('', true) . '.log';
        ErrorLogger::resetForTesting();
        ErrorLogger::setLogPath($this->logPath);
    }

    protected function tearDown(): void
    {
        ErrorLogger::resetForTesting();
        if (is_file($this->logPath)) {
            unlink($this->logPath);
        }
    }

    private function runner(): PageRunner
    {
        return new PageRunner(PageRegistry::fromConfig(null));
    }

    /** @param array<string, mixed> $catalog katalog `core.system.pageTexts` v jazyce požadavku */
    private function context(array $catalog = []): PageContext
    {
        return new PageContext(
            pageId: 'test.pages.static',
            db: $this->createStub(DataSourceConnection::class),
            config: ConfigRuntimeFactory::fromItems($catalog === [] ? [] : [PageRunner::TEXTS_ITEM => $catalog]),
            language: 'cs',
        );
    }

    public function testPageAndCardBodyGoThroughTheContract(): void
    {
        $declaration = new PageDeclaration('test.pages.static', StaticPage::class, 'Static');

        $this->assertSame('Static page', $this->runner()->page($declaration, $this->context())['title']);
        $this->assertSame(
            ['items' => [], 'content' => null],
            $this->runner()->cardBody($declaration, $this->context(), 'known'),
        );
        $this->assertNull($this->runner()->cardBody($declaration, $this->context(), 'unknown'));
        $this->assertFileDoesNotExist($this->logPath);
    }

    public function testFailureTextsComeFromTheCatalogOfTheRequestLanguage(): void
    {
        $declaration = new PageDeclaration('test.pages.args', NeedsArgumentsPage::class, 'Argumenty');
        $ctx = $this->context([
            'buildFailed' => ['text' => 'Stránku se nepodařilo sestavit.'],
            'cardFailed'  => ['text' => 'Obsah karty se nepodařilo načíst.'],
        ]);

        $page = $this->runner()->page($declaration, $ctx);
        $body = $this->runner()->cardBody($declaration, $ctx, 'any');

        $this->assertSame('Argumenty', $page['title']);
        $this->assertSame(
            [['type' => 'notice', 'tone' => 'danger', 'text' => 'Stránku se nepodařilo sestavit.']],
            $page['notices'],
        );
        $this->assertSame(
            ['type' => 'notice', 'tone' => 'danger', 'text' => 'Obsah karty se nepodařilo načíst.'],
            $body['content'],
        );
        // Chyba konstruktoru (Error, ne Exception) se izoluje také.
        $this->assertStringContainsString('ArgumentCountError', (string) file_get_contents($this->logPath));
    }

    public function testCatalogIsRegisteredInTheCoreModule(): void
    {
        $module = JsoncParser::parseFile(dirname(__DIR__, 4) . '/modules/core/system/module.jsonc');

        $this->assertContains(PageRunner::TEXTS_ITEM, array_column($module['config'], 'id'));
    }
}
