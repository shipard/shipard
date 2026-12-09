<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

use Shipard\Core\Accounting\RuleDescription;
use Shipard\Core\Database\RecordPattern;
use Shipard\Core\Form\FormDefinition;
use Shipard\Core\Form\RecalculateResult;
use Shipard\Core\Form\TableForm;
use Shipard\Core\Form\TabBuilder;

/**
 * Formulář pravidla účtování (#197 U16). Nahoře věta pravidla, která se
 * obnovuje přepočtem; pole podmínek **podle deklarací**
 * `economy.accounting.ruleConditions` — lookup u podmínky s `lookup: true`,
 * jinak select nad tabulkou nebo cfgItemem. Nový záznam smí dostat výchozí
 * hodnoty z odkazu (`?defaults[synthetic]=602&defaults[item_kind]=5`).
 */
class AccountingRuleForm extends TableForm
{
    /** Stav Smazáno — volby selectů ho vynechávají. */
    private const STATE_DELETED = 90;

    public function buildFormDefinition(array $data, bool $isNew): FormDefinition
    {
        $rule = $this->tab('rule', $this->defaultGeneralTabLabel())
            ->section(title: 'Pravidlo')
                ->col();
        $sentence = $this->sentence($data);
        if ($sentence !== null) {
            $rule->content([['type' => 'notice', 'tone' => 'info', 'text' => $sentence]]);
        }
        $rule
                    ->select('synthetic', options: $this->syntheticOptions(), required: true, triggers: 'reload')
                    ->lookup(
                        'account',
                        table: 'economy_accounting_accounts',
                        filter: ['account_level' => 4],
                        required: true,
                        triggers: 'reload',
                        hint: $this->formText(
                            'economy.accounting.formTexts',
                            'rule.accountHint',
                            'Active analytic account of the same account kind as the synthetic account; it may lie under another synthetic account (311 → 315xxx).',
                        ),
                    )
            ->section(title: 'Podmínky')
                ->col()
                    ->content([['type' => 'hint', 'text' => $this->formText(
                        'economy.accounting.formTexts',
                        'rule.conditionsHint',
                        'Fill in only the conditions that must hold — an empty condition applies to any value. A rule without conditions is the default account of the synthetic account. When more rules apply, the more specific one wins: item › item kind › operation › document kind › person › document type › currency.',
                    )]]);
        $this->conditionFields($rule);
        $rule
            ->section(title: 'Platnost')
                ->col()
                    ->date('valid_from', triggers: 'reload')
                    ->date('valid_to', triggers: 'reload')
                    ->textarea('note');

        return new FormDefinition(
            table: $this->table,
            title: 'Pravidlo účtování',
            titleNew: 'Nové pravidlo účtování',
            tabs: [$rule->build()],
        );
    }

    /** Přepočet jen obnoví větu pravidla. */
    public function recalculate(string $changedColumn, array $data): RecalculateResult
    {
        return new RecalculateResult($this->buildFormDefinition($data, empty($data['id'])), $data);
    }

    /** Pole podmínek v pořadí přednosti (cfgItem je seřazený podle priority). */
    private function conditionFields(TabBuilder $builder): void
    {
        foreach ($this->conditions() as $conditionId => $condition) {
            $column = (string) ($condition['ruleColumn'] ?? '');
            if ($column === '') {
                continue;
            }
            $label = (string) ($condition['name'] ?? $conditionId);
            if (isset($condition['table']) && !empty($condition['lookup'])) {
                $builder->lookup($column, table: (string) $condition['table'], label: $label, triggers: 'reload');
                continue;
            }
            $builder->select($column, label: $label, options: $this->conditionOptions($condition), required: false, triggers: 'reload');
        }
    }

    /**
     * Volby podmínky: řádky tabulky (mimo koš) popsané vzorem tabulky,
     * nebo položky cfgItemu (`labelField` — název).
     *
     * @param array<string, mixed> $condition
     * @return list<array{value: string, label: string}>
     */
    private function conditionOptions(array $condition): array
    {
        if (isset($condition['cfgItem'])) {
            $items = $this->config?->cfgItem((string) $condition['cfgItem']);
            if (!is_array($items)) {
                return [];
            }
            $labelField = (string) ($condition['labelField'] ?? 'name');
            $options = [];
            foreach ($items as $key => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $short = trim((string) ($entry[$labelField] ?? ''));
                $name = trim((string) ($entry['name'] ?? ''));
                $label = $short !== '' && $name !== '' && $short !== $name ? $short . ' — ' . $name : ($short !== '' ? $short : ($name !== '' ? $name : (string) $key));
                $options[] = ['value' => (string) $key, 'label' => $label];
            }
            return $options;
        }

        $table = (string) ($condition['table'] ?? '');
        if ($table === '' || $this->db === null) {
            return [];
        }
        // Definice tabulek formulář běžně nedostává — sloupec stavu zjistí schéma.
        $hasState = $this->db->fetchAll('SHOW COLUMNS FROM %n LIKE %s', $table, 'docState') !== [];
        $rows = $hasState
            ? $this->db->fetchAll('SELECT * FROM %n WHERE [docState] <> %i ORDER BY [id]', $table, self::STATE_DELETED)
            : $this->db->fetchAll('SELECT * FROM %n ORDER BY [id]', $table);
        $pattern = new RecordPattern((string) ($condition['displayPattern'] ?? '{name}'));
        $options = [];
        foreach ($rows as $row) {
            $options[] = [
                'value' => (string) $row['id'],
                'label' => $pattern->render($row, '', $this->language) ?? '#' . $row['id'],
            ];
        }
        usort($options, static fn (array $a, array $b): int => strcoll($a['label'], $b['label']));
        return $options;
    }

    /** @return list<array{value: string, label: string}> */
    private function syntheticOptions(): array
    {
        if ($this->db === null) {
            return [];
        }
        $options = [];
        foreach ($this->db->fetchAll(
            'SELECT `number`, `name` FROM `economy_accounting_accounts`'
            . ' WHERE `account_level` = 3 AND `docState` IN %in ORDER BY `number`',
            AccountingRuleDocument::LIVING_STATES,
        ) as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $options[] = [
                'value' => (string) $row['number'],
                'label' => $name !== '' ? $row['number'] . ' — ' . $name : (string) $row['number'],
            ];
        }
        return $options;
    }

    /** Věta pravidla — až když je vybraná syntetika. */
    private function sentence(array $data): ?string
    {
        if (trim((string) ($data['synthetic'] ?? '')) === '' || $this->db === null) {
            return null;
        }
        return RuleDescription::fromConfig($this->config, $this->language)
            ->describe($data, $this->db->getDibiConnection());
    }

    /** @return array<string, array<string, mixed>> */
    private function conditions(): array
    {
        return RuleDescription::fromConfig($this->config, $this->language)->conditions();
    }
}
