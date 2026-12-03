<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModulePathResolver;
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
 * `DsUpgradeCommand` i `SetupController`. Vzor: `ItemKindsProvisioner`.
 */
class AccountChartProvisioner
{
    public const MODULE = 'economy.accounting';

    /** Seed soubor výchozí osnovy podle druhu (`economy.accountChart`). */
    private const SEED_FILES = [
        'default' => 'accountChartDefault.jsonc',
        'npo'     => 'accountChartNpo.jsonc',
    ];

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly string $seedFilePath,
    ) {}

    /**
     * Cesta k seed souboru výchozí osnovy daného druhu; null = neznámý
     * druh, modul mimo kořeny, nebo soubor chybí.
     */
    public static function seedFile(ModulePathResolver $modules, string $kind): ?string
    {
        $file = self::SEED_FILES[$kind] ?? null;
        $modulePath = $modules->getPath(self::MODULE);
        if ($file === null || $modulePath === null) {
            return null;
        }
        $path = $modulePath . '/config/' . $file;
        return is_file($path) ? $path : null;
    }

    /** Provisioner výchozí osnovy daného druhu; null = seed soubor není ({@see self::seedFile()}). */
    public static function forKind(DataSourceConnection $db, ModulePathResolver $modules, string $kind): ?self
    {
        $seedFile = self::seedFile($modules, $kind);
        return $seedFile === null ? null : new self($db, $seedFile);
    }

    /**
     * @return array{accountChart: array{created: int, existing: int}}
     */
    public function provision(): array
    {
        $seed = JsoncParser::parseFile($this->seedFilePath);
        if (!is_array($seed)) {
            throw new \RuntimeException('Account chart seed file must contain a JSON array: ' . $this->seedFilePath);
        }

        $created = 0;
        $existing = 0;

        foreach ($seed as $entry) {
            if (!is_array($entry) || !isset($entry['number']) || trim((string) $entry['number']) === '') {
                throw new \RuntimeException('Invalid seed entry — missing number');
            }

            $number = trim((string) $entry['number']);
            $row = $this->db->fetchRow(
                'SELECT id FROM economy_accounting_accounts WHERE number = %s',
                $number,
            );
            if ($row !== null) {
                $existing++;
                continue;
            }

            $structure = AccountDocument::deriveStructure($number);

            $values = [
                'number'        => $number,
                'name'          => (string) ($entry['name'] ?? $number),
                'short_name'    => isset($entry['short_name']) ? (string) $entry['short_name'] : null,
                'account_level' => $structure['account_level'],
                'g1'            => $structure['g1'],
                'g2'            => $structure['g2'],
                'g3'            => $structure['g3'],
                'is_system'     => 1,
                'docState'      => 40,
                'docStateMain'  => 3,
            ];

            // Enumy se vkládají jen pokud je klíč v seed záznamu přítomen.
            // account_kind MŮŽE být 0 (= Aktiva) a v tom případě se 0 vkládá;
            // costs_type / results_type se hodnotou 0 (= ---) do seedu nepíšou,
            // takže chybějící klíč → sloupec zůstane NULL.
            if (array_key_exists('account_kind', $entry)) {
                $values['account_kind'] = (int) $entry['account_kind'];
            }
            if (array_key_exists('costs_type', $entry)) {
                $values['costs_type'] = (int) $entry['costs_type'];
            }
            if (array_key_exists('results_type', $entry)) {
                $values['results_type'] = (int) $entry['results_type'];
            }

            $this->db->insertRow('economy_accounting_accounts', $values);
            $created++;
        }

        return ['accountChart' => ['created' => $created, 'existing' => $existing]];
    }
}
