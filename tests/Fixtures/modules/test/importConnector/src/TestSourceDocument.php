<?php

declare(strict_types=1);

namespace Shipard\Module\Test\ImportConnector;

use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\SourceDocument;

/**
 * Fixture: dokument zdroje převodu s konektorem `testSystem` — zkompilovaná
 * konfigurace testovacího zdroje dat ho nezná (fixture modul v něm zapnutý
 * není).
 */
final class TestSourceDocument extends SourceDocument
{
    protected function connectors(): ImportConnectors
    {
        return new ImportConnectors([TestSystemConnector::KIND => new TestSystemConnector()]);
    }
}
