<?php

declare(strict_types=1);

namespace Shipard\Core\Server;

/**
 * Zámek zdroje dat pro `ds-upgrade` a `ds-module` (#178 D5, U2) — vylučuje
 * souběh změny modulů z aplikace s nasazením i dvou administrátorů
 * a dispatcheru cronu říká, že zdroj dat je právě uprostřed upgradu.
 *
 * Soubor per zdroj dat v adresáři běhu serveru
 * (`/opt/shipard/run/ds-upgrade-<id>.lock`), `flock`. Kdo zámek drží:
 *
 *  - `ds-upgrade` po celý běh (čeká na něj nejvýš {@see DEFAULT_TIMEOUT});
 *  - `ds-module enable|disable|finish` od kontroly pravidel přes zápis
 *    `main.json` po konec upgradu;
 *  - request stránky Doplňky krátce, než založí změnu a spustí proces.
 *
 * **Znovu vstupitelný v rámci procesu:** `ds-module` zámek drží a volá
 * `ds-upgrade` ve stejném procesu — druhé `flock` nad nově otevřeným
 * souborem by se zablokovalo samo na sobě (zámek patří otevření souboru,
 * ne procesu). Držené zámky proto eviduje statický registr podle cesty.
 *
 * Soubor se otevírá s `e` (close-on-exec): proces spuštěný z držitele
 * (odpojený `ds-module` z requestu, podprocesy upgradu) by jinak otevřený
 * soubor zdědil a zámek držel dál za rodiče.
 *
 * Kdo se jen ptá ({@see isHeld()} — cron, čtení stránky), soubor nezakládá
 * a bere sdílený zámek, takže se dva tazatelé navzájem nevidí.
 */
final class DataSourceUpgradeLock
{
    /** Jak dlouho `ds-upgrade` a `ds-module` na zámek čekají (sekundy). */
    public const int DEFAULT_TIMEOUT = 600;

    public const string FILE_PREFIX = 'ds-upgrade-';

    /** @var array<string, array{handle: resource, count: int}> */
    private static array $held = [];

    public function __construct(
        private readonly string $path,
        private readonly ?FileOwnership $ownership = null,
    ) {
    }

    /** Zámek zdroje dat podle jeho adresáře (jméno adresáře = ID zdroje dat). */
    public static function forDataSource(string $dsDir, string $runDir = CronProvisioner::RUN_DIR): self
    {
        $real = realpath($dsDir);
        $id = basename($real !== false ? $real : rtrim($dsDir, '/'));
        return new self(rtrim($runDir, '/') . '/' . self::FILE_PREFIX . $id . '.lock');
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Vezme zámek, je-li volný. `false` = drží ho jiný proces.
     *
     * @throws \RuntimeException soubor zámku nejde otevřít — bez zámku se neběží
     */
    public function tryAcquire(): bool
    {
        if (isset(self::$held[$this->path])) {
            self::$held[$this->path]['count']++;
            return true;
        }

        $handle = $this->open();
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        self::$held[$this->path] = ['handle' => $handle, 'count' => 1];
        return true;
    }

    /**
     * Vezme zámek, nejvýš po `$timeoutSeconds` čekání. `false` = nedočkal se.
     *
     * @param (callable(): void)|null $onWait zavolá se jednou, když je potřeba čekat
     * @throws \RuntimeException soubor zámku nejde otevřít
     */
    public function acquire(int $timeoutSeconds = self::DEFAULT_TIMEOUT, ?callable $onWait = null, float $pollSeconds = 0.2): bool
    {
        $deadline = microtime(true) + max(0, $timeoutSeconds);
        $announced = false;
        while (true) {
            if ($this->tryAcquire()) {
                return true;
            }
            if (microtime(true) >= $deadline) {
                return false;
            }
            if (!$announced && $onWait !== null) {
                $onWait();
                $announced = true;
            }
            usleep((int) round(max(0.01, $pollSeconds) * 1_000_000));
        }
    }

    /** Uvolní jedno převzetí; soubor se zavře až s posledním. */
    public function release(): void
    {
        if (!isset(self::$held[$this->path])) {
            return;
        }
        if (--self::$held[$this->path]['count'] > 0) {
            return;
        }
        $handle = self::$held[$this->path]['handle'];
        unset(self::$held[$this->path]);
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /** Drží zámek tento proces? */
    public function heldByThisProcess(): bool
    {
        return isset(self::$held[$this->path]);
    }

    /**
     * Drží zámek někdo (tento, nebo jiný proces)? Soubor nezakládá —
     * neexistující soubor znamená, že zámek ještě nikdo nevzal. Soubor,
     * který nejde otevřít, se bere jako nedržený: tazatel (cron) se zachová
     * fail-loud a chybu ukáže až ten, kdo zámek opravdu potřebuje.
     */
    public function isHeld(): bool
    {
        if (isset(self::$held[$this->path])) {
            return true;
        }
        if (!is_file($this->path)) {
            return false;
        }
        $handle = @fopen($this->path, 're');
        if ($handle === false) {
            return false;
        }
        $free = flock($handle, LOCK_SH | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
        return !$free;
    }

    /**
     * @return resource
     * @throws \RuntimeException
     */
    private function open()
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("cannot create the run directory {$dir}");
        }

        $existed = is_file($this->path);
        $handle = @fopen($this->path, 'ce');
        if ($handle === false) {
            throw new \RuntimeException("cannot open the lock file {$this->path}");
        }

        // Soubor založený pod rootem (`sudo shpd-ds ds-upgrade`) musí jít
        // otevřít z PHP-FPM a z cronu — vlastník podle adresáře běhu
        // (docs/operations/permissions.md → Soubory zapisované pod rootem).
        if (!$existed && function_exists('posix_geteuid') && posix_geteuid() === 0) {
            try {
                ($this->ownership ?? new FileOwnership())->matchTo($this->path, $dir);
            } catch (\RuntimeException $e) {
                fclose($handle);
                @unlink($this->path);
                throw $e;
            }
        }

        return $handle;
    }
}
