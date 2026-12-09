<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting\Checks;

use Shipard\Core\Accounting\RuleDescription;
use Shipard\Core\Alerts\AlertCheck;
use Shipard\Core\Alerts\AlertFinding;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Module\Economy\Accounting\AccountingRuleDocument;
use Shipard\Module\Economy\Accounting\RuleProblem;
use Shipard\Module\Economy\Accounting\RuleReferenceCheck;

/**
 * Neplatné pravidlo účtování (#197 D9, U18, U22) — živé pravidlo, jehož
 * odkaz neplatí: cíl není aktivní analytický účet (archivovaný, smazaný),
 * má jinou povahu, syntetika v rozvrhu chybí, hodnota podmínky chybí nebo
 * je v koši ({@see RuleReferenceCheck::problems()}, táž kontrola jako při
 * uložení pravidla), nebo cíl k dnešku neplatí, zatímco pravidlo platí dál
 * ({@see RuleReferenceCheck::targetExpired()}). Jeden nález na pravidlo
 * (`findingKey` = id).
 */
class RulesInvalidCheck extends AlertCheck
{
    /** Stable tableId of economy_accounting_rules. */
    private const SUBJECT_TABLE_ID = 492;

    private const EXPIRED = 'target_expired';

    public function run(): array
    {
        $rules = $this->loadLivingRules();
        if ($rules === []) {
            return [];
        }
        $conditions = $this->conditions();
        $check = $this->referenceCheck();
        $today = $this->today();

        $invalid = [];
        foreach ($rules as $rule) {
            $problems = $check->problems($rule, $conditions);
            if ($problems !== []) {
                $invalid[] = [$rule, $problems[0]->code, $problems[0]->column];
            } elseif ($check->targetExpired($rule, $today)) {
                $invalid[] = [$rule, self::EXPIRED, 'account'];
            }
        }
        if ($invalid === []) {
            return [];
        }

        $sentences = $this->sentences(array_column($invalid, 0));
        $findings = [];
        foreach ($invalid as [$rule, $code, $column]) {
            $findings[] = $this->finding($rule, $sentences[(int) $rule['id']] ?? '', $code, $column, $conditions);
        }
        return $findings;
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, array<string, mixed>> $conditions
     */
    private function finding(array $rule, string $sentence, string $code, string $column, array $conditions): AlertFinding
    {
        $id = (int) $rule['id'];
        $synthetic = (string) ($rule['synthetic'] ?? '');
        $cs = $this->language === 'cs';
        $reason = $this->reason($code, $column, $synthetic, $conditions);
        $consequence = $cs
            ? 'Doklady, na které pravidlo dopadne, skončí s chybou účtování.'
            : 'Documents the rule applies to end up with an accounting error.';

        return new AlertFinding(
            findingKey: (string) $id,
            title: $cs
                ? sprintf('Neplatné pravidlo účtování pro %s', $synthetic)
                : sprintf('Invalid accounting rule for %s', $synthetic),
            message: trim(($sentence !== '' ? $sentence . '. ' : '') . $reason . ' '
                . ($code === RuleProblem::CONDITION_VALUE_INVALID ? '' : $consequence)),
            severity: 'warning',
            subjectTableId: self::SUBJECT_TABLE_ID,
            subjectRowId: $id,
            actions: [[
                'id'      => 'open_rule',
                'label'   => $cs ? 'Otevřít pravidlo' : 'Open rule',
                'kind'    => 'open_form',
                'variant' => 'primary',
                'primary' => true,
                'target'  => ['table' => AccountingRuleDocument::TABLE, 'mode' => 'edit', 'id' => $id],
            ]],
            context: ['code' => $code, 'column' => $column, 'synthetic' => $synthetic],
        );
    }

    /** @param array<string, array<string, mixed>> $conditions */
    private function reason(string $code, string $column, string $synthetic, array $conditions): string
    {
        $cs = $this->language === 'cs';
        return match ($code) {
            RuleProblem::SYNTHETIC_NOT_FOUND => $cs
                ? sprintf('Syntetický účet %s v účtovém rozvrhu není.', $synthetic)
                : sprintf('Synthetic account %s is not in the chart of accounts.', $synthetic),
            RuleProblem::ACCOUNT_INVALID => $cs
                ? 'Cílový účet není aktivní analytický účet rozvrhu — je archivovaný nebo smazaný.'
                : 'The target account is not an active analytic account — it is archived or deleted.',
            RuleProblem::ACCOUNT_KIND_MISMATCH => $cs
                ? sprintf('Cílový účet má jinou povahu než syntetický účet %s.', $synthetic)
                : sprintf('The target account has a different kind than synthetic account %s.', $synthetic),
            RuleProblem::CONDITION_VALUE_INVALID => $cs
                ? sprintf('Hodnota podmínky „%s“ neexistuje nebo je v koši — pravidlo se nepoužije.', $this->conditionName($column, $conditions))
                : sprintf('The value of condition "%s" does not exist or is in the trash — the rule is never used.', $this->conditionName($column, $conditions)),
            self::EXPIRED => $cs
                ? 'Platnost cílového účtu skončila, pravidlo ale platí dál.'
                : 'The target account is no longer valid, but the rule still is.',
            default => $cs ? 'Pravidlo nemá vyplněný účet.' : 'The rule has no account.',
        };
    }

    /** @param array<string, array<string, mixed>> $conditions */
    private function conditionName(string $column, array $conditions): string
    {
        foreach ($conditions as $id => $condition) {
            if (($condition['ruleColumn'] ?? null) === $column) {
                return (string) ($condition['name'] ?? $id);
            }
        }
        return $column;
    }

    /** @return array<string, array<string, mixed>> */
    private function conditions(): array
    {
        $conditions = $this->config->cfgItem(ConfigCompiler::ACCOUNTING_RULE_CONDITIONS_ITEM);
        return is_array($conditions) ? $conditions : [];
    }

    // ── Čtení (přepsatelné v testech) ───────────────────────────────────────

    protected function today(): string
    {
        return date('Y-m-d');
    }

    protected function referenceCheck(): RuleReferenceCheck
    {
        return new RuleReferenceCheck($this->db->getDibiConnection(), $this->config);
    }

    /** @return list<array<string, mixed>> */
    protected function loadLivingRules(): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM [economy_accounting_rules] WHERE [docState] IN %in ORDER BY [synthetic], [id]',
            AccountingRuleDocument::LIVING_STATES,
        );
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @return array<int, string>
     */
    protected function sentences(array $rules): array
    {
        return RuleDescription::fromConfig($this->config, $this->language)
            ->describeAll($rules, $this->db->getDibiConnection());
    }
}
