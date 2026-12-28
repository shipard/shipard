<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\AreaRuleException;
use Shipard\Module\Imports\Core\Areas\AreaRuleTexts;
use Shipard\Module\Imports\Core\Areas\AreaStore;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeChange;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeInput;
use Shipard\Module\Imports\Core\Areas\Scope\ScopePlan;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeRefused;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeResolver;
use Shipard\Module\Imports\Core\Areas\Scope\ScopeSetup;
use Shipard\Module\Imports\Core\Areas\Scope\SourceScope;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;
use Shipard\Module\Imports\Core\Raw\SourceState;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * `shpd-ds import-scope <kód> [--choices=…] [--accounts=…] [--item-kinds=…]
 * [--number-series=…] [--documents-from=…] [--usage-from=<rok|all>]
 * [--dry-run] [--json]` — rozsah převodu zdroje (#225 D8, task U10).
 *
 * Bez voleb vypíše dnešní rozsah: které oblasti do něj patří a proč,
 * a jejich způsoby. S volbami rozsah nastaví nebo změní přes
 * {@see ScopeSetup} — jedinou cestu zápisu rozsahu: uloží rozsah a období,
 * nastaví způsoby oblastí a obnoví mapy. `--dry-run` jen řekne, co by se
 * změnilo. V terminálu se před zápisem zeptá; bez terminálu zapíše rovnou.
 */
class ImportScopeCommand extends RawCommand
{
    /** Volba příkazu → oblast podkladu. */
    private const UNDERLAY_OPTIONS = [
        'accounts' => 'accounts',
        'item-kinds' => 'itemKinds',
        'number-series' => 'numberSeries',
    ];

    protected function configure(): void
    {
        $this->setName('import-scope')
             ->setDescription('Show the conversion scope of an import source, or set it: the chosen areas, where the underlays come from and the periods')
             ->addArgument('code', InputArgument::REQUIRED, 'Import source code (<kind>-<id>)')
             ->addOption('choices', null, InputOption::VALUE_REQUIRED, 'Chosen areas and their extras, comma separated (e.g. persons,items); an empty value chooses nothing')
             ->addOption('accounts', null, InputOption::VALUE_REQUIRED, 'Where the accounts come from: source | standard')
             ->addOption('item-kinds', null, InputOption::VALUE_REQUIRED, 'Where the item kinds come from: source | standard')
             ->addOption('number-series', null, InputOption::VALUE_REQUIRED, 'Where the number series come from: source | standard')
             ->addOption('documents-from', null, InputOption::VALUE_REQUIRED, 'First converted fiscal year of the documents (key of a year of the source)')
             ->addOption('usage-from', null, InputOption::VALUE_REQUIRED, 'Persons and items count as used from this year of the source, or "all" for the whole history')
             ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would change')
             ->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON');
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
        $this->configureLogging($config, 'import-scope');

        $db = $this->connection($config);
        $source = $this->registry($config)->findSource($code);
        if ($source === null) {
            return $this->fail($output, "Import source {$code} is not registered in this data source");
        }
        $json = (bool) $input->getOption('json');
        $plan = ConversionPlan::forDataSource($this->runtime($config), $config);

        try {
            $scopeInput = $this->scopeInput($input, $source);
        } catch (\InvalidArgumentException | \LogicException $e) {
            return $this->fail($output, $e->getMessage());
        }
        if ($scopeInput === null) {
            return $this->show($output, $db, $plan, $source, $json);
        }
        if ((string) $source['state'] !== SourceState::Open->value) {
            return $this->fail($output, "Import source {$code} is locked — its conversion is closed");
        }

        $dryRun = (bool) $input->getOption('dry-run');
        try {
            $setup = $this->createSetup($config, $db);
            $change = $setup->plan($source, $scopeInput);
            if (!$dryRun) {
                if (!$json && $input->isInteractive()) {
                    $this->writeChange($output, $plan, $change);
                    $question = new ConfirmationQuestion('Set the conversion scope and refresh the maps? [y/N] ', false);
                    if (!$this->getHelper('question')->ask($input, $output, $question)) {
                        $output->writeln('Aborted.');
                        return Command::SUCCESS;
                    }
                }
                $change = $setup->apply($source, $scopeInput, null);
            }
        } catch (ScopeRefused $e) {
            return $this->fail($output, $e->getMessage());
        } catch (AreaRuleException $e) {
            return $this->fail($output, AreaRuleTexts::ofException(null, $e));
        } catch (RawSnapshotUnavailable | ConnectorMissing | \LogicException $e) {
            // Obnova map: snímek nebo konektor mezitím zmizel, konektor porušuje pravidla definic.
            return $this->fail($output, $e->getMessage());
        }

        if ($json) {
            $output->writeln((string) json_encode(
                ['source' => (string) $code, 'dryRun' => $dryRun] + $change->toArray(),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE,
            ));
            return Command::SUCCESS;
        }
        if ($dryRun || !$input->isInteractive()) {
            $this->writeChange($output, $plan, $change);
        }
        if ($dryRun) {
            $output->writeln('Dry run — nothing was written.');
            return Command::SUCCESS;
        }
        $output->writeln(sprintf(
            '<info>The conversion scope is set.</info> Maps refreshed: %d.',
            count($change->refresh?->maps ?? []),
        ));
        foreach ([...($change->refresh?->skippedLines(null) ?? []), ...($change->refresh?->revertedLines(null) ?? [])] as $line) {
            $output->writeln('  ' . $line, OutputInterface::OUTPUT_RAW);
        }
        return Command::SUCCESS;
    }

    /** Produkční zapojení (přepsatelné v testech). */
    protected function createSetup(DataSourceConfig $config, DataSourceConnection $db): ScopeSetup
    {
        return ScopeSetup::forDataSource($db, $config, $this->runtime($config));
    }

    /**
     * Vstup služby z voleb příkazu; `null` = žádná volba, jen výpis. Bez
     * `--choices` se mění dosavadní rozsah zdroje.
     *
     * @param array<string, mixed> $source
     * @throws \InvalidArgumentException neplatná hodnota volby
     * @throws \LogicException změna bez `--choices` u zdroje, kterému rozsah nikdo nevybral
     */
    private function scopeInput(InputInterface $input, array $source): ?ScopeInput
    {
        $underlays = [];
        foreach (self::UNDERLAY_OPTIONS as $option => $areaId) {
            $value = $input->getOption($option);
            if ($value === null) {
                continue;
            }
            $mode = AreaMode::tryFrom((string) $value);
            if (!in_array($mode, [AreaMode::Source, AreaMode::Standard], true)) {
                throw new \InvalidArgumentException("--{$option} is 'source' or 'standard'.");
            }
            $underlays[$areaId] = $mode;
        }
        $choices = $input->getOption('choices');
        $documents = $input->getOption('documents-from');
        $usage = $input->getOption('usage-from');
        if ($choices === null && $underlays === [] && $documents === null && $usage === null) {
            return null;
        }
        $chosen = $choices === null
            ? (SourceScope::ofSource($source)->choices
                ?? throw new \LogicException('The import source has no conversion scope yet — name the chosen areas with --choices.'))
            : array_values(array_filter(array_map(trim(...), explode(',', (string) $choices)), static fn (string $id): bool => $id !== ''));

        return new ScopeInput(
            $chosen,
            $underlays,
            is_string($documents) && $documents !== '' ? $documents : null,
            is_string($usage) && $usage !== '' && $usage !== 'all' ? $usage : null,
            $usage === 'all',
        );
    }

    /**
     * Dnešní rozsah zdroje — nic nepočítá nad snímkem ani cílem.
     *
     * @param array<string, mixed> $source
     */
    private function show(OutputInterface $output, DataSourceConnection $db, ConversionPlan $plan, array $source, bool $json): int
    {
        $stored = SourceScope::ofSource($source);
        $modes = AreaStore::modesOf((new AreaStore($db))->rows());
        $scope = null;
        if ($stored->isChosen()) {
            try {
                $scope = ScopeResolver::resolve($plan, $stored->choices ?? []);
            } catch (\InvalidArgumentException $e) {
                return $this->fail($output, 'The stored conversion scope does not match the conversion plan: ' . $e->getMessage());
            }
        }
        if ($json) {
            $areas = [];
            foreach ($plan->areas() as $area) {
                $inScope = $scope?->area($area->id);
                $areas[] = [
                    'area' => $area->id,
                    'inScope' => $inScope === null ? true : $inScope->inScope,
                    'reasons' => $inScope === null ? [] : $inScope->reasons,
                    'chosen' => $inScope?->chosen ?? false,
                    'forced' => $inScope?->forced ?? false,
                    'always' => $inScope?->always ?? false,
                    'mode' => ($modes[$area->id] ?? AreaMode::Undecided)->value,
                ];
            }
            $output->writeln((string) json_encode(
                [
                    'source' => (string) $source['code'],
                    'chosen' => $stored->isChosen(),
                    'choices' => $scope?->choices,
                    'firstYear' => $source['first_fiscal_year'] ?? null,
                    'convertFrom' => $stored->convertFrom,
                    'usageFrom' => $stored->usageStart(),
                    'areas' => $areas,
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE,
            ));
            return Command::SUCCESS;
        }

        $output->writeln(sprintf('<info>%s</info>', (string) $source['code']));
        if ($scope === null) {
            $output->writeln('  Scope: not chosen yet — the whole conversion plan is converted');
        } else {
            $output->writeln('  Scope: ' . ($scope->choices === [] ? 'nothing chosen' : implode(', ', $scope->choices)));
        }
        $this->writePeriod($output, $stored->hasDocuments() ? ($source['first_fiscal_year'] ?? null) : null, $stored->convertFrom, $stored->usageStart(), $stored->hasDocuments());
        $this->writeAreas($output, $plan, $scope, $modes, []);
        return Command::SUCCESS;
    }

    private function writeChange(OutputInterface $output, ConversionPlan $plan, ScopeChange $change): void
    {
        $output->writeln('  Scope: ' . ($change->scope->choices === [] ? 'nothing chosen' : implode(', ', $change->scope->choices)));
        $this->writePeriod($output, $change->firstYear, $change->convertFrom, $change->usageFrom, $change->firstYear !== null);
        $this->writeAreas($output, $plan, $change->scope, $change->modes, $change->changed);

        $names = static fn (array $ids): string => implode(', ', array_map(static fn (string $id): string => $plan->area($id)?->name ?? $id, $ids));
        foreach ([
            'Added to the scope' => $change->added,
            'Left out of the scope' => $change->removed,
            'No longer marked as done' => $change->unlocked,
            'Answers not needed by the scope' => $change->ignored,
        ] as $label => $ids) {
            if ($ids !== []) {
                $output->writeln("  {$label}: " . $names($ids), OutputInterface::OUTPUT_RAW);
            }
        }
        if ($change->mismatched !== []) {
            $parts = [];
            foreach ($change->mismatched as $areaId => $count) {
                $parts[] = ($plan->area((string) $areaId)?->name ?? $areaId) . ' (' . $count . ')';
            }
            $output->writeln(
                '  Keep data converted in another mode — use Rebuild from decisions: ' . implode(', ', $parts),
                OutputInterface::OUTPUT_RAW,
            );
        }
        if ($change->changed === []) {
            $output->writeln('  No mode of an area changes.');
        }
    }

    private function writePeriod(OutputInterface $output, mixed $firstYear, ?string $convertFrom, ?string $usageFrom, bool $documents): void
    {
        $output->writeln('  Documents from: ' . match (true) {
            !$documents => '– (documents are not converted)',
            $convertFrom === null => 'not chosen yet',
            default => $convertFrom . ' (year ' . (string) $firstYear . ')',
        }, OutputInterface::OUTPUT_RAW);
        $output->writeln('  Persons and items used from: ' . ($usageFrom ?? 'the whole history'));
    }

    /**
     * @param array<string, AreaMode> $modes
     * @param array<string, array{0: AreaMode, 1: AreaMode}> $changed
     */
    private function writeAreas(OutputInterface $output, ConversionPlan $plan, ?ScopePlan $scope, array $modes, array $changed): void
    {
        foreach ($plan->steps() as $step) {
            $output->writeln('  ' . $step->name, OutputInterface::OUTPUT_RAW);
            foreach ($step->areas as $area) {
                $inScope = $scope?->area($area->id);
                $why = match (true) {
                    $inScope === null => '',
                    !$inScope->inScope => 'out of the scope',
                    $inScope->chosen && !$inScope->forced => 'chosen',
                    $inScope->always && $inScope->reasons === [] => 'always',
                    default => 'needed by ' . implode(', ', array_map(
                        static fn (string $id): string => $plan->area($id)?->name ?? $id,
                        array_values(array_diff($inScope->reasons, [$area->id])),
                    )),
                };
                $mode = ($modes[$area->id] ?? AreaMode::Undecided)->value;
                if (isset($changed[$area->id])) {
                    $mode = $changed[$area->id][0]->value . ' → ' . $mode;
                }
                $output->writeln(
                    sprintf('    %-28s %-22s %s', $area->id, $mode, $why),
                    OutputInterface::OUTPUT_RAW,
                );
            }
        }
    }
}
