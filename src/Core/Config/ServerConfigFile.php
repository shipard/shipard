<?php

declare(strict_types=1);

namespace Shipard\Core\Config;

use Shipard\Core\Server\FileOwnership;

/**
 * Jediný zápis `server.json` za běhu systému (#201 D3): nahradí jeden klíč
 * nejvyšší úrovně, ostatní nechá beze změny. Zakládá ho `server-init`.
 *
 * Soubor nese heslo správce databáze a čte ho celý Shipard, proto:
 *
 *  - zapisuje se do dočasného souboru ve stejném adresáři, který od vzniku
 *    nemá práva pro nikoho jiného, a teprve hotový nahradí původní (`rename`);
 *  - vlastník, skupina a práva se převezmou z původního souboru — zápis běží
 *    pod rootem a soubor `root:root` by PHP-FPM ani cron nepřečetly;
 *  - chyba kteréhokoli kroku je výjimka a původní soubor zůstává nedotčený;
 *  - JSON se čte jako objekty, aby se prázdný objekt jiné sekce nezměnil
 *    na prázdný seznam.
 */
final class ServerConfigFile
{
    public function __construct(
        private readonly string $path = '/etc/shipard/server.json',
        private readonly ?FileOwnership $ownership = null,
    ) {
    }

    /** @throws \RuntimeException soubor nejde přečíst nebo zapsat; původní zůstává */
    public function patch(string $key, mixed $value): void
    {
        // Symbolický odkaz: nahradit cíl, ne odkaz samotný.
        $file = realpath($this->path);
        if ($file === false) {
            throw new \RuntimeException("cannot read {$this->path}");
        }
        $content = @file_get_contents($file);
        if ($content === false) {
            throw new \RuntimeException("cannot read {$file}");
        }
        $config = json_decode($content);
        if (!$config instanceof \stdClass) {
            throw new \RuntimeException("{$file} is not a JSON object");
        }

        $config->{$key} = $value;
        try {
            $json = json_encode(
                $config,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
            ) . "\n";
        } catch (\JsonException $e) {
            throw new \RuntimeException("cannot encode {$file}: " . $e->getMessage(), 0, $e);
        }

        $this->replace($file, $json);
    }

    private function replace(string $file, string $json): void
    {
        $mode = @fileperms($file);
        if ($mode === false) {
            throw new \RuntimeException("cannot read permissions of {$file}");
        }

        $tmp = $file . '.tmp-' . bin2hex(random_bytes(6));
        try {
            $this->writeNew($tmp, $json);
            ($this->ownership ?? new FileOwnership())->matchTo($tmp, $file);
            if (!@chmod($tmp, $mode & 0777)) {
                throw new \RuntimeException("cannot set permissions of {$tmp}");
            }
            if (!@rename($tmp, $file)) {
                throw new \RuntimeException("cannot replace {$file}");
            }
        } catch (\RuntimeException $e) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            throw $e;
        }
    }

    /** Nový soubor s právy 0600 od vzniku — obsah nikdy není čitelný ostatním. */
    private function writeNew(string $tmp, string $json): void
    {
        $umask = umask(0077);
        try {
            $handle = @fopen($tmp, 'x');
        } finally {
            umask($umask);
        }
        if ($handle === false) {
            throw new \RuntimeException('cannot write to ' . dirname($tmp) . ' — run it with sudo');
        }
        $written = @fwrite($handle, $json);
        $flushed = fflush($handle) && @fsync($handle);
        fclose($handle);
        if ($written !== strlen($json) || !$flushed) {
            throw new \RuntimeException("cannot write {$tmp}");
        }
    }
}
