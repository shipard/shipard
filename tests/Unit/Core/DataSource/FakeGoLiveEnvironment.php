<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\DataSource;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\DataSource\GoLiveContext;
use Shipard\Core\DataSource\GoLiveEnvironment;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Server\DataSourceUpgradeLock;

/**
 * Okolí služby přechodu pro testy: server, moduly, spojení, zámek a hodiny
 * z testu. Zdroj dat sám (`main.json`, `state.json`) je skutečný adresář —
 * služba ho čte a zapisuje stejně jako v provozu.
 */
final class FakeGoLiveEnvironment implements GoLiveEnvironment
{
    public bool $production = false;
    public MailSafetyConfig $serverSafety;
    public ?ConfigRuntime $config = null;
    /** @var list<ModuleDefinition> */
    public array $modules = [];
    /** Výjimka místo kontextu handlerů. */
    public ?\Throwable $contextFails = null;
    /** Výjimka místo služby resetu. */
    public ?\Throwable $resetFails = null;
    public string $now = '2027-01-04 10:00:00';
    /** @var list<array{mode: string, empty: bool}> s čím si služba řekla o kontext */
    public array $contexts = [];
    public int $resets = 0;

    public function __construct(
        private readonly string $dsDir,
        private readonly string $runDir,
        private readonly DataSourceConnection $db,
        private readonly DataSourceReset $reset,
    ) {
        $this->serverSafety = MailSafetyConfig::off();
    }

    public function isProduction(): bool
    {
        return $this->production;
    }

    public function serverMailSafety(): MailSafetyConfig
    {
        return $this->serverSafety;
    }

    public function config(): ?ConfigRuntime
    {
        return $this->config;
    }

    public function modules(DataSourceConfig $config): array
    {
        return $this->modules;
    }

    public function context(DataSourceConfig $config, bool $empty, \DateTimeImmutable $now): GoLiveContext
    {
        if ($this->contextFails !== null) {
            throw $this->contextFails;
        }
        $this->contexts[] = ['mode' => $config->operatingMode()->value, 'empty' => $empty];
        return new GoLiveContext($this->db, $config, $this->config, 'en', $empty, $now);
    }

    public function reset(DataSourceConfig $config): DataSourceReset
    {
        if ($this->resetFails !== null) {
            throw $this->resetFails;
        }
        $this->resets++;
        return $this->reset;
    }

    public function lock(): DataSourceUpgradeLock
    {
        return DataSourceUpgradeLock::forDataSource($this->dsDir, $this->runDir);
    }

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->now);
    }
}
