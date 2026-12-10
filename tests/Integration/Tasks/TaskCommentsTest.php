<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Tasks;

use Shipard\Api\AuthContext;
use Shipard\Api\Controller\TasksController;
use Shipard\Api\DocumentLoader;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Core\Auth\CurrentUser;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Module\Tasks\Core\TasksViewer;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Komentáře úkolů proti skutečné databázi (#199 D13, D16, U6): komentář,
 * komentář s uzavřením v jedné transakci, znovuotevření, úprava jen
 * autorem — a časová osa v detailu vieweru.
 */
class TaskCommentsTest extends IntegrationTestCase
{
    private const TASKS = 'tasks_core_tasks';
    private const TIMELINE = 'tasks_core_timeline';
    private const USERS = 'core_system_users';

    private DocumentRegistry $documents;
    private ConfigRuntime $config;

    private int $author;
    private int $other;

    /** @var list<int> */
    private array $taskIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!isset($this->tables[self::TIMELINE])) {
            $this->markTestSkipped('Data source is not upgraded to the tasks rebuild schema (run ds-upgrade).');
        }

        $resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $this->documents = DocumentLoader::load($this->dsConfig, $resolver);
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');

        $this->author = $this->createUser('it_comment_author', 'Petr Svoboda');
        $this->other = $this->createUser('it_comment_other', 'Jana Horáková');
        CurrentUser::set($this->author);
        // Controller loguje každé volání na úrovni info — v testu jen šum.
        ErrorLogger::setLogLevel('error');
    }

    protected function onTearDown(): void
    {
        ErrorLogger::resetForTesting();
        CurrentUser::reset();
        if ($this->taskIds !== []) {
            $this->db->execute('DELETE FROM %n WHERE [task] IN %in', self::TIMELINE, $this->taskIds);
            $this->db->execute('DELETE FROM %n WHERE [id] IN %in', self::TASKS, $this->taskIds);
        }
        $this->db->execute('DELETE FROM %n WHERE [id] IN %in', self::USERS, [$this->author ?? 0, $this->other ?? 0]);
    }

    private function createUser(string $login, string $name): int
    {
        return $this->db->insertRow(self::USERS, [
            'login' => $login . '_' . bin2hex(random_bytes(4)),
            'full_name' => $name,
            'is_active' => 1,
            'is_system' => 0,
        ]);
    }

    private function gateway(): TableGateway
    {
        $definition = $this->tables[self::TASKS];
        return new TableGateway(
            self::TASKS, $this->db->getDibiConnection(), $this->documents, $definition->childTables,
            $this->config, $this->dsConfig, null, $definition->docStates, $definition,
        );
    }

    private function createTask(string $title = 'Integration comments'): int
    {
        $result = $this->gateway()->saveDocument(['title' => $title, 'description' => 'Popis']);
        $this->assertTrue($result->isSuccess());
        $id = (int) $result->getData()['id'];
        $this->taskIds[] = $id;
        return $id;
    }

    private function controller(): TasksController
    {
        return new TasksController($this->db, $this->tables, $this->config, $this->dsConfig, $this->documents);
    }

    /** @param array<string, mixed> $body */
    private function post(int $taskId, array $body, ?int $userId = null): Response
    {
        return $this->as($userId, fn (AuthContext $auth): Response => $this->controller()->addComment(
            $taskId,
            Request::fromArray('POST', "/_tasks/tasks/{$taskId}/comments", [], (string) json_encode($body), ['Content-Type' => 'application/json']),
            $auth,
        ));
    }

    /** @param array<string, mixed> $body */
    private function patch(int $commentId, array $body, ?int $userId = null): Response
    {
        return $this->as($userId, fn (AuthContext $auth): Response => $this->controller()->editComment(
            $commentId,
            Request::fromArray('PATCH', "/_tasks/comments/{$commentId}", [], (string) json_encode($body), ['Content-Type' => 'application/json']),
            $auth,
        ));
    }

    /** Volání jako daný uživatel (výchozí autor) — jako v požadavku API. */
    private function as(?int $userId, callable $call): Response
    {
        $userId ??= $this->author;
        CurrentUser::set($userId);
        try {
            return $call(new AuthContext(true, $userId, 'session', null, false));
        } finally {
            CurrentUser::set($this->author);
        }
    }

    /** @return array<string, mixed> */
    private function task(int $id): array
    {
        return (array) $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', self::TASKS, $id);
    }

    /** @return list<array<string, mixed>> */
    private function timeline(int $taskId): array
    {
        return $this->db->fetchAll(
            'SELECT [id], [kind], [event], [author], [text], [edited] FROM %n WHERE [task] = %i ORDER BY [created], [id]',
            self::TIMELINE, $taskId,
        );
    }

    private static function code(Response $response): ?string
    {
        return $response->getPayload()['error']['code'] ?? null;
    }

    public function testCommentIsAddedAndTaskStaysOpen(): void
    {
        $task = $this->createTask();

        $response = $this->post($task, ['text' => "  První **komentář**\n"]);

        $this->assertSame(200, $response->getStatus(), (string) json_encode($response->getPayload()));
        $this->assertSame(['ok' => true], $response->getPayload()['data']);
        $timeline = $this->timeline($task);
        $this->assertCount(1, $timeline);
        $this->assertSame('comment', $timeline[0]['kind']);
        $this->assertSame('První **komentář**', $timeline[0]['text']);
        $this->assertSame($this->author, (int) $timeline[0]['author']);
        $this->assertNull($timeline[0]['edited']);
        $this->assertSame(10, (int) $this->task($task)['docState']);
    }

    public function testEmptyCommentWithoutTransitionIsRejected(): void
    {
        $task = $this->createTask();

        foreach ([[], ['text' => '   '], ['text' => null]] as $body) {
            $response = $this->post($task, $body);
            $this->assertSame(422, $response->getStatus());
            $this->assertSame('TASK_COMMENT_EMPTY', self::code($response));
        }
        $this->assertSame([], $this->timeline($task));
    }

    public function testCommentAndCloseWritesCommentBeforeTheEvent(): void
    {
        $task = $this->createTask();

        $response = $this->post($task, ['text' => 'Hotovo, uzavírám.', 'close' => 'resolved']);

        $this->assertSame(200, $response->getStatus(), (string) json_encode($response->getPayload()));
        $timeline = $this->timeline($task);
        $this->assertSame(['comment', 'event'], array_column($timeline, 'kind'));
        $this->assertSame('Hotovo, uzavírám.', $timeline[0]['text']);
        $this->assertSame('resolved', $timeline[1]['event']);
        $stored = $this->task($task);
        $this->assertSame(40, (int) $stored['docState']);
        $this->assertSame(4, (int) $stored['docStateMain']);
        $this->assertNotNull($stored['closed_at']);
    }

    public function testCloseWithoutTextAndReopenWithText(): void
    {
        $task = $this->createTask();

        $this->assertSame(200, $this->post($task, ['close' => 'notPlanned'])->getStatus());
        $this->assertSame(70, (int) $this->task($task)['docState']);

        // Uzavřený úkol jde komentovat i znovu otevřít s komentářem.
        $this->assertSame(200, $this->post($task, ['text' => 'Ještě poznámka'])->getStatus());
        $this->assertSame(70, (int) $this->task($task)['docState']);
        $this->assertSame(200, $this->post($task, ['text' => 'Vracím zpět', 'reopen' => true])->getStatus());

        $stored = $this->task($task);
        $this->assertSame(10, (int) $stored['docState']);
        $this->assertNull($stored['closed_at']);
        $timeline = $this->timeline($task);
        $this->assertSame(['event', 'comment', 'comment', 'event'], array_column($timeline, 'kind'));
        $this->assertSame(['notPlanned', null, null, 'reopened'], array_column($timeline, 'event'));
    }

    public function testInvalidTransitionWritesNothing(): void
    {
        $task = $this->createTask();

        // Otevřený úkol nejde znovu otevřít, uzavřený nejde uzavřít jinak.
        $reopen = $this->post($task, ['text' => 'Nemá se zapsat', 'reopen' => true]);
        $this->assertSame(422, $reopen->getStatus());
        $this->assertSame('TASK_TRANSITION_INVALID', self::code($reopen));

        $this->post($task, ['close' => 'resolved']);
        $again = $this->post($task, ['text' => 'Nemá se zapsat', 'close' => 'notPlanned']);
        $this->assertSame(422, $again->getStatus());
        $this->assertSame('TASK_TRANSITION_INVALID', self::code($again));

        $this->assertSame(['event'], array_column($this->timeline($task), 'kind'));
        $this->assertSame(40, (int) $this->task($task)['docState']);
    }

    public function testInvalidRequestsAndUnknownTask(): void
    {
        $task = $this->createTask();

        $this->assertSame('TASK_COMMENT_INVALID', self::code($this->post($task, ['text' => 'x', 'close' => 'later'])));
        $this->assertSame('TASK_COMMENT_INVALID', self::code($this->post($task, ['close' => 'resolved', 'reopen' => true])));
        $this->assertSame('TASK_COMMENT_INVALID', self::code($this->post($task, ['text' => ['x']])));
        $this->assertSame('TASK_COMMENT_INVALID', self::code($this->post($task, ['text' => 'x', 'reopen' => 'yes'])));

        $missing = $this->post(2000000000, ['text' => 'x']);
        $this->assertSame(404, $missing->getStatus());
        $this->assertSame('TASK_NOT_FOUND', self::code($missing));

        $anonymous = $this->controller()->addComment(
            $task,
            Request::fromArray('POST', '/x', [], '{"text":"x"}', ['Content-Type' => 'application/json']),
            new AuthContext(false, null, null, null, false),
        );
        $this->assertSame(401, $anonymous->getStatus());
        $this->assertSame([], $this->timeline($task));
    }

    public function testOnlyTheAuthorEditsACommentAndEventsCannotBeEdited(): void
    {
        $task = $this->createTask();
        $this->post($task, ['text' => 'Původní text', 'close' => 'resolved']);
        [$comment, $event] = $this->timeline($task);

        $foreign = $this->patch((int) $comment['id'], ['text' => 'Cizí zásah'], $this->other);
        $this->assertSame(403, $foreign->getStatus());
        $this->assertSame('TASK_COMMENT_FORBIDDEN', self::code($foreign));

        $empty = $this->patch((int) $comment['id'], ['text' => '  ']);
        $this->assertSame(422, $empty->getStatus());

        $this->assertSame(404, $this->patch((int) $event['id'], ['text' => 'Přepsaná událost'])->getStatus());
        $this->assertSame(404, $this->patch(2000000000, ['text' => 'x'])->getStatus());

        $stored = $this->timeline($task);
        $this->assertSame('Původní text', $stored[0]['text']);
        $this->assertNull($stored[0]['edited']);
        $this->assertNull($stored[1]['text']);

        $ok = $this->patch((int) $comment['id'], ['text' => 'Opravený text']);
        $this->assertSame(200, $ok->getStatus(), (string) json_encode($ok->getPayload()));
        $stored = $this->timeline($task);
        $this->assertSame('Opravený text', $stored[0]['text']);
        $this->assertNotNull($stored[0]['edited']);
        $this->assertSame($this->author, (int) $stored[0]['author']);
    }

    public function testViewerDetailShowsTheTimeline(): void
    {
        $task = $this->createTask('Integration timeline');
        $this->post($task, ['text' => 'Komentář autora']);
        $this->post($task, ['text' => 'Komentář kolegyně', 'close' => 'resolved'], $this->other);

        $viewer = new TasksViewer($this->db, self::TASKS);
        $viewer->setConfig($this->config);
        $viewer->setLanguage('cs');
        $viewer->setTables($this->tables);
        $detail = $viewer->renderDetail($task);

        $this->assertSame('Integration timeline', $detail['title']);
        $this->assertStringContainsString('Založil Petr Svoboda', (string) $detail['subtitle']);
        $this->assertStringContainsString('2 komentáře', (string) $detail['subtitle']);
        $this->assertSame(['Vyřešený'], array_column($detail['badges'], 'label'));

        $content = $detail['tabs'][0]['content'];
        $this->assertSame('task-timeline', $content['type']);
        $this->assertSame(['description', 'comment', 'comment', 'event'], array_column($content['items'], 'kind'));
        $this->assertSame('Popis', $content['items'][0]['text']);
        $this->assertTrue($content['items'][1]['canEdit']);
        $this->assertFalse($content['items'][2]['canEdit']);
        $this->assertSame('Jana Horáková', $content['items'][3]['author']);
        $this->assertSame('uzavřeno jako vyřešené', $content['items'][3]['text']);
        $this->assertSame('check', $content['items'][3]['icon']);
        $this->assertSame('reopen', $content['composer']['actions'][0]['id']);
        $this->assertSame('Znovu otevřít', $content['composer']['actions'][0]['label']);

        // Řádek seznamu počítá jen komentáře, ne události.
        $rows = $viewer->selectRows('Integration timeline', [['id' => 'viewGroup', 'value' => 'all']], 0);
        $row = $viewer->renderRow(array_values(array_filter($rows, static fn (array $r): bool => (int) $r['id'] === $task))[0]);
        $this->assertContains('2 komentáře', array_column($row['t2'], 'text'));
    }
}
