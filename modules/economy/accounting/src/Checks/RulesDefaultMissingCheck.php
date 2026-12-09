<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Checks;

use Shipard\Core\Alerts\AlertCheck;
use Shipard\Core\Alerts\AlertFinding;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Module\Economy\Accounting\AccountingRuleDocument;
use Shipard\Module\Economy\Accounting\AccountingRules;
use Shipard\Module\Economy\Accounting\AccountMaskResolver;

/**
 * Chybí výchozí pravidlo účtování (#197 D5, U22, U25) — předpis používá
 * syntetiku jako holou masku, ta najde víc než jednu aktivní analytiku
 * a syntetika nemá pravidlo bez podmínek, takže engine bere první analytiku
 * podle čísla. Jeden nález na syntetiku (`findingKey` = číslo syntetiky),
 * závažnost `info`.
 *
 * Masky dává {@see AccountingRules::ruleMasks()}: hlásí se jen syntetika
 * s holou maskou (první maska záznamu); delší masky a přesné účty ne —
 * výchozí pravidlo na ně nepůsobí (U26). Analytiky, které pokrývá delší
 * maska téže syntetiky (3149 → 314900), se nepočítají; stejně tak
 * analytiky, které jsou účtem živé účetní položky (typ Účetní položka) —
 * řádek s takovou položkou se účtuje přímo na její účet, bez masky
 * a pravidel. Syntetika musí
 * v rozvrhu existovat. Aktivní analytika = úroveň 4, stav Koncept /
 * V pořádku / V opravě, platná k dnešku. Výchozí pravidlo = živé pravidlo
 * bez hodnot všech podmínek, platné k dnešku.
 */
class RulesDefaultMissingCheck extends AlertCheck
{
    /** Stable tableId of economy_accounting_accounts. */
    private const SUBJECT_TABLE_ID = 412;

    private const LEVEL_SYNTHETIC = 3;
    private const LEVEL_ANALYTIC = 4;
    private const STATE_DELETED = 90;

    /** Typ položky Účetní položka (cfgItem `economy.items.itemTypes`). */
    private const ITEM_TYPE_ACC_ENTRY = 2;

    public function run(): array
    {
        $masks = array_filter(
            AccountingRules::ruleMasks($this->resolvedRules()),
            static fn (array $group): bool => $group['bare'] !== null,
        );
        if ($masks === []) {
            return [];
        }
        $existing = $this->loadSynthetics(array_map('strval', array_keys($masks)));
        $columns = $this->conditionColumns();
        $today = $this->today();

        $findings = [];
        foreach ($masks as $synthetic => $group) {
            $synthetic = (string) $synthetic;
            $syntheticId = $existing[$synthetic] ?? null;
            if ($syntheticId === null) {
                continue;
            }
            ['free' => $analytics, 'onItems' => $onItems] = $this->countActiveAnalytics($synthetic, $group['longer'], $today);
            if ($analytics < 2 || $this->hasDefaultRule($synthetic, $columns, $today)) {
                continue;
            }
            $mask = (string) $group['bare'];
            $findings[] = $this->finding(
                $synthetic,
                $syntheticId,
                $analytics,
                $onItems,
                $mask,
                $this->currentAccount($mask, $today),
            );
        }
        return $findings;
    }

    private function finding(
        string $synthetic,
        int $syntheticId,
        int $analytics,
        int $onItems,
        string $mask,
        ?string $current,
    ): AlertFinding {
        $cs = $this->language === 'cs';
        $title = $cs
            ? sprintf('Syntetický účet %s nemá výchozí pravidlo účtování', $synthetic)
            : sprintf('Synthetic account %s has no default accounting rule', $synthetic);
        $today = $current !== null
            ? ($cs ? sprintf(' Maska %s dnes vede na %s — první aktivní analytiku podle čísla.', $mask, $current)
                   : sprintf(' Mask %s now leads to %s — the first active analytic account by number.', $mask, $current))
            : '';
        $items = $onItems > 0
            ? ($cs ? sprintf(' Analytiky účetních položek (%d) se nepočítají — účtuje se na ně položkou.', $onItems)
                   : sprintf(' Analytic accounts of accounting items (%d) are not counted — items post to them directly.', $onItems))
            : '';
        $message = $cs
            ? sprintf('Účet %s má víc aktivních analytik (%d) a žádné pravidlo bez podmínek.%s%s '
                . 'Přidej výchozí pravidlo, ať je jasné, kam se účtuje.', $synthetic, $analytics, $items, $today)
            : sprintf('Account %s has several active analytic accounts (%d) and no rule without conditions.%s%s '
                . 'Add a default rule to make the target account explicit.', $synthetic, $analytics, $items, $today);

        return new AlertFinding(
            findingKey: $synthetic,
            title: $title,
            message: $message,
            severity: 'info',
            subjectTableId: self::SUBJECT_TABLE_ID,
            subjectRowId: $syntheticId,
            actions: [[
                'id'      => 'add_default_rule',
                'label'   => $cs ? 'Přidat výchozí pravidlo' : 'Add default rule',
                'kind'    => 'open_form',
                'variant' => 'primary',
                'primary' => true,
                'target'  => [
                    'table'  => AccountingRuleDocument::TABLE,
                    'mode'   => 'create',
                    'preset' => ['synthetic' => $synthetic],
                ],
            ]],
            context: [
                'synthetic'      => $synthetic,
                'mask'           => $mask,
                'analytics'      => $analytics,
                'itemAnalytics'  => $onItems,
                'currentAccount' => $current,
            ],
        );
    }

    /** @return list<string> sloupce podmínek pravidla */
    private function conditionColumns(): array
    {
        $conditions = $this->config->cfgItem(ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM);
        return array_values(array_map(
            static fn (array $condition): string => (string) $condition['ruleColumn'],
            is_array($conditions) ? $conditions : [],
        ));
    }

    // ── Čtení (přepsatelné v testech) ───────────────────────────────────────

    protected function today(): string
    {
        return date('Y-m-d');
    }

    /** @return array<string, mixed>|null */
    protected function resolvedRules(): ?array
    {
        return AccountingRules::resolve($this->config, $this->db->getDibiConnection());
    }

    /**
     * Syntetiky, které v rozvrhu existují (úroveň 3, mimo koš).
     *
     * @param list<string> $numbers
     * @return array<string, int> číslo → id
     */
    protected function loadSynthetics(array $numbers): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT [id], [number] FROM [economy_accounting_accounts]
             WHERE [number] IN %in AND [account_level] = %i AND [docState] <> %i',
            $numbers,
            self::LEVEL_SYNTHETIC,
            self::STATE_DELETED,
        ) as $row) {
            $out[(string) $row['number']] = (int) $row['id'];
        }
        return $out;
    }

    /**
     * Aktivní analytiky holé masky bez těch, které vybírá delší maska téže
     * syntetiky (`$excluded` — předpony, např. 3149). `free` = analytiky,
     * na které může vést maska; `onItems` = analytiky, které jsou účtem
     * živé účetní položky — do `free` se nepočítají.
     *
     * @param list<string> $excluded
     * @return array{free: int, onItems: int}
     */
    protected function countActiveAnalytics(string $synthetic, array $excluded, string $today): array
    {
        $args = [
            'SELECT COUNT(*) AS [total], COUNT(i.[account]) AS [onItems]
             FROM [economy_accounting_accounts] a
             LEFT JOIN (
                SELECT DISTINCT [accounting_account] AS [account] FROM [economy_items]
                WHERE [item_type] = %i AND [docState] IN %in AND [accounting_account] IS NOT NULL
             ) i ON i.[account] = a.[id]
             WHERE a.[number] LIKE %like~ AND a.[account_level] = %i AND a.[docState] IN %in
               AND (a.[valid_from] IS NULL OR a.[valid_from] <= %s) AND (a.[valid_to] IS NULL OR a.[valid_to] >= %s)',
            self::ITEM_TYPE_ACC_ENTRY,
            AccountingRuleDocument::LIVING_STATES,
            $synthetic,
            self::LEVEL_ANALYTIC,
            AccountingRuleDocument::LIVING_STATES,
            $today,
            $today,
        ];
        foreach ($excluded as $prefix) {
            $args[] = 'AND a.[number] NOT LIKE %like~';
            $args[] = $prefix;
        }
        $row = $this->db->fetchRow(...$args);
        $total = (int) ($row['total'] ?? 0);
        $onItems = (int) ($row['onItems'] ?? 0);
        return ['free' => $total - $onItems, 'onItems' => $onItems];
    }

    /** @param list<string> $columns */
    protected function hasDefaultRule(string $synthetic, array $columns, string $today): bool
    {
        $where = '';
        foreach ($columns as $column) {
            $where .= ' AND ([' . $column . '] IS NULL OR [' . $column . "] IN ('', '0'))";
        }
        return (int) $this->db->fetchSingle(
            'SELECT COUNT(*) FROM [economy_accounting_rules]
             WHERE [synthetic] = %s AND [docState] IN %in
               AND ([valid_from] IS NULL OR [valid_from] <= %s) AND ([valid_to] IS NULL OR [valid_to] >= %s)'
            . $where,
            $synthetic,
            AccountingRuleDocument::LIVING_STATES,
            $today,
            $today,
        ) > 0;
    }

    /** Účet, na který engine dnes vede masku bez pravidla. */
    protected function currentAccount(string $mask, string $today): ?string
    {
        return (new AccountMaskResolver($this->db->getDibiConnection()))->resolve($mask, $today)['number'] ?? null;
    }
}
