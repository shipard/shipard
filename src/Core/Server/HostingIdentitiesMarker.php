<?php

declare(strict_types=1);

namespace Shipard\Core\Server;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Značka „identity zdroje dat se změnily“ (#44 D12) — prázdný soubor
 * `tmp/hosting-identities.changed` v adresáři zdroje dat.
 *
 * Zakládá ji služba identit po připojení a odpojení účtu, čte a maže ji
 * agent `hosting-sync`: zdroj dat se značkou pošle hostingu snímek identit
 * hned, ne až s pravidelnou kadencí. Jediné místo, které zná cestu značky.
 *
 * Značka je jen urychlení — o správnost se stará pravidelný snímek. Proto
 * její zápis nikdy nesmí shodit připojení účtu (volající chybu jen loguje)
 * a drobný souběh se neřeší zámkem: agent značku smaže, jen když se od
 * začátku sběru nezměnila ({@see clearIfUnchanged()}).
 */
final class HostingIdentitiesMarker
{
    public const string DIRECTORY = 'tmp';
    public const string FILE_NAME = 'hosting-identities.changed';

    public function __construct(
        private readonly string $dataSourceDir,
        private readonly ?FileOwnership $ownership = null,
    ) {
    }

    /** Značka zdroje dat, ke kterému spojení patří; `null`, když ho spojení nezná. */
    public static function forConnection(DataSourceConnection $db): ?self
    {
        $dir = $db->getDataSourceDir();

        return $dir !== null && $dir !== '' ? new self($dir) : null;
    }

    public function path(): string
    {
        return rtrim($this->dataSourceDir, '/') . '/' . self::DIRECTORY . '/' . self::FILE_NAME;
    }

    /**
     * Založí značku, nebo existující posune čas změny. Zapisuje se i pod
     * rootem (`user-create` agenta, `user-identity-unlink`) — nový adresář
     * i soubor proto dostanou vlastníka zdroje dat.
     *
     * @throws \RuntimeException když adresář nebo značku nejde založit nebo
     *   jim nejde nastavit vlastník
     */
    public function touch(): void
    {
        $path = $this->path();
        $dir = dirname($path);
        $ownership = $this->ownership ?? new FileOwnership();
        $reference = FileOwnership::dataSourceReference($this->dataSourceDir);

        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0700) && !is_dir($dir)) {
                throw new \RuntimeException("Cannot create directory {$dir}");
            }
            @chmod($dir, 0700);
            $ownership->matchTo($dir, $reference);
        }

        $existed = is_file($path);
        if (!@touch($path)) {
            throw new \RuntimeException("Cannot write marker {$path}");
        }
        if (!$existed) {
            @chmod($path, 0600);
            $ownership->matchTo($path, $reference);
        }
    }

    public function exists(): bool
    {
        return $this->modifiedAt() !== null;
    }

    /** Čas poslední změny značky (unix), `null` bez značky. */
    public function modifiedAt(): ?int
    {
        $path = $this->path();
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return null;
        }
        $mtime = @filemtime($path);

        return $mtime === false ? null : $mtime;
    }

    /**
     * Smaže značku, jen když má pořád čas změny `$seenAt` — značku, kterou
     * mezitím posunulo další připojení nebo odpojení, nechá pro příští běh.
     *
     * @return bool true = značka je pryč (nebo nebyla)
     */
    public function clearIfUnchanged(?int $seenAt): bool
    {
        $current = $this->modifiedAt();
        if ($current === null) {
            return true;
        }
        if ($seenAt === null || $current !== $seenAt) {
            return false;
        }

        return @unlink($this->path());
    }
}
