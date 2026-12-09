<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core\Timeline;

use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\I18n\DisplayDate;
use Shipard\Module\Tasks\Core\TaskComments;
use Shipard\Module\Tasks\Core\TaskDocument;
use Shipard\Module\Tasks\Core\TaskTexts;
use Shipard\Module\Tasks\Core\TaskUsers;

/**
 * Blok `task-timeline` detailu úkolu (#199 D5, D18, U7): popis úkolu jako
 * první položka, pod ním komentáře a události od nejstarší, a popis pole
 * pro komentář. Všechny texty skládá server — věta události vzniká až tady
 * z údajů v `data` a z katalogu `tasks.core.viewerDetailLabels`, bez rodu
 * („řešitel: Petr Svoboda“), protože server pohlaví uživatele nezná.
 *
 * Osa se čte celá, bez stránkování; jména autorů a řešitelů z událostí
 * jedním dotazem.
 */
class TaskTimelineBuilder
{
    public const TYPE = 'task-timeline';

    private const EVENTS_CFG_ITEM = 'tasks.core.timelineEvents';
    private const STATES_CFG_ITEM = 'tasks.core.docStatesTasks';

    /** Anglické věty událostí — fallback shodný s holým `name` katalogu. */
    private const EVENT_TEXTS = [
        TimelineWriter::EVENT_ASSIGNED         => 'assignee: {name}',
        TimelineWriter::EVENT_UNASSIGNED       => 'assignee removed',
        TimelineWriter::EVENT_DUE_DATE         => 'due date: {date}',
        TimelineWriter::EVENT_DUE_DATE_CLEARED => 'due date removed',
        TimelineWriter::EVENT_RESOLVED         => 'closed as resolved',
        TimelineWriter::EVENT_NOT_PLANNED      => 'closed as not planned',
        TimelineWriter::EVENT_REOPENED         => 'reopened',
    ];

    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly ?ConfigRuntime $config,
        private readonly string $language,
        private readonly ?int $userId,
    ) {
    }

    /**
     * @param array<string, mixed> $task řádek úkolu
     * @param array<string, mixed> $aside blok s údaji úkolu vedle osy (`properties`)
     * @return array<string, mixed>
     */
    public function block(array $task, array $aside): array
    {
        $taskId = (int) ($task['id'] ?? 0);
        $rows = $this->rows($taskId);
        $names = $this->names($task, $rows);

        $items = [$this->descriptionItem($task, $names)];
        foreach ($rows as $row) {
            $items[] = (string) $row['kind'] === TimelineWriter::KIND_COMMENT
                ? $this->commentItem($row, $names)
                : $this->eventItem($row, $names);
        }

        return [
            'type'     => self::TYPE,
            'taskId'   => $taskId,
            'items'    => $items,
            'composer' => $this->composer((int) ($task['docState'] ?? TaskDocument::STATE_OPEN)),
            'labels'   => [
                'edited' => $this->text('edited', 'edited'),
                'edit'   => $this->text('commentEdit', 'Edit'),
                'save'   => $this->text('commentSave', 'Save'),
                'cancel' => $this->text('commentCancel', 'Cancel'),
            ],
            'aside'    => $aside,
        ];
    }

    /**
     * Řádky osy od nejstaršího — šev pro testy.
     *
     * @return list<array<string, mixed>>
     */
    protected function rows(int $taskId): array
    {
        return $this->db->fetchAll(
            'SELECT `id`, `kind`, `event`, `author`, `created`, `text`, `edited`, `data`'
            . ' FROM `' . TimelineWriter::TABLE . '` WHERE `task` = %i ORDER BY `created`, `id`',
            $taskId,
        );
    }

    /**
     * Jména uživatelů podle id — šev pro testy.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    protected function userNames(array $ids): array
    {
        return TaskUsers::names($this->db, $ids);
    }

    /**
     * @param array<string, mixed> $task
     * @param list<array<string, mixed>> $rows
     * @return array<int, string>
     */
    private function names(array $task, array $rows): array
    {
        $ids = [TaskDocument::userId($task['created_by'] ?? null)];
        foreach ($rows as $row) {
            $ids[] = TaskDocument::userId($row['author'] ?? null);
            $ids[] = TaskDocument::userId(self::data($row)['assignee'] ?? null);
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (?int $id): bool => $id !== null)));

        return $ids !== [] ? $this->userNames($ids) : [];
    }

    /**
     * @param array<string, mixed> $task
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private function descriptionItem(array $task, array $names): array
    {
        $author = $this->userName($task['created_by'] ?? null, $names);
        $text = trim((string) ($task['description'] ?? ''));

        $item = [
            'id'       => 'description',
            'kind'     => 'description',
            'author'   => $author,
            'initials' => TaskUsers::initials($author),
            'at'       => self::iso($task['created'] ?? null),
            'atText'   => DisplayDate::dateTime($task['created'] ?? null, $this->language) ?? '',
            'text'     => $text,
            'label'    => $this->text('descriptionLabel', 'task description'),
        ];
        if ($text === '') {
            $item['emptyText'] = $this->text('noDescription', 'No description.');
        }
        return $item;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private function commentItem(array $row, array $names): array
    {
        $authorId = TaskDocument::userId($row['author'] ?? null);
        $author = $this->userName($authorId, $names);

        return [
            'id'       => (int) $row['id'],
            'kind'     => TimelineWriter::KIND_COMMENT,
            'author'   => $author,
            'initials' => TaskUsers::initials($author),
            'at'       => self::iso($row['created'] ?? null),
            'atText'   => DisplayDate::dateTime($row['created'] ?? null, $this->language) ?? '',
            'text'     => (string) ($row['text'] ?? ''),
            'edited'   => !empty($row['edited']),
            // Upravit smí jen autor (D13) — totéž hlídá služba komentářů.
            'canEdit'  => $authorId !== null && $authorId === $this->userId,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private function eventItem(array $row, array $names): array
    {
        $event = (string) ($row['event'] ?? '');
        $definition = $this->config?->cfgItem(self::EVENTS_CFG_ITEM)[$event] ?? [];

        return [
            'id'     => (int) $row['id'],
            'kind'   => TimelineWriter::KIND_EVENT,
            'icon'   => (string) ($definition['icon'] ?? 'info'),
            'author' => $this->userName($row['author'] ?? null, $names),
            'at'     => self::iso($row['created'] ?? null),
            'atText' => DisplayDate::dateTime($row['created'] ?? null, $this->language) ?? '',
            'text'   => $this->eventText($event, self::data($row), $names, $definition),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string> $names
     * @param array<string, mixed> $definition
     */
    private function eventText(string $event, array $data, array $names, array $definition): string
    {
        $fallback = self::EVENT_TEXTS[$event] ?? null;
        if ($fallback === null) {
            // Událost, kterou tahle verze nezná: její název z konfigurace, jinak id.
            return (string) ($definition['name'] ?? $event);
        }

        return $this->text('event.' . $event, $fallback, [
            'name' => $this->userName($data['assignee'] ?? null, $names),
            'date' => DisplayDate::date($data['dueDate'] ?? null, $this->language) ?? '',
        ]);
    }

    /**
     * Pole pro komentář: otevřený úkol jde uzavřít jako vyřešený nebo bez
     * řešení (#199 D20), uzavřený znovu otevřít.
     *
     * `actions` je seznam: **první akce je hlavní, další jdou do nabídky
     * děleného tlačítka** (`docs/frontend.md` → Formát detail panelu).
     *
     * @return array<string, mixed>
     */
    private function composer(int $docState): array
    {
        $states = $this->config?->cfgItem(self::STATES_CFG_ITEM) ?? [];
        $actionName = static fn (int $state, string $fallback): string
            => (string) ($states[(string) $state]['actionName'] ?? $fallback);

        $actions = $docState === TaskDocument::STATE_OPEN
            ? [
                [
                    'id'            => 'close',
                    'close'         => TaskComments::CLOSE_RESOLVED,
                    'label'         => $actionName(TaskDocument::STATE_RESOLVED, 'Close as resolved'),
                    'labelWithText' => $this->text('composerCloseWithText', 'Comment and close'),
                ],
                [
                    'id'            => 'closeNotPlanned',
                    'close'         => TaskComments::CLOSE_NOT_PLANNED,
                    'label'         => $actionName(TaskDocument::STATE_NOT_PLANNED, 'Close as not planned'),
                    'labelWithText' => $this->text(
                        'composerCloseNotPlannedWithText',
                        'Comment and close as not planned',
                    ),
                ],
            ]
            : [
                [
                    'id'            => 'reopen',
                    'reopen'        => true,
                    'label'         => $actionName(TaskDocument::STATE_OPEN, 'Reopen'),
                    'labelWithText' => $this->text('composerReopenWithText', 'Comment and reopen'),
                ],
            ];

        return [
            'canComment'  => $this->userId !== null,
            'actions'     => $actions,
            'submitLabel' => $this->text('composerSubmit', 'Comment'),
            'placeholder' => $this->text('composerPlaceholder', 'Write a comment…'),
        ];
    }

    /** @param array<int, string> $names */
    private function userName(mixed $userId, array $names): string
    {
        $id = TaskDocument::userId($userId);
        return $id !== null && isset($names[$id]) && $names[$id] !== ''
            ? $names[$id]
            : $this->text('unknownUser', 'unknown user');
    }

    /** @param array<string, scalar> $params */
    private function text(string $key, string $englishFallback, array $params = []): string
    {
        return TaskTexts::text($this->config, $key, $englishFallback, $params);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function data(array $row): array
    {
        $data = $row['data'] ?? null;
        if (is_string($data) && $data !== '') {
            $data = json_decode($data, true);
        }
        return is_array($data) ? $data : [];
    }

    /** Čas položky strojově (`2026-12-02T10:14:00`); bez času `null`. */
    private static function iso(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s');
        }
        return is_string($value) && $value !== '' ? str_replace(' ', 'T', $value) : null;
    }
}
