<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\CrudController;
use Shipard\Api\Controller\FormController;
use Shipard\Api\Controller\ViewerController;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Api\TableAccessGuard;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Form\FormRegistry;
use Shipard\Core\Form\Lookup\LookupRegistry;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Core\Viewer\ViewerDefinition;
use Shipard\Core\Viewer\ViewerRegistry;

/** CRUD nad pevnými řádky — test práv nepotřebuje databázi. */
class FixedRowsCrudController extends CrudController
{
    protected function fetchList(string $tableName, array $columns, array $filters, array $sorts, int $limit, int $offset): array
    {
        return [['id' => 1]];
    }

    protected function countList(string $tableName, array $filters): int
    {
        return 1;
    }

    protected function fetchById(string $tableName, int $id, array $columns): ?array
    {
        return ['id' => $id];
    }
}

/**
 * Fronta odchozí pošty, její log a odesílatelé jsou jen pro správce: tělo
 * zprávy pozvánky a obnovy hesla nese odkaz s tokenem a odesílatel určuje,
 * kudy pošta odchází. Test jde nad **skutečnými** definicemi tabulek —
 * `adminOnly` z definice nesmí zmizet.
 */
class MailOutboundTablesAccessTest extends TestCase
{
    private const TABLES = ['core_mail_outbox', 'core_mail_outbox_log', 'core_mail_senders'];

    /** @return array<string, array{string}> */
    public static function tables(): array
    {
        return array_combine(self::TABLES, array_map(static fn (string $t): array => [$t], self::TABLES));
    }

    /** @return array<string, TableDefinition> */
    private function definitions(): array
    {
        $definitions = [];
        foreach (self::TABLES as $table) {
            $paths = glob(dirname(__DIR__, 4) . '/modules/*/*/tables/' . $table . '.jsonc') ?: [];
            $this->assertCount(1, $paths, "definition of {$table}");
            $definitions[$table] = TableDefinition::fromArray(
                ConfigLocalizer::localize(JsoncParser::parseFile($paths[0]), 'en'),
            );
        }
        return $definitions;
    }

    private function db(): DataSourceConnection
    {
        return (new \ReflectionClass(DataSourceConnection::class))->newInstanceWithoutConstructor();
    }

    private function user(): AuthContext
    {
        return new AuthContext(true, 2, 'session', 'shpd_st_y');
    }

    private function admin(): AuthContext
    {
        return new AuthContext(true, 1, 'session', 'shpd_st_x', isAdmin: true);
    }

    private function req(string $method = 'GET', string $body = ''): Request
    {
        return Request::fromArray($method, '/api/v1/x', [], $body, []);
    }

    private function statusOf(Response $response): int
    {
        return (new \ReflectionClass($response))->getProperty('status')->getValue($response);
    }

    private function assertAdminOnly(Response $response, string $what): void
    {
        $this->assertSame(403, $this->statusOf($response), $what);
        $this->assertSame('FORBIDDEN_ADMIN_ONLY', $response->getPayload()['error']['code'], $what);
    }

    #[DataProvider('tables')]
    public function testDefinitionIsAdminOnly(string $table): void
    {
        $definition = $this->definitions()[$table];

        $this->assertTrue($definition->adminOnly);
        $this->assertNull(TableAccessGuard::guardTable($table, $this->admin(), $definition));
    }

    #[DataProvider('tables')]
    public function testCrudIsForbiddenForNonAdmin(string $table): void
    {
        $ctrl = new FixedRowsCrudController($this->db(), $this->definitions(), null, $this->user());

        $this->assertAdminOnly($ctrl->list($table, $this->req()), 'list');
        $this->assertAdminOnly($ctrl->show($table, 1, $this->req()), 'show');
        $this->assertAdminOnly($ctrl->create($table, $this->req('POST', '{"email_from":"x@firma.example"}')), 'create');
    }

    #[DataProvider('tables')]
    public function testCrudReadsForAdmin(string $table): void
    {
        $ctrl = new FixedRowsCrudController($this->db(), $this->definitions(), null, $this->admin());

        $this->assertSame(200, $this->statusOf($ctrl->list($table, $this->req())));
        $this->assertSame(200, $this->statusOf($ctrl->show($table, 1, $this->req())));
    }

    #[DataProvider('tables')]
    public function testFormIsForbiddenForNonAdmin(string $table): void
    {
        $ctrl      = new FormController();
        $forms     = new FormRegistry();
        $lookups   = new LookupRegistry();
        $resolver  = new ModulePathResolver([]);
        $tableDefs = $this->definitions();

        $this->assertAdminOnly(
            $ctrl->meta($table, null, $tableDefs, $this->db(), $forms, null, $lookups, $resolver, 'en', [], $this->user()),
            'meta',
        );
        $this->assertAdminOnly(
            $ctrl->save(
                $table, null, $this->req('POST', '{"email_from":"x@firma.example"}'), $tableDefs, $this->db(),
                null, $forms, $resolver, $lookups, 'en', null, null, $this->user(),
            ),
            'save',
        );
    }

    public function testSendersViewerIsForbiddenForNonAdmin(): void
    {
        $registry = new ViewerRegistry();
        $registry->register(new ViewerDefinition(
            id: 'core.mail.senders',
            name: 'Mail senders',
            table: 'core_mail_senders',
            class: null,
            moduleId: 'core.mailOutbound',
            icon: null,
        ));
        $ctrl   = new ViewerController();
        $tables = $this->definitions();

        $this->assertAdminOnly($ctrl->meta('core.mail.senders', $this->user(), $registry, $tables, $this->db()), 'meta');
        $this->assertAdminOnly(
            $ctrl->rows('core.mail.senders', $this->req(), $this->user(), $registry, $tables, $this->db()),
            'rows',
        );
        $this->assertAdminOnly(
            $ctrl->detail('core.mail.senders', 1, $this->user(), $registry, $tables, $this->db()),
            'detail',
        );
    }
}
