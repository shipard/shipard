<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

use Shipard\Core\Accounting\RuleDescription;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\I18n\CatalogText;
use Shipard\Core\Module\ModuleExtensionContext;
use Shipard\Core\Viewer\Detail\ActionsContent;
use Shipard\Core\Viewer\DetailExtension;

/**
 * Záložka Účtování na kartě položky, druhu položky a druhu dokladu
 * (`detailExtensions`, #197 D8, U20) — pravidla účtování, která se záznamu
 * týkají, a tlačítko Přidat pravidlo s předvyplněnou podmínkou.
 *
 * - **druh položky / druh dokladu** — pravidla s tímto druhem,
 * - **položka** — pravidla s touto položkou a pod mezititulkem pravidla
 *   jejího druhu; **účetní položka** se účtuje na účet položky, pravidla
 *   se jí netýkají — místo tabulky nápověda a bez tlačítka.
 *
 * Řádek = věta pravidla (odkaz, který pravidlo otevře), platnost a stav.
 * Pravidla v živých stavech, archivovaná tlumeně, koš ne; pořadí syntetika,
 * věta. Přidat pravidlo u druhu dokladu předvyplní i syntetiku saldokonta
 * typu dokladu podle předpisu ({@see AccountingRules::balanceSyntheticFor()}).
 */
class AccountingDetailExtension implements DetailExtension
{
    public const TAB_ID = 'accounting';

    public const RULES_TABLE = 'economy_accounting_rules';

    /** Stavy pravidel v záložce — živé a archivované (tlumeně), koš ne. */
    public const STATES = [...AccountingRuleDocument::LIVING_STATES, self::STATE_ARCHIVED];

    private const STATE_ARCHIVED = 70;

    /** Typ položky „Účetní položka“ (`economy.items.itemTypes`) — účtuje se na účet položky. */
    public const ITEM_TYPE_ACCOUNTING = 2;

    private const STATES_CFG_ITEM = 'core.system.docStatesArchive';

    /** Sloupec podmínky pravidla podle tabulky karty. */
    private const CONDITION_COLUMNS = [
        'economy_items'       => 'item',
        'economy_items_kinds' => 'item_kind',
        'docs_core_kinds'     => 'doc_kind',
    ];

    public function tabs(string $table, array $record, ModuleExtensionContext $context): array
    {
        $column = self::CONDITION_COLUMNS[$table] ?? null;
        $id = (int) ($record['id'] ?? 0);
        if ($column === null || $id <= 0) {
            return [];
        }

        if ($table === 'economy_items' && (int) ($record['item_type'] ?? -1) === self::ITEM_TYPE_ACCOUNTING) {
            $content = ['type' => 'hint', 'text' => $this->text(
                $context,
                'rulesAccountingItem',
                'An accounting item is posted to the item\'s account — accounting rules do not apply to it.',
            )];
        } else {
            $blocks = [$this->rulesBlock($this->loadRules($column, $id, $context), 'rulesEmpty', 'No accounting rule applies to this record.', $context)];

            $kindId = $table === 'economy_items' ? (int) ($record['item_kind'] ?? 0) : 0;
            if ($kindId > 0) {
                $blocks[] = ['type' => 'heading', 'text' => $this->text(
                    $context,
                    'rulesItemKindHeading',
                    'Rules of item kind {kind}',
                    ['kind' => $this->loadItemKindName($kindId, $context) ?? '#' . $kindId],
                )];
                $blocks[] = $this->rulesBlock(
                    $this->loadRules('item_kind', $kindId, $context),
                    'rulesItemKindEmpty',
                    'The item kind has no accounting rule.',
                    $context,
                );
            }

            $preset = [$column => $id];
            if ($table === 'docs_core_kinds') {
                $synthetic = AccountingRules::balanceSyntheticFor(
                    $this->resolvedRules($context),
                    (string) ($record['doc_type'] ?? ''),
                );
                if ($synthetic !== null) {
                    $preset['synthetic'] = $synthetic;
                }
            }
            $blocks[] = ActionsContent::block([[
                'id'      => 'economy.accounting.addRule',
                'label'   => $this->text($context, 'rulesAdd', 'Add rule'),
                'kind'    => 'open_form',
                'variant' => 'primary',
                'icon'    => 'add',
                'target'  => ['table' => self::RULES_TABLE, 'mode' => 'create', 'preset' => $preset],
            ]]);
            $content = ['type' => 'composite', 'blocks' => $blocks];
        }

        return [[
            'id'      => self::TAB_ID,
            'label'   => $this->text($context, 'rulesTab', 'Accounting'),
            'content' => $content,
        ]];
    }

    public function badges(string $table, array $record, ModuleExtensionContext $context): array
    {
        return [];
    }

    /**
     * Tabulka pravidel, bez pravidel prázdný stav.
     *
     * @param list<array<string, mixed>> $rules
     * @return array<string, mixed>
     */
    private function rulesBlock(array $rules, string $emptyKey, string $emptyFallback, ModuleExtensionContext $context): array
    {
        if ($rules === []) {
            return ['type' => 'empty', 'text' => $this->text($context, $emptyKey, $emptyFallback)];
        }

        $description = RuleDescription::fromConfig($context->config, $context->language);
        // Věta bez platnosti — platnost má vlastní sloupec.
        $sentences = $this->sentences(
            array_map(static fn (array $rule): array => ['valid_from' => null, 'valid_to' => null] + $rule, $rules),
            $description,
            $context,
        );
        $statesCfg = $context->config?->cfgItem(self::STATES_CFG_ITEM);
        $states = DocStateConfig::fromCfgItem(is_array($statesCfg) ? $statesCfg : null);
        $always = $this->text($context, 'ruleValidAlways', 'Always');

        $rows = [];
        foreach ($rules as $rule) {
            $id = (int) $rule['id'];
            $state = (int) ($rule['docState'] ?? 0);
            $row = [
                '_synthetic' => (string) ($rule['synthetic'] ?? ''),
                'rule'       => $sentences[$id] ?? '#' . $id,
                'validity'   => $description->validity($rule['valid_from'] ?? null, $rule['valid_to'] ?? null) ?? $always,
                'state'      => (string) ($states->getState($state)['stateName'] ?? ''),
                '_action'    => [
                    'id'     => 'economy.accounting.openRule',
                    'kind'   => 'open_form',
                    'target' => ['table' => self::RULES_TABLE, 'mode' => 'edit', 'id' => $id],
                ],
            ];
            if ($state === self::STATE_ARCHIVED) {
                $row['_class'] = 'muted';
            }
            $rows[] = $row;
        }
        usort($rows, static fn (array $a, array $b): int
            => strnatcmp($a['_synthetic'], $b['_synthetic']) ?: strnatcasecmp($a['rule'], $b['rule']));
        foreach ($rows as &$row) {
            unset($row['_synthetic']);
        }
        unset($row);

        return [
            'type'    => 'table',
            'columns' => [
                ['id' => 'rule', 'label' => $this->text($context, 'rulesColumnRule', 'Rule'), 'link' => true],
                ['id' => 'validity', 'label' => $this->text($context, 'ruleValidity', 'Validity')],
                ['id' => 'state', 'label' => $this->text($context, 'rulesColumnState', 'State')],
            ],
            'rows'    => $rows,
        ];
    }

    /** @param array<string, string|int> $params */
    private function text(ModuleExtensionContext $context, string $key, string $englishFallback, array $params = []): string
    {
        $catalog = $context->config?->cfgItem(RuleDescription::TEXTS_ITEM);
        return CatalogText::resolve(
            is_array($catalog) ? ($catalog['texts'] ?? null) : null,
            $key,
            $englishFallback,
            $params,
        );
    }

    // ── Čtení (přepsatelné v testech) ───────────────────────────────────────

    /**
     * Pravidla s hodnotou podmínky ve stavech záložky.
     *
     * @return list<array<string, mixed>>
     */
    protected function loadRules(string $column, int $id, ModuleExtensionContext $context): array
    {
        return $context->db->fetchAll(
            'SELECT * FROM %n WHERE %n = %i AND [docState] IN %in',
            self::RULES_TABLE,
            $column,
            $id,
            self::STATES,
        );
    }

    protected function loadItemKindName(int $kindId, ModuleExtensionContext $context): ?string
    {
        $name = $context->db->fetchSingle('SELECT [name] FROM [economy_items_kinds] WHERE [id] = %i', $kindId);
        return is_string($name) && trim($name) !== '' ? $name : null;
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @return array<int, string>
     */
    protected function sentences(array $rules, RuleDescription $description, ModuleExtensionContext $context): array
    {
        return $description->describeAll($rules, $context->db->getDibiConnection());
    }

    /** @return array<string, mixed>|null */
    protected function resolvedRules(ModuleExtensionContext $context): ?array
    {
        return AccountingRules::resolve($context->config, $context->db->getDibiConnection());
    }
}
