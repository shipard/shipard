<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

use Shipard\Core\Server\FileOwnership;

/**
 * Zámek zdroje převodu (#185 task U5 krok 4, D49): `flock` na
 * `raw/<kód>/.lock`. Neblokující — souběžné načtení, stažení nebo smazání
 * téhož zdroje se odmítne a nečeká. Soubor se otevírá close-on-exec, aby
 * zámek nezdědil podproces (klient databáze, `ssh`, `rsync`); po pádu
 * procesu ho jádro uvolní samo.
 *
 * **Znovu vstupitelný v rámci procesu** (vzor `DataSourceUpgradeLock`):
 * `raw-fetch` zámek drží po celý běh a načtení snímku ho uvnitř bere znovu
 * — druhé `flock` nad nově otevřeným souborem by se zablokovalo samo na
 * sobě, protože zámek patří otevření souboru, ne procesu. Držené zámky
 * proto eviduje statický registr podle skutečné cesty souboru; soubor se
 * zavře až s posledním uvolněním.
 */
final class RawSourceLock
{
    /** @var array<string, array{handle: resource, count: int}> skutečná cesta → držený zámek */
    private static array $held = [];

    /** Kolikrát zámek vzala tato instance — tolikrát ho i uvolní. */
    private int $acquired = 0;
    private ?string $key = null;

    public function __construct(
        private readonly string $path,
        private readonly string $ownerReference,
        private readonly ?FileOwnership $ownership = null,
    ) {
    }

    /**
     * Vezme zámek, je-li volný, nebo ho tento proces už drží. `false` =
     * drží ho jiný proces.
     *
     * @throws \RuntimeException když soubor zámku nejde otevřít
     */
    public function tryAcquire(): bool
    {
        $key = $this->key();
        if (isset(self::$held[$key])) {
            self::$held[$key]['count']++;
            $this->acquired++;
            return true;
        }

        $existed = is_file($this->path);
        $handle = @fopen($this->path, 'ce');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open lock file {$this->path}");
        }
        if (!$existed) {
            @chmod($this->path, 0640);
            ($this->ownership ?? new FileOwnership())->matchTo($this->path, $this->ownerReference);
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        self::$held[$key] = ['handle' => $handle, 'count' => 1];
        $this->acquired++;
        return true;
    }

    /** Uvolní jedno převzetí této instance; soubor se zavře až s posledním v procesu. */
    public function release(): void
    {
        if ($this->acquired === 0) {
            return;
        }
        $this->acquired--;
        $key = $this->key();
        if (!isset(self::$held[$key])) {
            return;
        }
        if (--self::$held[$key]['count'] > 0) {
            return;
        }
        $handle = self::$held[$key]['handle'];
        unset(self::$held[$key]);
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /** Drží zámek tento proces (kteroukoli instancí)? */
    public function heldByThisProcess(): bool
    {
        return isset(self::$held[$this->key()]);
    }

    /**
     * Drží zámek na této cestě někdo (tento, nebo jiný proces)? Soubor
     * nezakládá — neexistující soubor znamená, že zámek ještě nikdo nevzal;
     * soubor, který nejde otevřít, se bere jako nedržený (vzor
     * `DataSourceUpgradeLock::isHeld()`). Sonda bere na okamžik sdílený
     * zámek: nevolat ji ve chvíli, kdy výlučný zámek teprve někdo bere
     * (evidence úloh se ptá až po lhůtě na start procesu).
     */
    public static function isHeldAt(string $path): bool
    {
        $dir = realpath(dirname($path));
        if ($dir !== false && isset(self::$held[$dir . '/' . basename($path)])) {
            return true;
        }
        if (!is_file($path)) {
            return false;
        }
        $handle = @fopen($path, 're');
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

    public function __destruct()
    {
        while ($this->acquired > 0) {
            $this->release();
        }
    }

    /**
     * Klíč registru: skutečná cesta adresáře + jméno souboru, aby dva
     * zápisy téže cesty (symlink, koncové lomítko) byly jeden zámek.
     */
    private function key(): string
    {
        if ($this->key !== null) {
            return $this->key;
        }
        $dir = realpath(dirname($this->path));
        if ($dir === false) {
            // Adresář ještě není — bez něj zámek stejně nejde otevřít.
            return $this->path;
        }
        return $this->key = $dir . '/' . basename($this->path);
    }
}
