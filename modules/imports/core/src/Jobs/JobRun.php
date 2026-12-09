<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Jobs;

use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Server\FileOwnership;
use Shipard\Core\Server\OsUser;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawSourceLock;
use Shipard\Module\Imports\Core\Raw\SourceCode;

/**
 * Jeden běh úlohy převodu v evidenci úloh (#185 D58, D72, D113, #196 D146)
 * — `raw-fetch`, `import-rebuild`, `import-start-over` i převod záznamů
 * `import-convert --area`: řádek úlohy převezme (`--job=<id>` z aplikace)
 * nebo si ho založí (konzole), po celý běh zapisuje fázi a průběh a na
 * konci výsledek.
 *
 * **Drží zámek zdroje od převzetí po zápis výsledku.** `RawFetcher` ho
 * uvnitř bere znovu (zámek je v procesu znovu vstupitelný) a uvolní dřív,
 * než příkaz výsledek zapíše — bez vnějšího držení by úloha na ten okamžik
 * vypadala jako přerušená ({@see Job::effectiveState()}). Zámek zároveň
 * brání tomu, aby se zdroj během úlohy načítal nebo mazal odjinud.
 *
 * Zápis fáze a průběhu běh neshodí: chyba databáze uprostřed půlhodinového
 * stahování se jen zaloguje.
 */
final class JobRun
{
    private bool $closed = false;

    private function __construct(
        private readonly JobLog $log,
        private readonly Job $job,
        private readonly RawSourceLock $lock,
    ) {
    }

    /**
     * @param string $kind druh úlohy ({@see Job::KINDS})
     * @param int $sourceId řádek zdroje převodu v evidenci
     * @param int|null $takeOverId úloha založená aplikací; `null` = založit vlastní s původem `cli`
     * @param string $ownerReference soubor, podle kterého dostane soubor zámku vlastníka
     * @param string|null $area oblast plánu převodu — jen úloha převodu záznamů
     * @throws JobRunRefused úlohu nejde převzít ani založit, nebo zdroj dělá jiný proces
     */
    public static function begin(
        JobLog $log,
        string $kind,
        int $sourceId,
        SourceCode $code,
        string $mode,
        ?int $takeOverId,
        RawPaths $paths,
        string $ownerReference,
        ?FileOwnership $ownership = null,
        ?string $area = null,
    ): self {
        try {
            $job = $takeOverId !== null
                ? $log->takeOver($takeOverId, $kind, $sourceId, $mode, $area)
                : $log->start($kind, $sourceId, $mode, Job::ORIGIN_CLI, osUser: OsUser::current(), taken: true, area: $area);
        } catch (JobConflict $e) {
            throw new JobRunRefused("Source {$code} already has a running job ({$e->running->id}) — try again when it finishes.");
        } catch (\RuntimeException $e) {
            throw new JobRunRefused($takeOverId !== null ? "Cannot take over job {$takeOverId}: {$e->getMessage()}." : $e->getMessage());
        }

        // Úloha existuje — cokoli se teď nepovede, uzavře ji.
        $busy = "Source {$code} is being loaded, fetched or dropped by another process — try again when it finishes.";
        try {
            $paths->ensure($code);
            $lock = new RawSourceLock($paths->lockFile($code), $ownerReference, $ownership);
            $acquired = $lock->tryAcquire();
        } catch (\RuntimeException $e) {
            $log->finish($job->id, Job::STATE_FAILED, message: $e->getMessage());
            throw new JobRunRefused($e->getMessage());
        }
        if (!$acquired) {
            $log->finish($job->id, Job::STATE_FAILED, message: $busy);
            throw new JobRunRefused($busy);
        }
        return new self($log, $job, $lock);
    }

    public function job(): Job
    {
        return $this->job;
    }

    public function phase(string $phase): void
    {
        $this->quietly(fn () => $this->log->phase($this->job->id, $phase), 'phase');
    }

    public function bytes(int $done, ?int $total): void
    {
        $this->quietly(fn () => $this->log->progress($this->job->id, $done, $total), 'progress');
    }

    /**
     * Průběh počtem záznamů (převod záznamů) — hotovo z celku; běh
     * s filtrem celek nezná. První hlášení (nula hotových) a poslední (vše
     * hotovo) se zapíšou vždy — celek je vidět od začátku fáze a ukončená
     * úloha nese konečný počet.
     */
    public function count(int $done, ?int $total): void
    {
        $edge = $done === 0 || ($total !== null && $done >= $total);
        $this->quietly(fn () => $this->log->progress($this->job->id, $done, $total, $edge), 'progress');
    }

    /**
     * Běh doběhl: aktivní snímek a stav jeho příloh (jen načtení snímku)
     * a zpráva — varování, u přestavby a Začít od začátku souhrn.
     */
    public function done(?int $snapshot = null, ?string $attState = null, ?string $message = null): void
    {
        $this->close(Job::STATE_DONE, $snapshot, $attState, $message, null);
    }

    /**
     * Běh selhal. Snímek a stav příloh nese jen selhání po přepnutí snímku
     * (nepovedené stažení příloh).
     */
    public function failed(?string $message, ?string $outputTail, ?int $snapshot = null, ?string $attState = null): void
    {
        $this->close(Job::STATE_FAILED, $snapshot, $attState, $message, $outputTail);
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    private function close(string $state, ?int $snapshot, ?string $attState, ?string $message, ?string $outputTail): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            $this->log->finish($this->job->id, $state, $snapshot, $attState, $message, $outputTail);
        } catch (\Throwable $e) {
            // Řádek zůstane `running` a po uvolnění zámku se ukáže jako přerušený.
            ErrorLogger::error('import job result could not be written', ['job' => $this->job->id, 'state' => $state, 'reason' => $e->getMessage()]);
        } finally {
            $this->lock->release();
        }
    }

    private function quietly(\Closure $write, string $what): void
    {
        if ($this->closed) {
            return;
        }
        try {
            $write();
        } catch (\Throwable $e) {
            ErrorLogger::warn('import job progress could not be written', ['job' => $this->job->id, 'what' => $what, 'reason' => $e->getMessage()]);
        }
    }
}
