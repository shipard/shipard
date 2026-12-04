<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Items;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Utils\JsoncParser;

/**
 * Idempotentní seed systémových druhů položek do tabulky `economy_items_kinds`.
 * Stejný pattern jako `UnitsProvisioner` — `system_code` je marker systémového záznamu.
 *
 * Systémový druh vzniká i s kódem (přirozený klíč, #185 D105) rovným
 * systémovému kódu. Druh seedu se bere jako existující, když ho v tabulce
 * drží řádek se stejným `system_code` **nebo se stejným kódem** — v jakémkoli
 * stavu. Kód může držet druh převzatý převodem (typ zdroje `service`
 * založený ze zdroje): druhý řádek s týmž kódem unikátní index nedovolí
 * a existující řádek provisioner nemění.
 *
 * Volá se z `DsUpgradeCommand` a z plniče výchozích dat převodu
 * (`ItemKindsFill`).
 */
class ItemKindsProvisioner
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

    /** Cesta k seedu systémových druhů modulu; null = soubor chybí. */
    public static function defaultSeedFile(): ?string
    {
        $path = dirname(__DIR__) . '/config/itemKindsSeed.jsonc';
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
     * dotazem. Druh, který tabulka má v jakémkoli stavu (i v archivu nebo
     * v koši), nechybí; stejně tak druh, jehož kód drží jiný řádek.
     *
     * @return list<string> systémové kódy seedu, které v tabulce chybí
     */
    public function plan(): array
    {
        $codes = $this->codes();
        if ($codes === []) {
            return [];
        }
        $existing = [];
        $rows = $this->db->fetchAll(
            'SELECT system_code, code FROM economy_items_kinds WHERE system_code IN %in OR code IN %in',
            $codes,
            $codes,
        );
        foreach ($rows as $row) {
            foreach (['system_code', 'code'] as $column) {
                if (($row[$column] ?? null) !== null && $row[$column] !== '') {
                    $existing[strtolower((string) $row[$column])] = true;
                }
            }
        }
        return array_values(array_filter(
            $codes,
            static fn (string $code): bool => !isset($existing[strtolower($code)]),
        ));
    }

    /**
     * Systémové kódy seedu bez ohledu na tabulku — jen čte soubor. Jsou to
     * zároveň kódy (přirozené klíče) systémových druhů; převod podle nich
     * pozná „založit“, které by s výchozími druhy kolidovalo (#185 D91).
     *
     * @return list<string> každý kód jednou, v pořadí seedu
     */
    public function codes(): array
    {
        return array_values(array_unique(array_column($this->seed(), 'system_code')));
    }

    /**
     * @return array{kinds: array{created: int, existing: int}}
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

            $this->db->insertRow('economy_items_kinds', [
                'name'         => (string) ($entry['name:cs'] ?? $entry['name'] ?? $code),
                'item_type'    => (int) ($entry['item_type'] ?? 3),
                'system_code'  => $code,
                'code'         => $code,
                'docState'     => 40,
                'docStateMain' => 3,
            ]);
            // Kód, který je v seedu dvakrát, se zakládá jen jednou.
            unset($missing[$code]);
            $created++;
        }

        return ['kinds' => ['created' => $created, 'existing' => $existing]];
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
            throw new \RuntimeException('Item kinds seed file must contain a JSON array: ' . $this->seedFilePath);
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
