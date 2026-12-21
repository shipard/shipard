<?php

declare(strict_types=1);

namespace Shipard\Core\Mail;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Settings\SettingsStore;
use Shipard\Module\Core\Attachments\AttachmentService;

/**
 * Jediný wiring point služby odchozí pošty — používají CLI příkazy
 * (mail-outbox-run, mail-send-test) a HTTP volající (auth Fáze 0b).
 * Tady se také mergí relay konfigurace: DS override ?? server default
 * (config třídy se navzájem nevidí, záměrně). Pojistka odchozí pošty
 * (`mail.safety`, #95) je výsledná pojistka zdroje dat — server a nad ním
 * jen zpřísnění ze zdroje dat (`MailSafetyConfig::forDataSource()`, #191 D32).
 *
 * Co služba dostane navíc, říkají **aktivní moduly zdroje dat**: posluchače
 * výsledku transportu deklarují moduly (`mailOutboxListeners` —
 * {@see OutboxListeners}) a přílohy zpráv umí jen zdroj dat s modulem
 * `core.attachments`. Továrna sama žádný modul nad rámec odchozí pošty
 * nezná, takže funguje i ve zdroji dat bez agendy pošty (hosting).
 */
final class MailServiceFactory
{
    /** Modul, bez kterého zpráva nemůže nést přílohy. */
    private const ATTACHMENTS_MODULE = 'core.attachments';

    /**
     * @param ?ModulePathResolver $modulePaths Cesty modulů, pokud je volající
     *        už má (API); jinak si je továrna složí ze `server.json`.
     */
    public static function create(
        DataSourceConfig $dsConfig,
        DataSourceConnection $db,
        ?ServerConfig $serverConfig = null,
        ?ModulePathResolver $modulePaths = null,
    ): MailOutboxService {
        $loadError = null;
        if ($serverConfig === null) {
            try {
                $serverConfig = new ServerConfig();
                $serverConfig->load();
            } catch (\Throwable $e) {
                // Chybějící/rozbitý server.json nesmí položit DS operace —
                // bez relay skončí zpráva ve fail větvi s jasnou hláškou.
                // Pro pojistku to neplatí: bez konfigurace nic neodejde.
                $serverConfig = null;
                $loadError    = $e->getMessage();
            }
        }

        $relay  = $dsConfig->getMailRelay() ?? self::serverRelay($serverConfig);
        $safety = MailSafetyConfig::forDataSource(
            $serverConfig !== null
                ? $serverConfig->getMailSafety()
                : MailSafetyConfig::failClosed('server.json cannot be read: ' . $loadError),
            $dsConfig,
        );

        $modules = self::activeModules($dsConfig, $modulePaths ?? self::modulePaths($serverConfig));

        $service = new MailOutboxService(
            $db,
            new TransportResolver($db, $dsConfig, $relay),
            new MailComposer(
                self::isActive($modules, self::ATTACHMENTS_MODULE)
                    ? new AttachmentService($db, $dsConfig->getDataSourceDir())
                    : null,
            ),
            new SettingsStore($db),
            $safety,
        );

        // Kdo do fronty zařazuje a chce znát výsledek, deklaruje posluchače
        // (Odeslaná pošta, #90 D43).
        OutboxListeners::register($service, $modules, $db);

        return $service;
    }

    /**
     * Aktivní moduly zdroje dat včetně závislostí — stejné zjišťování jako
     * loadery registrací v API.
     *
     * @return list<ModuleDefinition>
     */
    private static function activeModules(DataSourceConfig $dsConfig, ModulePathResolver $modulePaths): array
    {
        $errors = [];
        return array_values(ModuleResolver::resolve(
            ModuleLoader::loadAllModules($modulePaths),
            $dsConfig->getModules(),
            $errors,
        ));
    }

    /** @param list<ModuleDefinition> $modules */
    private static function isActive(array $modules, string $moduleId): bool
    {
        foreach ($modules as $module) {
            if ($module->id === $moduleId) {
                return true;
            }
        }
        return false;
    }

    /**
     * Cesty modulů pro volající bez vlastního resolveru (příkazy,
     * `PasswordController`). Bez čitelného `server.json` jen hlavní kořen —
     * moduly z dalších kořenů pak resolver nezná a jejich posluchači chybí.
     */
    private static function modulePaths(?ServerConfig $serverConfig): ModulePathResolver
    {
        $mainRoot = dirname(__DIR__, 3) . '/modules';
        if ($serverConfig === null) {
            return new ModulePathResolver([$mainRoot]);
        }
        try {
            return ModulePathResolver::fromServerConfig($serverConfig, $mainRoot);
        } catch (\Throwable) {
            return new ModulePathResolver([$mainRoot]);
        }
    }

    private static function serverRelay(?ServerConfig $serverConfig): ?MailRelayConfig
    {
        try {
            return $serverConfig?->getMailRelay();
        } catch (\Throwable) {
            // Chybný `mail.relay` se chová jako chybějící relay.
            return null;
        }
    }
}
