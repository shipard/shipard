<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Cli\TailOutput;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\DataSource\ResetPlan;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Imports\Core\Areas\AreaConverter;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\AreaDiffGroup;
use Shipard\Module\Imports\Core\Areas\AreaMode;
use Shipard\Module\Imports\Core\Areas\Records\RecordRunOptions;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobRun;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\TargetTables;
use Shipard\Module\Imports\Core\Raw\RawSnapshotUnavailable;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds import-rebuild <kód> [--job=<id>] [--yes]` — **Přestavět
 * z rozhodnutí** (#185 D72, #196 D146): vrátí cílový zdroj dat
 * převodu do čistého stavu a nechá, co převod potřebuje k novému začátku.
 *
 * 1. reset zdroje dat ({@see DataSourceReset}) — zůstane, co moduly drží
 *    v `keepOnReset`: uživatelé, nastavení, AI a evidence převodu se
 *    snímky, mapami a rozhodnutími,
 * 2. `ds-upgrade` ve stejném procesu — v režimu převodu jen schéma
 *    a systémové věci,
 * 3. obnova map zdroje jako po novém snímku (D62),
 * 4. **Převést vše** — z rozhodnutí map a zamčených oblastí se znovu založí,
 *    co převod spravuje ({@see AreaConverter::convertAll()}), a po nich
 *    v témže procesu záznamy oblastí záznamů (doklady, fáze `records`);
 *    `--no-convert` obojí vynechá.
 *
 * Kontroly, potvrzení, úloha v evidenci a fáze `reset` + `upgrade` pod
 * zámkem upgradu jsou společné se Začít od začátku
 * ({@see ConversionResetCommand}). Evidence úloh reset přežije
 * (`keepOnReset`), takže se do ní zapisuje po celý běh.
 *
 * Selhání při mazání nebo při upgradu nechá zdroj dat neúplný: úloha končí
 * `failed` a hláška říká, co dál. Nepovedená obnova map úlohu neshodí —
 * mapy zůstanou označené jako neaktuální, oblasti se nepřevádějí a „Další
 * krok“ nabídne obnovu map. Ani nález nebo vrácená oblast při převodu
 * úlohu neshodí: skončí `done` s varováním a souhrn nese počty po
 * oblastech; kde převod vázne, ukáže „Další krok“.
 */
class ImportRebuildCommand extends ConversionResetCommand
{
    /** Konvertor oblastí tohoto běhu — fáze záznamů z něj čte stav plánu po převodu oblastí. */
    private ?AreaConverter $areaConverter = null;

    protected function configure(): void
    {
        $this->configureResetCommand(
            'import-rebuild',
            'Rebuild the data conversion from the decisions: reset the data source (users, settings, AI and the conversion records with snapshots, maps and decisions stay), run ds-upgrade, refresh the maps of the import source and convert its areas from the decisions — only in the conversion mode (ds-conversion); --job takes over the job created by the application, --no-convert leaves the areas unconverted, --yes skips the confirmation',
        );
        $this->addOption('no-convert', null, InputOption::VALUE_NONE, 'Do not convert the areas after the maps are refreshed');
    }

    protected function kind(): string
    {
        return Job::KIND_REBUILD;
    }

    protected function actionName(): string
    {
        return 'Rebuild from decisions';
    }

    protected function reportPlan(DataSourceConfig $config, SourceCode $code, ResetPlan $plan, InputInterface $input, OutputInterface $output): void
    {
        $output->writeln("Rebuild from decisions of import source {$code}:");
        self::writeResetPlan($plan, 'users, settings, AI and the conversion records (snapshots, maps with decisions, jobs)', $output);
        $output->writeln('  then runs ds-upgrade (schema only in the conversion mode) and refreshes the maps');
        $output->writeln(!$input->getOption('no-convert')
            ? '  and converts the areas filled from the source again from the decisions of their maps'
            : '  the areas are left unconverted (--no-convert)');
    }

    protected function confirmQuestion(ResetPlan $plan): string
    {
        return 'Drop ' . count($plan->drop) . ' table(s) and rebuild the conversion from the decisions?';
    }

    // ── Švy pro testy ──────────────────────────────────────────────────────

    /**
     * Obnova map — až po upgradu: konektory se čtou z konfigurace, kterou
     * upgrade právě zkompiloval.
     */
    protected function createMapRefresher(DataSourceConfig $config): MapRefresher
    {
        $db = $this->connection($config);
        return new MapRefresher(
            $db,
            $config,
            $this->connectors($config),
            TargetTables::forDataSource($db, $config),
            // Plán ze zkompilované konfigurace — nese i kroky modulů (D125).
            ConversionPlan::forDataSource($this->runtime($config), $config),
        );
    }

    // ── Běh ────────────────────────────────────────────────────────────────

    protected function runJob(
        DataSourceConfig $config,
        SourceCode $code,
        int $sourceId,
        DataSourceReset $reset,
        ResetPlan $plan,
        JobRun $run,
        InputInterface $input,
        TailOutput $output,
    ): int {
        $exit = $this->resetAndUpgrade($run, $config, $code, $sourceId, $reset, $plan, $output);
        if ($exit !== null) {
            return $exit;
        }
        $convert = !$input->getOption('no-convert');

        $run->phase(Job::PHASE_MAPS);
        [$refreshed, $maps] = $this->refreshMaps($config, $code, $output);

        $summary = 'Dropped ' . count($plan->drop) . ' table(s). ' . $maps;
        if ($convert && $refreshed) {
            $run->phase(Job::PHASE_CONVERT);
            $summary .= ' ' . $this->convertAreas($config, $code, $output);
            foreach ($this->convertRecords($config, $code, $run, $output) as $sentence) {
                $summary .= ' ' . $sentence;
            }
        } elseif ($convert) {
            // Bez aktuálních map by převod každou oblast odmítl.
            $summary .= ' The areas were not converted: the maps are not refreshed.';
        }
        $run->done(message: $summary);
        $output->writeln('<info>Rebuild complete.</info> ' . OutputFormatter::escape($summary));
        return Command::SUCCESS;
    }

    /**
     * Obnova map jako po novém snímku (D62). Vrací, jestli se mapy
     * obnovily, a větu do souhrnu úlohy — zdroj bez snímku nebo konektoru
     * se přeskočí, chyba je jen varování.
     *
     * @return array{bool, string}
     */
    private function refreshMaps(DataSourceConfig $config, SourceCode $code, OutputInterface $output): array
    {
        $output->writeln("Refreshing the maps of source {$code}...");
        try {
            // Po resetu ještě nejsou výchozí data ani systémové účty: schválená
            // „stejný kód“ bez cíle se tu nevracejí (#195 D153) — co po fázi
            // `convert` zbude bez cíle, ukáže nález plánu oblasti (D151).
            $result = $this->createMapRefresher($config)->refresh($code, null, revertStaleSameCode: false);
        } catch (RawSnapshotUnavailable) {
            return [false, 'The maps were not refreshed: the source has no active snapshot.'];
        } catch (ConnectorMissing) {
            return [false, "The maps were not refreshed: source kind '{$code->kind}' has no connector in this data source."];
        } catch (\Throwable $e) {
            ErrorLogger::error('import rebuild failed', ['source' => $code->code(), 'step' => Job::PHASE_MAPS, 'reason' => $e->getMessage()]);
            $output->writeln('<comment>Warning: the maps could not be refreshed: ' . OutputFormatter::escape($e->getMessage()) . '</comment>');
            return [false, "Warning: the maps could not be refreshed: {$e->getMessage()} Run the action Refresh maps (shpd-ds import-maps-refresh {$code})."];
        }

        return [true, implode(' ', [
            sprintf(
                'Maps refreshed: %d map(s), %d new, %d updated and %d vanished entries.',
                count($result->maps),
                $result->created(),
                $result->updated(),
                $result->vanished(),
            ),
            // Mapy pro oblast mimo plán zdroje dat (D125); vrácená „stejný kód“ (D153) tu nejsou — pro úplnost.
            ...$result->skippedLines(null),
            ...$result->revertedLines(null),
        ])];
    }

    /**
     * Fáze `convert` (D72): Převést vše — krok za krokem z rozhodnutí map,
     * zamčené oblasti včetně. Vrací větu do souhrnu úlohy s počty po
     * oblastech; nález, vrácená oblast ani chyba převodu úlohu neshodí —
     * věta pak začíná varováním.
     */
    private function convertAreas(DataSourceConfig $config, SourceCode $code, OutputInterface $output): string
    {
        $output->writeln("Converting the areas of source {$code}...");
        try {
            // Řádek zdroje se čte znovu — evidence převodu reset přežila.
            $source = $this->registry($config)->findSource($code)
                ?? throw new \RuntimeException("import source {$code} is no longer registered");
            $results = ($this->areaConverter = $this->createConverter($config, $this->connection($config)))->convertAll($source);
        } catch (\Throwable $e) {
            ErrorLogger::error('import rebuild failed', ['source' => $code->code(), 'step' => Job::PHASE_CONVERT, 'reason' => $e->getMessage()]);
            $output->writeln('<comment>Warning: the areas could not be converted: ' . OutputFormatter::escape($e->getMessage()) . '</comment>');
            return "Warning: the areas could not be converted: {$e->getMessage()} Run the action Convert all (shpd-ds import-convert {$code}).";
        }
        if ($results === []) {
            $output->writeln('  No area can be converted now.');
            return 'Converted: no area is filled from the source in an open step.';
        }
        try {
            $runtime = $this->runtime($config);
        } catch (\RuntimeException) {
            // Texty výpisu nesmí shodit úlohu, která už převedla — bez konfigurace anglicky.
            $runtime = null;
        }
        $this->writeConvertResults($output, $runtime, $results);

        $clean = true;
        $areas = [];
        foreach ($results as $result) {
            $clean = $clean && $result->isClean() && $result->written;
            if ($result->area->isSettings()) {
                // Oblast bez tabulky: parametry se nastavují, nezakládají.
                $areas[] = sprintf(
                    $result->written ? '%s: set %d, unchanged %d, findings %d' : '%s: nothing written (set %d, unchanged %d), findings %d',
                    $result->area->id,
                    $result->count(AreaDiffGroup::Create),
                    $result->count(AreaDiffGroup::Unchanged),
                    count($result->findings),
                );
                continue;
            }
            $areas[] = sprintf(
                $result->written
                    ? '%s: created %d, updated %d, archived %d, restored %d, findings %d'
                    : '%s: nothing written (create %d, update %d, archive %d, restore %d), findings %d',
                $result->area->id,
                $result->count(AreaDiffGroup::Create),
                $result->count(AreaDiffGroup::Update),
                $result->count(AreaDiffGroup::Archive),
                $result->count(AreaDiffGroup::Restore),
                count($result->findings),
            );
        }
        return $clean
            ? 'Converted — ' . implode('; ', $areas) . '.'
            : 'Warning: the conversion has findings — ' . implode('; ', $areas) . ". Open the areas of the conversion, or run shpd-ds import-convert {$code} --dry-run.";
    }

    /**
     * Fáze `records` (D113, task import-records U7): po tabulkových
     * oblastech převede oblasti záznamů **v témže procesu** — doklady se
     * postaví z rozhodnutí jako ostatní oblasti. Vrací věty do souhrnu
     * úlohy; odmítnutý běh (krok zůstal zavřený nálezem dřívější oblasti),
     * nález ani chyba úlohu neshodí. Oblast, která se ze zdroje neplní, se
     * mlčky přeskočí.
     *
     * @return list<string>
     */
    private function convertRecords(DataSourceConfig $config, SourceCode $code, JobRun $run, OutputInterface $output): array
    {
        if ($this->areaConverter === null) {
            // Převod oblastí se ani nepostavil — varování o tom už v souhrnu je.
            return [];
        }
        $sentences = [];
        try {
            $source = $this->registry($config)->findSource($code)
                ?? throw new \RuntimeException("import source {$code} is no longer registered");
            // Stav plánu po převodu oblastí: jen oblasti záznamů plněné ze zdroje.
            $areas = [];
            foreach ($this->areaConverter->status($source)->steps as $step) {
                foreach ($step->areas as $area) {
                    if ($area->area->isRecords() && $area->mode === AreaMode::Source) {
                        $areas[] = $area->area;
                    }
                }
            }
            if ($areas === []) {
                return [];
            }
            $converter = $this->createRecordConverter($config, $this->connection($config));
        } catch (\Throwable $e) {
            ErrorLogger::error('import rebuild failed', ['source' => $code->code(), 'step' => Job::PHASE_RECORDS, 'reason' => $e->getMessage()]);
            $output->writeln('<comment>Warning: the records could not be converted: ' . OutputFormatter::escape($e->getMessage()) . '</comment>');
            return ["Warning: the records could not be converted: {$e->getMessage()}"];
        }
        foreach ($areas as $area) {
            $started = false;
            try {
                $result = $converter->run(
                    $source,
                    $area->id,
                    new RecordRunOptions(),
                    static function (int $done, ?int $total) use (&$started, $run, $area, $output): void {
                        // Fáze až s prvním hlášením — odmítnutý běh ji nezačne.
                        if (!$started) {
                            $started = true;
                            $run->phase(Job::PHASE_RECORDS);
                            $output->writeln("Converting the records of the area {$area->id}...");
                        }
                        $run->count($done, $total);
                    },
                );
            } catch (\Throwable $e) {
                ErrorLogger::error('import rebuild failed', ['source' => $code->code(), 'step' => Job::PHASE_RECORDS, 'area' => $area->id, 'reason' => $e->getMessage()]);
                $output->writeln('<comment>Warning: the records of the area ' . $area->id . ' could not be converted: ' . OutputFormatter::escape($e->getMessage()) . '</comment>');
                $sentences[] = "Warning: the records of the area {$area->id} could not be converted: {$e->getMessage()} Run shpd-ds import-convert {$code} --area={$area->id}.";
                continue;
            }
            $sentence = ucfirst($area->id) . ': ' . $result->summary();
            $output->writeln('  ' . OutputFormatter::escape($sentence));
            $sentences[] = $sentence;
        }
        return $sentences;
    }
}
