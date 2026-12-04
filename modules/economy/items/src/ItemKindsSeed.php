<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Utils\JsoncParser;

/**
 * Seed systémových druhů položek (`config/itemKindsSeed.jsonc`) — jediné
 * čtení souboru. Říká, které systémové druhy Shipard má a kterému typu
 * položky patří; podle toho je zakládá {@see ItemKindsProvisioner} a hledá
 * výchozí druh typu {@see ItemKinds} (#185 D108).
 */
final class ItemKindsSeed
{
    /** Typ položky záznamu seedu, který ho neuvádí (Ostatní). */
    private const DEFAULT_ITEM_TYPE = 3;

    /**
     * Seedy podle cesty souboru — soubor se čte jednou za proces (plán
     * provisioneru se volá při každém čtení stavu plánu převodu).
     *
     * @var array<string, self>
     */
    private static array $loaded = [];

    /** @param list<array<string, mixed>> $entries */
    private function __construct(private readonly array $entries)
    {
    }

    /** Cesta k seedu systémových druhů modulu; null = soubor chybí. */
    public static function defaultFile(): ?string
    {
        $path = dirname(__DIR__) . '/config/itemKindsSeed.jsonc';
        return is_file($path) ? $path : null;
    }

    /** Seed modulu; null = soubor chybí. */
    public static function default(): ?self
    {
        $path = self::defaultFile();
        return $path === null ? null : self::fromFile($path);
    }

    /**
     * @throws \RuntimeException seed není pole, nebo záznam nemá systémový kód
     */
    public static function fromFile(string $path): self
    {
        if (isset(self::$loaded[$path])) {
            return self::$loaded[$path];
        }
        $seed = JsoncParser::parseFile($path);
        if (!is_array($seed)) {
            throw new \RuntimeException('Item kinds seed file must contain a JSON array: ' . $path);
        }
        $entries = [];
        foreach ($seed as $entry) {
            if (!is_array($entry) || empty($entry['system_code'])) {
                throw new \RuntimeException('Invalid seed entry — missing system_code');
            }
            $entries[] = [
                'system_code' => (string) $entry['system_code'],
                'item_type'   => (int) ($entry['item_type'] ?? self::DEFAULT_ITEM_TYPE),
            ] + $entry;
        }
        return self::$loaded[$path] = new self($entries);
    }

    /**
     * @return list<array<string, mixed>> záznamy v pořadí souboru;
     *         `system_code` je řetězec, `item_type` celé číslo
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /** @return list<string> systémové kódy, každý jednou, v pořadí seedu */
    public function codes(): array
    {
        return array_values(array_unique(array_column($this->entries, 'system_code')));
    }

    /** @return list<string> systémové kódy druhů daného typu položky */
    public function codesForType(int $itemType): array
    {
        $codes = [];
        foreach ($this->entries as $entry) {
            if ($entry['item_type'] === $itemType) {
                $codes[$entry['system_code']] = true;
            }
        }
        return array_map('strval', array_keys($codes));
    }
}
