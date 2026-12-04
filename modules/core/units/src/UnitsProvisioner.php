<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Units;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Utils\JsoncParser;

/**
 * Idempotentní seed systémových jednotek do tabulky `core_units`.
 *
 * Pro každý záznam v `unitsSeed.jsonc`:
 *   - existuje-li v DB záznam se stejným `system_code` (libovolný stav,
 *     včetně `V archívu` / `Smazáno`), nic neděláme — uživatel si jednotku
 *     mohl zarchivovat a nechceme mu ji znovu obnovovat
 *   - jinak INSERT s docState = 40 (V pořádku), docStateMain = 3
 *
 * Volá se z `DsUpgradeCommand` a z plniče výchozích dat převodu
 * (`UnitsFill`, #185 D105). Vzor: `MailRouterProvisioner`.
 */
class UnitsProvisioner
{
    /**
     * Záznamy seedu podle cesty souboru — soubor se čte jednou za proces
     * ({@see self::plan()} se volá při každém čtení stavu plánu převodu).
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private static array $seeds = [];

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly string $seedFilePath,
    ) {}

    /** Cesta k seedu systémových jednotek modulu; null = soubor chybí. */
    public static function defaultSeedFile(): ?string
    {
        $path = dirname(__DIR__) . '/config/unitsSeed.jsonc';
        return is_file($path) ? $path : null;
    }

    /** Provisioner nad seedem modulu; null = seed soubor není. */
    public static function forDefaultSeed(DataSourceConnection $db): ?self
    {
        $seedFile = self::defaultSeedFile();
        return $seedFile === null ? null : new self($db, $seedFile);
    }

    /**
     * Co by {@see self::provision()} založil — jen čte (#185 D105), jedním
     * dotazem. Jednotka, kterou tabulka má v jakémkoli stavu (i v archivu
     * nebo v koši), nechybí.
     *
     * @return list<string> systémové kódy seedu, které v tabulce chybí
     */
    public function plan(): array
    {
        $codes = array_column($this->seed(), 'system_code');
        if ($codes === []) {
            return [];
        }
        $existing = [];
        foreach ($this->db->fetchAll('SELECT system_code FROM core_units WHERE system_code IN %in', $codes) as $row) {
            $existing[strtolower((string) $row['system_code'])] = true;
        }
        return array_values(array_filter(
            $codes,
            static fn (string $code): bool => !isset($existing[strtolower($code)]),
        ));
    }

    /**
     * @return array{units: array{created: int, existing: int}}
     */
    public function provision(): array
    {
        $missing = array_fill_keys($this->plan(), true);
        $created = 0;
        $existing = 0;

        foreach ($this->seed() as $entry) {
            $code = $entry['system_code'];
            if (!isset($missing[$code])) {
                $existing++;
                continue;
            }

            $this->db->insertRow('core_units', [
                'name'         => (string) ($entry['name:cs'] ?? $entry['name'] ?? $code),
                'shortcut'     => (string) ($entry['shortcut'] ?? ''),
                'system_code'  => $code,
                'quantity'     => (string) ($entry['quantity'] ?? 'other'),
                'coefficient'  => $entry['coefficient'] ?? null,
                'is_base'      => !empty($entry['is_base']) ? 1 : 0,
                'docState'     => 40,
                'docStateMain' => 3,
            ]);
            // Kód, který je v seedu dvakrát, se zakládá jen jednou.
            unset($missing[$code]);
            $created++;
        }

        return ['units' => ['created' => $created, 'existing' => $existing]];
    }

    /**
     * @return list<array<string, mixed>> záznamy seedu, `system_code` jako řetězec
     * @throws \RuntimeException seed není pole, nebo záznam nemá systémový kód
     */
    private function seed(): array
    {
        if (isset(self::$seeds[$this->seedFilePath])) {
            return self::$seeds[$this->seedFilePath];
        }
        $seed = JsoncParser::parseFile($this->seedFilePath);
        if (!is_array($seed)) {
            throw new \RuntimeException('Units seed file must contain a JSON array: ' . $this->seedFilePath);
        }
        $entries = [];
        foreach ($seed as $entry) {
            if (!is_array($entry) || empty($entry['system_code'])) {
                throw new \RuntimeException('Invalid seed entry — missing system_code');
            }
            $entries[] = ['system_code' => (string) $entry['system_code']] + $entry;
        }
        return self::$seeds[$this->seedFilePath] = $entries;
    }
}
