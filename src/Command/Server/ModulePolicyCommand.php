<?php

declare(strict_types=1);

namespace Shipard\Command\Server;

use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Config\ServerConfigFile;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleKind;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModulePolicy;
use Shipard\Core\Module\ModulePolicyFindings;
use Shipard\Core\Utils\IdGenerator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * shpd-server module-policy — které moduly smí který zdroj dat zapnout
 * (#201 D3); sekce `modulePolicy` v `server.json`:
 *
 *   module-policy [list] [--json]
 *   module-policy allow <modul> <id zdroje dat>… | '*'
 *   module-policy revoke <modul> <id zdroje dat>… | '*'
 *
 * Výklad sekce je v {@see ModulePolicy}, uplatnění v `DataSourceAddons`,
 * zápis v {@see ServerConfigFile}. Zápis chce roota, výpis ne.
 *
 * Nad neplatnou sekcí se nezapisuje: politika z ní je prázdná a zápis by
 * zahodil, co v ní správce má.
 */
class ModulePolicyCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('module-policy')
             ->setDescription('Which modules a data source may enable: list, allow or revoke modules from extra roots and restricted add-ons')
             ->addArgument('action', InputArgument::OPTIONAL, 'list | allow | revoke', 'list')
             ->addArgument('module', InputArgument::OPTIONAL, 'Module ID (<group>.<module>)')
             ->addArgument('data-sources', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, "Data source IDs (xxxx-xxxx-xxxx-xxxx), or '*' for every data source")
             ->addOption('json', null, InputOption::VALUE_NONE, 'JSON output (list only)');
    }

    // ── švy pro testy ───────────────────────────────────────────────────────

    protected function getServerConfigPath(): string
    {
        return '/etc/shipard/server.json';
    }

    protected function getDataSourcesDir(): string
    {
        return '/opt/shipard/data-sources';
    }

    protected function getMainModulesPath(): string
    {
        return dirname(__DIR__, 3) . '/modules';
    }

    protected function getConfigFile(): ServerConfigFile
    {
        return new ServerConfigFile($this->getServerConfigPath());
    }

    // ── běh ─────────────────────────────────────────────────────────────────

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');
        $moduleId = (string) $input->getArgument('module');
        /** @var list<string> $dataSources */
        $dataSources = array_values(array_unique(array_map('strval', (array) $input->getArgument('data-sources'))));
        $json = (bool) $input->getOption('json');

        $usage = match (true) {
            !in_array($action, ['list', 'allow', 'revoke'], true) => "Unknown action '{$action}'",
            $action === 'list' && $moduleId !== '' => 'list takes no arguments',
            $action === 'list' => null,
            $json => '--json is only for list',
            $moduleId === '' || $dataSources === [] => "Give a module ID and data source IDs or '*'",
            default => $this->argumentProblem($moduleId, $dataSources),
        };
        if ($usage !== null) {
            return $this->usage($output, $usage);
        }

        $config = new ServerConfig($this->getServerConfigPath());
        try {
            $config->load();
        } catch (\Throwable $e) {
            return $this->fail($output, $e->getMessage());
        }
        $policy = ModulePolicy::fromServerConfig($config);

        if ($action === 'list') {
            return $this->runList($config, $policy, $json, $output);
        }
        if ($policy->problems() !== []) {
            foreach ($policy->problems() as $problem) {
                $output->writeln("  ✗ {$problem}");
            }
            return $this->fail($output, "The modulePolicy section is invalid — nothing is allowed and nothing was written. Fix it in {$this->getServerConfigPath()} first.");
        }
        return $action === 'allow'
            ? $this->runAllow($config, $policy, $moduleId, $dataSources, $output)
            : $this->runRevoke($config, $policy, $moduleId, $dataSources, $output);
    }

    /**
     * Nejdřív všechny argumenty, pak teprve cokoli dalšího: nezacitovanou
     * hvězdičku shell rozvine na jména souborů.
     *
     * @param list<string> $dataSources
     */
    private function argumentProblem(string $moduleId, array $dataSources): ?string
    {
        if (preg_match(ModuleDefinition::ID_PATTERN, $moduleId) !== 1) {
            return "'{$moduleId}' is not a module ID (<group>.<module>)";
        }
        foreach ($dataSources as $dsId) {
            if ($dsId !== ModulePolicy::ANY && preg_match(IdGenerator::ID_PATTERN, $dsId) !== 1) {
                return "'{$dsId}' is not a data source ID (xxxx-xxxx-xxxx-xxxx); for every data source write '*' in quotes";
            }
        }
        if (in_array(ModulePolicy::ANY, $dataSources, true) && count($dataSources) > 1) {
            return "Use either '*' or a list of IDs, not both";
        }
        return null;
    }

    private function runList(ServerConfig $config, ModulePolicy $policy, bool $json, OutputInterface $output): int
    {
        $names = [];
        $modulesError = null;
        $findings = null;
        try {
            [$resolver, $definitions] = $this->modules($config);
            foreach ($definitions as $definition) {
                $names[$definition->id] = $definition->name;
            }
            $findings = $this->findings($policy, $definitions, $resolver);
        } catch (\Throwable $e) {
            $modulesError = $e->getMessage();
        }
        $exit = $policy->problems() === [] && $modulesError === null ? Command::SUCCESS : Command::FAILURE;

        if ($json) {
            $output->writeln((string) json_encode([
                'allow' => (object) $policy->allowed(),
                'problems' => $policy->problems(),
                'unknownModules' => $findings->unknownModules ?? [],
                'enabledWithoutPermission' => $findings->enabledWithoutPermission ?? [],
                'modulesError' => $modulesError,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
            return $exit;
        }

        if ($policy->allowed() === []) {
            $output->writeln('  (nothing is allowed — modules from extra roots and restricted add-ons cannot be enabled)');
        } else {
            $table = new Table($output);
            $table->setHeaders(['Module', 'Name', 'Data sources']);
            foreach ($policy->allowed() as $moduleId => $dataSources) {
                $table->addRow([
                    $moduleId,
                    $names[$moduleId] ?? '?',
                    match ($dataSources) {
                        [] => '—',
                        [ModulePolicy::ANY] => '* (every data source)',
                        default => implode("\n", $dataSources),
                    },
                ]);
            }
            $table->render();
        }
        foreach ($policy->problems() as $problem) {
            $output->writeln("  ✗ {$problem}");
        }
        if ($policy->problems() !== []) {
            $output->writeln("  The section is invalid, so nothing is allowed. Fix it in {$this->getServerConfigPath()}.");
        }
        if ($modulesError !== null) {
            $output->writeln("  ✗ modules cannot be loaded, the policy was not compared with data sources: {$modulesError}");
        }
        foreach ($findings->unknownModules ?? [] as $moduleId) {
            $output->writeln("  ⚠ {$moduleId}: allowed, but no module root contains it");
        }
        foreach ($findings->enabledWithoutPermission ?? [] as $finding) {
            $output->writeln("  ⚠ {$finding['dataSource']}: module {$finding['module']} is enabled without permission");
        }
        return $exit;
    }

    /** @param list<string> $dataSources */
    private function runAllow(ServerConfig $config, ModulePolicy $policy, string $moduleId, array $dataSources, OutputInterface $output): int
    {
        try {
            [$resolver, $definitions] = $this->modules($config);
        } catch (\Throwable $e) {
            return $this->fail($output, 'Modules cannot be loaded: ' . $e->getMessage());
        }
        $module = array_find($definitions, static fn (ModuleDefinition $d): bool => $d->id === $moduleId);
        if ($module === null) {
            return $this->fail($output, "Module '{$moduleId}' not found in any module root (modules/, extraModulesPath).");
        }
        if (!$policy->governs($module, $resolver->isInMainRoot($moduleId))) {
            return $this->fail($output, $module->kind === ModuleKind::Install
                ? "Module '{$moduleId}' is an install module — it is chosen in ds-create and the policy does not govern it."
                : "Module '{$moduleId}' is not governed by the policy — it is available to every data source without permission.");
        }

        $current = $policy->allowed()[$moduleId] ?? [];
        $new = match (true) {
            $current === [ModulePolicy::ANY], $dataSources === [ModulePolicy::ANY] => [ModulePolicy::ANY],
            default => array_values(array_unique([...$current, ...$dataSources])),
        };

        foreach ($dataSources as $dsId) {
            if ($dsId !== ModulePolicy::ANY && !is_file($this->getDataSourcesDir() . "/{$dsId}/config/main.json")) {
                $output->writeln("  ⚠ {$dsId}: no such data source on this server — the permission is stored in advance");
            }
        }
        if ($new === $current) {
            $output->writeln("  · {$moduleId}: unchanged — already allowed" . ($current === [ModulePolicy::ANY] ? ' for every data source' : ''));
            return Command::SUCCESS;
        }
        if (!$this->write($policy, $moduleId, $new, $output)) {
            return Command::FAILURE;
        }
        $output->writeln("  ✓ {$moduleId}: allowed for " . self::describe($dataSources));
        $output->writeln("  Enable it in the data source: shpd-ds ds-module enable {$moduleId}, or Settings → Add-ons for an add-on");
        return Command::SUCCESS;
    }

    /** @param list<string> $dataSources */
    private function runRevoke(ServerConfig $config, ModulePolicy $policy, string $moduleId, array $dataSources, OutputInterface $output): int
    {
        $current = $policy->allowed()[$moduleId] ?? null;
        if ($current === null) {
            $output->writeln("  · {$moduleId}: unchanged — not allowed for any data source");
            return Command::SUCCESS;
        }
        if ($current === [ModulePolicy::ANY] && $dataSources !== [ModulePolicy::ANY]) {
            return $this->fail($output, "Module '{$moduleId}' is allowed for every data source — a single one cannot be excluded. Revoke '*' and allow the data sources one by one.");
        }

        $new = $dataSources === [ModulePolicy::ANY] ? [] : array_values(array_diff($current, $dataSources));
        if ($new === $current && $new !== []) {
            $output->writeln("  · {$moduleId}: unchanged — not allowed for " . self::describe($dataSources));
            return Command::SUCCESS;
        }
        if (!$this->write($policy, $moduleId, $new, $output)) {
            return Command::FAILURE;
        }
        $output->writeln("  ✓ {$moduleId}: permission revoked for " . self::describe($dataSources));
        $this->reportStillEnabled($config, $moduleId, $output);
        return Command::SUCCESS;
    }

    /** Odebrání povolení modul nevypne (D6) — řekni, kde zůstal zapnutý. */
    private function reportStillEnabled(ServerConfig $config, string $moduleId, OutputInterface $output): void
    {
        try {
            $config->load();
            [$resolver, $definitions] = $this->modules($config);
            $findings = $this->findings(ModulePolicy::fromServerConfig($config), $definitions, $resolver);
        } catch (\Throwable) {
            return; // zápis proběhl; stav ukáže `list` a `doctor`
        }
        foreach ($findings->enabledWithoutPermission as $finding) {
            if ($finding['module'] === $moduleId) {
                $output->writeln("  ⚠ {$finding['dataSource']}: the module stays enabled — switch it off there with shpd-ds ds-module disable {$moduleId}");
            }
        }
    }

    /** @param list<string> $dataSources prázdný seznam = modul ze sekce odebrat */
    private function write(ModulePolicy $policy, string $moduleId, array $dataSources, OutputInterface $output): bool
    {
        $allow = $policy->allowed();
        if ($dataSources === []) {
            unset($allow[$moduleId]);
        } else {
            $allow[$moduleId] = $dataSources;
        }
        ksort($allow, SORT_STRING);

        try {
            $this->getConfigFile()->patch('modulePolicy', ['allow' => (object) $allow]);
        } catch (\RuntimeException $e) {
            $this->fail($output, "{$this->getServerConfigPath()} was not changed: " . $e->getMessage());
            return false;
        }
        return true;
    }

    /**
     * @return array{ModulePathResolver, list<ModuleDefinition>}
     * @throws \Throwable kořen neexistuje, kolize ID, neplatný module.jsonc
     */
    private function modules(ServerConfig $config): array
    {
        $resolver = ModulePathResolver::fromServerConfig($config, $this->getMainModulesPath());
        return [$resolver, array_values(ModuleLoader::loadAllModules($resolver))];
    }

    /** @param list<ModuleDefinition> $definitions */
    private function findings(ModulePolicy $policy, array $definitions, ModulePathResolver $resolver): ModulePolicyFindings
    {
        $dirs = array_filter(
            glob($this->getDataSourcesDir() . '/*', GLOB_ONLYDIR) ?: [],
            static fn (string $dir): bool => is_file($dir . '/config/main.json'),
        );
        return ModulePolicyFindings::compute($policy, $definitions, $resolver, ModulePolicyFindings::directModules($dirs));
    }

    /** @param list<string> $dataSources */
    private static function describe(array $dataSources): string
    {
        return $dataSources === [ModulePolicy::ANY] ? 'every data source' : implode(', ', $dataSources);
    }

    private function fail(OutputInterface $output, string $why): int
    {
        $output->writeln("<error>{$why}</error>");
        return Command::FAILURE;
    }

    private function usage(OutputInterface $output, string $why): int
    {
        $output->writeln("<error>{$why}</error>");
        $output->writeln('Usage: module-policy [list] [--json]');
        $output->writeln("       module-policy allow <module> <ds-id>… | '*'");
        $output->writeln("       module-policy revoke <module> <ds-id>… | '*'");
        return Command::FAILURE;
    }
}
