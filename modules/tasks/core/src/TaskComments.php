<?php

declare(strict_types=1);

namespace Shipard\Module\Tasks\Core;

use Dibi\Connection;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Document\TableGateway;
use Shipard\Module\Tasks\Core\Timeline\TimelineWriter;

/**
 * Komentáře úkolu (#199 D13, D16, U6): přidání komentáře — samotného, nebo
 * spolu s uzavřením či znovuotevřením úkolu — a úprava vlastního komentáře.
 *
 * Komentář s přechodem stavu jde **přes dokument úkolu**: služba uloží úkol
 * v novém stavu s klíčem `_comment` a `TaskDocument` komentář i událost
 * zapíše v jedné transakci uložení (komentář před událostí). Neplatný
 * přechod nebo chyba uložení tak nezapíše nic. Samotný komentář úkol
 * nemění a zapisuje se rovnou do osy.
 */
final class TaskComments
{
    public const CLOSE_RESOLVED = 'resolved';
    public const CLOSE_NOT_PLANNED = 'notPlanned';

    private const CLOSE_STATES = [
        self::CLOSE_RESOLVED    => TaskDocument::STATE_RESOLVED,
        self::CLOSE_NOT_PLANNED => TaskDocument::STATE_NOT_PLANNED,
    ];

    /** @param TableGateway $tasks gateway tabulky úkolů (s dokumentem úkolu a jeho stavy) */
    public function __construct(
        private readonly Connection $db,
        private readonly TableGateway $tasks,
        private readonly DocStateConfig $states,
    ) {
    }

    /**
     * Přidá komentář, případně jen změní stav (uzavření bez komentáře).
     *
     * @param string|null $close `resolved` | `notPlanned` — uzavřít úkol
     * @param bool $reopen znovu otevřít uzavřený úkol
     * @throws TaskCommentException
     */
    public function add(int $taskId, ?string $text, ?string $close = null, bool $reopen = false): void
    {
        $text = trim((string) $text);

        if ($close !== null && !isset(self::CLOSE_STATES[$close])) {
            throw TaskCommentException::invalid("Unknown close value '{$close}'");
        }
        if ($close !== null && $reopen) {
            throw TaskCommentException::invalid('A task cannot be closed and reopened at once');
        }
        $target = $reopen ? TaskDocument::STATE_OPEN : ($close !== null ? self::CLOSE_STATES[$close] : null);

        if ($text === '' && $target === null) {
            throw TaskCommentException::emptyText();
        }

        $task = $this->tasks->loadDocument($taskId);
        if ($task === null) {
            throw TaskCommentException::taskNotFound($taskId);
        }

        if ($target === null) {
            // Komentovat jde i uzavřený úkol — úkol sám se nemění.
            TimelineWriter::comment($this->db, $taskId, $text);
            return;
        }

        $current = (int) ($task['docState'] ?? 0);
        if ($target === $current || !$this->states->isTransitionAllowed($current, $target)) {
            throw TaskCommentException::invalidTransition($current, $target);
        }

        $task['docState'] = $target;
        $task['docStateMain'] = $this->states->getMainState($target);
        if ($text !== '') {
            $task[TaskDocument::COMMENT_KEY] = $text;
        }

        $result = $this->tasks->saveDocument($task);
        if (!$result->isSuccess()) {
            $details = array_map(
                static fn ($error): array => [
                    'field'   => (string) $error->column,
                    'code'    => $error->code !== '' ? (string) $error->code : 'INVALID',
                    'message' => (string) $error->message,
                ],
                $result->getValidation()?->getErrors() ?? [],
            );
            throw TaskCommentException::saveFailed($result->getErrorMessage() ?? 'Task could not be saved', $details);
        }
    }

    /**
     * Přepíše text komentáře. Upravit ho smí jen jeho autor; událost
     * upravit nejde.
     *
     * @throws TaskCommentException
     */
    public function edit(int $commentId, ?string $text, ?int $userId): void
    {
        $comment = $this->comment($commentId);
        if ($comment === null || (string) $comment['kind'] !== TimelineWriter::KIND_COMMENT) {
            throw TaskCommentException::commentNotFound($commentId);
        }
        if ($userId === null || TaskDocument::userId($comment['author'] ?? null) !== $userId) {
            throw TaskCommentException::notAuthor();
        }

        $text = trim((string) $text);
        if ($text === '') {
            throw TaskCommentException::emptyText();
        }

        TimelineWriter::editComment($this->db, $commentId, $text);
    }

    /**
     * Id úkolu, ke kterému komentář patří — `null`, když komentář není.
     * Controller podle něj ověřuje přístup k úkolu.
     */
    public function taskOf(int $commentId): ?int
    {
        $comment = $this->comment($commentId);
        return $comment !== null ? (int) $comment['task'] : null;
    }

    /** @return array<string, mixed>|null */
    private function comment(int $commentId): ?array
    {
        $row = $this->db->fetch(
            'SELECT [id], [task], [kind], [author] FROM %n WHERE [id] = %i',
            TimelineWriter::TABLE,
            $commentId,
        );
        return $row !== null ? $row->toArray() : null;
    }
}
