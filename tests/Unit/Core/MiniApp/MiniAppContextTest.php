<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\MiniApp;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\MiniApp\MiniAppContext;

/**
 * Kontext operace miniaplikace: co operace zakládající doklad potřebuje,
 * je nepovinné — bez toho je `null`, aby to operace poznala a odmítla.
 */
class MiniAppContextTest extends TestCase
{
    public function testDocumentServicesAreMissingByDefault(): void
    {
        $ctx = new MiniAppContext('demo', $this->createStub(DataSourceConnection::class), new \DateTimeImmutable('2026-12-24 10:00:00'));

        $this->assertNull($ctx->documents);
        $this->assertSame([], $ctx->tables);
        $this->assertNull($ctx->dispatcher);
    }

    public function testCarriesDocumentServices(): void
    {
        $documents = new DocumentRegistry();
        $dispatcher = new DocumentEventDispatcher();

        $ctx = new MiniAppContext(
            'demo',
            $this->createStub(DataSourceConnection::class),
            new \DateTimeImmutable('2026-12-24 10:00:00'),
            documents: $documents,
            tables: ['docs_core_heads' => 'definition'],
            dispatcher: $dispatcher,
        );

        $this->assertSame($documents, $ctx->documents);
        $this->assertSame(['docs_core_heads' => 'definition'], $ctx->tables);
        $this->assertSame($dispatcher, $ctx->dispatcher);
    }
}
