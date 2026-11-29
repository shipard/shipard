<?php

declare(strict_types=1);

namespace Shipard\Command\Server;

use Shipard\Core\Config\DataSourceState;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Server\CronJob;
use Shipard\Core\Server\CronJobRegistry;
use Shipard\Core\Server\CronProvisioner;
use Shipard\Core\Server\DataSourceModules;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Utils\IdGenerator;
use Shipard\Core\Version;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Dispatcher periodických úloh — volá ho /etc/cron.d/shipard. Pro každý
 * aktivní data source spustí per-DS příkazy slotu subprocesem (shpd-ds);
 * server-level příkazy slotu (SERVER_SLOT_JOBS, shpd-server) běží jednou
 * za běh. Lock proti překryvu běhů a heartbeat soubor pro doctor.
 *
 * Úlohy per DS deklarují moduly (`cronJobs` v `module.jsonc`, #172 D6):
 * příkaz téhož modulu s volbami, slot, pořadí a stavy zdroje dat. Skládá
 * je `CronJobRegistry` z definic všech modulů; jádro žádnou per-DS úlohu
 * nezná. Platné sloty jsou `CronProvisioner::SLOTS`.
 *
 * Exit kód: SUCCESS i při selhaných jobech (reportuje doctor/alerty),
 * FAILURE jen infra chyba (neznámý slot, definice modulů nejdou načíst,
 * nečitelný seznam DS, heartbeat nelze zapsat).
 *
 * Přepínač periodických úloh per DS (`cron: false` v state.json, #115 D1,
 * D7): dispatcher takový DS přeskočí celý včetně úklidu, serverové joby
 * běží dál. Řídí jen tuto smyčku — přímo spuštěné příkazy ho nečtou.
 *
 * `--ds=<id>` (D8): jeden tik pro jeden DS — přepínač ignoruje, stav DS
 * platí dál, bez zámku slotu, bez heartbeatu (ruční běh nesmí v doctoru
 * zakrýt neběžící cron), bez serverových jobů; exit FAILURE při selhané
 * úloze.
 *
 * Aktivní moduly (D15): úloha běží jen na DS, který má aktivní modul, jenž
 * ji deklaruje (moduly z main.json přes resolver — `DataSourceModules`,
 * definice jednou za běh). Pořadí kontrol: přepínač → stav (`states`
 * úlohy, výchozí jen `active`) → moduly; moduly zdroje dat se zjišťují až
 * pro DS, kterému po stavu zbyla aspoň jedna úloha.
 * Vyřazená úloha se nespouští ani nepočítá (není běh ani selhání, žádný
 * čítač v heartbeatu). Nelze-li moduly určit, běží všechny úlohy jako
 * dřív — chyba se ukáže jako selhaná úloha, tiché vynechání by ji schovalo.
 * `--ds` vyřazené úlohy vypíše (`skipped (module <id> not active)`).
 *
 * Zámek upgradu (#178 U2): zdroj dat, kterému právě běží `ds-upgrade` nebo
 * změna modulů (`DataSourceUpgradeLock`), se v tiku přeskočí celý — mezi
 * zápisem `main.json` a koncem upgradu by jinak běžely úlohy modulu, který
 * ještě nemá tabulky. Kontrola je za stavem a před moduly, čítač
 * `upgradingDataSources` jde do heartbeatu a výpisu; platí i pro `--ds`.
 */
class CronCommand extends Command
{
    /**
     * slot → server-level shpd-server příkazy — jednou za běh slotu, ne per
     * DS. Neřídí se stavem DS (běží i pro zavřené DS — ds-state-check právě
     * ty hlídá, #56 D8).
     */
    public const SERVER_SLOT_JOBS = [
        'two-minutes' => ['hosting-sync'],
        'daily'       => ['ds-state-check'],
    ];

    private const JOB_TIMEOUT_SECONDS = 600;

    /** Kolik posledních bajtů výstupu jobu se drží pro log při selhání. */
    private const FAILURE_OUTPUT_TAIL_BYTES = 8192;

    protected function configure(): void
    {
        $this->setName('cron')
             ->setDescription('Run scheduled per-DS jobs for the given slot (invoked from /etc/cron.d/shipard)')
             ->addOption('slot', null, InputOption::VALUE_REQUIRED, 'Slot to run: ' . implode(', ', CronProvisioner::SLOTS))
             ->addOption('ds', null, InputOption::VALUE_REQUIRED, 'Run the slot jobs for this data source only (ignores its cron switch; no lock, no heartbeat, no server-level jobs)');
    }

    protected function getDataSourcesDir(): string
    {
        return '/opt/shipard/data-sources';
    }

    protected function getShpdDsPath(): string
    {
        return dirname(__DIR__, 3) . '/bin/shpd-ds';
    }

    protected function getShpdServerPath(): string
    {
        return dirname(__DIR__, 3) . '/bin/shpd-server';
    }

    protected function getRunDir(): string
    {
        return CronProvisioner::RUN_DIR;
    }

    protected function getJobTimeoutSeconds(): int
    {
        return self::JOB_TIMEOUT_SECONDS;
    }

    /** Log path ze server.json; null (= default ErrorLoggeru) když config chybí. */
    protected function getLogPath(): ?string
    {
        try {
            $cfg = new ServerConfig();
            $cfg->load();
            ErrorLogger::setLogLevel($cfg->getLogLevel());
            return $cfg->getLogFile();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $slot = $input->getOption('slot');
        if (!is_string($slot) || !in_array($slot, CronProvisioner::SLOTS, true)) {
            $output->writeln(sprintf(
                '<error>Unknown or missing --slot (valid: %s)</error>',
                implode(', ', CronProvisioner::SLOTS),
            ));
            return Command::FAILURE;
        }

        ErrorLogger::setLogPath($this->getLogPath());

        // Úlohy slotu z definic modulů — jedna instance na běh, definice se
        // načítají jednou. Bez definic dispatcher neví, co spouštět: infra
        // chyba, ne tichý prázdný slot.
        $modules = $this->createDataSourceModules();
        $definitions = $modules->definitions();
        if ($definitions === null) {
            $output->writeln('<error>Cannot load module definitions — no jobs to run (see shipard.log)</error>');
            ErrorLogger::error('cron: module definitions cannot be loaded', ['slot' => $slot]);
            return Command::FAILURE;
        }
        $jobs = (new CronJobRegistry($definitions))->forSlot($slot);

        // `--ds` zadané = cokoli jiného než null. Prázdná hodnota je chyba
        // (neprojde přes formát ID), nikdy nesmí propadnout do běhu celého
        // slotu nad všemi DS.
        $dsOption = $input->getOption('ds');
        if ($dsOption !== null) {
            return $this->executeSingle($slot, (string) $dsOption, $jobs, $modules, $output);
        }

        ErrorLogger::setRequestContext('cli: cron --slot=' . $slot);

        // Lock per slot — překrývající se běh se tiše ukončí, aby se minute
        // slot nehromadil, když jeden běh trvá déle než minutu.
        $runDir = $this->getRunDir();
        if (!is_dir($runDir)) {
            @mkdir($runDir, 0750, true);
        }
        $lockHandle = @fopen(CronProvisioner::lockPath($slot, $runDir), 'c');
        if ($lockHandle === false) {
            $output->writeln('<error>Cannot open lock file in ' . $runDir . '</error>');
            ErrorLogger::error('cron: cannot open lock file', ['slot' => $slot, 'runDir' => $runDir]);
            return Command::FAILURE;
        }
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            $output->writeln('Previous run still active — skipping.');
            ErrorLogger::info('cron slot skipped — previous run still active', ['slot' => $slot]);
            return Command::SUCCESS;
        }

        $startedAt = microtime(true);

        $dsDir = $this->getDataSourcesDir();
        if (!is_dir($dsDir)) {
            $output->writeln('<error>Data sources directory not found: ' . $dsDir . '</error>');
            ErrorLogger::error('cron: data sources directory not found', ['slot' => $slot, 'dir' => $dsDir]);
            return Command::FAILURE;
        }

        $allDirs = glob($dsDir . '/*', GLOB_ONLYDIR) ?: [];
        sort($allDirs);
        $candidates = array_values(array_filter(
            $allDirs,
            static fn(string $d): bool => is_file($d . '/config/main.json')
        ));

        $serverJobs = self::SERVER_SLOT_JOBS[$slot] ?? [];
        ErrorLogger::info('cron slot started', [
            'slot' => $slot,
            'dsCount' => count($candidates),
            'jobs' => array_map(static fn(CronJob $job): string => $job->command, $jobs),
            'serverJobs' => $serverJobs,
        ]);

        $jobsRun = 0;
        $failures = [];
        $skippedDataSources = 0;
        $cronDisabledDataSources = 0;
        $upgradingDataSources = 0;
        $corruptedStateFiles = 0;
        // Server-level joby (shpd-server) — jednou za běh slotu, ne per DS.
        foreach ($serverJobs as $job) {
            $result = $this->runServerJob($job);
            $jobsRun++;
            if ($result['exitCode'] !== 0 || $result['timedOut']) {
                $failures[] = [
                    'ds' => '(server)',
                    'job' => $job,
                    'exitCode' => $result['exitCode'],
                    'timedOut' => $result['timedOut'],
                ];
                ErrorLogger::error('cron server job failed', [
                    'slot' => $slot,
                    'job' => $job,
                    'exitCode' => $result['exitCode'],
                    'timedOut' => $result['timedOut'],
                    'outputTail' => $result['output'],
                ]);
            }
        }

        foreach ($candidates as $d) {
            $id = basename($d);
            // DS mohl zmizet během běhu (ds-delete) — přeskočit, ne selhat.
            if (!is_file($d . '/config/main.json')) {
                ErrorLogger::info('cron: data source disappeared mid-run — skipped', ['slot' => $slot, 'ds' => $id]);
                continue;
            }
            // Gating podle config/state.json — čte jen stavový soubor,
            // main.json ani DB se nedotýká. Přeskočený DS = tichý skip
            // (minute slot by logem spamoval), počet jde do heartbeatu.
            $state = DataSourceState::load($d);
            if ($state->isCorrupted()) {
                $corruptedStateFiles++;
            }
            // Přepínač (#115 D1) před stavem — DS se počítá jen do jednoho
            // čítače. Vypnuto = nic, ani úklidové joby.
            if (!$state->isCronEnabled()) {
                $cronDisabledDataSources++;
                continue;
            }
            $dsJobs = self::jobsForState($jobs, $state->getEffectiveState());
            if ($dsJobs === []) {
                $skippedDataSources++;
                continue;
            }
            // Zámek upgradu (#178 U2): zdroj dat uprostřed `ds-upgrade` nebo
            // změny modulů se v tomto tiku přeskočí celý — `main.json` už
            // může tvrdit aktivní modul, který ještě nemá tabulky.
            if (DataSourceUpgradeLock::forDataSource($d, $runDir)->isHeld()) {
                $upgradingDataSources++;
                ErrorLogger::info('cron: data source skipped — upgrade in progress', ['slot' => $slot, 'ds' => $id]);
                continue;
            }
            // Moduly až po stavu (D15). Úloha bez aktivního modulu se
            // nespouští a nepočítá — DS bez zbylé úlohy není skip stavem.
            $dsJobs = self::jobsForModules($dsJobs, $modules->activeIds($d));
            foreach ($dsJobs as $job) {
                $result = $this->runJob($d, $job->command);
                $jobsRun++;
                if ($result['exitCode'] !== 0 || $result['timedOut']) {
                    $failures[] = [
                        'ds' => $id,
                        'job' => $job->command,
                        'exitCode' => $result['exitCode'],
                        'timedOut' => $result['timedOut'],
                    ];
                    ErrorLogger::error('cron job failed', [
                        'slot' => $slot,
                        'ds' => $id,
                        'job' => $job->command,
                        'exitCode' => $result['exitCode'],
                        'timedOut' => $result['timedOut'],
                        'outputTail' => $result['output'],
                    ]);
                }
            }
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
        $heartbeat = [
            'ts' => date('c'),
            'slot' => $slot,
            'templateVersion' => CronProvisioner::TEMPLATE_VERSION,
            'appVersion' => Version::VERSION,
            'dsCount' => count($candidates),
            'skippedDataSources' => $skippedDataSources,
            'cronDisabledDataSources' => $cronDisabledDataSources,
            'upgradingDataSources' => $upgradingDataSources,
            'corruptedStateFiles' => $corruptedStateFiles,
            'jobsRun' => $jobsRun,
            'failedCount' => count($failures),
            'failures' => $failures,
            'durationMs' => $durationMs,
        ];
        if (!$this->writeHeartbeat(CronProvisioner::heartbeatPath($slot, $runDir), $heartbeat)) {
            $output->writeln('<error>Cannot write heartbeat file in ' . $runDir . '</error>');
            ErrorLogger::error('cron: cannot write heartbeat', ['slot' => $slot, 'runDir' => $runDir]);
            return Command::FAILURE;
        }

        ErrorLogger::info('cron slot finished', [
            'slot' => $slot,
            'dsCount' => count($candidates),
            'skippedDataSources' => $skippedDataSources,
            'cronDisabledDataSources' => $cronDisabledDataSources,
            'upgradingDataSources' => $upgradingDataSources,
            'jobsRun' => $jobsRun,
            'failedCount' => count($failures),
            'durationMs' => $durationMs,
        ]);
        $output->writeln(sprintf(
            'Slot %s: %d data source(s), %d upgrading, %d skipped by state, %d cron off, %d job(s) run, %d failed, %d ms',
            $slot,
            count($candidates),
            $upgradingDataSources,
            $skippedDataSources,
            $cronDisabledDataSources,
            $jobsRun,
            count($failures),
            $durationMs,
        ));
        foreach ($failures as $f) {
            $output->writeln(sprintf(
                '<comment>  failed: %s %s (exit %d%s)</comment>',
                $f['ds'],
                $f['job'],
                $f['exitCode'],
                $f['timedOut'] ? ', timed out' : '',
            ));
        }

        // Selhané joby nejsou infra chyba — cron nesmí spamovat MAILTO,
        // problémy per DS reportuje doctor a centrální log.
        return Command::SUCCESS;
    }

    /**
     * `--ds=<id>` — jeden tik pro jeden DS (#115 D8). Přepínač ignoruje,
     * stav z #56 platí; bez zámku, heartbeatu i serverových jobů. Formát ID
     * se ověřuje před složením cesty.
     *
     * @param list<CronJob> $jobs úlohy slotu
     */
    private function executeSingle(string $slot, string $dsId, array $jobs, DataSourceModules $modules, OutputInterface $output): int
    {
        if (!preg_match(IdGenerator::ID_PATTERN, $dsId)) {
            $output->writeln('<error>Invalid --ds: ' . ($dsId === '' ? '(empty)' : $dsId) . ' (expected xxxx-xxxx-xxxx-xxxx)</error>');
            return Command::FAILURE;
        }
        $dsDir = $this->getDataSourcesDir() . '/' . $dsId;
        if (!is_file($dsDir . '/config/main.json')) {
            $output->writeln('<error>Unknown data source: ' . $dsId . ' (no config/main.json in ' . $dsDir . ')</error>');
            return Command::FAILURE;
        }

        ErrorLogger::setRequestContext(sprintf('cli: cron --slot=%s --ds=%s', $slot, $dsId));

        $state = DataSourceState::load($dsDir);
        $stateLabel = $state->isCorrupted()
            ? 'suspended (state.json unusable — fail-closed)'
            : ($state->isMaintenanceActive()
                ? sprintf('suspended (maintenance: %s)', $state->getMaintenanceReason())
                : $state->getEffectiveState());
        $output->writeln(sprintf(
            'Slot %s on %s — state %s%s',
            $slot,
            $dsId,
            $stateLabel,
            $state->isCronEnabled() ? '' : ', cron switch off (ignored by --ds)',
        ));

        $dsJobs = self::jobsForState($jobs, $state->getEffectiveState());
        if ($dsJobs === []) {
            $output->writeln('  No jobs of this slot run in the current data source state.');
            return Command::SUCCESS;
        }

        // Zámek upgradu (#178 U2) platí i pro ruční tik — úlohy by běžely
        // proti schématu uprostřed změny.
        if (DataSourceUpgradeLock::forDataSource($dsDir, $this->getRunDir())->isHeld()) {
            $output->writeln('  skipped (upgrade in progress) — ds-upgrade or a module change holds the data source lock.');
            return Command::SUCCESS;
        }

        // Moduly (D15): vyřazené úlohy se vypíší, na exit kód nemají vliv.
        $runnable = self::jobsForModules($dsJobs, $modules->activeIds($dsDir));
        foreach ($dsJobs as $job) {
            if (!in_array($job, $runnable, true)) {
                $output->writeln(sprintf('  · %s: skipped (module %s not active)', $job->command, $job->module));
            }
        }
        $dsJobs = $runnable;

        $failed = 0;
        foreach ($dsJobs as $cronJob) {
            $job = $cronJob->command;
            $startedAt = microtime(true);
            $result = $this->runJob($dsDir, $job);
            $ms = (int) round((microtime(true) - $startedAt) * 1000);
            if ($result['exitCode'] === 0 && !$result['timedOut']) {
                $output->writeln(sprintf('  %s: ok (%d ms)', $job, $ms));
                continue;
            }
            $failed++;
            $output->writeln(sprintf(
                '  <error>%s: %s (%d ms)</error>',
                $job,
                $result['timedOut'] ? 'timed out' : 'failed, exit ' . $result['exitCode'],
                $ms,
            ));
            foreach (preg_split('/\R/', rtrim($result['output'])) ?: [] as $line) {
                if ($line !== '') {
                    $output->writeln('    ' . $line);
                }
            }
            ErrorLogger::error('cron job failed', [
                'slot' => $slot,
                'ds' => $dsId,
                'job' => $job,
                'exitCode' => $result['exitCode'],
                'timedOut' => $result['timedOut'],
                'outputTail' => $result['output'],
            ]);
        }

        // Ruční tik je vzácný — jeden info řádek per běh nevadí a ops vidí,
        // kdo DS spustil mimo plán.
        ErrorLogger::info('cron single data source run finished', [
            'slot' => $slot,
            'ds' => $dsId,
            'jobsRun' => count($dsJobs),
            'failedCount' => $failed,
        ]);

        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Úlohy slotu, které běží v efektivním stavu DS (`states` úlohy; bez
     * deklarace jen `active` — fail-closed). V `suspended` / maintenance /
     * `pending_deletion` neběží nic, pokud to úloha výslovně nedeklaruje.
     *
     * @param list<CronJob> $jobs
     * @return list<CronJob>
     */
    public static function jobsForState(array $jobs, string $effectiveState): array
    {
        return array_values(array_filter(
            $jobs,
            static fn(CronJob $job): bool => $job->runsIn($effectiveState),
        ));
    }

    /**
     * Úlohy, jejichž modul je na DS aktivní. `$activeModules === null` =
     * moduly nelze určit → beze změny (fail-loud, D15).
     *
     * @param list<CronJob> $jobs
     * @param list<string>|null $activeModules
     * @return list<CronJob>
     */
    public static function jobsForModules(array $jobs, ?array $activeModules): array
    {
        if ($activeModules === null) {
            return $jobs;
        }
        return array_values(array_filter(
            $jobs,
            static fn(CronJob $job): bool => in_array($job->module, $activeModules, true),
        ));
    }

    /** Definice modulů a aktivní moduly DS — protected seam pro testy. */
    protected function createDataSourceModules(): DataSourceModules
    {
        return new DataSourceModules();
    }

    /**
     * Spustí `shpd-ds <job>` s cwd v adresáři DS. Timeout: SIGTERM,
     * 5 s grace, pak SIGKILL. Výstup ořezaný na posledních pár KB.
     *
     * @return array{exitCode: int, timedOut: bool, output: string}
     */
    protected function runJob(string $dsDir, string $job): array
    {
        $argv = preg_split('/\s+/', trim($job)) ?: [$job];
        return $this->runProcessJob([$this->getShpdDsPath(), ...$argv], $dsDir);
    }

    /**
     * Spustí server-level `shpd-server <job>` — jednou za běh slotu.
     *
     * @return array{exitCode: int, timedOut: bool, output: string}
     */
    protected function runServerJob(string $job): array
    {
        return $this->runProcessJob([$this->getShpdServerPath(), $job], null);
    }

    /**
     * @param list<string> $argv
     * @return array{exitCode: int, timedOut: bool, output: string}
     */
    private function runProcessJob(array $argv, ?string $cwd): array
    {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($argv, $descriptors, $pipes, $cwd);
        if (!is_resource($process)) {
            return ['exitCode' => -1, 'timedOut' => false, 'output' => 'proc_open failed'];
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $deadline = microtime(true) + $this->getJobTimeoutSeconds();
        $output = '';
        $timedOut = false;
        $exitCode = -1;

        $drain = function () use (&$output, $pipes): void {
            foreach ([1, 2] as $i) {
                $chunk = @stream_get_contents($pipes[$i]);
                if (is_string($chunk) && $chunk !== '') {
                    $output = substr($output . $chunk, -self::FAILURE_OUTPUT_TAIL_BYTES);
                }
            }
        };

        while (true) {
            $drain();
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exitCode = $status['exitcode'];
                break;
            }
            if (microtime(true) > $deadline) {
                $timedOut = true;
                proc_terminate($process, 15); // SIGTERM
                $grace = microtime(true) + 5.0;
                while (microtime(true) < $grace) {
                    usleep(100_000);
                    $status = proc_get_status($process);
                    if (!$status['running']) {
                        break;
                    }
                }
                if ($status['running']) {
                    proc_terminate($process, 9); // SIGKILL
                }
                break;
            }
            usleep(100_000);
        }

        $drain();
        foreach ($pipes as $pipe) {
            @fclose($pipe);
        }
        proc_close($process);

        return ['exitCode' => $exitCode, 'timedOut' => $timedOut, 'output' => $output];
    }

    /** Atomický zápis (tmp + rename), aby doctor nikdy nečetl rozepsaný soubor. */
    private function writeHeartbeat(string $path, array $data): bool
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return false;
        }
        $tmp = $path . '.tmp';
        if (@file_put_contents($tmp, $json . "\n") === false) {
            return false;
        }
        @chmod($tmp, 0640);
        return @rename($tmp, $path);
    }
}
