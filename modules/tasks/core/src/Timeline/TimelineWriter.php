<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core\Timeline;

use Dibi\Connection;
use Shipard\Core\Auth\CurrentUser;

/**
 * Jediné místo zápisu do časové osy úkolu (`tasks_core_timeline`, #199 D14).
 *
 * Komentář zapisuje služba `TaskComments` (a `TaskDocument`, když jde
 * komentář spolu s přechodem stavu), události `TaskDocument` při uložení
 * úkolu. Autor je přihlášený uživatel; strojový kontext (CLI, cron) nechává
 * `NULL`. Údaje události jsou id a hodnoty, nikdy texty — větu skládá
 * server až při čtení (D18).
 */
final class TimelineWriter
{
    public const TABLE = 'tasks_core_timeline';

    public const KIND_COMMENT = 'comment';
    public const KIND_EVENT   = 'event';

    public const EVENT_ASSIGNED         = 'assigned';
    public const EVENT_UNASSIGNED       = 'unassigned';
    public const EVENT_DUE_DATE         = 'dueDate';
    public const EVENT_DUE_DATE_CLEARED = 'dueDateCleared';
    public const EVENT_RESOLVED         = 'resolved';
    public const EVENT_NOT_PLANNED      = 'notPlanned';
    public const EVENT_REOPENED         = 'reopened';

    /** @return int id vloženého komentáře */
    public static function comment(Connection $db, int $taskId, string $text): int
    {
        $db->insert(self::TABLE, [
            'task'    => $taskId,
            'kind'    => self::KIND_COMMENT,
            'author'  => CurrentUser::id(),
            'created' => date('Y-m-d H:i:s'),
            'text'    => $text,
        ])->execute();

        return (int) $db->getInsertId();
    }

    /** Přepíše text komentáře a poznamená čas úpravy (#199 D13). Autor a čas vzniku se nemění. */
    public static function editComment(Connection $db, int $commentId, string $text): void
    {
        $db->update(self::TABLE, [
            'text'   => $text,
            'edited' => date('Y-m-d H:i:s'),
        ])->where('[id] = %i AND [kind] = %s', $commentId, self::KIND_COMMENT)->execute();
    }

    /** @param array<string, int|string>|null $data údaje události — id a hodnoty */
    public static function event(Connection $db, int $taskId, string $event, ?array $data = null): void
    {
        $db->insert(self::TABLE, [
            'task'    => $taskId,
            'kind'    => self::KIND_EVENT,
            'event'   => $event,
            'author'  => CurrentUser::id(),
            'created' => date('Y-m-d H:i:s'),
            'data'    => $data !== null ? json_encode($data, JSON_THROW_ON_ERROR) : null,
        ])->execute();
    }
}
