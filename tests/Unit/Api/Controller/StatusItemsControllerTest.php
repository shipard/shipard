<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\StatusItemsController;
use Shipard\Api\Response;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItemCollector;
use Shipard\Core\Status\StatusItemRegistry;
use Shipard\Tests\Fixtures\Core\Status\StaticProvider;

/** `GET /_ui/status-items` (#128 D6): 401 anonym, 200 přihlášený i bez práv správce; kontext se staví až po kontrole. */
final class StatusItemsControllerTest extends TestCase
{
    private int $contextBuilds = 0;

    public function testAnonymousGets401WithoutBuildingContext(): void
    {
        $resp = $this->controller()->index(AuthContext::anonymous());

        $this->assertSame(401, $this->getStatus($resp));
        $this->assertSame('UNAUTHORIZED', $resp->getPayload()['error']['code']);
        $this->assertSame(0, $this->contextBuilds);
    }

    public function testSignedInUserGetsItems(): void
    {
        $resp = $this->controller()->index(new AuthContext(true, 1, 'session', 'shpd_st_test'));

        $this->assertSame(200, $this->getStatus($resp));
        $this->assertSame(
            ['items' => [[
                'id' => 'fixture.static', 'group' => 'module', 'tone' => 'info', 'icon' => 'info',
                'label' => 'Fixture', 'text' => 'Fixture item.', 'order' => 1000,
                'actions' => [], 'progress' => null,
            ]]],
            $resp->getPayload()['data'],
        );
        $this->assertSame(1, $this->contextBuilds);
    }

    public function testNoProvidersGiveEmptyItemsList(): void
    {
        $resp = $this->controller(new StatusItemRegistry())->index(new AuthContext(true, 1, 'session', 'shpd_st_test'));

        $this->assertSame(200, $this->getStatus($resp));
        $this->assertSame(['items' => []], $resp->getPayload()['data']);
        $this->assertStringContainsString('"items":[]', (string) json_encode($resp->getPayload()));
    }

    private function controller(?StatusItemRegistry $registry = null): StatusItemsController
    {
        if ($registry === null) {
            $registry = new StatusItemRegistry();
            $registry->add('fixture', 10, new StaticProvider());
        }
        $db = $this->createStub(DataSourceConnection::class);
        $ds = $this->createStub(DataSourceConfig::class);

        return new StatusItemsController($registry, new StatusItemCollector(), function () use ($db, $ds): StatusContext {
            $this->contextBuilds++;
            return new StatusContext($db, null, $ds, null, 'cs');
        });
    }

    private function getStatus(Response $response): int
    {
        return (new \ReflectionClass($response))->getProperty('status')->getValue($response);
    }
}
