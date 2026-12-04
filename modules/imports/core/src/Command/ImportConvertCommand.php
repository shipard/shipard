<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Cli\TailOutput;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Server\FileOwnership;
use Shipard\Module\Imports\Core\Areas\AreaConvertResult;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\PlanArea;
use Shipard\Module\Imports\Core\Areas\Records\RecordRunOptions;
use Shipard\Module\Imports\Core\Areas\Records\RecordRunResult;
use Shipard\Module\Imports\Core\Connector\RecordFilter;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobLog;
use Shipard\Module\Imports\Core\Jobs\JobRun;
use Shipard\Module\Imports\Core\Jobs\JobRunRefused;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\SourceState;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds import-convert <kód> [--area=<id>] [--dry-run] [--json]` — akce
 * **Převést** z konzole (#185 D68, D72, task U5): srovná cílové tabulky
 * oblastí s rozhodnutími položek map. Bez `--area` převede všechny oblasti
 * ve způsobu „ze zdroje“ v odemčených krocích (Převést vše), s `--area`
 * jednu. `--dry-run` jen vypíše plán převodu a nic nezapíše.
 *
 * **Oblast záznamů** (D113, task import-records U7) se převádí jen
 * s `--area=<id>` a po záznamech: `--dry-run` je **Zkontrolovat** (pokyn
 * projde aplikátorem bez zápisu do cíle, výsledky kontroly se uloží),
 * `--group`, `--from`, `--to`, `--key` a `--limit` běh zužují. Běh je
 * **úloha v evidenci** ({@see JobRun}): akce Převést a Zkontrolovat ji
 * založí a příkaz ji převezme (`--job=<id>`), běh z konzole si založí
 * vlastní s původem `cli`. Úloha drží zámek zdroje převodu.
 *
 * Exit 0 = hotovo bez nálezů, 1 = nález, vrácená nebo odmítnutá oblast.
 */
class ImportConvertCommand extends RawCommand
{
    /** Volby, které zužují jen běh nad oblastí záznamů. */
    private const array RECORD_OPTIONS = ['job', 'group', 'from', 'to', 'key', 'limit'];

    protected function configure(): void
    {
        $this->setName('import-convert')
             ->setDescription('Convert the areas of an import source: bring the target tables in line with the decisions of the map entries; an area of records (documents) is converted record by record with --area, --dry-run checks it without writing')
             ->addArgument('code', InputArgument::REQUIRED, 'Import source code (<kind>-<id>)')
             ->addOption('area', null, InputOption::VALUE_REQUIRED, 'Convert only this area of the conversion plan')
             ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would be written; for an area of records check the records without writing the target')
             ->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON')
             ->addOption('job', null, InputOption::VALUE_REQUIRED, 'Area of records: take over the job record created by the application (id of a running job)')
             ->addOption('group', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Area of records: only records of this group (repeatable)')
             ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Area of records: only records dated from YYYY-MM-DD')
             ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Area of records: only records dated to YYYY-MM-DD')
             ->addOption('key', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Area of records: only the record with this key in the source (repeatable)')
             ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Area of records: at most this many records');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->dataSource($output);
        if ($config === null) {
            return Command::FAILURE;
        }
        $code = $this->sourceCode((string) $input->getArgument('code'), $output);
        if ($code === null) {
            return Command::FAILURE;
        }
        $this->configureLogging($config, 'import-convert');

        $db = $this->connection($config);
        $source = $this->registry($config)->findSource($code);
        if ($source === null) {
            return $this->fail($output, "Import source {$code} is not registered in this data source");
        }
        if ((string) $source['state'] !== SourceState::Open->value) {
            return $this->fail($output, "Import source {$code} is locked — its conversion is closed");
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $areaId = $input->getOption('area');
        $areaId = is_string($areaId) && $areaId !== '' ? $areaId : null;
        $runtime = $this->runtime($config);
        $plan = ConversionPlan::forDataSource($runtime, $config);

        $recordsArea = $areaId === null ? null : $plan->area($areaId);
        if ($recordsArea?->isRecords() === true) {
            return $this->convertRecords($input, new TailOutput($output), $config, $runtime, $code, $source, $recordsArea, $dryRun);
        }
        foreach (self::RECORD_OPTIONS as $option) {
            $value = $input->getOption($option);
            if ($value !== null && $value !== []) {
                return $this->fail($output, "--{$option} belongs to an area of records — name one with --area.");
            }
        }
        if (JobLog::forDataSource($db, $config)->runningOf((int) $source['id']) !== null) {
            return $this->fail($output, "A job of the import source {$code} is running — wait until it ends");
        }

        try {
            $converter = $this->createConverter($config, $db);
            $results = $areaId !== null
                ? [$converter->convert($source, $areaId, $dryRun)]
                : $converter->convertAll($source, $dryRun);
        } catch (AreaRuleException $e) {
            return $this->fail($output, AreaRuleTexts::of($runtime, $e->rule, (string) ($e->params['area'] ?? $areaId)));
        } catch (\LogicException $e) {
            return $this->fail($output, $e->getMessage());
        }

        $clean = true;
        foreach ($results as $result) {
            $clean = $clean && $result->isClean() && ($result->dryRun || $result->written);
        }
        // Oblasti záznamů se s ostatními nepřevádějí — běh bez --area je jen jmenuje.
        $records = $areaId !== null ? [] : array_values(array_filter(
            $plan->areas(),
            static fn (PlanArea $area): bool => $area->isRecords(),
        ));

        if ((bool) $input->getOption('json')) {
            $output->writeln((string) json_encode(
                [
                    'source' => $code->code(),
                    'dryRun' => $dryRun,
                    'areas' => array_map(static fn (AreaConvertResult $result): array => $result->toArray(), $results),
                    'recordAreas' => array_map(static fn (PlanArea $area): string => $area->id, $records),
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE,
            ));
            return $clean ? Command::SUCCESS : Command::FAILURE;
        }

        $output->writeln(sprintf('<info>%s</info>%s', $code->code(), $dryRun ? '  (dry run — nothing is written)' : ''));
        if ($results === []) {
            $output->writeln('  No area can be converted now.');
        }
        $this->writeConvertResults($output, $runtime, $results);
        foreach ($records as $area) {
            $output->writeln(sprintf(
                '  %s is converted record by record on its own: shpd-ds import-convert %s --area=%s (--dry-run checks it).',
                $area->name,
                $code->code(),
                $area->id,
            ));
        }
        return $clean ? Command::SUCCESS : Command::FAILURE;
    }

    /** Evidence úloh převodu (přepsatelné v testech). */
    protected function jobLog(DataSourceConfig $config): JobLog
    {
        return JobLog::forDataSource($this->connection($config), $config);
    }

    /**
     * Převod záznamů oblasti jako úloha v evidenci: Převést, s `--dry-run`
     * Zkontrolovat.
     *
     * @param array<string, mixed> $source řádek zdroje převodu
     */
    private function convertRecords(
        InputInterface $input,
        TailOutput $output,
        DataSourceConfig $config,
        ?ConfigRuntime $runtime,
        SourceCode $code,
        array $source,
        PlanArea $area,
        bool $check,
    ): int {
        $jobId = null;
        $jobOption = $input->getOption('job');
        if ($jobOption !== null) {
            if (!is_string($jobOption) || preg_match('/^[1-9]\d{0,9}\z/', $jobOption) !== 1) {
                return $this->fail($output, '--job expects the id of a running job (a positive number).');
            }
            $jobId = (int) $jobOption;
        }
        try {
            $filter = self::filter($input);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($output, $e->getMessage());
        }
        if ($jobId !== null && !$filter->isAll()) {
            return $this->fail($output, '--job cannot be combined with --group, --from, --to, --key or --limit — a job of the application is always a full run.');
        }
        $json = (bool) $input->getOption('json');

        try {
            $run = $this->beginRecordsJob($config, $code, (int) $source['id'], $area->id, $check, $jobId);
        } catch (JobRunRefused $e) {
            ErrorLogger::warn('record conversion refused', ['source' => $code->code(), 'area' => $area->id, 'job' => $jobId, 'reason' => $e->getMessage()]);
            return $this->fail($output, OutputFormatter::escape($e->getMessage()));
        }

        try {
            $run?->phase($check ? Job::PHASE_RECORDS_CHECK : Job::PHASE_RECORDS);
            $result = $this->createRecordConverter($config, $this->connection($config))->run(
                $source,
                $area->id,
                new RecordRunOptions($check, $filter),
                static function (int $done, ?int $total) use ($run, $output, $json): void {
                    $run?->count($done, $total);
                    if (!$json) {
                        $output->writeln('[' . date('H:i:s') . '] ' . $done . ($total === null ? '' : ' / ' . $total));
                    }
                },
            );
        } catch (\Throwable $e) {
            $run?->failed('Unexpected error: ' . $e->getMessage(), $output->tail());
            throw $e;
        }

        if ($result->refused !== null) {
            $message = AreaRuleTexts::of($runtime, $result->refused, $area->name);
            $run?->failed($message, null);
            return $this->fail($output, OutputFormatter::escape($message));
        }
        $summary = $result->summary();
        $run?->done(message: $summary);
        ErrorLogger::info('record conversion finished', [
            'source' => $code->code(), 'area' => $area->id, 'check' => $check, 'job' => $run?->job()->id,
            'processed' => $result->processed, 'created' => $result->created, 'withFindings' => $result->withFindings,
            'seconds' => round($result->seconds, 2),
        ]);

        if ($json) {
            $output->writeln((string) json_encode(
                ['source' => $code->code(), 'dryRun' => $check, 'records' => $result->toArray()],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE,
            ));
        } else {
            $output->writeln(sprintf(
                '<info>%s</info> — %s%s',
                $code->code(),
                OutputFormatter::escape($area->name),
                $check ? '  (check — the target is not written)' : '',
            ));
            $this->writeRecordResult($output, $result);
        }
        return $result->isClean() ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Řádek evidence pro běh nad oblastí záznamů: `--job` převezme úlohu
     * z aplikace, jinak si běh založí vlastní. Bez tabulky evidence běží
     * konzole bez záznamu — převzetí úlohy z aplikace ale selže.
     *
     * @throws JobRunRefused
     */
    private function beginRecordsJob(DataSourceConfig $config, SourceCode $code, int $sourceId, string $areaId, bool $check, ?int $jobId): ?JobRun
    {
        $log = $this->jobLog($config);
        if (!$log->available()) {
            if ($jobId !== null) {
                throw new JobRunRefused("Cannot take over job {$jobId}: the job history is unavailable (table " . JobLog::TABLE . ' is missing or the database cannot be reached).');
            }
            return null;
        }
        return JobRun::begin(
            $log,
            Job::KIND_RECORDS,
            $sourceId,
            $code,
            $check ? Job::MODE_CHECK : Job::MODE_CONVERT,
            $jobId,
            $this->paths($config),
            FileOwnership::dataSourceReference($config->getDataSourceDir()),
            $this->fileOwnership(),
            $areaId,
        );
    }

    /** @throws \InvalidArgumentException volba nemá platný tvar */
    private static function filter(InputInterface $input): RecordFilter
    {
        $list = static fn (string $option): array => array_values(array_filter(
            array_map(static fn (mixed $value): string => trim((string) $value), (array) $input->getOption($option)),
            static fn (string $value): bool => $value !== '',
        ));
        $date = static function (string $option) use ($input): ?string {
            $value = $input->getOption($option);
            return is_string($value) && $value !== '' ? $value : null;
        };
        $limit = $input->getOption('limit');
        if ($limit !== null && (!is_string($limit) || preg_match('/^[1-9]\d{0,8}\z/', $limit) !== 1)) {
            throw new \InvalidArgumentException('--limit expects a positive number.');
        }
        try {
            return new RecordFilter($list('key'), $list('group'), $date('from'), $date('to'), $limit === null ? null : (int) $limit);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException('--from and --to expect dates YYYY-MM-DD, --from not after --to (' . $e->getMessage() . ').');
        }
    }

    /** Výsledek běhu nad oblastí záznamů: věta, počty po stavu a skupině a první nálezy. */
    private function writeRecordResult(OutputInterface $output, RecordRunResult $result): void
    {
        $output->writeln('  ' . $result->summary());
        foreach ($result->counts as $state => $groups) {
            $parts = [];
            foreach ($groups as $group => $count) {
                $parts[] = $group . ' ' . $count;
            }
            $output->writeln(sprintf('    %-11s %s', $state, implode(', ', $parts)), OutputInterface::OUTPUT_RAW);
        }
        foreach ($result->examples as $example) {
            $output->writeln(
                sprintf('    %s %s (%s): %s %s', $example['state'], $example['label'], $example['key'], $example['code'], $example['message']),
                OutputInterface::OUTPUT_RAW,
            );
        }
        if ($result->withFindings > count($result->examples)) {
            $output->writeln(sprintf('    … and %d more with findings — see the records of the conversion in the application.', $result->withFindings - count($result->examples)));
        }
    }
}
