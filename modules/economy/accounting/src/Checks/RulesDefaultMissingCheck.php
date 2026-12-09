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
 * maska téže syntetiky (3149 → 314900), se nepočítají. Syntetika musí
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
            $analytics = $this->countActiveAnalytics($synthetic, $group['longer'], $today);
            if ($analytics < 2 || $this->hasDefaultRule($synthetic, $columns, $today)) {
                continue;
            }
            $mask = (string) $group['bare'];
            $findings[] = $this->finding($synthetic, $syntheticId, $analytics, $mask, $this->currentAccount($mask, $today));
        }
        return $findings;
    }

    private function finding(string $synthetic, int $syntheticId, int $analytics, string $mask, ?string $current): AlertFinding
    {
        $cs = $this->language === 'cs';
        $title = $cs
            ? sprintf('Syntetický účet %s nemá výchozí pravidlo účtování', $synthetic)
            : sprintf('Synthetic account %s has no default accounting rule', $synthetic);
        $today = $current !== null
            ? ($cs ? sprintf(' Maska %s dnes vede na %s — první aktivní analytiku podle čísla.', $mask, $current)
                   : sprintf(' Mask %s now leads to %s — the first active analytic account by number.', $mask, $current))
            : '';
        $message = $cs
            ? sprintf('Účet %s má víc aktivních analytik (%d) a žádné pravidlo bez podmínek.%s '
                . 'Přidej výchozí pravidlo, ať je jasné, kam se účtuje.', $synthetic, $analytics, $today)
            : sprintf('Account %s has several active analytic accounts (%d) and no rule without conditions.%s '
                . 'Add a default rule to make the target account explicit.', $synthetic, $analytics, $today);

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
     * syntetiky (`$excluded` — předpony, např. 3149).
     *
     * @param list<string> $excluded
     */
    protected function countActiveAnalytics(string $synthetic, array $excluded, string $today): int
    {
        $args = [
            'SELECT COUNT(*) FROM [economy_accounting_accounts]
             WHERE [number] LIKE %like~ AND [account_level] = %i AND [docState] IN %in
               AND ([valid_from] IS NULL OR [valid_from] <= %s) AND ([valid_to] IS NULL OR [valid_to] >= %s)',
            $synthetic,
            self::LEVEL_ANALYTIC,
            AccountingRuleDocument::LIVING_STATES,
            $today,
            $today,
        ];
        foreach ($excluded as $prefix) {
            $args[] = 'AND [number] NOT LIKE %like~';
            $args[] = $prefix;
        }
        return (int) $this->db->fetchSingle(...$args);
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
