<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Accounting;

use Shipard\Core\Accounting\RuleDescription;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Module\Economy\Accounting\Reaccount\ReaccountLock;
use Shipard\Module\Economy\Accounting\Reaccount\RuleReaccountLog;

/**
 * Pravidla účtování (#197 U15, U16) — Nastavení → Účetnictví. Řádek je
 * věta pravidla ({@see RuleDescription}, i s platností) a štítek stavu; spodní
 * taby podle třídy syntetiky, filtr syntetiky a cílového účtu. Detail
 * ukazuje podmínky a kolik řádků deníku a dokladů pravidlo určilo.
 */
class AccountingRulesViewer extends TableViewer
{
    public const TAB_BALANCE = 'balance';
    public const TAB_RESULT = 'result';
    public const TAB_OTHER = 'other';

    public const FILTER_SYNTHETIC = 'synthetic';
    public const FILTER_ACCOUNT = 'account';

    private const LABELS_CFG_ITEM = 'economy.accounting.viewerDetailLabels';

    /** Třídy syntetiky spodních tabů (první číslice). */
    private const TAB_CLASSES = [
        self::TAB_BALANCE => ['3'],
        self::TAB_RESULT  => ['5', '6'],
    ];

    protected ?string $docStatesCfgItem = 'core.system.docStatesArchive';

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = 'SELECT r.* FROM `' . AccountingRuleDocument::TABLE . '` r'
            . ' LEFT JOIN `economy_accounting_accounts` a ON a.`id` = r.`account`';
        $conditions = [];
        $params = [];

        $viewGroup = 'active';
        $bottomTab = self::TAB_BALANCE;
        foreach ($filters as $filter) {
            $id = (string) ($filter['id'] ?? '');
            $value = trim((string) ($filter['value'] ?? ''));
            if ($id === 'viewGroup') {
                $viewGroup = $value;
            } elseif ($id === 'bottomTab' && $value !== '') {
                $bottomTab = $value;
            } elseif ($id === self::FILTER_SYNTHETIC && $value !== '') {
                $conditions[] = 'r.`synthetic` = %s';
                $params[] = $value;
            } elseif ($id === self::FILTER_ACCOUNT && ctype_digit($value)) {
                $conditions[] = 'r.`account` = %i';
                $params[] = (int) $value;
            }
        }

        if ($viewGroup !== 'all') {
            [$vgSql, $vgParams] = $this->buildViewGroupFilter($this->docStatesCfgItem, $viewGroup);
            if ($vgSql !== '') {
                $conditions[] = str_replace('`docState`', 'r.`docState`', $vgSql);
                $params = array_merge($params, $vgParams);
            }
        }

        [$tabSql, $tabParams] = self::tabCondition($bottomTab);
        $conditions[] = $tabSql;
        $params = array_merge($params, $tabParams);

        if ($search !== null && $search !== '') {
            [$searchSql, $searchParams] = $this->buildSearchCondition(
                ['r.`synthetic`', 'r.`note`', 'a.`number`', 'a.`name`'],
                $search,
            );
            if ($searchSql !== '') {
                $conditions[] = $searchSql;
                $params = array_merge($params, $searchParams);
            }
        }

        $sql .= ' WHERE ' . implode(' AND ', $conditions)
            . ' ORDER BY r.`docStateMain` ASC, r.`synthetic` ASC, r.`id` ASC';
        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        $rows = $this->db->fetchAll($sql, ...$params);
        // Věty celé stránky jedním dohledáním popisků.
        $sentences = $this->description()->describeAll($rows, $this->db->getDibiConnection());
        foreach ($rows as $i => $row) {
            $rows[$i]['_sentence'] = $sentences[(int) $row['id']] ?? '';
        }
        return $rows;
    }

    /**
     * Podmínka spodního tabu nad první číslicí syntetiky; neznámý tab =
     * Ostatní.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function tabCondition(string $tab): array
    {
        $classes = self::TAB_CLASSES[$tab] ?? null;
        if ($classes !== null) {
            return ['LEFT(r.`synthetic`, 1) IN %in', [$classes]];
        }
        return ['LEFT(r.`synthetic`, 1) NOT IN %in', [array_merge(...array_values(self::TAB_CLASSES))]];
    }

    /** @return list<array{id: string, label: string}> */
    public function getBottomTabs(): array
    {
        return [
            ['id' => self::TAB_BALANCE, 'label' => $this->text('ruleTabBalance', 'Receivables and payables')],
            ['id' => self::TAB_RESULT,  'label' => $this->text('ruleTabResult', 'Costs and revenues')],
            ['id' => self::TAB_OTHER,   'label' => $this->text('ruleTabOther', 'Other')],
        ];
    }

    /**
     * Filtr syntetiky a cílového účtu — nabídka jen z hodnot, které
     * pravidla mají.
     *
     * @return list<array{id: string, label: string, type: string, options: list<array{value: string, label: string}>}>
     */
    public function getFilters(): array
    {
        $synthetics = [];
        foreach ($this->db->fetchAll(
            'SELECT DISTINCT r.`synthetic`, a.`name` FROM `' . AccountingRuleDocument::TABLE . '` r'
            . ' LEFT JOIN `economy_accounting_accounts` a ON a.`number` = r.`synthetic` AND a.`account_level` = 3'
            . ' ORDER BY r.`synthetic`',
        ) as $row) {
            $synthetic = (string) $row['synthetic'];
            $synthetics[$synthetic] ??= ['value' => $synthetic, 'label' => self::accountLabel($synthetic, $row['name'] ?? null)];
        }

        $accounts = [];
        foreach ($this->db->fetchAll(
            'SELECT DISTINCT a.`id`, a.`number`, a.`name` FROM `' . AccountingRuleDocument::TABLE . '` r'
            . ' JOIN `economy_accounting_accounts` a ON a.`id` = r.`account`'
            . ' ORDER BY a.`number`',
        ) as $row) {
            $accounts[] = ['value' => (string) $row['id'], 'label' => self::accountLabel((string) $row['number'], $row['name'] ?? null)];
        }

        $filters = [];
        if ($synthetics !== []) {
            $filters[] = [
                'id'        => self::FILTER_SYNTHETIC,
                'label'     => $this->columnLabel('synthetic', 'Synthetic account'),
                'type'      => 'select',
                'keyword'   => 'synthetic',
                'placement' => ViewerFilter::PLACEMENT_BAR,
                'options'   => array_values($synthetics),
            ];
        }
        if ($accounts !== []) {
            $filters[] = [
                'id'        => self::FILTER_ACCOUNT,
                'label'     => $this->columnLabel('account', 'Account'),
                'type'      => 'select',
                'keyword'   => 'account',
                'placement' => ViewerFilter::PLACEMENT_BAR,
                'options'   => $accounts,
            ];
        }
        return $filters;
    }

    public function renderRow(array $rowData): array
    {
        $docState = (int) ($rowData['docState'] ?? 10);
        $row = [
            'id'         => (int) $rowData['id'],
            't1'         => (string) ($rowData['_sentence'] ?? ''),
            'stateStyle' => $this->stateStyleOf($docState),
        ];

        // Platnost nese věta pravidla (přípona v závorce); t2 jen štítek stavu.
        $stateTag = $this->rowStateTag($docState);
        $row['t2'] = $stateTag !== null ? [$stateTag] : null;

        if (trim((string) ($rowData['note'] ?? '')) !== '') {
            $row['t3'] = (string) $rowData['note'];
        }
        return $row;
    }

    /** Titulek = věta pravidla. */
    protected function detailHeader(array $record): DetailHeader
    {
        $sentence = $this->description()->describe($record, $this->db->getDibiConnection());
        return new DetailHeader($sentence !== '' ? $sentence : '#' . (int) ($record['id'] ?? 0), null);
    }

    protected function detailTabs(array $record): array
    {
        $description = $this->description();
        $labels = $description->loadLabels([$record], $this->db->getDibiConnection());

        $ruleItems = [];
        $synthetic = (string) ($record['synthetic'] ?? '');
        $syntheticName = $synthetic !== ''
            ? $this->db->fetchSingle(
                'SELECT `name` FROM `economy_accounting_accounts` WHERE `number` = %s AND `account_level` = 3 AND `docState` <> 90',
                $synthetic,
            )
            : null;
        $this->addItem($ruleItems, $this->columnLabel('synthetic', 'Synthetic account'), self::accountLabel($synthetic, $syntheticName));
        $this->addItem(
            $ruleItems,
            $this->columnLabel('account', 'Account'),
            $labels->accounts[(int) ($record['account'] ?? 0)] ?? null,
        );
        $this->addItem(
            $ruleItems,
            $this->text('ruleValidity', 'Validity'),
            $description->validity($record['valid_from'] ?? null, $record['valid_to'] ?? null)
                ?? $this->text('ruleValidAlways', 'Always'),
        );
        $this->addItem($ruleItems, $this->columnLabel('note', 'Note'), $record['note'] ?? null);

        $conditionItems = [];
        foreach ($description->conditions() as $conditionId => $condition) {
            $value = $record[(string) ($condition['ruleColumn'] ?? '')] ?? null;
            if ($value === null || $value === '' || $value === 0) {
                continue;
            }
            $this->addItem(
                $conditionItems,
                (string) ($condition['name'] ?? $conditionId),
                $labels->values[(string) $conditionId][(string) $value] ?? (string) $value,
            );
        }

        $usage = $this->db->fetchRow(
            'SELECT COUNT(*) AS `lines`, COUNT(DISTINCT `doc_head`) AS `docs`'
            . ' FROM `economy_accounting_journal` WHERE `account_rule` = %i',
            (int) $record['id'],
        );
        $usageItems = [];
        $this->addItem($usageItems, $this->text('ruleUsageLines', 'Journal lines'), (string) (int) ($usage['lines'] ?? 0));
        $this->addItem($usageItems, $this->text('ruleUsageDocs', 'Documents'), (string) (int) ($usage['docs'] ?? 0));

        return [$this->propertiesTab([
            ['title' => $this->text('ruleGroupRule', 'Rule'), 'items' => $ruleItems],
            ['title' => $this->text('ruleGroupConditions', 'Conditions'), 'items' => $conditionItems],
            ['title' => $this->text('ruleGroupUsage', 'Usage'), 'items' => $usageItems],
            ['title' => $this->text('ruleGroupReaccount', 'Last reaccounting'), 'items' => $this->reaccountItems($record)],
        ])];
    }

    /**
     * Poslední přeúčtování (#197 U24): stav, začátek a konec, po dokončeném
     * běhu počty. Pravidlo bez přeúčtování skupinu nemá (prázdná zmizí).
     *
     * @param array<string, mixed> $record
     * @return array<int, array{label: string, value: string}>
     */
    private function reaccountItems(array $record): array
    {
        $state = RuleReaccountLog::state($record, $this->reaccountRunning());
        if ($state === null) {
            return [];
        }
        $stateTexts = [
            RuleReaccountLog::STATE_RUNNING      => ['reaccountStateRunning', 'Running'],
            RuleReaccountLog::STATE_UNFINISHED   => ['reaccountStateUnfinished', 'Unfinished'],
            RuleReaccountLog::STATE_DONE         => ['reaccountStateDone', 'Finished'],
            RuleReaccountLog::ERROR_NOT_STARTED  => ['reaccountStateNotStarted', 'Not started'],
            RuleReaccountLog::ERROR_BUSY         => ['reaccountStateBusy', 'Rejected — another reaccounting was running'],
            RuleReaccountLog::ERROR_FAILED       => ['reaccountStateFailed', 'Failed'],
        ];
        $items = [];
        $this->addItem($items, $this->text('reaccountState', 'State'), $this->text(...$stateTexts[$state]));
        $this->addItem($items, $this->text('reaccountStartedAt', 'Started'), $this->formatDateTime($record['reaccount_started_at'] ?? null));
        $this->addItem($items, $this->text('reaccountFinishedAt', 'Finished'), $this->formatDateTime($record['reaccount_finished_at'] ?? null));
        if ($state !== RuleReaccountLog::STATE_DONE) {
            return $items;
        }
        $result = RuleReaccountLog::result($record);
        foreach ([
            'candidates'       => ['reaccountCandidates', 'Documents selected'],
            'reaccounted'      => ['reaccountReaccounted', 'Reaccounted'],
            'accountingErrors' => ['reaccountErrors', 'With accounting error'],
            'skippedLocked'    => ['reaccountLocked', 'Skipped locked'],
            'failed'           => ['reaccountFailed', 'Failed'],
        ] as $key => [$textKey, $fallback]) {
            $this->addItem($items, $this->text($textKey, $fallback), (string) (int) ($result[$key] ?? 0));
        }
        return $items;
    }

    /** Drží zámek hromadného přeúčtování někdo? (šev pro testy) */
    protected function reaccountRunning(): bool
    {
        return (new ReaccountLock($this->db))->isRunning();
    }

    private function description(): RuleDescription
    {
        return RuleDescription::fromConfig($this->config, $this->language ?? 'en');
    }

    private function stateStyleOf(int $docState): string
    {
        $cfg = DocStateConfig::fromCfgItem($this->config?->cfgItem((string) $this->docStatesCfgItem));
        return $cfg->getState($docState)['stateStyle'] ?? 'concept';
    }

    private static function accountLabel(string $number, mixed $name): string
    {
        $name = trim((string) $name);
        return $name !== '' ? $number . ' — ' . $name : $number;
    }

    private function text(string $key, string $englishFallback, array $params = []): string
    {
        return $this->detailText(self::LABELS_CFG_ITEM, $key, $englishFallback, $params);
    }

    /** @param array<int, array{label: string, value: string}> $items */
    private function addItem(array &$items, string $label, mixed $value): void
    {
        if ($value !== null && $value !== '') {
            $items[] = ['label' => $label, 'value' => (string) $value];
        }
    }
}
