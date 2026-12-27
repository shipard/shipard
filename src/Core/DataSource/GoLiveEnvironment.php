<?php

declare(strict_types=1);

namespace Shipard\Core\DataSource;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Server\DataSourceUpgradeLock;

/**
 * Co služba přechodu do ostrého provozu ({@see GoLive}) potřebuje od okolí:
 * server, moduly zdroje dat, spojení a hodiny. Produkční zapojení je
 * {@see GoLiveRuntime}; testy dávají vlastní, takže služba sama nesahá na
 * `server.json`, databázi ani globální čas.
 *
 * Konfiguraci zdroje dat dostávají metody parametrem — služba ji čte
 * z `main.json` sama a pod zámkem znovu.
 */
interface GoLiveEnvironment
{
    /** Server je v režimu `production`. */
    public function isProduction(): bool;

    /** Pojistka odchozí pošty serveru (`mail.safety` v `server.json`). */
    public function serverMailSafety(): MailSafetyConfig;

    /** Zkompilovaná konfigurace v jazyce volajícího pro texty jádra; `null` = anglický fallback. */
    public function config(): ?ConfigRuntime;

    /**
     * Aktivní moduly zdroje dat v pořadí resolveru.
     *
     * @return list<ModuleDefinition>
     */
    public function modules(DataSourceConfig $config): array;

    /** Kontext handlerů; `$config` je konfigurace v režimu, který končí. */
    public function context(DataSourceConfig $config, bool $empty, \DateTimeImmutable $now): GoLiveContext;

    public function reset(DataSourceConfig $config): DataSourceReset;

    public function lock(): DataSourceUpgradeLock;

    public function now(): \DateTimeImmutable;
}
