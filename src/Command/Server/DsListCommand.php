<?php

declare(strict_types=1);

namespace Shipard\Command\Server;

use Shipard\Core\Ai\ServerAiConnection;
use Shipard\Core\Config\DataClass;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DatabaseManager;
use Shipard\Core\Database\RawDatabaseNames;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Server\DataSourceInfo;
use Shipard\Core\Server\DataSourceInventory;
use Shipard\Core\Utils\IdGenerator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * shpd-server ds-list [--json] — přehled zdrojů dat na stroji (#126 D10):
 * ID, název, třída dat, účel, původ, země, moduly, cron, stav a ve vývoji
 * efektivní serverové AI. Jediný zdroj přehledu i pro Clauda (`--json`
 * je stabilní kontrakt, {@see DataSourceInfo::toArray}).
 *
 * Čte jen `config/main.json` a `config/state.json` přes
 * {@see DataSourceInventory} — bez tajemství, funguje i pro zdroj v údržbě;
 * sudo nepotřebuje, stačí uživatel, který `main.json` přečte (vlastník
 * zdrojů dat). Nečitelné řádky dostanou `?` a radu pod tabulkou. Exit 0
 * i bez zdrojů dat.
 *
 * Jediný dotaz do databáze dělá `--json`: `rawDatabases` = počet surových
 * databází zdroje dat (`<db>__raw_<n>`, #185 D18) podle vzoru názvu, jedním
 * dotazem přes admin spojení pro celý server. Když server neodpoví nebo
 * `server.json` nejde přečíst, je hodnota `null` a příkaz dál končí 0.
 */
class DsListCommand extends Command
{
    private const int PURPOSE_WIDTH = 40;

    protected function configure(): void
    {
        $this->setName('ds-list')
             ->setDescription('List data sources with data class, purpose, origin, modules, cron, state and server AI (--json for scripts)')
             ->addOption('json', null, InputOption::VALUE_NONE, 'Machine-readable output (stable contract, no secrets)');
    }

    protected function getDataSourcesDir(): string
    {
        return '/opt/shipard/data-sources';
    }

    /** Moduly kvůli výchozí zóně země (#179 D8); bez server.json jen hlavní kořen. */
    protected function getModulePathResolver(): ModulePathResolver
    {
        $main = dirname(__DIR__, 3) . '/modules';
        try {
            $cfg = new ServerConfig();
            $cfg->load();
            return ModulePathResolver::fromServerConfig($cfg, $main);
        } catch (\Throwable) {
            return new ModulePathResolver([$main]);
        }
    }

    /** Server mode; 'development' when server.json is missing (production always has it). */
    protected function getServerMode(): string
    {
        try {
            $cfg = new ServerConfig();
            $cfg->load();
            return $cfg->getMode();
        } catch (\Throwable) {
            return 'development';
        }
    }

    /** Server nabízí serverové AI připojení (režim development + uložený klíč). */
    protected function serverOffersAi(): bool
    {
        return ServerAiConnection::detect() !== null;
    }

    /**
     * Názvy všech surových databází serveru, nebo null, když se na ně nejde
     * zeptat (bez `server.json`, databáze neběží). Šev pro testy.
     *
     * @return list<string>|null
     */
    protected function rawDatabaseNames(): ?array
    {
        try {
            $cfg = new ServerConfig();
            $cfg->load();
            return (new DatabaseManager($cfg))->listDatabasesContaining(RawDatabaseNames::INFIX);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $infos = (new DataSourceInventory($this->getDataSourcesDir(), $this->getModulePathResolver()))->scan();
        $mode = $this->getServerMode();
        $development = $mode === ServerAiConnection::MODE_DEVELOPMENT;
        $serverAi = $development && $this->serverOffersAi();

        if ($input->getOption('json')) {
            $rawNames = $this->rawDatabaseNames();
            // Nečitelný `main.json` = neznámý název databáze, počet se nehádá.
            $rawCount = static fn (DataSourceInfo $i): ?int => $rawNames === null || !$i->readable
                ? null
                : count(RawDatabaseNames::filter($rawNames, $i->databaseName ?? IdGenerator::toDatabaseName($i->id)));
            $output->writeln((string) json_encode([
                'server' => ['mode' => $mode, 'serverAi' => $serverAi],
                'dataSources' => array_map(
                    static fn (DataSourceInfo $i): array => $i->toArray($serverAi) + ['rawDatabases' => $rawCount($i)],
                    $infos,
                ),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return Command::SUCCESS;
        }

        if ($infos === []) {
            $output->writeln('  (no data sources)');
            return Command::SUCCESS;
        }

        $headers = ['ID', 'Name', 'Class', 'Purpose', 'Origin', 'Country', 'Time zone', 'Modules', 'Cron', 'State'];
        if ($development) {
            $headers[] = 'Server AI';
        }
        // Režim zdroje dat (#56 D11) až na konci — většina zdrojů dat je ostrá.
        $headers[] = 'Mode';
        $table = new Table($output);
        $table->setHeaders($headers);

        $free = 0;
        $implicit = 0;
        $unreadable = 0;
        foreach ($infos as $info) {
            if ($info->dataClass === DataClass::Free) {
                $free++;
            }
            if (!$info->dataClassExplicit) {
                $implicit++;
            }
            if (!$info->readable) {
                $unreadable++;
            }
            $row = [
                $info->id,
                $info->name,
                $this->classLabel($info),
                $info->readable ? $this->shorten($info->purpose) : '?',
                $info->readable ? ($info->origin ?? '') : '?',
                $info->readable ? ($info->country ?? '') : '?',
                $this->timeZoneLabel($info),
                $info->readable ? implode(', ', $info->modules) : '?',
                $info->state === 'corrupted' ? '?' : ($info->cronEnabled ? 'on' : '<comment>off</comment>'),
                $info->state,
            ];
            if ($development) {
                $row[] = $info->usesServerAi($serverAi) ? 'on' : 'off';
            }
            $row[] = $this->modeLabel($info);
            $table->addRow($row);
        }
        $table->render();

        $output->writeln('  Class: free | realCopy | realCopy* = not set in main.json (counts as realCopy) | realCopy! = invalid value (counts as realCopy)');
        $output->writeln('  Time zone: (config) = main.json timeZone | (country) = default time zone of the country | invalid = cannot be determined — the API answers 503, fix with shpd-ds ds-timezone set <zone>');
        $output->writeln('  Mode (main.json operatingMode, shpd-ds ds-mode): live | trial = can be reset also on a production server | conversion = target of a data conversion — ds-upgrade creates no reference data, nothing is sent out and the data source can be reset, also from the application | live! = invalid value (counts as live)');
        if ($unreadable > 0) {
            $output->writeln('  ? = config/main.json not readable — run as the data sources owner or with sudo');
        }
        $output->writeln(sprintf(
            '  %d data source(s): %d free, %d realCopy (%d without explicit class)',
            count($infos),
            $free,
            count($infos) - $free,
            $implicit,
        ));

        return Command::SUCCESS;
    }

    private function modeLabel(DataSourceInfo $info): string
    {
        if (!$info->readable) {
            return '?';
        }
        if ($info->operatingModeInvalid) {
            return '<error>' . $info->operatingMode->value . '!</error>';
        }
        return $info->operatingMode === OperatingMode::Live
            ? $info->operatingMode->value
            : '<comment>' . $info->operatingMode->value . '</comment>';
    }

    private function classLabel(DataSourceInfo $info): string
    {
        if (!$info->readable) {
            return '?';
        }
        if ($info->dataClassInvalid) {
            return $info->dataClass->value . '!';
        }
        if (!$info->dataClassExplicit) {
            return $info->dataClass->value . '*';
        }
        return $info->dataClass->value;
    }

    private function timeZoneLabel(DataSourceInfo $info): string
    {
        if (!$info->readable) {
            return '?';
        }
        if ($info->timeZone === null) {
            return '<error>invalid</error>';
        }
        return $info->timeZone . ' (' . $info->timeZoneSource . ')';
    }

    private function shorten(?string $purpose): string
    {
        if ($purpose === null) {
            return '';
        }
        return mb_strlen($purpose) > self::PURPOSE_WIDTH
            ? rtrim(mb_substr($purpose, 0, self::PURPOSE_WIDTH - 1)) . '…'
            : $purpose;
    }
}
