<?php

declare(strict_types=1);

namespace Shipard\Tests\Integration\Tasks;

use Shipard\Api\AuthContext;
use Shipard\Api\Controller\CrudController;
use Shipard\Api\Controller\FormController;
use Shipard\Api\DocumentLoader;
use Shipard\Api\FormLoader;
use Shipard\Api\LookupLoader;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Core\Auth\CurrentUser;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentRegistry;
use Shipard\Core\Form\FormRegistry;
use Shipard\Core\Form\Lookup\LookupRegistry;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Tests\Integration\IntegrationTestCase;

/**
 * Úkoly proti skutečné databázi (#199 U2–U5): číslo při založení, přechody
 * stavů z formuláře přes dokument (událost v ose a `closed_at`), události
 * řešitele a ochrana tabulky osy před generickým zápisem.
 */
class TaskNumberingTest extends IntegrationTestCase
{
    private const TASKS = 'tasks_core_tasks';
    private const TIMELINE = 'tasks_core_timeline';
    private const USERS = 'core_system_users';

    private ModulePathResolver $resolver;
    private DocumentRegistry $documents;
    private ConfigRuntime $config;
    private FormRegistry $forms;
    private LookupRegistry $lookups;
    private AuthContext $auth;

    /** @var list<int> */
    private array $taskIds = [];

    /** @var list<int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!isset($this->tables[self::TIMELINE])) {
            $this->markTestSkipped('Data source is not upgraded to the tasks rebuild schema (run ds-upgrade).');
        }

        $this->resolver = new ModulePathResolver([dirname(__DIR__, 3) . '/modules']);
        $this->documents = DocumentLoader::load($this->dsConfig, $this->resolver);
        $this->config = ConfigRuntime::load($this->realDsPath, 'cs');
        $this->forms = FormLoader::load($this->dsConfig, $this->resolver);
        $this->lookups = LookupLoader::load($this->dsConfig, $this->resolver);

        $this->userIds[] = $this->createUser('it_task_author', active: true);
        $this->auth = new AuthContext(true, $this->userIds[0], 'session', null, true);
        CurrentUser::set($this->userIds[0]);
    }

    protected function onTearDown(): void
    {
        CurrentUser::reset();
        if ($this->taskIds !== []) {
            $this->db->execute('DELETE FROM %n WHERE [task] IN %in', self::TIMELINE, $this->taskIds);
            $this->db->execute('DELETE FROM %n WHERE [id] IN %in', self::TASKS, $this->taskIds);
        }
        if ($this->userIds !== []) {
            $this->db->execute('DELETE FROM %n WHERE [id] IN %in', self::USERS, $this->userIds);
        }
    }

    private function createUser(string $login, bool $active): int
    {
        $login .= '_' . bin2hex(random_bytes(4));
        return $this->db->insertRow(self::USERS, [
            'login' => $login,
            'full_name' => 'Integration ' . $login,
            'is_active' => $active ? 1 : 0,
            'is_system' => 0,
        ]);
    }

    /** @param array<string, mixed> $body */
    private function save(array $body, ?int $id): Response
    {
        $request = Request::fromArray(
            $id === null ? 'POST' : 'PUT', '/_ui/form/' . self::TASKS . '/save', [],
            (string) json_encode($body), ['Content-Type' => 'application/json'],
        );
        $response = (new FormController())->save(
            self::TASKS, $id, $request, $this->tables, $this->db, $this->config, $this->forms,
            $this->resolver, $this->lookups, 'cs', $this->documents, $this->dsConfig, $this->auth, null,
        );
        if ($id === null && in_array($response->getStatus(), [200, 201], true)) {
            $this->taskIds[] = (int) $response->getPayload()['data']['id'];
        }
        return $response;
    }

    /** @param array<string, mixed> $body */
    private function create(array $body): int
    {
        $response = $this->save($body, null);
        $this->assertContains($response->getStatus(), [200, 201], (string) json_encode($response->getPayload()));
        return (int) $response->getPayload()['data']['id'];
    }

    /** @return array<string, mixed> */
    private function task(int $id): array
    {
        return (array) $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', self::TASKS, $id);
    }

    /** @return list<array{kind: string, event: ?string, author: ?int, data: mixed, text: ?string}> */
    private function timeline(int $taskId): array
    {
        return array_map(
            static fn (array $row): array => [
                'kind' => (string) $row['kind'],
                'event' => $row['event'] === null ? null : (string) $row['event'],
                'author' => $row['author'] === null ? null : (int) $row['author'],
                'data' => $row['data'] === null ? null : json_decode((string) $row['data'], true),
                'text' => $row['text'] === null ? null : (string) $row['text'],
            ],
            $this->db->fetchAll(
                'SELECT [kind], [event], [author], [data], [text] FROM %n WHERE [task] = %i ORDER BY [created], [id]',
                self::TIMELINE, $taskId,
            ),
        );
    }

    public function testCreateAssignsConsecutiveNumbersAndOpenState(): void
    {
        $first = $this->create(['title' => 'Integration task A', 'due_date' => '2026-12-31']);
        // Stav z těla se u nového úkolu nebere — úkol vzniká otevřený (D4, D12).
        $second = $this->create(['title' => 'Integration task B', 'docState' => 40]);

        $a = $this->task($first);
        $b = $this->task($second);

        $this->assertGreaterThan(0, (int) $a['number']);
        $this->assertSame((int) $a['number'] + 1, (int) $b['number']);
        $this->assertSame(10, (int) $b['docState']);
        $this->assertSame(1, (int) $b['docStateMain']);
        $this->assertNull($b['closed_at']);
        $this->assertSame($this->userIds[0], (int) $a['created_by']);
        $this->assertNotNull($a['created']);
        $this->assertNotNull($a['modified']);
        $this->assertSame([], $this->timeline($first), 'termín při založení událost není');
        $this->assertSame([], $this->timeline($second));
    }

    public function testStateTransitionFromFormWritesEventAndClosedAt(): void
    {
        $id = $this->create(['title' => 'Integration task C']);

        $response = $this->save(['docState' => 40], $id);
        $this->assertSame(200, $response->getStatus(), (string) json_encode($response->getPayload()));

        $task = $this->task($id);
        $this->assertSame(40, (int) $task['docState']);
        $this->assertSame(4, (int) $task['docStateMain']);
        $this->assertNotNull($task['closed_at']);

        // Uzavřený úkol nejde přepnout rovnou do druhého uzavřeného stavu.
        $this->assertSame(422, $this->save(['docState' => 70], $id)->getStatus());

        $response = $this->save(['docState' => 10], $id);
        $this->assertSame(200, $response->getStatus(), (string) json_encode($response->getPayload()));

        $task = $this->task($id);
        $this->assertSame(10, (int) $task['docState']);
        $this->assertNull($task['closed_at']);

        $timeline = $this->timeline($id);
        $this->assertSame(['resolved', 'reopened'], array_column($timeline, 'event'));
        $this->assertSame(['event', 'event'], array_column($timeline, 'kind'));
        $this->assertSame([$this->userIds[0], $this->userIds[0]], array_column($timeline, 'author'));
    }

    public function testAssigneeChangesWriteEventsAndInactiveUserIsRejected(): void
    {
        $active = $this->userIds[] = $this->createUser('it_task_assignee', active: true);
        $inactive = $this->userIds[] = $this->createUser('it_task_inactive', active: false);

        $id = $this->create(['title' => 'Integration task D', 'assignee' => $active]);
        $number = (int) $this->task($id)['number'];

        $response = $this->save(['title' => 'Integration task D', 'assignee' => $inactive], $id);
        $this->assertSame(422, $response->getStatus());
        $this->assertSame($active, (int) $this->task($id)['assignee']);

        $response = $this->save(['title' => 'Integration task D', 'assignee' => null, 'due_date' => '2027-01-15'], $id);
        $this->assertSame(200, $response->getStatus(), (string) json_encode($response->getPayload()));

        $task = $this->task($id);
        $this->assertNull($task['assignee']);
        $this->assertSame($number, (int) $task['number'], 'číslo se uložením nemění');

        $timeline = $this->timeline($id);
        $this->assertSame(['assigned', 'unassigned', 'dueDate'], array_column($timeline, 'event'));
        $this->assertSame(['assignee' => $active], $timeline[0]['data']);
        $this->assertSame(['dueDate' => '2027-01-15'], $timeline[2]['data']);
    }

    public function testTimelineIsClosedToGenericWrites(): void
    {
        $id = $this->create(['title' => 'Integration task E']);
        $this->save(['docState' => 70], $id);

        $row = (array) $this->db->fetchRow('SELECT * FROM %n WHERE [task] = %i', self::TIMELINE, $id);
        $rowId = (int) $row['id'];
        $crud = new CrudController($this->db, $this->tables, $this->config, $this->auth, $this->documents);
        $json = static fn (string $method, array $body): Request => Request::fromArray(
            $method, '/' . self::TIMELINE, [], (string) json_encode($body), ['Content-Type' => 'application/json'],
        );

        $tampered = ['task' => $id, 'kind' => 'comment', 'event' => null, 'text' => 'tampered', 'author' => 999999];

        $created = $crud->create(self::TIMELINE, $json('POST', $tampered));
        $this->assertGreaterThanOrEqual(400, $created->getStatus());

        $crud->update(self::TIMELINE, $rowId, $json('PUT', $tampered));
        $crud->patch(self::TIMELINE, $rowId, $json('PATCH', ['text' => 'tampered']));
        $this->assertGreaterThanOrEqual(400, $crud->delete(self::TIMELINE, $rowId)->getStatus());

        $formRequest = Request::fromArray(
            'PUT', '/_ui/form/' . self::TIMELINE . '/save', [],
            (string) json_encode($tampered), ['Content-Type' => 'application/json'],
        );
        $formResponse = (new FormController())->save(
            self::TIMELINE, $rowId, $formRequest, $this->tables, $this->db, $this->config, $this->forms,
            $this->resolver, $this->lookups, 'cs', $this->documents, $this->dsConfig, $this->auth, null,
        );
        $this->assertGreaterThanOrEqual(400, $formResponse->getStatus());

        $after = (array) $this->db->fetchRow('SELECT * FROM %n WHERE [id] = %i', self::TIMELINE, $rowId);
        $this->assertEquals($row, $after, 'řádek osy se generickým zápisem nezměnil');
        $this->assertSame(
            1,
            (int) $this->db->fetchSingle('SELECT COUNT(*) FROM %n WHERE [task] = %i', self::TIMELINE, $id),
        );
    }
}
