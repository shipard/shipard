<?php

declare(strict_types=1);

namespace Shipard\Command\Server;

use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Server\PermissionSpec;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Orchestrace nasazení nové verze: git pull (hlavní repozitář a pak
 * repozitáře dalších kořenů modulů, #201 D7) → composer → frontend build →
 * ds-upgrade-all → (ve vývoji dev-https) → doctor. Tenký orchestrátor — každý krok běží jako
 * subproces (passthru), protože příkaz aktualizuje kód, ze kterého sám
 * běží: od `git pull` dál se v tomto procesu nesmí lazy-loadovat žádné
 * další třídy (nová verze na disku ≠ stará verze v paměti). Vše potřebné
 * (composer path, shipard user, kořeny modulů) se resolví před pullem.
 */
class UpgradeCommand extends Command
{
    public function __construct(
        private readonly ?ServerConfig $serverConfig = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('upgrade')
             ->setDescription('Deploy a new version: git pull (also extra module repositories), composer, frontend build, ds-upgrade-all, doctor')
             ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show incoming commits and the step plan without changing anything')
             ->addOption('full', null, InputOption::VALUE_NONE, 'Force the composer and frontend steps even without relevant changes')
             ->addOption('skip-ds-upgrade', null, InputOption::VALUE_NONE, 'Skip the ds-upgrade-all step');
    }

    protected function getRepoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /** Server mode; 'development' when server.json is missing (production always has it). */
    protected function getServerMode(): string
    {
        try {
            $cfg = $this->serverConfig;
            if ($cfg === null) {
                $cfg = new ServerConfig();
                $cfg->load();
            }
            return $cfg->getMode();
        } catch (\Throwable) {
            return 'development';
        }
    }

    protected function getServerConfigPath(): string
    {
        return '/etc/shipard/server.json';
    }

    /**
     * Další kořeny modulů (`extraModulesPath`). Bez server.json žádné;
     * nečitelný nebo neplatný server.json je výjimka — tiše vynechaný
     * privátní repozitář by zůstal na staré verzi pod novým jádrem.
     *
     * @return list<string>
     */
    protected function getExtraModuleRoots(): array
    {
        $cfg = $this->serverConfig;
        if ($cfg === null) {
            $path = $this->getServerConfigPath();
            if (!file_exists($path)) {
                return [];
            }
            if (!is_readable($path)) {
                throw new \RuntimeException("Config file is not readable: {$path}");
            }
            $cfg = new ServerConfig($path);
            $cfg->load();
        }
        return $cfg->getExtraModulesPath();
    }

    protected function getEuid(): int
    {
        return posix_geteuid();
    }

    protected function getCurrentUserName(): string
    {
        $info = posix_getpwuid(posix_getuid());
        return is_array($info) && isset($info['name']) ? $info['name'] : 'unknown';
    }

    protected function detectShipardUser(string $mode): string
    {
        return PermissionSpec::detectShipardUser($mode);
    }

    /**
     * Spustí příkaz a zachytí výstup (stdout+stderr).
     *
     * @return array{lines: string[], exitCode: int}
     */
    protected function capture(string $shellCmd): array
    {
        $lines = [];
        $exitCode = 1;
        @exec($shellCmd . ' 2>&1', $lines, $exitCode);
        return ['lines' => $lines, 'exitCode' => $exitCode];
    }

    /** Spustí krok s živým výstupem (passthru), vrátí exit code. */
    protected function runStep(string $shellCmd): int
    {
        $exitCode = 0;
        passthru($shellCmd, $exitCode);
        return $exitCode;
    }

    /** Verze běžícího PHP (např. '8.5') — suffix názvu FPM služby. */
    protected function getPhpVersion(): string
    {
        return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    }

    /**
     * Které kroky se mají provést — čistá funkce kvůli testům.
     *
     * @param string[] $changedFiles
     * @return array{composer: bool, frontend: bool, dsUpgradeAll: bool, cronInstall: bool, nginxReload: bool, fpmReload: bool}
     */
    public function computePlan(array $changedFiles, bool $full, bool $skipDsUpgrade): array
    {
        $composer = $full;
        $frontend = $full;
        $nginxReload = $full;
        $fpmReload = $full;
        foreach ($changedFiles as $file) {
            if ($file === 'composer.json' || $file === 'composer.lock') {
                $composer = true;
            }
            if (str_starts_with($file, 'frontend/')) {
                $frontend = true;
            }
            if (str_starts_with($file, 'docs/nginx/')) {
                $nginxReload = true;
            }
            if (str_starts_with($file, 'docs/php/')) {
                $fpmReload = true;
            }
        }
        return [
            'composer' => $composer,
            'frontend' => $frontend,
            'dsUpgradeAll' => !$skipDsUpgrade,
            // Vždy — subproces je levný a idempotentní; konvergence cron
            // souboru nesmí záviset na tom, které cesty se zrovna změnily.
            'cronInstall' => true,
            'nginxReload' => $nginxReload,
            'fpmReload' => $fpmReload,
        ];
    }

    /**
     * Repozitáře dalších kořenů k aktualizaci — čistá funkce kvůli testům.
     * Kořeny ve stejném repozitáři = jeden repozitář, kořen uvnitř hlavního
     * checkoutu aktualizuje pull hlavního repozitáře. Pořadí kořenů zůstává.
     *
     * @param array<string, ?string> $topLevels kořen → repozitář; null = není git checkout
     * @return array{repositories: list<string>, skipped: list<string>}
     */
    public function groupRepositories(string $mainRoot, array $topLevels): array
    {
        $repositories = [];
        $skipped = [];
        foreach ($topLevels as $moduleRoot => $topLevel) {
            if ($topLevel === null) {
                $skipped[] = (string) $moduleRoot;
            } elseif ($topLevel !== $mainRoot && !in_array($topLevel, $repositories, true)) {
                $repositories[] = $topLevel;
            }
        }
        return ['repositories' => $repositories, 'skipped' => $skipped];
    }

    /**
     * Je co nasazovat — stačí příchozí commit v kterémkoli repozitáři.
     *
     * @param list<int> $incomingCounts
     */
    public function hasWork(array $incomingCounts, bool $full): bool
    {
        return $full || array_sum($incomingCounts) > 0;
    }

    /**
     * Leží adresář v git checkoutu? Hledá `.git` směrem nahoru — exit code
     * gitu neodliší „není repozitář“ od „dubious ownership“ (obojí 128)
     * a nedostupný checkout se přeskočit nesmí.
     */
    private function isInGitCheckout(string $dir): bool
    {
        $dir = realpath($dir) ?: $dir;
        while (true) {
            if (file_exists($dir . '/.git')) {
                return true;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                return false;
            }
            $dir = $parent;
        }
    }

    /**
     * Repozitáře dalších kořenů modulů; null = chyba (už vypsaná).
     *
     * @param list<string> $moduleRoots
     * @return array{repositories: list<string>, skipped: list<string>}|null
     */
    private function resolveRepositories(OutputInterface $output, string $mainRoot, array $moduleRoots, ?string $sudoUser): ?array
    {
        $topLevels = [];
        foreach ($moduleRoots as $moduleRoot) {
            if (!is_dir($moduleRoot)) {
                $output->writeln('<error>Module root does not exist or is not a directory: ' . $moduleRoot . '</error>');
                return null;
            }
            if (!$this->isInGitCheckout($moduleRoot)) {
                $topLevels[$moduleRoot] = null;
                continue;
            }
            $res = $this->git('rev-parse --show-toplevel', $moduleRoot, $sudoUser);
            $topLevel = trim($res['lines'][0] ?? '');
            if ($res['exitCode'] !== 0 || !str_starts_with($topLevel, '/')) {
                $output->writeln('<error>Could not determine the git repository of module root ' . $moduleRoot . ':</error>');
                $this->writeLines($output, $res['lines'], 10);
                return null;
            }
            $topLevels[$moduleRoot] = $topLevel;
        }
        return $this->groupRepositories(realpath($mainRoot) ?: $mainRoot, $topLevels);
    }

    /**
     * Kontrola jednoho repozitáře před pullem: čistý strom, větev, fetch,
     * protějšek větve na origin, fast-forward. Nic nenasazuje.
     *
     * @param string $label prázdný = hlavní repozitář, jinak cesta do hlášek
     * @return array{path: string, label: string, branch: string, oldHash: string, incoming: int}|null null = chyba (už vypsaná)
     */
    private function preflight(OutputInterface $output, string $path, string $label, ?string $sudoUser): ?array
    {
        $prefix = $label === '' ? '' : $label . ': ';

        $status = $this->git('status --porcelain', $path, $sudoUser);
        if ($status['exitCode'] !== 0) {
            $output->writeln('<error>' . $prefix . 'git status failed:</error>');
            $this->writeLines($output, $status['lines'], 10);
            return null;
        }
        if (!empty($status['lines'])) {
            $output->writeln('<error>' . $prefix . 'Working tree is not clean — commit, stash or discard local changes first:</error>');
            $this->writeLines($output, $status['lines'], 10);
            return null;
        }

        $branchRes = $this->git('rev-parse --abbrev-ref HEAD', $path, $sudoUser);
        $branch = trim($branchRes['lines'][0] ?? '');
        if ($branchRes['exitCode'] !== 0 || $branch === '') {
            $output->writeln('<error>' . $prefix . 'Could not determine the current branch.</error>');
            return null;
        }
        if ($branch === 'HEAD') {
            $output->writeln('<error>' . $prefix . 'Detached HEAD — check out a branch first.</error>');
            return null;
        }

        $oldHash = $this->shortHash($path, $sudoUser);

        $output->writeln($label === '' ? 'Fetching origin...' : 'Fetching origin of ' . $label . '...');
        $fetch = $this->git('fetch', $path, $sudoUser);
        if ($fetch['exitCode'] !== 0) {
            $output->writeln('<error>' . $prefix . 'git fetch failed:</error>');
            $this->writeLines($output, $fetch['lines'], 10);
            return null;
        }

        $countRes = $this->git('rev-list --count ' . escapeshellarg('HEAD..origin/' . $branch), $path, $sudoUser);
        if ($countRes['exitCode'] !== 0) {
            $output->writeln('<error>' . $prefix . 'Could not compare with origin/' . $branch . ' — does the branch exist on origin?</error>');
            $this->writeLines($output, $countRes['lines'], 10);
            return null;
        }
        $incoming = (int) trim($countRes['lines'][0] ?? '0');

        if ($incoming > 0) {
            $ancestor = $this->git('merge-base --is-ancestor HEAD ' . escapeshellarg('origin/' . $branch), $path, $sudoUser);
            if ($ancestor['exitCode'] !== 0) {
                $output->writeln('<error>' . $prefix . 'Local commits diverge from origin/' . $branch . ' — git pull --ff-only would fail.</error>');
                return null;
            }
        }

        return ['path' => $path, 'label' => $label, 'branch' => $branch, 'oldHash' => $oldHash, 'incoming' => $incoming];
    }

    private function shortHash(string $path, ?string $sudoUser): string
    {
        return trim($this->git('rev-parse --short HEAD', $path, $sudoUser)['lines'][0] ?? '');
    }

    /** @param array{label: string} $repo */
    private function pullStepName(array $repo): string
    {
        return trim('git pull ' . $repo['label']);
    }

    /** @return array{lines: string[], exitCode: int} */
    private function git(string $args, string $root, ?string $sudoUser): array
    {
        $cmd = 'git -C ' . escapeshellarg($root) . ' ' . $args;
        if ($sudoUser !== null) {
            $cmd = 'sudo -u ' . escapeshellarg($sudoUser) . ' -H ' . $cmd;
        }
        return $this->capture($cmd);
    }

    private function wrapUser(string $shellCmd, ?string $sudoUser): string
    {
        if ($sudoUser === null) {
            return $shellCmd;
        }
        return 'sudo -u ' . escapeshellarg($sudoUser) . ' -H sh -c ' . escapeshellarg($shellCmd);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $root = $this->getRepoRoot();
        if (!is_dir($root . '/.git')) {
            $output->writeln('<error>Not a git checkout: ' . $root . '</error>');
            return Command::FAILURE;
        }

        // --- Uživatelé (D2) — resolvnout před jakoukoli změnou ---
        $mode = $this->getServerMode();
        $shipardUser = $this->detectShipardUser($mode);
        $euid = $this->getEuid();
        $currentUser = $this->getCurrentUserName();

        $sudoUser = null;
        $runDoctor = false;
        if ($euid === 0) {
            $sudoUser = $shipardUser;
            $runDoctor = true;
        } elseif ($currentUser !== $shipardUser && $mode === 'production') {
            $output->writeln(sprintf(
                '<error>On production, upgrade must run as root or as %s (current user: %s) — files would change owner.</error>',
                $shipardUser,
                $currentUser,
            ));
            return Command::FAILURE;
        }

        // --- Repozitáře dalších kořenů modulů (#201 D7) ---
        try {
            $moduleRoots = $this->getExtraModuleRoots();
        } catch (\Throwable $e) {
            $output->writeln('<error>Could not read the extra module roots: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $extra = $this->resolveRepositories($output, $root, $moduleRoots, $sudoUser);
        if ($extra === null) {
            return Command::FAILURE;
        }
        foreach ($extra['skipped'] as $moduleRoot) {
            $output->writeln('[skip] module root ' . $moduleRoot . ' (not a git checkout — update it manually)');
        }

        // --- Git pre-flight (D3) — všechny repozitáře dřív než jakýkoli pull ---
        $repos = [];
        foreach (['' => $root] + array_combine($extra['repositories'], $extra['repositories']) as $label => $path) {
            $repo = $this->preflight($output, $path, (string) $label, $sudoUser);
            if ($repo === null) {
                return Command::FAILURE;
            }
            $repos[] = $repo;
        }

        $full = (bool) $input->getOption('full');
        if (!$this->hasWork(array_column($repos, 'incoming'), $full)) {
            $output->writeln('<info>Already up to date.</info>');
            return Command::SUCCESS;
        }

        foreach ($repos as $repo) {
            if ($repo['incoming'] === 0) {
                continue;
            }
            $output->writeln('');
            $output->writeln($repo['label'] === ''
                ? sprintf('<info>Incoming commits (%d):</info>', $repo['incoming'])
                : sprintf('<info>Incoming commits in %s (%d):</info>', $repo['label'], $repo['incoming']));
            $log = $this->git('log --oneline -20 ' . escapeshellarg('HEAD..origin/' . $repo['branch']), $repo['path'], $sudoUser);
            $this->writeLines($output, $log['lines'], 20);
            if ($repo['incoming'] > 20) {
                $output->writeln(sprintf('  ... and %d more', $repo['incoming'] - 20));
            }
        }

        // --- Plán kroků (D4) ---
        // Jen ze změn hlavního repozitáře — privátní modul je backend-only.
        $diff = $this->git('diff --name-only HEAD ' . escapeshellarg('origin/' . $repos[0]['branch']), $root, $sudoUser);
        $skipDsUpgrade = (bool) $input->getOption('skip-ds-upgrade');
        $plan = $this->computePlan($diff['lines'], $full, $skipDsUpgrade);

        $output->writeln('');
        $output->writeln('<info>Plan:</info>');
        foreach ($repos as $repo) {
            $output->writeln(rtrim($repo['incoming'] > 0
                ? '  [run]  git pull --ff-only ' . $repo['label']
                : '  [skip] ' . $this->pullStepName($repo) . ' (no incoming commits)'));
        }
        $output->writeln($plan['composer']
            ? '  [run]  composer install' . ($full ? ' (--full)' : ' (composer.json/lock changed)')
            : '  [skip] composer install (no composer.json/lock changes)');
        $output->writeln($plan['frontend']
            ? '  [run]  frontend build' . ($full ? ' (--full)' : ' (frontend/ changed)')
            : '  [skip] frontend build (no frontend/ changes)');
        $output->writeln($plan['dsUpgradeAll']
            ? '  [run]  ds-upgrade-all'
            : '  [skip] ds-upgrade-all (--skip-ds-upgrade)');
        $output->writeln($euid === 0
            ? '  [run]  cron install'
            : '  [skip] cron install (not running as root)');
        $output->writeln($euid === 0
            ? '  [run]  completion install'
            : '  [skip] completion install (not running as root)');
        $output->writeln(match (true) {
            !$plan['nginxReload'] => '  [skip] nginx reload (no docs/nginx/ changes)',
            $euid !== 0 => '  [skip] nginx reload (not running as root)',
            default => '  [run]  nginx reload' . ($full ? ' (--full)' : ' (docs/nginx/ changed)'),
        });
        $output->writeln(match (true) {
            !$plan['fpmReload'] => '  [skip] php-fpm reload (no docs/php/ changes)',
            $euid !== 0 => '  [skip] php-fpm reload (not running as root)',
            default => '  [run]  php-fpm reload' . ($full ? ' (--full)' : ' (docs/php/ changed)'),
        });
        // https vstupy vývojového serveru (#183 U3): obnova certifikátu pro IP
        // a site souboru — jen ve vývoji, jen pod rootem.
        $runDevHttps = $euid === 0 && $mode === 'development';
        if ($mode === 'development') {
            $output->writeln($runDevHttps
                ? '  [run]  dev https'
                : '  [skip] dev https (not running as root)');
        }
        $output->writeln($runDoctor
            ? '  [run]  doctor'
            : '  [skip] doctor (not running as root)');
        $output->writeln('');

        if ($input->getOption('dry-run')) {
            $output->writeln('<comment>--dry-run: nothing changed</comment>');
            return Command::SUCCESS;
        }

        // --- Příprava před pullem: composer path (self-update, D1) ---
        $composerPath = null;
        if ($plan['composer']) {
            $which = $this->capture('command -v composer');
            $composerPath = trim($which['lines'][0] ?? '');
            if ($which['exitCode'] !== 0 || $composerPath === '') {
                $output->writeln('<error>composer not found in PATH — install it or rerun without composer changes.</error>');
                return Command::FAILURE;
            }
        }

        $verbosityFlag = match (true) {
            $output->isDebug() => ' -vvv',
            $output->isVeryVerbose() => ' -vv',
            $output->isVerbose() => ' -v',
            default => '',
        };

        $shpdServer = escapeshellarg($root . '/bin/shpd-server');
        $steps = [];
        $pullSteps = [];
        foreach ($repos as $repo) {
            if ($repo['incoming'] === 0) {
                continue;
            }
            $pullSteps[] = $this->pullStepName($repo);
            $steps[] = [$this->pullStepName($repo), $this->wrapUser(
                'cd ' . escapeshellarg($repo['path']) . ' && git pull --ff-only',
                $sudoUser,
            )];
        }
        if ($plan['composer']) {
            $steps[] = ['composer install', $this->wrapUser(
                'cd ' . escapeshellarg($root) . ' && ' . escapeshellarg($composerPath) . ' install --no-dev --optimize-autoloader',
                $sudoUser,
            )];
        }
        if ($plan['frontend']) {
            $steps[] = ['frontend build', $this->wrapUser(
                'cd ' . escapeshellarg($root . '/frontend') . ' && npm ci && npm run build',
                $sudoUser,
            )];
        }
        if ($plan['dsUpgradeAll']) {
            // Nový proces = nový kód (po pullu).
            $steps[] = ['ds-upgrade-all', $this->wrapUser($shpdServer . ' ds-upgrade-all' . $verbosityFlag, $sudoUser)];
        }
        // Cron install a reload kroky běží přímo jako root (žádný wrapUser —
        // /etc/cron.d i systemctl potřebují root, ne shipard uživatele).
        if ($euid === 0) {
            $steps[] = ['cron install', $shpdServer . ' cron-install'];
            $steps[] = ['completion install', $shpdServer . ' completion-install'];
        }
        $nginxReloadCmd = 'nginx -t && systemctl reload nginx';
        $fpmReloadCmd = 'systemctl reload php' . $this->getPhpVersion() . '-fpm';
        $reloadSteps = [];
        if ($euid === 0) {
            if ($plan['nginxReload']) {
                $steps[] = ['nginx reload', $nginxReloadCmd];
                $reloadSteps[] = 'nginx reload';
            }
            if ($plan['fpmReload']) {
                $steps[] = ['php-fpm reload', $fpmReloadCmd];
                $reloadSteps[] = 'php-fpm reload';
            }
        }

        // --- Provedení (D5) — od git pull dál žádné lazy-loadované třídy ---
        $executed = [];
        foreach ($steps as [$name, $cmd]) {
            $this->writeStepBanner($output, $name);
            $exitCode = $this->runStep($cmd);
            if ($exitCode !== 0) {
                $output->writeln('');
                $output->writeln(sprintf('<error>Step "%s" failed (exit code %d) — upgrade aborted.</error>', $name, $exitCode));
                if (in_array($name, $pullSteps, true)) {
                    $this->writePullFailure($output, $repos, $executed, $sudoUser, $euid);
                } elseif (in_array($name, $reloadSteps, true)) {
                    $output->writeln('<error>Code is deployed — only the service config/reload is broken.</error>');
                    $output->writeln('Fix the config, then reload manually:');
                    $output->writeln('  ' . $nginxReloadCmd);
                    $output->writeln('  ' . $fpmReloadCmd);
                } else {
                    $output->writeln('Finish the remaining steps manually, see docs/operations/production.md §11.');
                }
                return Command::FAILURE;
            }
            $executed[] = $name;
        }

        $newHashes = [];
        foreach ($repos as $i => $repo) {
            $newHashes[$i] = $this->shortHash($repo['path'], $sudoUser);
        }

        // Poslední krok před doctorem. Selhání upgrade nepřeruší (U22) —
        // kód je nasazený, rozbitý je nejvýš https vstup; doctor proběhne.
        $devHttpsFailed = false;
        if ($runDevHttps) {
            $this->writeStepBanner($output, 'dev https');
            $devHttpsFailed = $this->runStep($shpdServer . ' dev-https') !== 0;
            if (!$devHttpsFailed) {
                $executed[] = 'dev https';
            }
        }

        $doctorFailed = false;
        if ($runDoctor) {
            $this->writeStepBanner($output, 'doctor');
            $doctorFailed = $this->runStep($shpdServer . ' doctor') !== 0;
            if (!$doctorFailed) {
                $executed[] = 'doctor';
            }
        }

        // --- Summary (D11) — verze z gitu, konstanta v paměti je po pullu stará ---
        $output->writeln('');
        $output->writeln('==========================================');
        foreach ($repos as $i => $repo) {
            $output->writeln(sprintf(
                'Upgraded %s%s → %s (%d commits)',
                $repo['label'] === '' ? '' : $repo['label'] . ': ',
                $repo['oldHash'],
                $newHashes[$i],
                $repo['incoming'],
            ));
        }
        $output->writeln('Steps: ' . implode(', ', $executed));
        if (!$plan['composer']) {
            $output->writeln('Skipped: composer install (no changes)');
        }
        if (!$plan['frontend']) {
            $output->writeln('Skipped: frontend build (no changes)');
        }
        if (!$plan['dsUpgradeAll']) {
            $output->writeln('Skipped: ds-upgrade-all (--skip-ds-upgrade)');
        }
        if (!$runDoctor) {
            $output->writeln("Skipped: doctor — run 'sudo shpd-server doctor' to verify");
        }
        $output->writeln('==========================================');

        if ($euid !== 0) {
            $output->writeln('');
            $output->writeln('<comment>Root-only steps skipped — run manually as root:</comment>');
            $output->writeln('  sudo shpd-server cron-install');
            $output->writeln('  sudo shpd-server completion-install');
            if ($mode === 'development') {
                $output->writeln('  sudo shpd-server dev-https');
            }
            if ($plan['nginxReload']) {
                $output->writeln('  sudo nginx -t && sudo systemctl reload nginx');
            }
            if ($plan['fpmReload']) {
                $output->writeln('  sudo systemctl reload php' . $this->getPhpVersion() . '-fpm');
            }
        }

        if ($devHttpsFailed) {
            $output->writeln('<error>Code deployed, but dev-https failed — the https entries of this development server need attention:</error>');
            $output->writeln('  sudo shpd-server dev-https');
        }
        if ($doctorFailed) {
            $output->writeln('<error>Code deployed, but doctor reported issues — inspect the output above.</error>');
        }
        if ($devHttpsFailed || $doctorFailed) {
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * Selhal pull: co je nasazené, co ne, a jak pokračovat. Po nasazeném
     * pullu jen `--full` — další běh by změny hlavního repozitáře už neviděl
     * a přeskočil by composer i frontend.
     *
     * @param list<array{path: string, label: string, branch: string, oldHash: string, incoming: int}> $repos
     * @param list<string> $executed
     */
    private function writePullFailure(OutputInterface $output, array $repos, array $executed, ?string $sudoUser, int $euid): void
    {
        $deployed = false;
        $output->writeln('Repositories:');
        foreach ($repos as $repo) {
            if ($repo['incoming'] === 0) {
                $output->writeln(sprintf('  [unchanged]    %s (%s)', $repo['path'], $repo['oldHash']));
            } elseif (in_array($this->pullStepName($repo), $executed, true)) {
                $deployed = true;
                $output->writeln(sprintf('  [deployed]     %s (%s → %s)', $repo['path'], $repo['oldHash'], $this->shortHash($repo['path'], $sudoUser)));
            } else {
                $output->writeln(sprintf('  [not deployed] %s (still %s, %d incoming commits)', $repo['path'], $repo['oldHash'], $repo['incoming']));
            }
        }
        $output->writeln('The remaining steps, including ds-upgrade-all, did not run.');
        $output->writeln('Fix the failed repository, then run:');
        $output->writeln('  ' . ($euid === 0 ? 'sudo ' : '') . 'shpd-server upgrade' . ($deployed ? ' --full' : ''));
    }

    /** @param string[] $lines */
    private function writeLines(OutputInterface $output, array $lines, int $limit): void
    {
        foreach (array_slice($lines, 0, $limit) as $line) {
            $output->writeln('  ' . $line);
        }
        if (count($lines) > $limit) {
            $output->writeln(sprintf('  ... (%d more)', count($lines) - $limit));
        }
    }

    private function writeStepBanner(OutputInterface $output, string $name): void
    {
        $output->writeln('');
        $output->writeln('==========================================');
        $output->writeln('===== ' . $name . ' =====');
        $output->writeln('==========================================');
    }
}
