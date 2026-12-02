<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Transport;

use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Server\FileOwnership;
use Shipard\Module\Imports\Core\Connector\ConnectorMissing;
use Shipard\Module\Imports\Core\Maps\MapRefresher;
use Shipard\Module\Imports\Core\Maps\RefreshResult;
use Shipard\Module\Imports\Core\Raw\AttachmentCheck;
use Shipard\Module\Imports\Core\Raw\AttachmentCheckResult;
use Shipard\Module\Imports\Core\Raw\AttState;
use Shipard\Module\Imports\Core\Raw\Load\LoadResult;
use Shipard\Module\Imports\Core\Raw\Load\RawLoader;
use Shipard\Module\Imports\Core\Raw\Load\RawLoadFailed;
use Shipard\Module\Imports\Core\Raw\Load\RawLoadRefused;
use Shipard\Module\Imports\Core\Raw\Package\PackageException;
use Shipard\Module\Imports\Core\Raw\Package\PackageValidator;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\RawRegistry;
use Shipard\Module\Imports\Core\Raw\RawSourceLock;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Raw\SourceLimitReached;
use Shipard\Module\Imports\Core\Raw\SourceState;

/**
 * Automatický přenos snímku do surové vrstvy (#185 D49, task U7) —
 * orchestrátor `shpd-ds raw-fetch`. Pořadí kroků je pro všechny přenosy
 * stejné (D28) a řídí ho jen tato třída; přenos řeší jen to, jak se balík
 * a přílohy dostanou ze zdroje:
 *
 *  1. **párování** — zdroj je v `main.json`, přenos v registru, nabídka
 *     konektoru přenos obsahuje, nastavení i parametry projdou kontrolou,
 *  2. **zdroj převodu** není zamčený,
 *  3. **zámek zdroje** po celou dobu běhu (načtení ho uvnitř bere znovu),
 *  4. **kontrola přenosu** — `--dry-run` končí tady a nic nezapíše,
 *  5. **snímek**: balík do privátního `tmp/`, úklid balíku na zdroji,
 *     validace a načtení v procesu ({@see RawLoader} beze změny, D17),
 *     lokální balík se smaže vždy,
 *  6. **přílohy** do `raw/<kód>/att/`, má-li aktivní snímek jejich seznam,
 *  7. **kontrola příloh** proti seznamu, výsledek do evidence,
 *  8. **obnova map** po novém snímku (D62) — stejně jako
 *     `import-maps-refresh`, ještě pod zámkem zdroje. Bez konektoru se
 *     přeskočí s poznámkou; její chyba běh neshodí, snímek už platí.
 *
 * `--att` dělá jen kroky 1–4, 6 a 7 nad aktivním snímkem.
 *
 * Co se děje, hlásí {@see FetchProgress}: řádky, fázi (jméno kroku)
 * a stažené bajty — konzole je vypisuje, úloha na pozadí zapisuje do
 * evidence úloh (D60).
 */
final class RawFetcher
{
    public const STEP_CHECK = 'check';
    public const STEP_PACKAGE = 'package';
    public const STEP_LOAD = 'load';
    public const STEP_ATTACHMENTS = 'attachments';
    public const STEP_ATTACHMENTS_CHECK = 'attachmentsCheck';
    public const STEP_MAPS = 'maps';

    /** @var list<array{step: string, seconds: float}> */
    private array $steps = [];

    private FetchProgress $progress;

    /**
     * @param \Closure(): RawLoader $loader načtení snímku — vzniká až ve chvíli, kdy je potřeba (admin přístup k databázi)
     * @param int $showPaths kolik chybějících příloh si výsledek ponechá
     * @param (\Closure(): MapRefresher)|null $mapRefresher obnova map po novém snímku; bez ní se mapy neobnovují
     */
    public function __construct(
        private readonly DataSourceConfig $dsConfig,
        private readonly RawRegistry $registry,
        private readonly RawPaths $paths,
        private readonly PairingResolver $resolver,
        private readonly \Closure $loader,
        private readonly ?FileOwnership $ownership = null,
        private readonly int $showPaths = 20,
        private readonly ?\Closure $mapRefresher = null,
    ) {
        $this->progress = new CallbackFetchProgress();
    }

    /**
     * @param bool $refreshMaps po novém snímku obnovit mapy (D62); u `--att` a `--dry-run` se neobnovují nikdy
     * @throws RawFetchRefused nic se nezměnilo
     * @throws RawFetchFailed nový snímek nezačal platit, dosavadní zůstal
     */
    public function fetch(
        SourceCode $code,
        bool $attachmentsOnly = false,
        bool $dryRun = false,
        ?FetchProgress $progress = null,
        bool $refreshMaps = true,
    ): FetchResult {
        $progress ??= new CallbackFetchProgress();
        $this->progress = $progress;
        $this->steps = [];

        // 1. Párování.
        $resolved = $this->resolver->resolve($code, ImportSourceSettings::fromConfig($this->dsConfig));
        if ($resolved === null) {
            throw new RawFetchRefused(
                "Source {$code} is not paired with a remote source — pair it with shpd-ds raw-source set {$code} --transport=<type>,"
                . ' or load a package by hand (shpd-ds raw-load).',
            );
        }
        if (!$resolved->usable()) {
            throw new RawFetchRefused("The pairing of source {$code} cannot be used:", $resolved->problems);
        }
        assert($resolved->transport !== null);
        $transport = $resolved->transport;

        // 2. Zdroj převodu.
        $active = $this->inspect($code, $attachmentsOnly);

        // 3. Zámek zdroje. `--dry-run` nic nezakládá — bez adresáře zdroje
        // není co zamykat ani s kým se srazit.
        $lock = null;
        try {
            if (!$dryRun) {
                $this->paths->ensure($code);
            }
            if (is_dir($this->paths->sourceDir($code))) {
                $lock = new RawSourceLock(
                    $this->paths->lockFile($code),
                    FileOwnership::dataSourceReference($this->dsConfig->getDataSourceDir()),
                    $this->ownership,
                );
                if (!$lock->tryAcquire()) {
                    throw new RawFetchRefused("Source {$code} is being loaded, fetched or dropped by another process — try again when it finishes.");
                }
            }
        } catch (RawFetchRefused $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            throw new RawFetchRefused($e->getMessage());
        }

        try {
            // Pod zámkem znovu: zdroj mohl mezitím někdo zamknout.
            $active = $this->inspect($code, $attachmentsOnly);

            // 4. Kontrola přenosu.
            $context = $resolved->context(
                $this->dsConfig,
                $this->paths,
                $active !== null && (int) ($active['att_files'] ?? 0) > 0,
                self::attachmentsBytes($active),
            );
            $progress->message("Checking the transport '{$resolved->transportType}' of source {$code}");
            $check = $this->timed(self::STEP_CHECK, $code, static fn (): TransportCheck => $transport->check($context));
            foreach ($check->info as $line) {
                $progress->message('  ' . ucfirst($line));
            }
            if (!$check->ok()) {
                throw new RawFetchRefused("The transport '{$resolved->transportType}' of source {$code} cannot run:", $check->problems, $check->info);
            }
            // Surová data jsou vždy reálná (D22) — dřív, než se cokoli stáhne.
            if ($this->dsConfig->isFree() && $check->sourceSynthetic === false) {
                throw new RawFetchRefused(
                    'This data source has the data class "free" (sample data that may be reset or published) and the remote source'
                    . " {$code} holds real data — a raw snapshot is a complete copy of the source system."
                    . ' Fetch it into a data source with the class "realCopy".',
                    [],
                    $check->info,
                );
            }
            if ($dryRun) {
                return new FetchResult($code, true, $active === null ? null : (int) $active['id'], null, null, null, $check->info, [], $this->steps);
            }

            // 5. Snímek.
            $warnings = [];
            $load = $attachmentsOnly ? null : $this->fetchSnapshot($code, $transport, $context, $progress, $warnings);

            // 6. a 7. Přílohy a jejich kontrola.
            [$snapshotId, $attachments, $attachmentsError] = $this->fetchAttachments($code, $transport, $context, $progress);

            // 8. Obnova map — jen po novém snímku, ještě pod zámkem zdroje.
            [$maps, $mapsNote] = $load !== null && $refreshMaps
                ? $this->refreshMaps($code, $progress, $warnings)
                : [null, null];

            return new FetchResult($code, false, $snapshotId, $load, $attachments, $attachmentsError, $check->info, $warnings, $this->steps, $maps, $mapsNote);
        } finally {
            $lock?->release();
        }
    }

    /**
     * Zdroj převodu a jeho aktivní snímek; zamčený zdroj nic nepřijme.
     *
     * @return array<string, mixed>|null aktivní snímek
     * @throws RawFetchRefused
     */
    private function inspect(SourceCode $code, bool $attachmentsOnly): ?array
    {
        $source = $this->registry->findSource($code);
        if ($source !== null && (string) $source['state'] === SourceState::Locked->value) {
            throw new RawFetchRefused("Source {$code} is locked — it accepts no further snapshot or attachments.");
        }
        if ($source === null) {
            // Zdroj by založilo až načtení staženého balíku — vedle jiného
            // otevřeného zdroje nevznikne (#185 D75), a to je znát dřív, než se cokoli stáhne.
            try {
                $this->registry->refuseSecondOpenSource($code);
            } catch (SourceLimitReached $e) {
                throw new RawFetchRefused($e->getMessage());
            }
        }
        $active = $source === null ? null : $this->registry->activeSnapshot((int) $source['id']);
        if (!$attachmentsOnly) {
            return $active;
        }
        if ($active === null) {
            throw new RawFetchRefused(
                "Source {$code} has no active snapshot — --att only downloads the attachments of an active snapshot; run shpd-ds raw-fetch {$code} first.",
            );
        }
        if ((string) $active['att_state'] === AttState::None->value) {
            throw new RawFetchRefused("The active snapshot {$active['id']} of {$code} has no attachment list — there is nothing to download.");
        }
        return $active;
    }

    /**
     * Balík ze zdroje do privátního `tmp/`, úklid na zdroji, validace
     * a načtení. Lokální balík se smaže vždy.
     *
     * @param list<string> $warnings
     * @throws RawFetchFailed
     */
    private function fetchSnapshot(SourceCode $code, ImportTransport $transport, FetchContext $context, FetchProgress $progress, array &$warnings): LoadResult
    {
        $workspace = new FetchWorkspace($this->dsConfig->getDataSourceDir(), $this->ownership);
        $failure = null;
        $unexpected = null;
        $load = null;
        try {
            $dir = $workspace->prepare($code);
            $package = $this->timed(
                self::STEP_PACKAGE,
                $code,
                static fn (): FetchedPackage => $transport->fetchPackage($context, $dir, $progress),
                static fn (FetchedPackage $fetched): array => ['files' => $fetched->files, 'bytes' => $fetched->bytes],
            );

            // Úklid na zdroji hned po stažení — s načtením už nesouvisí.
            try {
                $transport->cleanupPackage($context, $package);
            } catch (TransportFailed $e) {
                $warnings[] = "Package {$package->remoteId} could not be removed on the source: {$e->getMessage()}";
            }

            try {
                $validated = (new PackageValidator())->validate($package->dir);
            } catch (PackageException $e) {
                throw new RawFetchFailed(self::STEP_PACKAGE, 'The downloaded package is not valid:', $e->problems, $e);
            }
            if ($validated->manifest->source->code() !== $code->code()) {
                throw new RawFetchFailed(
                    self::STEP_PACKAGE,
                    "The remote source sent a package of source {$validated->manifest->source}, not of {$code} — check the pairing.",
                );
            }

            $loader = ($this->loader)();
            $load = $this->timed(
                self::STEP_LOAD,
                $code,
                static function () use ($loader, $validated, $progress): LoadResult {
                    $progress->message("Loading the package of snapshot taken {$validated->manifest->snapshotAt->format('Y-m-d H:i P')}");
                    return $loader->load($validated, $progress->message(...));
                },
                static fn (LoadResult $loaded): array => [
                    'snapshot' => $loaded->snapshotId, 'tables' => count($loaded->tableRows),
                    'rows' => $loaded->rowsTotal(), 'bytes' => $loaded->databaseBytes,
                ],
            );
            // Od teď převody čtou nový snímek — přílohy se teprve stahují.
            $progress->message("Snapshot {$load->snapshotId} of {$code} is active");
        } catch (RawFetchFailed $e) {
            $failure = $e;
        } catch (TransportFailed $e) {
            $failure = new RawFetchFailed(self::STEP_PACKAGE, ucfirst($e->getMessage()), [], $e);
        } catch (RawLoadRefused $e) {
            $failure = new RawFetchFailed(self::STEP_LOAD, $e->getMessage(), [], $e);
        } catch (RawLoadFailed $e) {
            $failure = new RawFetchFailed(
                self::STEP_LOAD,
                "Loading snapshot {$e->snapshotId} failed: {$e->getMessage()} The new database was removed; the previous active snapshot is unchanged.",
                [],
                $e,
            );
        } catch (\RuntimeException $e) {
            $failure = new RawFetchFailed(self::STEP_PACKAGE, $e->getMessage(), [], $e);
        } catch (\Throwable $e) {
            // Cokoli nečekaného (chyba databáze mimo načtení, chyba v kódu)
            // jde dál beze změny — ale až po smazání balíku.
            $unexpected = $e;
        }

        // Balík nese tajemství (D39) — pryč vždy, po úspěchu i po chybě.
        try {
            $workspace->remove($code);
        } catch (\RuntimeException $e) {
            if ($unexpected !== null) {
                ErrorLogger::error('raw fetch failed', ['source' => $code->code(), 'step' => 'cleanup', 'reason' => $e->getMessage()]);
            } elseif ($failure === null) {
                $warnings[] = $e->getMessage();
            } else {
                $failure = new RawFetchFailed($failure->step, $failure->getMessage() . ' ' . $e->getMessage(), $failure->problems, $failure);
            }
        }

        if ($unexpected !== null) {
            throw $unexpected;
        }
        if ($failure !== null) {
            ErrorLogger::error('raw fetch failed', ['source' => $code->code(), 'step' => $failure->step, 'reason' => $failure->getMessage()]);
            throw $failure;
        }
        assert($load !== null);
        return $load;
    }

    /**
     * Přílohy aktivního snímku a jejich kontrola proti seznamu. Snímek už
     * platí, takže chyba tady běh neshodí — vrací se ve výsledku.
     *
     * @return array{?int, ?AttachmentCheckResult, ?string} id aktivního snímku, kontrola, chyba
     */
    private function fetchAttachments(SourceCode $code, ImportTransport $transport, FetchContext $context, FetchProgress $progress): array
    {
        $source = $this->registry->findSource($code);
        $active = $source === null ? null : $this->registry->activeSnapshot((int) $source['id']);
        if ($active === null) {
            return [null, null, "Source {$code} has no active snapshot after the load."];
        }
        $snapshotId = (int) $active['id'];
        if ((string) $active['att_state'] === AttState::None->value) {
            return [$snapshotId, null, null];
        }

        // Kontext vznikl před načtením — přílohy patří snímku, který platí teď.
        $context = $context->withAttachments((int) ($active['att_files'] ?? 0) > 0, self::attachmentsBytes($active));
        $attDir = $this->paths->attDir($code);
        $error = null;
        try {
            $this->timed(self::STEP_ATTACHMENTS, $code, static function () use ($transport, $context, $attDir, $progress): bool {
                $transport->syncAttachments($context, $attDir, $progress);
                return true;
            });
        } catch (TransportFailed $e) {
            $error = ucfirst($e->getMessage());
            ErrorLogger::error('raw fetch failed', ['source' => $code->code(), 'step' => self::STEP_ATTACHMENTS, 'reason' => $e->getMessage()]);
        }

        // Kontrola běží i po nepovedeném stažení — evidence má říkat, co chybí.
        $check = null;
        try {
            $listFile = $this->paths->listFile($code, $snapshotId);
            $check = $this->timed(
                self::STEP_ATTACHMENTS_CHECK,
                $code,
                function () use ($progress, $listFile, $attDir): AttachmentCheckResult {
                    $progress->message('Checking the attachments against the list of the snapshot');
                    return AttachmentCheck::run($listFile, $attDir, $this->showPaths);
                },
                static fn (AttachmentCheckResult $result): array => [
                    'snapshot' => $snapshotId, 'state' => $result->state()->value, 'listed' => $result->listed,
                    'missing' => $result->missing, 'sizeMismatch' => $result->sizeMismatch, 'extra' => $result->extra,
                ],
            );
            $this->registry->setAttachmentCheck($snapshotId, $check->state(), $check->missing, $check->sizeMismatch);
        } catch (PackageException $e) {
            $error ??= 'The attachment list cannot be read: ' . $e->getMessage();
        }
        return [$snapshotId, $check, $error];
    }

    /**
     * Obnova map zdroje z právě načteného snímku (D62) — totéž co
     * `shpd-ds import-maps-refresh`. Snímek už platí: zdroj bez konektoru
     * je jen poznámka a chyba obnovy varování, běh nekončí.
     *
     * @param list<string> $warnings
     * @return array{?RefreshResult, ?string} výsledek obnovy, poznámka proč neproběhla
     */
    private function refreshMaps(SourceCode $code, FetchProgress $progress, array &$warnings): array
    {
        if ($this->mapRefresher === null) {
            return [null, null];
        }
        try {
            $result = $this->timed(
                self::STEP_MAPS,
                $code,
                function () use ($code, $progress): RefreshResult {
                    $progress->message("Refreshing the maps of source {$code}");
                    return ($this->mapRefresher)()->refresh($code);
                },
                static fn (RefreshResult $refreshed): array => [
                    'maps' => count($refreshed->maps), 'created' => $refreshed->created(),
                    'updated' => $refreshed->updated(), 'vanished' => $refreshed->vanished(),
                ],
            );
            return [$result, null];
        } catch (ConnectorMissing) {
            return [null, "The maps were not refreshed: source kind '{$code->kind}' has no connector in this data source."];
        } catch (\Throwable $e) {
            ErrorLogger::error('raw fetch failed', ['source' => $code->code(), 'step' => self::STEP_MAPS, 'reason' => $e->getMessage()]);
            $warnings[] = "The maps could not be refreshed: {$e->getMessage()} Run shpd-ds import-maps-refresh {$code}.";
            return [null, null];
        }
    }

    /**
     * Velikost příloh podle seznamu snímku — celek pro průběh stahování.
     *
     * @param array<string, mixed>|null $snapshot
     */
    private static function attachmentsBytes(?array $snapshot): ?int
    {
        $bytes = $snapshot['att_bytes'] ?? null;
        return $bytes === null ? null : (int) $bytes;
    }

    /**
     * Změří krok a zapíše ho do logu: kód zdroje, krok, trvání a velikosti
     * — nic z obsahu dat. Krok je zároveň fáze průběhu.
     *
     * @template T
     * @param callable(): T $run
     * @param (callable(T): array<string, mixed>)|null $sizes co o výsledku zapsat do logu
     * @return T
     */
    private function timed(string $step, SourceCode $code, callable $run, ?callable $sizes = null): mixed
    {
        $started = microtime(true);
        $this->progress->phase($step);
        try {
            $result = $run();
        } finally {
            $seconds = round(microtime(true) - $started, 2);
            $this->steps[] = ['step' => $step, 'seconds' => $seconds];
        }
        ErrorLogger::info('raw fetch step', ['source' => $code->code(), 'step' => $step, 'seconds' => $seconds] + ($sizes === null ? [] : $sizes($result)));
        return $result;
    }
}
