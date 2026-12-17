<?php

declare(strict_types=1);

namespace Shipard\Cli;

use Shipard\Core\Server\DataSourceModules;
use Shipard\Core\Version;
use Symfony\Component\Console\Application;

/**
 * Registrace příkazů shpd-server — jediný zdroj pravdy pro binárku i testy
 * (drift test nápovědy staví Application odsud, ne z bin skriptu).
 */
final class ServerApplicationFactory
{
    /**
     * Příkazy jádra + `serverCommands` všech modulů ve stromu (#172 D2) —
     * `shpd-server` neběží ve zdroji dat, aktivní moduly tu nic neznamenají.
     * Definice modulů nejdou načíst (první instalace bez `modules/`) →
     * jen jádro.
     *
     * @param DataSourceModules|null $modules zdroj definic modulů (testy,
     *     `bin/shpd-server` předává resolver, který už má)
     */
    public static function create(?DataSourceModules $modules = null): Application
    {
        $app = new Application('Shipard Server Management', Version::VERSION);
        $app->add(new \Shipard\Command\Server\VersionCommand());
        $help = new \Shipard\Command\Server\HelpCommand();
        $app->add($help);
        $app->add(new \Shipard\Command\Server\ServerInitCommand());
        $app->add(new \Shipard\Command\Server\DsCreateCommand());
        $app->add(new \Shipard\Command\Server\DsDeleteCommand());
        $app->add(new \Shipard\Command\Server\DsUpgradeAllCommand());
        $app->add(new \Shipard\Command\Server\UpgradeCommand());
        $app->add(new \Shipard\Command\Server\NextTableIdCommand());
        $app->add(new \Shipard\Command\Server\DomainAddCommand());
        $app->add(new \Shipard\Command\Server\DomainListCommand());
        $app->add(new \Shipard\Command\Server\DomainRemoveCommand());
        $app->add(new \Shipard\Command\Server\CronCommand());
        $app->add(new \Shipard\Command\Server\CronInstallCommand());
        $app->add(new \Shipard\Command\Server\CompletionInstallCommand());
        $app->add(new \Shipard\Command\Server\DevHttpsCommand());
        $app->add(new \Shipard\Command\Server\HostingSyncCommand());
        $app->add(new \Shipard\Command\Server\DsStateCheckCommand());
        $app->add(new \Shipard\Command\Server\DsCronCommand());
        $app->add(new \Shipard\Command\Server\DsListCommand());
        $app->add(new \Shipard\Command\Server\ModulePolicyCommand());
        $app->add(new \Shipard\Command\Server\DevAiKeyCommand());
        $app->add(new \Shipard\Command\Server\DevJobRunCommand());
        $app->add(new \Shipard\Command\Server\DevUpdateCheckCommand());
        $app->add(new \Shipard\Command\Server\DevUpdateCommand());
        $app->add(new \Shipard\Command\Server\TestRoundCommand());
        $app->add(new \Shipard\Command\Server\TestRoundRunCommand());
        $app->add(new \Shipard\Command\Server\DoctorCommand());
        $app->add(new \Shipard\Command\Server\FixPermissionsCommand());
        $groups = (new ModuleCommands($modules ?? new DataSourceModules()))->serverGroups();
        foreach ($groups as $group) {
            foreach ($group->commands as $command) {
                $app->add($command);
            }
        }
        $help->setModuleGroups($groups);
        $app->setDefaultCommand('help');
        return $app;
    }
}
