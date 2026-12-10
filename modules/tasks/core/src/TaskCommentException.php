<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core;

/**
 * Odmítnutý komentář nebo přechod úkolu ze služby `TaskComments` (#199 U6).
 * Nese kód chyby pro API a stav HTTP; text je anglický — frontend překládá
 * podle kódu.
 */
final class TaskCommentException extends \RuntimeException
{
    public const NOT_FOUND = 'TASK_NOT_FOUND';
    public const COMMENT_NOT_FOUND = 'TASK_COMMENT_NOT_FOUND';
    public const FORBIDDEN = 'TASK_COMMENT_FORBIDDEN';
    public const EMPTY = 'TASK_COMMENT_EMPTY';
    public const INVALID = 'TASK_COMMENT_INVALID';
    public const INVALID_TRANSITION = 'TASK_TRANSITION_INVALID';
    public const SAVE_FAILED = 'TASK_SAVE_FAILED';

    /** @param list<array{field: string, code: string, message: string}> $details chyby validace úkolu */
    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function taskNotFound(int $taskId): self
    {
        return new self(self::NOT_FOUND, "Task {$taskId} not found", 404);
    }

    public static function commentNotFound(int $commentId): self
    {
        return new self(self::COMMENT_NOT_FOUND, "Comment {$commentId} not found", 404);
    }

    public static function notAuthor(): self
    {
        return new self(self::FORBIDDEN, 'Only the author can edit a comment', 403);
    }

    public static function emptyText(): self
    {
        return new self(self::EMPTY, 'Comment text is required', 422);
    }

    public static function invalid(string $message): self
    {
        return new self(self::INVALID, $message, 422);
    }

    public static function invalidTransition(int $from, int $to): self
    {
        return new self(self::INVALID_TRANSITION, "Transition from state {$from} to {$to} is not allowed.", 422);
    }

    /** @param list<array{field: string, code: string, message: string}> $details */
    public static function saveFailed(string $message, array $details = []): self
    {
        return new self(self::SAVE_FAILED, $message, 422, $details);
    }
}
