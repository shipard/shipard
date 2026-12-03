<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Utils\JsoncParser;

/**
 * Idempotentní seed standardní účtové osnovy do `economy_accounting_accounts`.
 *
 * Pro každý záznam v seed souboru:
 *   - existuje-li v DB záznam se stejným `number` (libovolný stav, včetně
 *     `V archívu` / `Smazáno`), nic neděláme — uživatel si účet mohl
 *     zarchivovat / upravit a nechceme mu ho přepisovat
 *   - jinak INSERT s is_system = 1, docState = 40 (V pořádku), docStateMain = 3
 *
 * Provisioner vkládá jen int hodnoty z enumů — nečte compiled config, takže
 * nemá závislost na pořadí kompilace. `account_level`/`g1`/`g2`/`g3` se
 * dopočítají z `number` přes `AccountDocument::deriveStructure()`.
 *
 * Kdy se doplňuje, říkají dva parametry vrstvy C — druh osnovy a doplňování
 * výchozí osnovy (`Core\Settings\AccountChartParameters`, #185 D90). Který
 * soubor patří kterému druhu, ví jen {@see self::forKind()} — volá ho
 * `DsUpgradeCommand`, `SetupController` i plnič převodu. Seed leží vedle
 * třídy v modulu, proto cesta nepotřebuje resolver modulů (#185 D84).
 *
 * {@see self::plan()} jen čte, co by {@see self::provision()} založil —
 * obě metody stojí na témže seznamu chybějících čísel. Vzor:
 * `ItemKindsProvisioner`.
 */
class AccountChartProvisioner
{
    /** Seed soubor výchozí osnovy podle druhu (`economy.accountChart`). */
    private const SEED_FILES = [
        'default' => 'accountChartDefault.jsonc',
        'npo'     => 'accountChartNpo.jsonc',
    ];

    /**
     * Záznamy seedu s ořezaným číslem podle cesty souboru — soubor se čte
     * jednou za proces (`plan()` se volá při každém čtení stavu převodu).
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private static array $seeds = [];

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly string $seedFilePath,
    ) {}

    /**
     * Cesta k seed souboru výchozí osnovy daného druhu; null = neznámý
     * druh, nebo soubor chybí.
     */
    public static function seedFile(string $kind): ?string
    {
        $file = self::SEED_FILES[$kind] ?? null;
        if ($file === null) {
            return null;
        }
        $path = dirname(__DIR__) . '/config/' . $file;
        return is_file($path) ? $path : null;
    }

    /** Provisioner výchozí osnovy daného druhu; null = seed soubor není ({@see self::seedFile()}). */
    public static function forKind(DataSourceConnection $db, string $kind): ?self
    {
        $seedFile = self::seedFile($kind);
        return $seedFile === null ? null : new self($db, $seedFile);
    }

    /**
     * Co by {@see self::provision()} založil — jen čte.
     *
     * @return list<string> čísla účtů seedu, která v rozvrhu chybí
     */
    public function plan(): array
    {
        return AccountProvisioning::missingNumbers($this->db, array_column($this->seed(), 'number'));
    }

    /**
     * Všechna čísla účtů seedu bez ohledu na rozvrh — jen čte soubor.
     * Převod podle nich pozná „založit“, které by s výchozí osnovou
     * kolidovalo (#185 D91).
     *
     * @return list<string> každé číslo jednou, v pořadí seedu
     */
    public function numbers(): array
    {
        return array_values(array_unique(array_column($this->seed(), 'number')));
    }

    /**
     * @return array{accountChart: array{created: int, existing: int}}
     */
    public function provision(): array
    {
        $missing = array_fill_keys($this->plan(), true);
        $created = 0;
        $existing = 0;

        foreach ($this->seed() as $entry) {
            $number = $entry['number'];
            if (!isset($missing[$number])) {
                $existing++;
                continue;
            }
            // Číslo, které je v seedu dvakrát, se zakládá jen jednou.
            unset($missing[$number]);

            // Enumy se vkládají jen pokud je klíč v seed záznamu přítomen.
            // account_kind MŮŽE být 0 (= Aktiva) a v tom případě se 0 vkládá;
            // costs_type / results_type se hodnotou 0 (= ---) do seedu nepíšou,
            // takže chybějící klíč → sloupec zůstane NULL.
            $enums = [];
            foreach (['account_kind', 'costs_type', 'results_type'] as $column) {
                if (array_key_exists($column, $entry)) {
                    $enums[$column] = (int) $entry[$column];
                }
            }

            AccountProvisioning::insert(
                $this->db,
                $number,
                (string) ($entry['name'] ?? $number),
                isset($entry['short_name']) ? (string) $entry['short_name'] : null,
                $enums,
            );
            $created++;
        }

        return ['accountChart' => ['created' => $created, 'existing' => $existing]];
    }

    /**
     * @return list<array<string, mixed>>
     * @throws \RuntimeException seed není pole, nebo záznam nemá číslo
     */
    private function seed(): array
    {
        if (isset(self::$seeds[$this->seedFilePath])) {
            return self::$seeds[$this->seedFilePath];
        }
        $seed = JsoncParser::parseFile($this->seedFilePath);
        if (!is_array($seed)) {
            throw new \RuntimeException('Account chart seed file must contain a JSON array: ' . $this->seedFilePath);
        }
        $entries = [];
        foreach ($seed as $entry) {
            if (!is_array($entry) || !isset($entry['number']) || trim((string) $entry['number']) === '') {
                throw new \RuntimeException('Invalid seed entry — missing number');
            }
            $entry['number'] = trim((string) $entry['number']);
            $entries[] = $entry;
        }
        return self::$seeds[$this->seedFilePath] = $entries;
    }
}
