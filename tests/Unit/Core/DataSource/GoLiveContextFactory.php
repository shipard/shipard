<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\DataSource;

use PHPUnit\Framework\MockObject\MockObject;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Utils\JsoncParser;

/**
 * Kontext handleru přechodu pro testy handlerů v modulech: konfigurace zdroje
 * dat ve zvoleném režimu a katalog textů modulu ze skutečného zdrojového
 * JSONC, lokalizovaný tak, jak ho dá kompilace.
 */
trait GoLiveContextFactory
{
    public const string GO_LIVE_NOW = '2027-01-04 10:00:00';

    protected function goLiveContext(
        DataSourceConnection $db,
        OperatingMode $from,
        bool $empty = false,
        ?ConfigRuntime $config = null,
        string $language = 'cs',
    ): GoLiveContext {
        $dsConfig = $this->createMock(DataSourceConfig::class);
        $dsConfig->method('operatingMode')->willReturn($from);
        $dsConfig->method('isConversion')->willReturn($from === OperatingMode::Conversion);

        return new GoLiveContext($db, $dsConfig, $config, $language, $empty, new \DateTimeImmutable(self::GO_LIVE_NOW));
    }

    /** Konfigurace s jedním katalogem ze zdrojového JSONC v daném jazyce. */
    protected function catalogConfig(string $cfgItemId, string $repoPath, string $language = 'cs'): ConfigRuntime&MockObject
    {
        $catalog = ConfigLocalizer::localize(JsoncParser::parseFile(dirname(__DIR__, 4) . '/' . $repoPath), $language);
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(static fn (string $id): mixed => $id === $cfgItemId ? $catalog : null);
        return $config;
    }

    /** Spojení, které na počet odpoví číslem a pamatuje si argumenty dotazu. */
    protected function countingDb(int $count, ?array &$query = null): DataSourceConnection&MockObject
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchSingle')->willReturnCallback(function (mixed ...$args) use ($count, &$query): int {
            $query = $args;
            return $count;
        });
        return $db;
    }
}
