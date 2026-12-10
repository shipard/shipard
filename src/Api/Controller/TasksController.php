<?php

declare(strict_types=1);

namespace Shipard\Api\Controller;

use Shipard\Api\AuthContext;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Api\TableAccessGuard;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\DocStateConfig;
use Shipard\Core\Document\DocumentEventDispatcher;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Module\Tasks\Core\TaskCommentException;
use Shipard\Module\Tasks\Core\TaskComments;
use Shipard\Module\Tasks\Core\TaskDocument;

/**
 * Komentáře úkolů (#199 D13, D16, U6):
 *   POST  /_tasks/tasks/{id}/comments   — {text?, close?: "resolved"|"notPlanned", reopen?: bool}
 *         komentář, komentář s uzavřením / znovuotevřením, nebo jen přechod
 *   PATCH /_tasks/comments/{commentId}  — {text}; jen autor komentáře
 *
 * Odpověď obou je `{ok: true}` — frontend si detail úkolu načte znovu.
 * Přístup jako k tabulce úkolů (`TableAccessGuard`); pravidla jsou ve službě
 * `TaskComments`, controller jen čte tělo a překládá chyby. Do logu jde, kdo
 * a k čemu psal — nikdy text komentáře.
 */
class TasksController
{
    /**
     * @param array<string, TableDefinition> $tables
     */
    public function __construct(
        private readonly DataSourceConnection $db,
        private readonly array $tables,
        private readonly ?ConfigRuntime $config = null,
        private readonly ?DataSourceConfig $dsConfig = null,
        private readonly ?DocumentRegistry $documents = null,
        private readonly ?DocumentEventDispatcher $dispatcher = null,
    ) {
    }

    /** POST /_tasks/tasks/{id}/comments */
    public function addComment(int $taskId, Request $request, AuthContext $auth): Response
    {
        $denied = $this->guard($auth);
        if ($denied !== null) {
            return $denied;
        }

        $body = $request->getBody() ?? [];
        $text = $body['text'] ?? null;
        $close = $body['close'] ?? null;
        $reopen = $body['reopen'] ?? false;
        if (($text !== null && !is_string($text)) || ($close !== null && !is_string($close)) || !is_bool($reopen)) {
            return Response::error('TASK_COMMENT_INVALID', 'Invalid comment request', 422);
        }

        try {
            $this->service()->add($taskId, $text, $close, $reopen);
        } catch (TaskCommentException $e) {
            return $this->failed($e, $auth, ['task' => $taskId]);
        }

        ErrorLogger::info('Task comment', [
            'user'    => $auth->userId,
            'task'    => $taskId,
            'comment' => trim((string) $text) !== '',
            'close'   => $close,
            'reopen'  => $reopen,
        ]);

        return Response::success(['ok' => true]);
    }

    /** PATCH /_tasks/comments/{commentId} */
    public function editComment(int $commentId, Request $request, AuthContext $auth): Response
    {
        $denied = $this->guard($auth);
        if ($denied !== null) {
            return $denied;
        }

        $text = ($request->getBody() ?? [])['text'] ?? null;
        if ($text !== null && !is_string($text)) {
            return Response::error('TASK_COMMENT_INVALID', 'Invalid comment request', 422);
        }

        try {
            $this->service()->edit($commentId, $text, $auth->userId);
        } catch (TaskCommentException $e) {
            return $this->failed($e, $auth, ['commentId' => $commentId]);
        }

        ErrorLogger::info('Task comment', ['user' => $auth->userId, 'commentId' => $commentId, 'edit' => true]);

        return Response::success(['ok' => true]);
    }

    /** Přihlášení, aktivní modul úkolů a přístup k tabulce úkolů. */
    private function guard(AuthContext $auth): ?Response
    {
        if (!$auth->isAuthenticated) {
            return Response::error('UNAUTHORIZED', 'Authentication required', 401);
        }
        if (!isset($this->tables[TaskDocument::TABLE])) {
            return Response::error('NOT_FOUND', 'Tasks are not available in this data source', 404);
        }
        return TableAccessGuard::guardTable(TaskDocument::TABLE, $auth, $this->tables[TaskDocument::TABLE]);
    }

    /** @param array<string, mixed> $context */
    private function failed(TaskCommentException $e, AuthContext $auth, array $context): Response
    {
        ErrorLogger::info('Task comment', ['user' => $auth->userId, 'result' => $e->errorCode] + $context);

        return Response::error($e->errorCode, $e->getMessage(), $e->status, $e->details);
    }

    /** Služba komentářů nad gateway tabulky úkolů — šev pro testy. */
    protected function service(): TaskComments
    {
        $definition = $this->tables[TaskDocument::TABLE];
        $connection = $this->db->getDibiConnection();

        $gateway = new TableGateway(
            TaskDocument::TABLE,
            $connection,
            $this->documents ?? new DocumentRegistry(),
            $definition->childTables,
            $this->config,
            $this->dsConfig,
            $this->dispatcher,
            $definition->docStates,
            $definition,
        );
        $states = DocStateConfig::fromCfgItem(
            $definition->docStates !== null ? $this->config?->cfgItem($definition->docStates->cfgItem) : null,
        );

        return new TaskComments($connection, $gateway, $states);
    }
}
