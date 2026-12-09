<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Command;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Economy\Accounting\AccountingRuleDocument;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountBusy;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountCandidates;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountFilter;
use Shipard\Module\Economy\Accounting\Reaccount\Reaccounting;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountLock;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountResult;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountRun;
use Shipard\Module\Economy\Accounting\Reaccount\RuleReaccountLog;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds accounting-reaccount` — hromadné přeúčtování dokladů V pořádku
 * (#197 U23): výběr podle období účetního data, syntetiky, pravidla, typu
 * dokladu a číselné řady ({@see ReaccountFilter}, {@see ReaccountCandidates}).
 * Zamčené doklady přeskočí, výjimka u jednoho dokladu běh nezastaví. Na
 * zdroj dat běží nejvýš jeden běh ({@see ReaccountLock}). S `--rule` zapíše
 * začátek, konec a výsledek na pravidlo ({@see RuleReaccountLog}) — tak ho
 * spouští akce Přeúčtovat doklady.
 *
 * Exit 0 = žádný doklad neselhal, 1 = chyba vstupu, obsazený zámek nebo
 * selhaný doklad. Chyba zaúčtování (stav 2) je výsledek, ne selhání.
 */
class AccountingReaccountCommand extends Command
{
    public function __construct(
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DataSourceConnection $dsConnection = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('accounting-reaccount')
            ->setDescription('Hromadně přeúčtuje doklady V pořádku podle období, syntetiky, pravidla, typu a řady; zamčené přeskočí')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Accounting date from (YYYY-MM-DD)')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Accounting date to (YYYY-MM-DD)')
            ->addOption('synthetic', null, InputOption::VALUE_REQUIRED, 'Synthetic account (3 digits)')
            ->addOption('rule', null, InputOption::VALUE_REQUIRED, 'Accounting rule id — its synthetic and validity; result is written to the rule')
            ->addOption('doc-type', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Document type (repeatable)')
            ->addOption('series', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Number series id (repeatable)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count candidates and locked documents');
    }

    protected function getDataSourceDir(): string
    {
        return (string) getcwd();
    }

    protected function buildResolver(): ModulePathResolver
    {
        return new ModulePathResolver([dirname(__DIR__, 5) . '/modules']);
    }

    protected function getLogPath(): ?string
    {
        try {
            $sc = new ServerConfig();
            $sc->load();
            ErrorLogger::setLogLevel($sc->getLogLevel());
            return $sc->getLogFile();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function buildRun(
        DataSourceConfig $dsConfig,
        DataSourceConnection $db,
        ?ConfigRuntime $config,
    ): ReaccountRun {
        return new ReaccountRun(
            $db,
            new ReaccountCandidates($db),
            new Reaccounting($dsConfig, $db, $config, $this->buildResolver()),
            new ReaccountLock($db),
        );
    }

    protected function buildLog(DataSourceConnection $db): RuleReaccountLog
    {
        return new RuleReaccountLog($db);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dsDir = $this->getDataSourceDir();
        if ($this->dsConfig === null && !file_exists($dsDir . '/config/main.json')) {
            $output->writeln('<error>Není zdroj dat: chybí config/main.json v aktuálním adresáři.</error>');
            return Command::FAILURE;
        }
        $dsConfig = $this->dsConfig ?? new DataSourceConfig($dsDir);
        $db = $this->dsConnection ?? new DataSourceConnection($dsConfig);
        $config = is_file($dsDir . '/config/configuration/compiled.cs.json')
            ? ConfigRuntime::load($dsDir, 'cs')
            : null;

        $dryRun = (bool) $input->getOption('dry-run');
        $ruleId = null;
        try {
            [$filter, $ruleId] = $this->filter($input, $db);
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        ErrorLogger::setLogPath($this->getLogPath());
        ErrorLogger::setDsId($dsConfig->getId());
        ErrorLogger::setRequestContext('cli: accounting-reaccount');

        $log = $ruleId !== null && !$dryRun ? $this->buildLog($db) : null;
        $log?->start($ruleId);
        try {
            $result = $this->buildRun($dsConfig, $db, $config)->run($filter, $dryRun);
        } catch (ReaccountBusy) {
            $log?->finish($ruleId, ['error' => RuleReaccountLog::ERROR_BUSY]);
            $output->writeln('<error>Přeúčtování už běží — zkus to po jeho skončení.</error>');
            return Command::FAILURE;
        } catch (\Throwable $e) {
            $log?->finish($ruleId, ['error' => RuleReaccountLog::ERROR_FAILED]);
            ErrorLogger::logException($e, 'accounting-reaccount failed');
            $output->writeln('<error>Přeúčtování selhalo: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $log?->finish($ruleId, $result->counts());

        $this->report($output, $result);
        return $result->failed() > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * @return array{0: ReaccountFilter, 1: int|null}
     * @throws \InvalidArgumentException chyba vstupu
     */
    private function filter(InputInterface $input, DataSourceConnection $db): array
    {
        $from = self::option($input, 'from');
        $to = self::option($input, 'to');
        $synthetic = self::option($input, 'synthetic');
        $rule = self::option($input, 'rule');
        $docTypes = array_values(array_filter(
            array_map(static fn(mixed $v): string => trim((string) $v), (array) $input->getOption('doc-type')),
            static fn(string $v): bool => $v !== '',
        ));
        $series = [];
        foreach ((array) $input->getOption('series') as $value) {
            $value = trim((string) $value);
            if (!ctype_digit($value) || (int) $value <= 0) {
                throw new \InvalidArgumentException('--series: id číselné řady je kladné číslo');
            }
            $series[] = (int) $value;
        }

        if ($rule === null) {
            return [new ReaccountFilter($from, $to, $synthetic, null, $docTypes, $series), null];
        }
        if ($synthetic !== null) {
            throw new \InvalidArgumentException('--rule a --synthetic spolu nejdou — pravidlo určuje syntetiku samo.');
        }
        if (!ctype_digit($rule) || (int) $rule <= 0) {
            throw new \InvalidArgumentException('--rule: id pravidla je kladné číslo');
        }
        $row = $db->fetchRow('SELECT * FROM %n WHERE `id` = %i', AccountingRuleDocument::TABLE, (int) $rule);
        if ($row === null) {
            throw new \InvalidArgumentException("Pravidlo #{$rule} nenalezeno.");
        }
        return [ReaccountFilter::fromRule($row, $from, $to, $docTypes, $series), (int) $rule];
    }

    private static function option(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);
        $value = is_scalar($value) ? trim((string) $value) : '';
        return $value === '' ? null : $value;
    }

    private function report(OutputInterface $output, ReaccountResult $result): void
    {
        $output->writeln(sprintf('Kandidátů: %d', $result->candidates));
        if ($result->dryRun) {
            $output->writeln(sprintf('Zamčených (přeskočí se): %d', $result->skippedLocked()));
            $output->writeln('--dry-run: nic se nezměnilo.');
        } else {
            $output->writeln(sprintf('Přeúčtováno: %d', $result->reaccounted()));
            $output->writeln(sprintf('  z toho s chybou zaúčtování: %d', $result->accountingErrors()));
            $output->writeln(sprintf('Přeskočeno zamčených: %d', $result->skippedLocked()));
            $output->writeln(sprintf('Selhalo: %d', $result->failed()));
        }
        if (!$output->isVerbose()) {
            return;
        }
        foreach ([
            'K přeúčtování' => $result->plannedDocs,
            'Přeúčtované' => $result->reaccountedDocs,
            'S chybou zaúčtování' => $result->errorDocs,
            'Zamčené' => $result->lockedDocs,
            'Selhané' => $result->failedDocs,
        ] as $title => $docs) {
            if ($docs !== []) {
                $output->writeln($title . ': ' . implode(', ', $docs));
            }
        }
    }
}
