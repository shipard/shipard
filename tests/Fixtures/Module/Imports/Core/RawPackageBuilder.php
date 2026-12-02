<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Imports\Core;

/**
 * Staví balík surové vrstvy (`shpd.raw.package.v1`) v adresáři pro testy:
 * dump z daného SQL, manifest se sedícím sha256 a velikostí, volitelně
 * seznam příloh a konfigurační soubory zdroje. Všechno syntetické — `synthetic: true`, dokud to test
 * výslovně nezmění. Vadné balíky vznikají úpravou přes {@see manifest()}
 * nebo přepsáním souboru po {@see write()}.
 */
final class RawPackageBuilder
{
    public const DUMP_END = "-- Dump completed on 2026-11-29 10:15:00\n";

    /** @var array<string, mixed> */
    private array $overrides = [];
    /** @var list<array{string, int}>|null */
    private ?array $attachments = null;
    private ?string $attachmentListText = null;
    /** @var array<string, ?string>|null */
    private ?array $configFiles = null;
    /** @var array<string, string> */
    private array $configReasons = [];

    /** @param list<string> $tables */
    public function __construct(
        private readonly string $sql,
        private readonly array $tables,
        private readonly string $sourceKind = 'testSystem',
        private readonly string $sourceId = '11111111111111',
    ) {
    }

    /** Dump jedné tabulky `items` se dvěma řádky, zakončený značkou konce. */
    public static function simple(string $sourceId = '11111111111111'): self
    {
        return new self(self::simpleSql(), ['items'], 'testSystem', $sourceId);
    }

    public static function simpleSql(): string
    {
        return "-- MariaDB dump\n"
            . "DROP TABLE IF EXISTS `items`;\n"
            . "CREATE TABLE `items` (`id` int NOT NULL, `name` varchar(50) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\n"
            . "INSERT INTO `items` VALUES (1,'first'),(2,'second');\n"
            . self::DUMP_END;
    }

    /**
     * Přepíše části manifestu (rekurzivní sloučení); hodnota `null` klíč
     * odebere.
     *
     * @param array<string, mixed> $overrides
     */
    public function manifest(array $overrides): self
    {
        $this->overrides = array_replace_recursive($this->overrides, $overrides);
        return $this;
    }

    /** @param list<array{string, int}> $entries [relativní cesta, bajty] */
    public function attachments(array $entries): self
    {
        $this->attachments = $entries;
        return $this;
    }

    /** Doslovný text seznamu příloh; manifest nese počty z {@see attachments()}. */
    public function attachmentListText(string $text): self
    {
        $this->attachmentListText = $text;
        return $this;
    }

    /**
     * Konfigurační soubory zdroje (D74): soubor se zapíše do `config/<cesta>`
     * a manifest nese jeho velikost a sha256; `null` = soubor, který na
     * zdroji chyběl.
     *
     * @param array<string, ?string> $files relativní cesta → obsah
     */
    public function configFiles(array $files): self
    {
        $this->configFiles = $files;
        return $this;
    }

    /**
     * Důvod chybějících konfiguračních souborů (`absent` / `notProvided`).
     * Chybějící soubor bez důvodu je balík z doby před důvody.
     *
     * @param array<string, string> $reasons relativní cesta → důvod
     */
    public function configReasons(array $reasons): self
    {
        $this->configReasons = $reasons;
        return $this;
    }

    /** Zapíše balík do adresáře (vytvoří ho) a vrátí jeho cestu. */
    public function write(string $dir): string
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $gz = (string) gzencode($this->sql, 6);
        file_put_contents($dir . '/database.sql.gz', $gz);

        $manifest = [
            'format' => 'shpd.raw.package.v1',
            'source' => ['kind' => $this->sourceKind, 'id' => $this->sourceId, 'name' => 'Test source', 'version' => '1.0'],
            'snapshotAt' => '2026-11-29T10:15:00+01:00',
            'synthetic' => true,
            'profile' => 'test',
            'database' => [
                'file' => 'database.sql.gz',
                'bytes' => strlen($gz),
                'sha256' => hash('sha256', $gz),
                'tables' => $this->tables,
                'excludedTables' => [],
                'nonTransactionalTables' => [],
            ],
        ];

        if ($this->attachments !== null) {
            $text = '';
            $bytes = 0;
            foreach ($this->attachments as [$path, $size]) {
                $text .= $path . "\t" . $size . "\n";
                $bytes += $size;
            }
            file_put_contents($dir . '/attachments.tsv', $this->attachmentListText ?? $text);
            $manifest['attachments'] = ['list' => 'attachments.tsv', 'files' => count($this->attachments), 'bytes' => $bytes];
        }

        if ($this->configFiles !== null) {
            $manifest['configFiles'] = [];
            foreach ($this->configFiles as $path => $content) {
                if ($content === null) {
                    $manifest['configFiles'][] = ['path' => $path, 'missing' => true]
                        + (isset($this->configReasons[$path]) ? ['reason' => $this->configReasons[$path]] : []);
                    continue;
                }
                $file = $dir . '/config/' . $path;
                if (!is_dir(dirname($file))) {
                    mkdir(dirname($file), 0700, true);
                }
                file_put_contents($file, $content);
                $manifest['configFiles'][] = ['path' => $path, 'size' => strlen($content), 'sha256' => hash('sha256', $content)];
            }
        }

        $manifest = self::strip(array_replace_recursive($manifest, $this->overrides));
        file_put_contents($dir . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $dir;
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function strip(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($value === null) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = self::strip($value);
            }
        }
        return $data;
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) && !is_link($path) ? self::removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
