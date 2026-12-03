<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accbal;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Utils\JsoncParser;

/**
 * Idempotentní seed standardních saldokont (skupiny + jejich účty) do
 * economy_accbal_balances / economy_accbal_balance_accounts.
 *
 * Idempotence dle `code` skupiny: existuje-li balance se stejným `code`
 * (libovolný stav, vč. archivu/koše), skupina ani její účty se **nepřepisují**
 * — uživatel si je mohl upravit. Doplní se jen účty seedu, které ve skupině
 * chybí (klíč account_number + acc_side + bal_side + modify_sign; #72 D6
 * přidal 315 do Pohledávek a existující DS ho potřebují dostat). Nová
 * skupina = INSERT skupiny (docState 40 / docStateMain 3) + INSERT účtů.
 *
 * Dvě varianty seedu (#69 D18): **výchozí** = seed jak je (sign-pravidla
 * dobropisů `creditNoteRule`, částky Kladné); **legacy** = importovaný DS
 * (`skipProvisioning`): řádky `creditNoteRule` se nezakládají a zbylé
 * řádky dostanou částky Všechny (0), dobropis zůstává záporně ve své
 * skupině jako ve starém systému. Varianta se zapíše do
 * `provisioning_variant` skupiny a řídí doplňování: do legacy skupiny
 * se `creditNoteRule` řádky nikdy nedoplní (přepnutí na výchozí chování
 * je ruční úkon účetní na přelomu roku, docs/accbal.md §3.2).
 *
 * Volá se z DsUpgradeCommand a z plniče saldokont převodu.
 * {@see self::plan()} jen čte, co by {@see self::provision()} založil —
 * obě stojí na {@see self::todo()}. Vzor: AccountChartProvisioner.
 */
class BalancesProvisioner
{
    public const VARIANT_LEGACY = 'legacy';

    /** @var list<array<string, mixed>>|null skupiny seedu — soubor se čte jednou */
    private ?array $seed = null;

    /** Seed výchozích saldokont — leží vedle třídy v modulu. */
    private const DEFAULT_SEED = 'balancesDefault.cz.jsonc';

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly string $seedFilePath,
    ) {}

    /** Cesta k seed souboru výchozích saldokont; null = soubor chybí. */
    public static function defaultSeedFile(): ?string
    {
        $path = dirname(__DIR__) . '/config/' . self::DEFAULT_SEED;
        return is_file($path) ? $path : null;
    }

    /**
     * Provisioner nad výchozím seedem — jediné místo cesty, volá ho
     * `DsUpgradeCommand` i plnič převodu (#185 D87); null = seed není.
     */
    public static function forDefaultSeed(DataSourceConnection $db): ?self
    {
        $seedFile = self::defaultSeedFile();
        return $seedFile === null ? null : new self($db, $seedFile);
    }

    /**
     * Co by {@see self::provision()} založil — jen čte (#185 D84).
     *
     * @return array{groups: list<string>, accounts: array<string, int>}
     *         kódy skupin, které chybí, a kód existující skupiny → kolik
     *         řádků seedu jí chybí
     */
    public function plan(bool $createGroups = true, bool $legacy = false): array
    {
        $groups = [];
        $accounts = [];
        foreach ($this->todo($createGroups, $legacy) as $item) {
            if ($item['balanceId'] === null) {
                $groups[] = $item['code'];
            } elseif ($item['accounts'] !== []) {
                $accounts[$item['code']] = count($item['accounts']);
            }
        }
        return ['groups' => $groups, 'accounts' => $accounts];
    }

    /**
     * @param bool $createGroups false = jen doplnit chybějící účty do existujících
     *        skupin, nové skupiny nezakládat.
     * @param bool $legacy nové skupiny ve variantě legacy (bez creditNoteRule,
     *        částky Všechny); existující skupiny se řídí svým `provisioning_variant`.
     * @return array{balances: array{created: int, existing: int}, accounts: array{added: int}}
     */
    public function provision(bool $createGroups = true, bool $legacy = false): array
    {
        $created = 0;
        $existing = 0;
        $addedAccounts = 0;

        foreach ($this->todo($createGroups, $legacy) as $item) {
            $code = $item['code'];
            $group = $item['group'];
            if ($item['balanceId'] !== null) {
                // Existující skupina se nepřepisuje — jen jí přibudou chybějící řádky.
                $existing++;
                $sort = $item['maxSort'];
                foreach ($item['accounts'] as $acc) {
                    $sort += 10;
                    $this->insertAccount($item['balanceId'], $code, $acc, $sort, $item['legacy']);
                    $addedAccounts++;
                }
                continue;
            }

            $balanceId = $this->db->insertRow('economy_accbal_balances', [
                'code'                 => $code,
                'name'                 => (string) ($group['name'] ?? $code),
                'short_name'           => isset($group['short_name']) ? (string) $group['short_name'] : null,
                'sort_order'           => (int) ($group['sort_order'] ?? 0),
                'show_in_navigation'   => !empty($group['show_in_navigation']) ? 1 : 0,
                // Enginový kontrakt skupiny (#79 D3a) — jen při založení,
                // existující skupina se nepřepisuje.
                'payment_category'     => self::category($group['payment_category'] ?? null),
                'closing_category'     => self::category($group['closing_category'] ?? null),
                'provisioning_variant' => $legacy ? self::VARIANT_LEGACY : null,
                'docState'             => 40,
                'docStateMain'         => 3,
            ]);

            $accSort = 0;
            foreach ($item['accounts'] as $acc) {
                $accSort += 10;
                $this->insertAccount($balanceId, $code, $acc, $accSort, $legacy);
            }

            $created++;
        }

        return [
            'balances' => ['created' => $created, 'existing' => $existing],
            'accounts' => ['added' => $addedAccounts],
        ];
    }

    /**
     * Co se má se skupinami seedu stát — společný základ {@see self::plan()}
     * a {@see self::provision()}, dva dotazy bez ohledu na počet skupin.
     *
     * Existující skupina (`balanceId`): `accounts` = řádky seedu, které v ní
     * chybí. Klíč je věcný — (account_number, acc_side, bal_side,
     * modify_sign), znaménko částek do klíče nepatří (uživatel ho mohl
     * přenastavit). Legacy skupina (`provisioning_variant`) creditNoteRule
     * řádky nedostane a doplněné řádky mají částky Všechny.
     *
     * Nová skupina (`balanceId` null, jen s `$createGroups`): `accounts`
     * = všechny řádky seedu, ve variantě legacy bez creditNoteRule.
     *
     * @return list<array{code: string, group: array<string, mixed>, balanceId: int|null, legacy: bool, maxSort: int, accounts: list<array<string, mixed>>}>
     */
    private function todo(bool $createGroups, bool $legacy): array
    {
        $seed = $this->seed();
        $codes = array_column($seed, 'code');

        $stored = [];
        foreach ($codes === [] ? [] : $this->db->fetchAll(
            'SELECT id, code, provisioning_variant FROM economy_accbal_balances WHERE code IN %in',
            $codes,
        ) as $row) {
            $stored[self::codeKey((string) $row['code'])] ??= $row;
        }

        $keys = [];
        $maxSort = [];
        $ids = array_map(static fn (array $row): int => (int) $row['id'], array_values($stored));
        foreach ($ids === [] ? [] : $this->db->fetchAll(
            'SELECT balance, account_number, acc_side, bal_side, modify_sign, sort_order
             FROM economy_accbal_balance_accounts WHERE balance IN %in',
            $ids,
        ) as $row) {
            $balanceId = (int) $row['balance'];
            $keys[$balanceId][$this->accountKey($row)] = true;
            $maxSort[$balanceId] = max($maxSort[$balanceId] ?? 0, (int) ($row['sort_order'] ?? 0));
        }

        $todo = [];
        foreach ($seed as $group) {
            $code = $group['code'];
            $row = $stored[self::codeKey($code)] ?? null;
            if ($row === null) {
                if (!$createGroups) {
                    continue;
                }
                // Skupina seedu, kterou seed uvádí dvakrát, se zakládá jednou.
                $stored[self::codeKey($code)] = false;
                $todo[] = [
                    'code'      => $code,
                    'group'     => $group,
                    'balanceId' => null,
                    'legacy'    => $legacy,
                    'maxSort'   => 0,
                    'accounts'  => array_values(array_filter(
                        $group['accounts'],
                        static fn (array $acc): bool => !($legacy && self::isCreditNoteRule($acc)),
                    )),
                ];
                continue;
            }
            if ($row === false) {
                continue;
            }

            $balanceId = (int) $row['id'];
            $groupLegacy = ($row['provisioning_variant'] ?? null) === self::VARIANT_LEGACY;
            $missing = [];
            foreach ($group['accounts'] as $acc) {
                $key = $this->accountKey($acc);
                if (isset($keys[$balanceId][$key]) || ($groupLegacy && self::isCreditNoteRule($acc))) {
                    continue;
                }
                $keys[$balanceId][$key] = true;
                $missing[] = $acc;
            }
            $todo[] = [
                'code'      => $code,
                'group'     => $group,
                'balanceId' => $balanceId,
                'legacy'    => $groupLegacy,
                'maxSort'   => $maxSort[$balanceId] ?? 0,
                'accounts'  => $missing,
            ];
        }
        return $todo;
    }

    /**
     * Skupiny seedu s ořezaným kódem a ověřenými řádky — soubor se čte jednou.
     *
     * @return list<array<string, mixed>>
     * @throws \RuntimeException seed není pole, skupina nemá kód, nebo řádek nemá účet
     */
    private function seed(): array
    {
        if ($this->seed !== null) {
            return $this->seed;
        }
        $seed = JsoncParser::parseFile($this->seedFilePath);
        if (!is_array($seed)) {
            throw new \RuntimeException('Balances seed file must contain a JSON array: ' . $this->seedFilePath);
        }
        $groups = [];
        foreach ($seed as $group) {
            if (!is_array($group) || !isset($group['code']) || trim((string) $group['code']) === '') {
                throw new \RuntimeException('Invalid balances seed entry — missing code');
            }
            $code = trim((string) $group['code']);
            $accounts = is_array($group['accounts'] ?? null) ? array_values($group['accounts']) : [];
            foreach ($accounts as $acc) {
                if (!is_array($acc) || trim((string) ($acc['account_number'] ?? '')) === '') {
                    throw new \RuntimeException("Invalid account entry in balance '{$code}' — missing account_number");
                }
            }
            $group['code'] = $code;
            $group['accounts'] = $accounts;
            $groups[] = $group;
        }
        return $this->seed = $groups;
    }

    /** Kód skupiny se hledá bez ohledu na velikost písmen — jako původní dotaz na jeden kód. */
    private static function codeKey(string $code): string
    {
        return strtolower($code);
    }

    /** @param array<string, mixed> $acc */
    private function accountKey(array $acc): string
    {
        return implode('|', [
            trim((string) ($acc['account_number'] ?? '')),
            (int) ($acc['acc_side'] ?? 0),
            (int) ($acc['bal_side'] ?? 0),
            !empty($acc['modify_sign']) ? 1 : 0,
        ]);
    }

    /** Kategorie předpisu ze seedu: prázdná → NULL. */
    private static function category(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value !== '' ? $value : null;
    }

    /** Sign-pravidlo dobropisu v seedu (`creditNoteRule: true`). */
    public static function isCreditNoteRule(mixed $acc): bool
    {
        return is_array($acc) && !empty($acc['creditNoteRule']);
    }

    /** @param array<string, mixed> $acc */
    private function insertAccount(int $balanceId, string $code, mixed $acc, int $defaultSort, bool $legacy = false): void
    {
        if (!is_array($acc) || trim((string) ($acc['account_number'] ?? '')) === '') {
            throw new \RuntimeException("Invalid account entry in balance '{$code}' — missing account_number");
        }
        $this->db->insertRow('economy_accbal_balance_accounts', [
            'balance'        => $balanceId,
            'account_number' => trim((string) $acc['account_number']),
            'acc_side'       => (int) ($acc['acc_side'] ?? 0),
            // Legacy: bez sign-pravidel musí řádek brát i záporné částky.
            'amounts_sign'   => $legacy ? 0 : (int) ($acc['amounts_sign'] ?? 0),
            'bal_side'       => (int) ($acc['bal_side'] ?? 0),
            'modify_sign'    => !empty($acc['modify_sign']) ? 1 : 0,
            'note'           => isset($acc['note']) ? (string) $acc['note'] : null,
            'sort_order'     => (int) ($acc['sort_order'] ?? $defaultSort),
            'docState'       => 40,
            'docStateMain'   => 3,
        ]);
    }
}
