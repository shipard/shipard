<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Exchange\Dataset\E2e;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Core\Exchange\Dataset\DatasetReader;

/**
 * Co dostane ověření průchodu sekce ({@see DatasetWalkthrough::verify()}):
 * spojení a konfigurace zdroje dat **po nahrání sady** (doplněk sady už je
 * zapnutý), čtečka sady a čas běhu v zóně zdroje dat.
 */
final readonly class WalkthroughVerifyContext
{
    public function __construct(
        public DataSourceConnection $db,
        public DataSourceConfig $dsConfig,
        public DatasetReader $reader,
        public \DateTimeImmutable $now,
    ) {}
}
