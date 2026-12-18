<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core;

use Shipard\Core\Auth\CurrentUser;
use Shipard\Core\Database\SearchCondition;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Viewer\Detail\DetailHeader;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Core\Viewer\ViewerFilter;
use Shipard\Module\Core\System\ActiveUsersOptions;
use Shipard\Module\Tasks\Core\Timeline\TaskTimelineBuilder;

/**
 * Seznam a detail úkolů (#199 U8, U10): záložky Otevřené / Uzavřené, filtr
 * podle řešitele a zakladatele, řádek s číslem, řešitelem, počtem komentářů
 * a termínem.
 */
class TasksViewer extends TableViewer
{
    private const TIMELINE_TABLE = 'tasks_core_timeline';

    /** Hodnoty filtru Řešitel mimo id uživatele. */
    private const ASSIGNEE_ME = 'me';
    private const ASSIGNEE_NONE = 'none';

    protected ?string $docStatesCfgItem = 'tasks.core.docStatesTasks';

    /** Záložky stavů s vlastními popisky — Otevřené / Uzavřené; Vše přidává frontend. */
    public function getViewGroups(): array
    {
        return [
            ['id' => 'active', 'label' => $this->text('tabOpen', 'Open')],
            ['id' => 'archive', 'label' => $this->text('tabClosed', 'Closed')],
        ];
    }

    public function getFilters(): array
    {
        $assignees = [
            ['value' => self::ASSIGNEE_ME, 'label' => $this->text('filterMe', 'Me')],
            ['value' => self::ASSIGNEE_NONE, 'label' => $this->text('unassigned', 'Unassigned')],
        ];
        foreach ($this->userOptions() as $option) {
            $assignees[] = ['value' => (string) $option['value'], 'label' => (string) $option['label']];
        }

        return [
            [
                'id'        => 'assignee',
                'label'     => $this->columnLabel('assignee', 'Assignee'),
                'type'      => 'select',
                'keyword'   => 'assignee',
                'placement' => ViewerFilter::PLACEMENT_BAR,
                'options'   => $assignees,
            ],
            [
                'id'        => 'createdByMe',
                'label'     => $this->text('filterCreatedByMe', 'Created by me'),
                'type'      => 'checkbox',
                'keyword'   => 'mine',
                'placement' => ViewerFilter::PLACEMENT_BAR,
            ],
        ];
    }

    public function selectRows(?string $search, array $filters, int $pageNumber): array
    {
        $sql = 'SELECT t.`id`, t.`number`, t.`title`, t.`due_date`, t.`docState`, t.`assignee`,'
            . ' u.`full_name` AS `assignee_name`, u.`login` AS `assignee_login`,'
            . ' (SELECT COUNT(*) FROM `' . self::TIMELINE_TABLE . '` c'
            . ' WHERE c.`task` = t.`id` AND c.`kind` = \'comment\') AS `comments`'
            . ' FROM `' . $this->table . '` t'
            . ' LEFT JOIN `' . TaskUsers::TABLE . '` u ON u.`id` = t.`assignee`';

        $conditions = [];
        $params = [];

        $viewGroup = $this->getDefaultViewGroup();
        $assignee = '';
        $createdByMe = false;
        foreach ($filters as $filter) {
            $value = $filter['value'] ?? null;
            match ($filter['id'] ?? null) {
                'viewGroup'   => $viewGroup = (string) $value,
                'assignee'    => $assignee = is_scalar($value) ? trim((string) $value) : '',
                'createdByMe' => $createdByMe = (string) (is_scalar($value) ? $value : '') === '1',
                default       => null,
            };
        }

        if ($viewGroup !== 'all') {
            [$vgSql, $vgParams] = $this->buildViewGroupFilter($this->docStatesCfgItem, $viewGroup);
            if ($vgSql !== '') {
                $conditions[] = str_replace('`docState`', 't.`docState`', $vgSql);
                $params = array_merge($params, $vgParams);
            }
        }

        $me = CurrentUser::id();
        if ($assignee === self::ASSIGNEE_NONE) {
            $conditions[] = 't.`assignee` IS NULL';
        } elseif ($assignee === self::ASSIGNEE_ME) {
            // Bez přihlášeného uživatele (strojový kontext) nemá „já“ žádné úkoly.
            $conditions[] = $me !== null ? 't.`assignee` = %i' : '1=0';
            if ($me !== null) {
                $params[] = $me;
            }
        } elseif ($assignee !== '' && ctype_digit($assignee)) {
            $conditions[] = 't.`assignee` = %i';
            $params[] = (int) $assignee;
        }

        if ($createdByMe) {
            $conditions[] = $me !== null ? 't.`created_by` = %i' : '1=0';
            if ($me !== null) {
                $params[] = $me;
            }
        }

        $search = trim((string) $search);
        if ($search !== '') {
            [$searchSql, $searchParams] = SearchCondition::anyContains(['t.`title`', 't.`description`'], $search);
            // „14“ i „#14“ najde úkol přesně podle čísla.
            if (preg_match('/^#?(\d{1,9})$/', $search, $match) === 1) {
                $searchSql = '(' . $searchSql . ' OR t.`number` = %i)';
                $searchParams[] = (int) $match[1];
            }
            $conditions[] = $searchSql;
            $params = array_merge($params, $searchParams);
        }

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= ' ORDER BY ' . $this->orderBy($viewGroup);

        [$offset, $limit] = $this->buildPaginationLimit($pageNumber);
        $sql .= ' LIMIT ' . $offset . ', ' . $limit;

        return $this->db->fetchAll($sql, ...$params);
    }

    /**
     * Otevřené podle termínu (bez termínu na konec) a pak od nejnovějšího
     * čísla, uzavřené od naposledy uzavřeného. Záložka Vše: nejdřív
     * otevřené, pak uzavřené, každé svým pořadím.
     */
    private function orderBy(string $viewGroup): string
    {
        $open = 't.`due_date` IS NULL ASC, t.`due_date` ASC, t.`number` DESC, t.`id` DESC';
        $closed = 't.`closed_at` DESC, t.`number` DESC, t.`id` DESC';

        if ($viewGroup === 'archive') {
            return $closed;
        }
        if ($viewGroup === 'all') {
            $isOpen = 't.`docState` = ' . TaskDocument::STATE_OPEN;
            return '(' . $isOpen . ') DESC,'
                . ' (CASE WHEN ' . $isOpen . ' THEN t.`due_date` END) IS NULL ASC,'
                . ' (CASE WHEN ' . $isOpen . ' THEN t.`due_date` END) ASC,'
                . ' ' . $closed;
        }
        return $open;
    }

    public function renderRow(array $rowData): array
    {
        $docState = (int) ($rowData['docState'] ?? TaskDocument::STATE_OPEN);

        $row = [
            'id'         => (int) $rowData['id'],
            't1'         => (string) ($rowData['title'] ?? ''),
            'stateStyle' => $this->resolveStateStyle($docState),
        ];

        $t2 = [];

        $number = (int) ($rowData['number'] ?? 0);
        if ($number > 0) {
            $t2[] = ['text' => '#' . $number, 'class' => 'bold'];
        }

        $assignee = TaskUsers::label($rowData['assignee_name'] ?? null, $rowData['assignee_login'] ?? null);
        if ($assignee !== '') {
            $row['avatar'] = TaskUsers::initials($assignee);
            $t2[] = ['text' => $assignee];
        } else {
            $t2[] = ['text' => $this->text('unassigned', 'Unassigned'), 'class' => 'muted'];
        }

        $comments = (int) ($rowData['comments'] ?? 0);
        if ($comments > 0) {
            $t2[] = ['text' => $this->commentsText($comments), 'class' => 'muted'];
        }

        $dueDate = $this->formatDate($rowData['due_date'] ?? null) ?? '';
        if ($dueDate !== '') {
            $t2[] = $this->isOverdue($rowData['due_date'], $docState)
                ? ['text' => $this->text('rowOverdue', 'Overdue {date}', ['date' => $dueDate]), 'class' => 'danger']
                : ['text' => $dueDate, 'class' => 'muted'];
        }

        $stateTag = $this->rowStateTag($docState);
        if ($stateTag !== null) {
            $t2[] = $stateTag;
        }

        $row['t2'] = $t2;

        return $row;
    }

    protected function loadDetailRecord(int $recordId): ?array
    {
        return $this->db->fetchRow(
            'SELECT t.*,'
            . ' c.`full_name` AS `creator_name`, c.`login` AS `creator_login`,'
            . ' a.`full_name` AS `assignee_name`, a.`login` AS `assignee_login`,'
            . ' (SELECT COUNT(*) FROM `' . self::TIMELINE_TABLE . '` x'
            . ' WHERE x.`task` = t.`id` AND x.`kind` = \'comment\') AS `comments`'
            . ' FROM `' . $this->table . '` t'
            . ' LEFT JOIN `' . TaskUsers::TABLE . '` c ON c.`id` = t.`created_by`'
            . ' LEFT JOIN `' . TaskUsers::TABLE . '` a ON a.`id` = t.`assignee`'
            . ' WHERE t.`id` = %i',
            $recordId,
        );
    }

    /**
     * Jediný vlastní tab **Úkol** s časovou osou (#199 U7, U8): popis,
     * komentáře a události vlevo, údaje úkolu vpravo. Tab Přílohy přidává
     * builder (`detailAttachments: "tab"`).
     */
    protected function detailTabs(array $record): array
    {
        return [[
            'id'      => 'task',
            'label'   => $this->detailTabLabel(TaskTexts::CFG_ITEM, 'task', 'Task'),
            'content' => $this->timelineBuilder()->block($record, $this->asideBlock($record)),
        ]];
    }

    /**
     * Údaje úkolu vedle osy: řešitel, termín, kdo a kdy úkol založil,
     * poslední změna a čas uzavření.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function asideBlock(array $record): array
    {
        $assignee = TaskUsers::label($record['assignee_name'] ?? null, $record['assignee_login'] ?? null);

        $items = [];
        $this->addItem(
            $items,
            $this->columnLabel('assignee', 'Assignee'),
            $assignee !== '' ? $assignee : $this->text('unassigned', 'Unassigned'),
        );
        $this->addItem($items, $this->columnLabel('due_date', 'Due date'), $this->formatDate($record['due_date'] ?? null));
        $this->addItem(
            $items,
            $this->columnLabel('created_by', 'Created by'),
            TaskUsers::label($record['creator_name'] ?? null, $record['creator_login'] ?? null),
        );
        $this->addItem($items, $this->columnLabel('created', 'Created'), $this->formatDateTime($record['created'] ?? null));
        $this->addItem($items, $this->columnLabel('modified', 'Modified'), $this->formatDateTime($record['modified'] ?? null));
        $this->addItem($items, $this->columnLabel('closed_at', 'Closed'), $this->formatDateTime($record['closed_at'] ?? null));

        return ['type' => 'properties', 'groups' => [['items' => $items]]];
    }

    /**
     * Titulek název úkolu, podtitul „#14 · Založil Petr Svoboda 02.12.2026
     * · 4 komentáře“; štítek stavu přidává builder (#136 D20).
     */
    protected function detailHeader(array $record): DetailHeader
    {
        $title = trim((string) ($record['title'] ?? ''));

        $parts = [];
        $number = (int) ($record['number'] ?? 0);
        if ($number > 0) {
            $parts[] = '#' . $number;
        }

        $creator = TaskUsers::label($record['creator_name'] ?? null, $record['creator_login'] ?? null);
        $created = $this->formatDate($record['created'] ?? null) ?? '';
        if ($creator !== '') {
            $parts[] = trim($this->text('headerCreatedBy', 'Created by {name} {date}', ['name' => $creator, 'date' => $created]));
        } elseif ($created !== '') {
            $parts[] = $this->text('headerCreated', 'Created {date}', ['date' => $created]);
        }

        $comments = (int) ($record['comments'] ?? 0);
        if ($comments > 0) {
            $parts[] = $this->commentsText($comments);
        }

        return new DetailHeader(
            $title !== '' ? $title : $this->sharedText('untitled', '(untitled)'),
            $parts !== [] ? implode(' · ', $parts) : null,
        );
    }

    /** Štítek Po termínu u otevřeného úkolu. */
    protected function detailBadges(array $record): array
    {
        $docState = (int) ($record['docState'] ?? TaskDocument::STATE_OPEN);
        $badges = [];

        if ($this->isOverdue($record['due_date'] ?? null, $docState)) {
            $badges[] = ['label' => $this->text('overdue', 'Overdue'), 'style' => 'danger'];
        }

        return $badges;
    }

    /** Builder časové osy pro přihlášeného uživatele — šev pro testy. */
    protected function timelineBuilder(): TaskTimelineBuilder
    {
        return new TaskTimelineBuilder($this->db, $this->config, $this->language ?? 'en', CurrentUser::id());
    }

    /**
     * Aktivní uživatelé pro filtr Řešitel — šev pro testy.
     *
     * @return list<array{value: int, label: string}>
     */
    protected function userOptions(): array
    {
        return ActiveUsersOptions::forForm($this->db, null, $this->language ?? 'en');
    }

    /** @param array<string, scalar> $params */
    private function text(string $key, string $englishFallback, array $params = []): string
    {
        return $this->detailText(TaskTexts::CFG_ITEM, $key, $englishFallback, $params);
    }

    private function commentsText(int $count): string
    {
        [$key, $fallback] = TaskTexts::commentsForm($count);
        return $this->text($key, $fallback, ['count' => $count]);
    }

    private function resolveStateStyle(int $docState): string
    {
        if ($this->config === null || $this->docStatesCfgItem === null) {
            return 'concept';
        }
        $cfg = DocStateConfig::fromCfgItem($this->config->cfgItem($this->docStatesCfgItem));
        return $cfg->getState($docState)['stateStyle'] ?? 'concept';
    }

    /** Po termínu je jen otevřený úkol s termínem před dneškem. */
    private function isOverdue(mixed $dueDate, int $docState): bool
    {
        if ($docState !== TaskDocument::STATE_OPEN) {
            return false;
        }
        $key = TaskDocument::dateKey($dueDate);
        return $key !== null && $key < date('Y-m-d');
    }

    /** @param array<int, array{label: string, value: string}> $items */
    private function addItem(array &$items, string $label, mixed $value): void
    {
        if ($value !== null && $value !== '') {
            $items[] = ['label' => $label, 'value' => (string) $value];
        }
    }
}
