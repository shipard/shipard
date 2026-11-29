<?php

declare(strict_types=1);

namespace Shipard\Module\Imports\Core\Raw;

use Shipard\Core\Server\FileOwnership;

/**
 * Zámek zdroje převodu (#185 task U5 krok 4): `flock` na `raw/<kód>/.lock`.
 * Neblokující — souběžné načtení nebo smazání téhož zdroje se odmítne
 * a nečeká. Soubor se otevírá close-on-exec, aby zámek nezdědil podproces
 * (klient databáze); po pádu procesu ho jádro uvolní samo.
 */
final class RawSourceLock
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(
        private readonly string $path,
        private readonly string $ownerReference,
        private readonly ?FileOwnership $ownership = null,
    ) {
    }

    /**
     * @throws \RuntimeException když soubor zámku nejde otevřít
     */
    public function tryAcquire(): bool
    {
        if ($this->handle !== null) {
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
        $this->handle = $handle;
        return true;
    }

    public function release(): void
    {
        if ($this->handle === null) {
            return;
        }
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
