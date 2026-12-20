<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\MiniAppsController;
use Shipard\Api\ReadOnlyPolicy;
use Shipard\Api\ReadOnlyVerdict;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Api\Route;
use Shipard\Api\Router;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\MiniApp\MiniAppContext;
use Shipard\Core\MiniApp\MiniAppRegistry;
use Shipard\Core\MiniApp\MiniAppRunner;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Tests\Unit\Core\Module\UiExtensionFixtures;

/**
 * `GET /_ui/mini-apps` a `GET|POST /_ui/mini-apps/{id}/op/{operace}`
 * (#184 U4, U5) nad fixturním modulem `test.miniApps`: konfigurace se
 * kompiluje z modulů zapnutých ve zdroji dat, takže test jde celou cestou
 * deklarace → cfgItem → registr → třída. 401 / 403 / 404 / 405 / 422,
 * izolace selhání třídy a zápis ve zdroji dat jen ke čtení.
 */
final class MiniAppsControllerTest extends TestCase
{
    use UiExtensionFixtures;

    private int $contextBuilds = 0;

    protected function setUp(): void
    {
        $this->setUpUiExtensionFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownUiExtensionFixtures();
    }

    /** Konfigurace zdroje dat zkompilovaná z fixturních modulů — jako po `ds-upgrade`. */
    private function compiledConfig(array $modules, string $language): ConfigRuntime
    {
        $errors = [];
        $resolved = ModuleResolver::resolve(ModuleLoader::loadAllModules(self::uiFixtureResolver()), $modules, $errors);
        $this->assertSame([], $errors);

        ConfigCompiler::compile($resolved, self::uiFixtureResolver(), ['cs', 'en'], $this->uiTmpDir . '/ds/config/configuration');

        return ConfigRuntime::load($this->uiTmpDir . '/ds', $language);
    }

    /** @param list<string> $modules moduly zapnuté ve zdroji dat */
    private function controller(array $modules = ['test.miniApps'], string $language = 'cs'): MiniAppsController
    {
        $config = $this->compiledConfig($modules, $language);
        $db = $this->createStub(DataSourceConnection::class);
        $registry = MiniAppRegistry::fromConfig($config);

        return new MiniAppsController(
            $registry,
            new MiniAppRunner($registry),
            function (string $appId) use ($db, $config, $language): MiniAppContext {
                $this->contextBuilds++;
                return new MiniAppContext(
                    $appId,
                    $db,
                    new \DateTimeImmutable('2026-12-20 14:05:09'),
                    $config,
                    language: $language,
                    userId: 2,
                    bodyLength: 15,
                );
            },
        );
    }

    private static function user(): AuthContext
    {
        return new AuthContext(true, 2, 'session', 'shpd_st_test');
    }

    private static function admin(): AuthContext
    {
        return new AuthContext(true, 1, 'session', 'shpd_st_test', isAdmin: true);
    }

    /** @param array<string, mixed>|null $body */
    private static function request(string $method, string $path, array $query = [], ?array $body = null): Request
    {
        return Request::fromArray(
            $method,
            $path,
            $query,
            $body === null ? '' : (string) json_encode($body),
            ['CONTENT_TYPE' => 'application/json'],
        );
    }

    private function assertError(int $status, string $code, Response $response): void
    {
        $this->assertSame($status, $response->getStatus(), (string) json_encode($response->getPayload()));
        $this->assertSame($code, $response->getPayload()['error']['code']);
    }

    /** @return array<mixed> */
    private function data(Response $response): array
    {
        $this->assertSame(200, $response->getStatus(), (string) json_encode($response->getPayload()));
        return $response->getPayload()['data'];
    }

    // ── seznam ──────────────────────────────────────────────────────────────

    public function testListHasMiniAppsAvailableToTheUserInTheirLanguage(): void
    {
        $list = $this->data($this->controller()->index(self::user()));

        $this->assertSame(
            ['id' => 'demo', 'name' => 'Ukázková aplikace', 'icon' => 'clock', 'component' => 'demo'],
            array_values(array_filter($list, static fn (array $app): bool => $app['id'] === 'demo'))[0],
        );
        $ids = array_column($list, 'id');
        $this->assertContains('deviceOnly', $ids, 'miniaplikace bez navigace v seznamu je');
        $this->assertNotContains('adminDemo', $ids);

        $this->assertContains('adminDemo', array_column($this->data($this->controller()->index(self::admin())), 'id'));
        $this->assertSame(
            'Demo app',
            array_column($this->data($this->controller(language: 'en')->index(self::user())), 'name', 'id')['demo'],
        );
    }

    public function testListIsEmptyWithoutTheModule(): void
    {
        $this->assertSame([], $this->data($this->controller(['test.uiHost'])->index(self::admin())));
    }

    // ── přístup ─────────────────────────────────────────────────────────────

    public function testAnonymousGets401WithoutBuildingContext(): void
    {
        $ctrl = $this->controller();
        $anonymous = AuthContext::anonymous();

        $this->assertError(401, 'UNAUTHORIZED', $ctrl->index($anonymous));
        $this->assertError(401, 'UNAUTHORIZED', $ctrl->read($anonymous, self::request('GET', '/x'), 'demo', 'info'));
        $this->assertError(401, 'UNAUTHORIZED', $ctrl->write($anonymous, self::request('POST', '/x'), 'demo', 'save'));
        $this->assertError(401, 'UNAUTHORIZED', $ctrl->read($anonymous, self::request('GET', '/x'), 'nope', 'info'));
        $this->assertSame(0, $this->contextBuilds);
    }

    public function testUnknownMiniAppAndMiniAppOfADisabledModuleAre404(): void
    {
        $this->assertError(
            404,
            'MINI_APP_NOT_FOUND',
            $this->controller()->read(self::admin(), self::request('GET', '/x'), 'nope', 'info'),
        );
        $this->assertError(
            404,
            'MINI_APP_NOT_FOUND',
            $this->controller(['test.uiHost'])->read(self::admin(), self::request('GET', '/x'), 'demo', 'info'),
        );
        $this->assertSame(0, $this->contextBuilds);
    }

    public function testAdminOnlyMiniAppIs403ForAUser(): void
    {
        $ctrl = $this->controller();

        $this->assertError(403, 'FORBIDDEN', $ctrl->read(self::user(), self::request('GET', '/x'), 'adminDemo', 'info'));
        $this->assertSame(0, $this->contextBuilds);
        $this->assertSame('adminDemo', $this->data($ctrl->read(self::admin(), self::request('GET', '/x'), 'adminDemo', 'info'))['app']);
    }

    // ── operace ─────────────────────────────────────────────────────────────

    public function testReadOperationGetsQueryParameters(): void
    {
        $data = $this->data($this->controller()->read(self::user(), self::request('GET', '/x', ['q' => 'abc']), 'demo', 'info'));

        $this->assertSame(['q' => 'abc'], $data['input']);
        $this->assertSame(2, $data['userId']);
        $this->assertSame('cs', $data['language']);
        $this->assertSame('2026-12-20 14:05:09', $data['now']);
    }

    public function testWriteOperationGetsJsonBody(): void
    {
        $ctrl = $this->controller();

        $this->assertSame(
            ['saved' => ['text' => 'ahoj'], 'bodyLength' => 15],
            $this->data($ctrl->write(self::user(), self::request('POST', '/x', ['ignored' => '1'], ['text' => 'ahoj']), 'demo', 'save')),
        );
        $this->assertSame(
            [],
            $this->data($ctrl->write(self::user(), self::request('POST', '/x'), 'demo', 'save'))['saved'],
            'chybějící tělo je prázdný vstup',
        );
    }

    public function testUnknownOperationIs404(): void
    {
        $ctrl = $this->controller();

        $this->assertError(404, 'MINI_APP_OPERATION_NOT_FOUND', $ctrl->read(self::user(), self::request('GET', '/x'), 'demo', 'nope'));
        $this->assertError(
            404,
            'MINI_APP_OPERATION_NOT_FOUND',
            $ctrl->read(self::user(), self::request('GET', '/x'), 'deviceOnly', 'info'),
        );
    }

    public function testOperationCalledByTheOtherMethodIs405(): void
    {
        $ctrl = $this->controller();

        $get = $ctrl->read(self::user(), self::request('GET', '/x'), 'demo', 'save');
        $this->assertError(405, 'METHOD_NOT_ALLOWED', $get);
        $this->assertSame('POST', $get->getHeaders()['Allow']);

        $post = $ctrl->write(self::user(), self::request('POST', '/x'), 'demo', 'info');
        $this->assertError(405, 'METHOD_NOT_ALLOWED', $post);
        $this->assertSame('GET', $post->getHeaders()['Allow']);
    }

    public function testInputErrorIs422WithDetails(): void
    {
        $response = $this->controller()->write(self::user(), self::request('POST', '/x', [], []), 'demo', 'check');

        $this->assertError(422, 'MINI_APP_INVALID', $response);
        $this->assertSame(
            [['field' => 'amount', 'code' => 'required', 'message' => 'Amount is required']],
            $response->getPayload()['error']['details'],
        );
    }

    public function testFailureOfTheClassIs500WithoutDetails(): void
    {
        $ctrl = $this->controller();

        foreach ([['demo', 'fail'], ['demo', 'badResult'], ['missing', 'info'], ['badOperations', 'remove']] as [$appId, $operation]) {
            $response = $ctrl->read(self::user(), self::request('GET', '/x'), $appId, $operation);
            $this->assertError(500, 'MINI_APP_FAILED', $response);
            $this->assertStringNotContainsString('fixture', (string) json_encode($response->getPayload()));
        }
        $this->assertCount(4, $this->uiLogLines());

        // Selhání jedné operace nic nerozbije — další volání projde.
        $this->assertSame('demo', $this->data($ctrl->read(self::user(), self::request('GET', '/x'), 'demo', 'info'))['app']);
    }

    // ── zdroj dat jen ke čtení ──────────────────────────────────────────────

    public function testWriteIsRefusedInAReadOnlyDataSourceAndReadIsNot(): void
    {
        $router = new Router();
        $policy = new ReadOnlyPolicy();

        $write = $router->resolve('/api/v1/_ui/mini-apps/demo/op/save', 'POST');
        $this->assertInstanceOf(Route::class, $write);
        $this->assertSame(ReadOnlyVerdict::Deny403, $policy->verdict($write));

        foreach ([['/_ui/mini-apps', 'GET'], ['/_ui/mini-apps/demo/op/info', 'GET']] as [$path, $method]) {
            $route = $router->resolve('/api/v1' . $path, $method);
            $this->assertInstanceOf(Route::class, $route);
            $this->assertSame(ReadOnlyVerdict::Allow, $policy->verdict($route), $path);
        }
    }
}
