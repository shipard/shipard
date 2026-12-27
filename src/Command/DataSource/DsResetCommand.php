<?php

declare(strict_types=1);

namespace Shipard\Command\DataSource;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Core\Server\FileOwnership;
use Shipard\Core\Server\MainConfigFile;
use Shipard\Core\Server\MainConfigPatcher;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Reset a data source to a clean state for repeated import testing.
 *
 * Drops all "data" tables (codebooks, persons, items, documents, mail, …)
 * while keeping "system" tables declared via `keepOnReset` in module.jsonc
 * (users, API keys, AI backend with its encrypted key), then delegates to
 * `ds-upgrade` to recreate the schema and re-run all idempotent provisioners.
 *
 * Settings that hold the id of a row of a dropped table (`clearSettingsOnReset`
 * in module.jsonc, e.g. the number series of asset accounting documents) are
 * deleted together with the table (#131 D42): `core_system_settings` survives
 * the reset, but the row is gone and the provisioners of `ds-upgrade` refill
 * the key only when it is empty.
 *
 * Shipard uses no database foreign keys, so tables can be dropped in any
 * order with a single DROP TABLE IF EXISTS.
 *
 * The whole run holds the upgrade lock of the data source (#56 D11, U8):
 * `main.json` is read under the lock, so the operating mode that allows the
 * reset on a production server is the one valid at the moment of deleting.
 * `--dry-run` changes nothing and takes no lock.
 *
 * After the tables are dropped the data source forgets its dataset (U9):
 * `dataset` leaves `main.json` and the origin `dataset-seed <name>` becomes
 * `ds-reset` — {@see MainConfigPatcher::withDatasetForgotten()}.
 */
class DsResetCommand extends Command
{
    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
        private readonly ?ServerConfig $serverConfig = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ds-reset')
             ->setDescription('Reset data source — drop all data tables and recreate them via ds-upgrade, keeping users, API keys and other protected tables')
             ->addOption('keep', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Additional table(s) to keep (repeatable); additive to declarative keepOnReset')
             ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List drop/keep tables without changing anything')
             ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Skip the confirmation prompt');
    }

    protected function getDataSourceDir(): string
    {
        return getcwd();
    }

    protected function getModulePathResolver(): ModulePathResolver
    {
        $cfg = $this->serverConfig;
        if ($cfg === null) {
            $cfg = new ServerConfig();
            $cfg->load();
        }
        return ModulePathResolver::fromServerConfig($cfg, dirname(__DIR__, 3) . '/modules');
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

    /** Run ds-upgrade in the same process. Separate method so tests can override. */
    protected function runUpgrade(OutputInterface $output): int
    {
        $app = $this->getApplication();
        if ($app === null) {
            $output->writeln('<error>Cannot run ds-upgrade: no application context</error>');
            return Command::FAILURE;
        }
        return $app->find('ds-upgrade')->run(new ArrayInput([]), $output);
    }

    /** Upgrade lock of the data source — a seam for tests (run directory outside `/opt/shipard/run`). */
    protected function createUpgradeLock(string $dsDir): DataSourceUpgradeLock
    {
        return DataSourceUpgradeLock::forDataSource($dsDir);
    }

    protected function lockTimeoutSeconds(): int
    {
        return DataSourceUpgradeLock::DEFAULT_TIMEOUT;
    }

    /** Owner of the rewritten `main.json` — a seam for tests; `null` = owner of the data source. */
    protected function mainConfigOwnership(): ?FileOwnership
    {
        return null;
    }

    /**
     * The data source no longer holds its dataset (U9). Returns true when
     * `main.json` was rewritten; a failed write throws.
     */
    protected function forgetDataset(string $dsDir): bool
    {
        $file = MainConfigFile::path($dsDir);
        if (!is_file($file)) {
            return false;
        }
        $raw = json_decode((string) file_get_contents($file), true);
        if (!is_array($raw) || MainConfigPatcher::withDatasetForgotten($raw) === $raw) {
            return false;
        }
        MainConfigFile::patch($dsDir, MainConfigPatcher::withDatasetForgotten(...), $this->mainConfigOwnership());
        return true;
    }

    /** Plan and execution of the reset. Separate method so tests can override. */
    protected function createReset(DataSourceConfig $dsConfig, DataSourceConnection $dsConnection, string $dsDir): DataSourceReset
    {
        return DataSourceReset::forDataSource($dsConfig, $dsConnection, $this->getModulePathResolver(), dsDir: $dsDir);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();

        // 1. Guard: must be a data source directory.
        if ($this->dsConfig === null && !file_exists($dsDir . '/config/main.json')) {
            $output->writeln('<error>Not a Shipard data source directory (config/main.json not found)</error>');
            return Command::FAILURE;
        }

        // 2. Dry run reads only — no lock.
        if ($input->getOption('dry-run')) {
            return $this->runReset($dsDir, $input, $output);
        }

        // 3. Everything else under the upgrade lock of the data source, from
        //    the check of the operating mode to the end of ds-upgrade (U8):
        //    a data source that went live meanwhile must not be deleted, and
        //    cron and module changes must not meet a half-deleted one.
        try {
            $lock = $this->createUpgradeLock($dsDir);
            $acquired = $lock->acquire($this->lockTimeoutSeconds(), static function () use ($output): void {
                $output->writeln('Waiting for another upgrade or module change of this data source to finish...');
            });
        } catch (\RuntimeException $e) {
            $output->writeln('<error>Cannot take the data source upgrade lock: ' . $e->getMessage() . ' — check the run directory (shpd-server fix-permissions). Nothing was deleted.</error>');
            return Command::FAILURE;
        }
        if (!$acquired) {
            $output->writeln(sprintf(
                '<error>Another upgrade or module change of this data source is still running (lock %s) — nothing was deleted. Try again when it finishes.</error>',
                $lock->path(),
            ));
            return Command::FAILURE;
        }
        try {
            return $this->runReset($dsDir, $input, $output);
        } finally {
            $lock->release();
        }
    }

    /** The reset itself; outside `--dry-run` the caller holds the upgrade lock. */
    private function runReset(string $dsDir, InputInterface $input, OutputInterface $output): int
    {
        // Production safety net — only the operating mode of the data source
        // allows the reset (#56 D11): the trial mode, or the conversion mode
        // (#185 D72 — the target of a conversion is rebuilt from the source).
        // The config is read here, under the lock; `enableReset` is not read
        // any more (U7).
        $dsConfig = $this->dsConfig ?? new DataSourceConfig($dsDir);
        $isProduction = $this->getServerMode() === 'production';
        $resetReason = $dsConfig->productionResetReason();
        if ($isProduction && $resetReason === null) {
            $output->writeln('<error>Refusing to reset a data source in production mode.</error>');
            $output->writeln('ds-reset is a destructive development/testing tool — on a production server only a data source in the trial mode or in the conversion mode can be reset (shpd-ds ds-mode).');
            if ($dsConfig->hasInvalidOperatingMode()) {
                $output->writeln('<comment>operatingMode in config/main.json is invalid — the data source counts as live.</comment>');
            }
            if ($dsConfig->hasLegacyEnableResetFlag()) {
                $output->writeln('<comment>"enableReset" in config/main.json is no longer read. For a disposable testing data source use: shpd-ds ds-mode trial</comment>');
            }
            return Command::FAILURE;
        }
        if ($isProduction) {
            $output->writeln("<comment>Reset allowed by the {$resetReason} — resetting a PRODUCTION data source.</comment>");
        }

        // 3. Plan — the rules (keepOnReset, --keep, clearSettingsOnReset #131
        //    D42, attachment folders) live in DataSourceReset, shared with the
        //    jobs Rebuild from decisions and Start from the beginning of the data
        //    conversion (#185 U5, #196).
        $dsConnection = $this->dsConnection ?? new DataSourceConnection($dsConfig);
        $reset = $this->createReset($dsConfig, $dsConnection, $dsDir);
        foreach ($reset->moduleErrors as $error) {
            $output->writeln('<error>' . $error . '</error>');
        }
        $plan = $reset->plan(array_map(strval(...), $input->getOption('keep')));
        $keptList = $plan->keep;
        $dropList = $plan->drop;
        $clearList = $plan->clearSettings;

        // 6. Report. Třída dat (#126 D11) i s --yes a --dry-run — u kopie
        // reálných dat ji zopakuje dotaz; chování --yes se nemění.
        $output->writeln('<info>Data source: ' . $dsConfig->getName() . ' (' . $dsConfig->getId() . ')</info>');
        $isFree = $dsConfig->isFree();
        $purpose = $dsConfig->getPurpose();
        $output->writeln($isFree
            ? 'Data class: free'
            : '<comment>Data class: realCopy — ' . ($purpose ?? 'no purpose set') . '</comment>');
        $output->writeln('Keeping ' . count($keptList) . ' table(s):');
        foreach ($keptList as $t) {
            $output->writeln('  <comment>[keep]</comment> ' . $t);
        }
        $output->writeln('Dropping ' . count($dropList) . ' table(s):');
        foreach ($dropList as $t) {
            $output->writeln('  [drop] ' . $t);
        }
        if ($clearList !== []) {
            $output->writeln('Clearing ' . count($clearList) . ' setting(s) holding ids of rows in dropped tables:');
            foreach ($clearList as $key => $table) {
                $output->writeln('  [clear] ' . $key . ' (id in ' . $table . ')');
            }
        }

        $cleansAttachments = $plan->cleansAttachments;
        if ($cleansAttachments) {
            $output->writeln('<comment>Will also clear att/ and cache/thumbnails/ (core_attachments_files is dropped).</comment>');
        }

        // 7. Dry run.
        if ($input->getOption('dry-run')) {
            $output->writeln('<info>--dry-run: nothing changed.</info>');
            return Command::SUCCESS;
        }

        // 8. Nothing to drop — still ensure schema via ds-upgrade.
        if (empty($dropList)) {
            $output->writeln('Nothing to drop. Running ds-upgrade to ensure schema...');
            return $this->runUpgrade($output);
        }

        // 9. Confirmation.
        if (!$input->getOption('yes')) {
            $helper = $this->getHelper('question');
            $question = new ConfirmationQuestion(
                ($isFree ? '' : 'This data source is a REAL COPY (purpose: ' . ($purpose ?? 'none') . '). ')
                . 'Drop ' . count($dropList) . ' table(s) and recreate? [y/N] ',
                false,
            );
            if (!$helper->ask($input, $output, $question)) {
                $output->writeln('Aborted.');
                return Command::SUCCESS;
            }
        }

        // 10. Drop the tables, delete the settings whose rows are gone (before
        //     ds-upgrade, whose provisioners refill an empty key and leave
        //     a filled one) and clean the attachment folders.
        $reset->execute($plan);
        $output->writeln('<info>Dropped ' . count($dropList) . ' table(s).</info>');
        if ($clearList !== []) {
            $output->writeln('<info>Cleared ' . count($clearList) . ' setting(s).</info>');
        }
        if ($cleansAttachments) {
            $output->writeln('Cleared att/ and cache/thumbnails/.');
        }

        // 11. The data source no longer holds its dataset (U9). A failed write
        //     does not stop the recovery of the schema — it fails the command
        //     at the end.
        $forgetError = null;
        try {
            if ($this->forgetDataset($dsDir)) {
                $output->writeln('Removed the dataset mark from config/main.json.');
            }
        } catch (\RuntimeException $e) {
            $forgetError = $e->getMessage();
        }

        // 12. Recreate via ds-upgrade.
        $output->writeln('Running ds-upgrade to recreate schema...');
        $upgradeResult = $this->runUpgrade($output);
        if ($upgradeResult !== Command::SUCCESS) {
            $output->writeln('<error>ds-upgrade failed. Re-run ds-upgrade to recover.</error>');
            return Command::FAILURE;
        }
        if ($forgetError !== null) {
            $output->writeln('<error>The data source was reset, but config/main.json still names its dataset: ' . $forgetError . '</error>');
            return Command::FAILURE;
        }

        // 13. Done.
        $output->writeln('<info>Data source reset complete.</info>');
        return Command::SUCCESS;
    }
}
