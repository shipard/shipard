<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Command;

use Shipard\Cli\TailOutput;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\DataSource\DataSourceReset;
use Shipard\Core\DataSource\ResetPlan;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Imports\Core\Areas\ConversionDiscard;
use Shipard\Module\Imports\Core\Areas\ConversionPlan;
use Shipard\Module\Imports\Core\Areas\DiscardPlan;
use Shipard\Module\Imports\Core\Areas\DiscardResult;
use Shipard\Module\Imports\Core\Jobs\Job;
use Shipard\Module\Imports\Core\Jobs\JobRun;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `shpd-ds import-start-over <kód> [--job=<id>] [--yes]` — **Začít od
 * začátku** (#196 D146–D148): vrátí zdroj převodu do stavu hned po načtení
 * snímku.
 *
 * 1. zahození rozhodnutí převodu ({@see ConversionDiscard}) — mapy zdroje
 *    s položkami a návrhy (i AI), způsoby a Hotovo oblastí, první převáděný
 *    rok a parametry Nastavení z plánu; jedna transakce,
 * 2. reset zdroje dat ({@see DataSourceReset}) — zůstane, co moduly drží
 *    v `keepOnReset`: uživatelé, ostatní nastavení, AI a evidence převodu
 *    se snímky, párováním a historií úloh,
 * 3. `ds-upgrade` ve stejném procesu — v režimu převodu jen schéma
 *    a systémové věci.
 *
 * Pořadí fází `discard` → `reset` → `upgrade`: zahození je transakce nad
 * evidencí převodu a Nastavením — selže-li reset nebo upgrade po něm,
 * opakované Začít od začátku doběhne bez ztráty. Mapy, převod oblastí ani
 * záznamy úloha nemá — převod pak začíná Úvodním nastavením.
 *
 * Kontroly, potvrzení, úloha v evidenci a fáze `reset` + `upgrade` pod
 * zámkem upgradu jsou společné s přestavbou ({@see ConversionResetCommand});
 * zahození běží v háčku před mazáním, už pod zámkem — když selže, nic se
 * nesmazalo.
 */
class ImportStartOverCommand extends ConversionResetCommand
{
    /** Plán zahození pro výpis — spočítaný před dotazem. */
    private ?DiscardPlan $discardPlan = null;

    /** Co fáze `discard` zahodila — do souhrnu úlohy. */
    private ?DiscardResult $discarded = null;

    protected function configure(): void
    {
        $this->configureResetCommand(
            'import-start-over',
            'Start the data conversion from the beginning: discard the decisions of the conversion (maps with their entries and proposals, the modes and the Done marks of the areas, the first converted year and the parameters of the conversion plan), reset the data source (users, other settings, AI and the conversion records with snapshots, pairing and jobs stay) and run ds-upgrade — only in the conversion mode (ds-mode); --job takes over the job created by the application, --yes skips the confirmation',
        );
    }

    protected function kind(): string
    {
        return Job::KIND_START_OVER;
    }

    protected function actionName(): string
    {
        return 'Start from the beginning';
    }

    /** Plán zahození dřív, než se příkaz zeptá — bez něj nemá co vypsat. */
    protected function prepare(DataSourceConfig $config, SourceCode $code, int $sourceId, OutputInterface $output): ?int
    {
        try {
            $this->discardPlan = $this->createDiscard($config)->plan($sourceId);
        } catch (\Throwable $e) {
            return $this->fail($output, 'Cannot plan the discard of the decisions: ' . OutputFormatter::escape($e->getMessage()));
        }
        return null;
    }

    protected function reportPlan(DataSourceConfig $config, SourceCode $code, ResetPlan $plan, InputInterface $input, OutputInterface $output): void
    {
        $discard = $this->discardPlan ?? throw new \LogicException('the discard plan is prepared before the report');
        $output->writeln("Start the conversion of import source {$code} from the beginning:");
        $output->writeln(sprintf(
            '  discards the decisions of the conversion: %d map(s) with %d entries (%d approved, %d AI proposals), the modes of %d area(s) and %d Done mark(s), %s, %s, %d setting(s) of the conversion plan',
            $discard->maps,
            $discard->entries,
            $discard->approved,
            $discard->aiProposals,
            $discard->decidedAreas,
            $discard->lockedAreas,
            $discard->scope === null ? 'no scope of the conversion is chosen' : 'the scope of the conversion (' . ($discard->scope === [] ? 'no choice' : implode(', ', $discard->scope)) . ')',
            $discard->firstYear === null ? 'no first converted year is chosen' : "the first converted year ({$discard->firstYear})",
            count($discard->settings),
        ));
        self::writeResetPlan($plan, 'users, other settings, AI and the conversion records (snapshots, pairing, jobs)', $output);
        $output->writeln('  then runs ds-upgrade (schema only in the conversion mode)');
        $output->writeln('  the conversion then starts with the initial setup');
    }

    protected function confirmQuestion(ResetPlan $plan): string
    {
        return 'Discard the decisions of the conversion, drop ' . count($plan->drop) . ' table(s) and start from the beginning?';
    }

    // ── Švy pro testy ──────────────────────────────────────────────────────

    /** Zahození rozhodnutí nad plánem převodu, jak ho vidí zdroj dat. */
    protected function createDiscard(DataSourceConfig $config): ConversionDiscard
    {
        return new ConversionDiscard(
            $this->connection($config),
            ConversionPlan::forDataSource($this->runtime($config), $config),
        );
    }

    // ── Běh ────────────────────────────────────────────────────────────────

    /**
     * Fáze `discard` — pod zámkem upgradu, před mazáním dat. Plán se čte
     * znovu: zahodí se, co je v evidenci teď, ne co viděl výpis.
     */
    protected function beforeReset(JobRun $run, DataSourceConfig $config, SourceCode $code, int $sourceId, TailOutput $output): ?int
    {
        $run->phase(Job::PHASE_DISCARD);
        $output->writeln('Discarding the decisions of the conversion...');
        try {
            $discard = $this->createDiscard($config);
            $this->discarded = $discard->execute($sourceId, $discard->plan($sourceId));
        } catch (\Throwable $e) {
            ErrorLogger::error($this->logEvent('failed'), ['source' => $code->code(), 'step' => Job::PHASE_DISCARD, 'reason' => $e->getMessage()]);
            return $this->failJob($run, $output, 'Discarding the decisions failed: ' . $e->getMessage() . ' Nothing was deleted — the decisions and the data stay.');
        }
        $output->writeln('  ' . OutputFormatter::escape($this->discarded->summary()));
        return null;
    }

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
        $discarded = $this->discarded ?? throw new \LogicException('the discard phase runs before the reset');
        $summary = $discarded->summary() . ' Dropped ' . count($plan->drop) . ' table(s).';
        $run->done(message: $summary);
        $output->writeln('<info>Start from the beginning complete.</info> ' . OutputFormatter::escape($summary));
        return Command::SUCCESS;
    }
}
