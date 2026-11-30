<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Reports;

use Shipard\Core\Reports\ReportRequest;
use Shipard\Module\Imports\Core\Bridge\BridgeComposer;
use Shipard\Module\Imports\Core\Bridge\BridgeTexts;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Maps\TargetTables;

/**
 * Co má jeden běh převodního můstku společné pro všechny zdroje převodu:
 * požadavek, konektory, texty, období ve dnech a cílové tabulky — ty se
 * staví až s prvním zdrojem, který je potřebuje (načítají definice tabulek).
 */
final class BridgeContext
{
    public ?TargetTables $targets = null;

    public function __construct(
        public readonly ReportRequest $request,
        public readonly ImportConnectors $connectors,
        public readonly BridgeTexts $texts,
        public readonly BridgeComposer $composer,
        public readonly string $dateFrom,
        public readonly string $dateTo,
    ) {
    }
}
