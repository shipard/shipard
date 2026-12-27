<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

use Shipard\Api\DocumentEventHandlerLoader;
use Shipard\Api\DocumentLoader;
use Shipard\Api\JournalEventHandlerLoader;
use Shipard\Api\TableLoader;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Server\DataSourceUpgradeLock;

/**
 * Produkční zapojení přechodu do ostrého provozu ({@see GoLiveEnvironment}):
 * server podle `server.json`, moduly a registrace zdroje dat stejným
 * zjišťováním jako příkazy a API.
 *
 * Bez čitelného `server.json` se server bere jako **neprodukční** (jako
 * `ds-reset`) a pojistka pošty je fail-closed — plán ji tak ukáže.
 * Registr dokumentů a definice tabulek pro kontext handlerů se načítají
 * nanejvýš jednou; když načíst nejdou, kontext je nedostane a handler,
 * který je potřebuje, skončí blokem.
 */
final class GoLiveRuntime implements GoLiveEnvironment
{
    private ?DataSourceConnection $connection = null;
    private bool $configLoaded = false;
    private ?ConfigRuntime $config = null;

    public function __construct(
        private readonly string $dsDir,
        private readonly ?ServerConfig $serverConfig,
        private readonly ModulePathResolver $modulePaths,
        private readonly string $language = 'en',
    ) {
    }

    /** Zapojení podle `/etc/shipard/server.json`; `$language` je jazyk textů nálezů (konzole anglicky). */
    public static function forDataSource(string $dsDir, string $language = 'en'): self
    {
        $mainRoot = dirname(__DIR__, 3) . '/modules';
        try {
            $serverConfig = new ServerConfig();
            $serverConfig->load();
            $paths = ModulePathResolver::fromServerConfig($serverConfig, $mainRoot);
        } catch (\Throwable) {
            $serverConfig = null;
            $paths = new ModulePathResolver([$mainRoot]);
        }
        return new self($dsDir, $serverConfig, $paths, $language);
    }

    public function isProduction(): bool
    {
        try {
            return $this->serverConfig?->getMode() === 'production';
        } catch (\Throwable) {
            return false;
        }
    }

    public function serverMailSafety(): MailSafetyConfig
    {
        return $this->serverConfig !== null
            ? MailSafetyConfig::forServer($this->serverConfig)
            : MailSafetyConfig::failClosed('server.json cannot be read');
    }

    public function config(): ?ConfigRuntime
    {
        if (!$this->configLoaded) {
            $this->configLoaded = true;
            try {
                $this->config = ConfigRuntime::load($this->dsDir, $this->language);
            } catch (\Throwable) {
                $this->config = null;
            }
        }
        return $this->config;
    }

    public function modules(DataSourceConfig $config): array
    {
        $errors = [];
        return array_values(ModuleResolver::resolve(
            ModuleLoader::loadAllModules($this->modulePaths),
            $config->getModules(),
            $errors,
        ));
    }

    public function context(DataSourceConfig $config, bool $empty, \DateTimeImmutable $now): GoLiveContext
    {
        $db = $this->connection($config);
        $runtime = $this->config();

        $documents = null;
        $tables = [];
        $dispatcher = null;
        try {
            $tables = TableLoader::load($config, $this->modulePaths, $this->language);
            $documents = DocumentLoader::load($config, $this->modulePaths);
            if ($runtime !== null) {
                $dibi = $db->getDibiConnection();
                $journal = JournalEventHandlerLoader::load($config, $this->modulePaths, $dibi, $runtime);
                $dispatcher = DocumentEventHandlerLoader::load($config, $this->modulePaths, $dibi, $runtime, $journal);
            }
        } catch (\Throwable $e) {
            ErrorLogger::error('go-live: document registry could not be loaded for the handlers', ['error' => $e->getMessage()]);
        }

        return new GoLiveContext(
            $db,
            $config,
            $runtime,
            $this->language,
            $empty,
            $now,
            $this->serverConfig,
            $documents,
            $tables,
            $dispatcher,
        );
    }

    public function reset(DataSourceConfig $config): DataSourceReset
    {
        return DataSourceReset::forDataSource($config, $this->connection($config), $this->modulePaths, dsDir: $this->dsDir);
    }

    public function lock(): DataSourceUpgradeLock
    {
        return DataSourceUpgradeLock::forDataSource($this->dsDir);
    }

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }

    /** Jedno spojení pro plán, handlery i reset — heslo k databázi se mezi režimy nemění. */
    private function connection(DataSourceConfig $config): DataSourceConnection
    {
        return $this->connection ??= new DataSourceConnection($config);
    }
}
