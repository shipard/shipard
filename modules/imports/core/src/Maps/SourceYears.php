<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Maps;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Connector\ImportConnectors;
use Shipard\Module\Imports\Core\Connector\SourceFiscalYear;
use Shipard\Module\Imports\Core\Raw\RawSnapshotReader;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;

/**
 * Fiskální roky zdroje převodu z jeho konektoru a aktivního snímku (#185
 * D33, task U4) — nabídka prvního převáděného roku ve formuláři zdroje
 * a její kontrola při uložení. Bez konektoru nebo snímku roky nejsou
 * a `status` říká proč.
 */
final readonly class SourceYears
{
    public const OK = 'ok';
    public const NO_CONNECTOR = 'noConnector';
    public const NO_SNAPSHOT = 'noSnapshot';

    /** @param list<SourceFiscalYear> $years */
    private function __construct(
        public string $status,
        public array $years = [],
    ) {
    }

    public static function load(
        DataSourceConnection $db,
        DataSourceConfig $dsConfig,
        ImportConnectors $connectors,
        string $code,
        string $kind,
    ): self {
        $connector = $connectors->get($kind);
        if ($connector === null) {
            return new self(self::NO_CONNECTOR);
        }
        try {
            $reader = RawSnapshotReader::forSource($db, $dsConfig, $code);
        } catch (RawSnapshotUnavailable | \InvalidArgumentException) {
            return new self(self::NO_SNAPSHOT);
        }
        try {
            return new self(self::OK, array_values($connector->fiscalYears($reader)));
        } finally {
            $reader->disconnect();
        }
    }

    public function available(): bool
    {
        return $this->status === self::OK;
    }

    public function find(string $key): ?SourceFiscalYear
    {
        foreach ($this->years as $year) {
            if ($year->key === $key) {
                return $year;
            }
        }
        return null;
    }
}
