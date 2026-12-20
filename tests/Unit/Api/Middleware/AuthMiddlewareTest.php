<?php
declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Middleware;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Middleware\AuthMiddleware;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Api\Route;
use Shipard\Api\Router;
use Shipard\Core\Database\DataSourceConnection;

class TestableAuthMiddleware extends AuthMiddleware
{
	private ?array $mockApiKeyRow = null;
	private ?array $mockSessionRow = null;
	public bool $lastUsedUpdated = false;

	public function setMockApiKeyRow(?array $row): void
	{
		$this->mockApiKeyRow = $row;
	}

	public function setMockSessionRow(?array $row): void
	{
		$this->mockSessionRow = $row;
	}

	protected function lookupApiKey(string $keyHash, string $keyPrefix, DataSourceConnection $db): ?array
	{
		return $this->mockApiKeyRow;
	}

	protected function lookupSession(string $token, DataSourceConnection $db): ?array
	{
		return $this->mockSessionRow;
	}

	protected function updateApiKeyLastUsed(int $id, DataSourceConnection $db): void
	{
		$this->lastUsedUpdated = true;
	}
}

class AuthMiddlewareTest extends TestCase
{
	private DataSourceConnection $db;
	private TestableAuthMiddleware $middleware;

	protected function setUp(): void
	{
		$ref = new \ReflectionClass(DataSourceConnection::class);
		$this->db = $ref->newInstanceWithoutConstructor();
		$this->middleware = new TestableAuthMiddleware();
	}

	private function req(string $method = 'GET', string $path = '/api/v1/some_table', array $server = []): Request
	{
		return Request::fromArray($method, $path, [], '', $server);
	}

	private function route(string $controller = 'crud', string $action = 'list'): Route
	{
		return new Route($controller, $action);
	}

	private function futureTimestamp(): string
	{
		return date('Y-m-d H:i:s', time() + 3600);
	}

	private function pastTimestamp(): string
	{
		return date('Y-m-d H:i:s', time() - 3600);
	}

	// --- Bez přihlašovacích údajů: fail-closed ---

	public function testMissingAuthHeaderReturns401(): void
	{
		$result = $this->middleware->handle($this->req(), $this->route(), $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $result->getStatus());
		$this->assertSame('UNAUTHORIZED', $result->getPayload()['error']['code']);
		$this->assertSame('Authentication required', $result->getPayload()['error']['message']);
	}

	public function testEmptyBearerTokenReturns401(): void
	{
		// `Bearer` bez mezery: webový server koncové mezery hlavičky ořezává.
		foreach (['Bearer ', 'Bearer   ', 'Bearer'] as $header) {
			$req = $this->req(server: ['HTTP_AUTHORIZATION' => $header]);
			$result = $this->middleware->handle($req, $this->route(), $this->db);

			$this->assertInstanceOf(Response::class, $result, $header);
			$this->assertSame(401, $result->getStatus(), $header);
			$this->assertSame('UNAUTHORIZED', $result->getPayload()['error']['code'], $header);
		}
	}

	/**
	 * Reprezentativní cesty všech skupin Routeru: bez hlavičky i s prázdným
	 * Bearer končí 401 už v middlewaru. Cesty jdou přes skutečný Router —
	 * přejmenovaná routa test neobejde.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('protectedRoutes')]
	public function testRouteWithoutCredentialsReturns401(string $method, string $path, string $expectedRoute): void
	{
		$route = (new Router())->resolve('/api/v1' . $path, $method);
		$this->assertInstanceOf(Route::class, $route, "{$method} {$path} není routa");
		$this->assertSame($expectedRoute, $route->controller . '.' . $route->action);

		foreach ([[], ['HTTP_AUTHORIZATION' => 'Bearer '], ['HTTP_AUTHORIZATION' => 'Bearer']] as $server) {
			// Zapnuté veřejné OpenAPI nesmí otevřít nic jiného než specifikaci.
			$result = $this->middleware->handle($this->req($method, '/api/v1' . $path, $server), $route, $this->db, openApiPublic: true);

			$this->assertInstanceOf(Response::class, $result, "{$method} {$path}");
			$this->assertSame(401, $result->getStatus(), "{$method} {$path}");
			$this->assertSame('UNAUTHORIZED', $result->getPayload()['error']['code'], "{$method} {$path}");
		}
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function protectedRoutes(): iterable
	{
		$routes = [
			// CRUD a metadata
			['GET', '/base_persons_persons', 'crud.list'],
			['GET', '/base_persons_persons/1', 'crud.show'],
			['POST', '/base_persons_persons', 'crud.create'],
			['PUT', '/base_persons_persons/1', 'crud.update'],
			['PATCH', '/base_persons_persons/1', 'crud.patch'],
			['DELETE', '/base_persons_persons/999999999', 'crud.delete'],
			['GET', '/_meta/tables', 'meta.tables'],
			['GET', '/_meta/tables/base_persons_persons', 'meta.table'],
			// Viewer, formulář, lookup
			['GET', '/_ui/viewer/base.persons.persons/meta', 'viewer.meta'],
			['GET', '/_ui/viewer/base.persons.persons/rows', 'viewer.rows'],
			['GET', '/_ui/viewer/base.persons.persons/detail/1', 'viewer.detail'],
			['GET', '/_ui/form/base_persons_persons/meta/1', 'form.meta'],
			['POST', '/_ui/form/base_persons_persons/save', 'form.save'],
			['POST', '/_ui/form/base_persons_persons/recalculate', 'form.recalculate'],
			['GET', '/_ui/form/base_persons_persons/subtable/contacts/1', 'form.subtable'],
			['GET', '/_ui/lookup/base_persons_persons/search', 'lookup.search'],
			['POST', '/_ui/lookup/base_persons_persons/create-defaults', 'lookup.createDefaults'],
			['POST', '/_ui/record-action/base_persons_persons/1/base.persons.test', 'recordAction.run'],
			// Dashboard, navigace, nastavení
			['GET', '/_ui/dashboard', 'dashboard.index'],
			['GET', '/_ui/section-badges', 'dashboard.sectionBadges'],
			['GET', '/_ui/dashboard/summary', 'dashboard.summary'],
			['GET', '/_ui/navigation', 'ui.navigation'],
			['GET', '/_ui/settings/navigation', 'settings.navigation'],
			['GET', '/_ui/account/navigation', 'settings.accountNavigation'],
			['GET', '/_ui/settings/page/app', 'settings.page'],
			['POST', '/_ui/settings/page/app', 'settings.savePage'],
			['GET', '/_ui/ds-about', 'dsAbout.about'],
			['GET', '/_ui/overview', 'overview.index'],
			['GET', '/_ui/status-items', 'statusItems.index'],
			['GET', '/_ui/mini-apps', 'miniApps.index'],
			['GET', '/_ui/mini-apps/clock/op/now', 'miniApps.read'],
			['POST', '/_ui/mini-apps/clock/op/echo', 'miniApps.write'],
			['GET', '/_ui/addons', 'addons.list'],
			// Přílohy
			['GET', '/_attachments', 'attachment.list'],
			['GET', '/_attachments/1/download', 'attachment.download'],
			['GET', '/_attachments/1/thumbnail', 'attachment.thumbnail'],
			['POST', '/_attachments/upload', 'attachment.upload'],
			['PATCH', '/_attachments/1', 'attachment.patch'],
			['DELETE', '/_attachments/1', 'attachment.delete'],
			['POST', '/_attachments/1/restore', 'attachment.restore'],
			// Chat, pošta, analýza
			['GET', '/_chat/conversations', 'chat.list'],
			['POST', '/_chat/conversations/1/messages', 'chat.sendMessage'],
			['POST', '/_mail/incoming', 'mail.receiveIncoming'],
			['POST', '/_mail/import', 'mail.importMessage'],
			['POST', '/_mail/messages/upload', 'mail.uploadMessages'],
			['GET', '/_mail/sender-addresses', 'mail.senderAddresses'],
			['POST', '/_mail/senders/1/password', 'mail.setSenderPassword'],
			['POST', '/_mail/auto-archive/undo', 'senderRules.undoAutoArchive'],
			['POST', '/_mail/sent/import', 'sentMessages.import'],
			['POST', '/_sent-messages/1/resend', 'sentMessages.resend'],
			['GET', '/_mail/messages/1/preview', 'analysis.previewMessage'],
			['POST', '/_mail/messages/1/apply', 'analysis.applyMessage'],
			// Reporty, tisky, tiskové úlohy
			['GET', '/_reports', 'reports.catalog'],
			['GET', '/_reports/economy.accounting.generalLedger', 'reports.run'],
			['GET', '/_prints/docs.invoicesOut.invoice/1', 'prints.run'],
			['GET', '/_prints/text-variables', 'prints.textVariables'],
			['POST', '/_prints/docs.invoicesOut.invoice/1/send', 'prints.send'],
			['POST', '/_print-jobs', 'printJobs.create'],
			['GET', '/_print-jobs/0b9f6c1e-52a4-4f0e-9a43-6f2d1c7e8a10', 'printJobs.get'],
			// Zařízení — registrace jen se session administrátora
			['POST', '/_devices/register', 'devices.register'],
			// MCP a výměnný formát
			['POST', '/_mcp', 'mcp.rpc'],
			['POST', '/_exchange/docs/document/apply', 'exchange.apply'],
			['POST', '/_exchange/persons/person/apply', 'exchange.person:apply'],
			['GET', '/_exchange/content-tags/overview', 'contentTags.overview'],
			// Hosting — portál a schválení přihlášení potřebují session
			['GET', '/_hosting/portal/my-datasources', 'hostingPortal.myDatasources'],
			['POST', '/_hosting/portal/create-datasource', 'hostingPortal.createDatasource'],
			['POST', '/_hosting/oidc/approve', 'hostingOidc.approve'],
			// Aplikace — avatar a zápis brandingu
			['GET', '/_app/avatar', 'app.avatarGet'],
			['POST', '/_app/avatar', 'app.avatarUpload'],
			['POST', '/_app/branding/icon', 'app.brandingUpload'],
			['DELETE', '/_app/branding/icon', 'app.brandingDelete'],
			// Účet
			['POST', '/_auth/refresh', 'auth.refresh'],
			['POST', '/_auth/password/change', 'password.change'],
			['GET', '/_auth/sessions', 'password.sessions'],
			['POST', '/_users/1/invite', 'password.invite'],
			// Účetnictví a agendy
			['POST', '/_vat/filing-compose', 'vat.filingCompose'],
			['POST', '/_bank/import-statement', 'bank.importStatement'],
			['POST', '/_accbal/match', 'accbal.match'],
			['POST', '/_accounting/reaccount', 'accounting.reaccount'],
			['POST', '/_assets/depreciation-run', 'assets.depreciationRun'],
			['POST', '/_docs/corrective', 'docs.corrective'],
			['GET', '/_setup/checklist', 'setup.checklist'],
			['POST', '/_registry/import', 'registry.import'],
			['GET', '/_alerts/registry', 'alerts.registry'],
			['GET', '/persons/registry', 'personsRegistry.search'],
		];
		foreach ($routes as $row) {
			yield "{$row[0]} {$row[1]}" => $row;
		}
	}

	// --- Výjimky ---

	/**
	 * Seznam výjimek je výslovné očekávání: nová výjimka (nebo zrušená) je
	 * vědomá změna tohoto testu, ne vedlejší účinek úpravy middlewaru.
	 */
	public function testExemptRoutesAreAnExplicitList(): void
	{
		$expected = [
			'app.brandingGet',
			'app.info',
			'app.manifest',
			'auth.login',
			'auth.oidcCallback',
			'auth.oidcExchange',
			'auth.oidcLinkCancel',
			'auth.oidcLinkConfirm',
			'auth.oidcLinkPending',
			'auth.oidcLinkStart',
			'auth.oidcStart',
			'devices.peripherals',
			'devices.printerProfiles',
			'devices.self',
			'hostingAiGateway.messages',
			'hostingMail.lookup',
			'hostingMail.report',
			'hostingOidc.authorize',
			'hostingOidc.discovery',
			'hostingOidc.jwks',
			'hostingOidc.token',
			'hostingServer.confirm',
			'hostingServer.dsUsers',
			'hostingServer.queue',
			'hostingServer.reconcile',
			'hostingServer.stats',
			'password.forgot',
			'password.reset',
			'password.tokenInfo',
		];

		$this->assertSame($expected, self::sorted(AuthMiddleware::exemptRoutes()));
		$this->assertSame(
			self::sorted([...$expected, 'openapi.spec']),
			self::sorted(AuthMiddleware::exemptRoutes(openApiPublic: true)),
		);
		$this->assertSame(['devices.challenge'], AuthMiddleware::optionalAuthRoutes());
	}

	public function testEveryExemptRoutePassesWithoutCredentials(): void
	{
		$routes = AuthMiddleware::exemptRoutes(openApiPublic: true);
		$this->assertNotEmpty($routes);

		foreach ($routes as $name) {
			[$controller, $action] = explode('.', $name);
			$route = new Route($controller, $action);

			// Bez hlavičky, s prázdným Bearer i s vadnou hlavičkou — výjimka
			// hlavičku nečte vůbec.
			foreach ([[], ['HTTP_AUTHORIZATION' => 'Bearer '], ['HTTP_AUTHORIZATION' => 'Token malformed']] as $server) {
				$result = $this->middleware->handle($this->req(server: $server), $route, $this->db, openApiPublic: true);

				$this->assertInstanceOf(AuthContext::class, $result, $name);
				$this->assertFalse($result->isAuthenticated, $name);
			}
		}
	}

	/** @param list<string> $routes @return list<string> */
	private static function sorted(array $routes): array
	{
		sort($routes);
		return $routes;
	}

	public function testLoginEndpointIsExemptFromAuth(): void
	{
		$route = new Route('auth', 'login');
		$result = $this->middleware->handle($this->req(), $route, $this->db);

		$this->assertInstanceOf(AuthContext::class, $result);
		$this->assertFalse($result->isAuthenticated);
	}

	public function testOpenApiExemptWhenPublic(): void
	{
		$route = new Route('openapi', 'spec');
		$result = $this->middleware->handle($this->req(), $route, $this->db, openApiPublic: true);

		$this->assertInstanceOf(AuthContext::class, $result);
		$this->assertFalse($result->isAuthenticated);
	}

	public function testAppInfoIsExempt(): void
	{
		// Exempt route propustí i request s vadnou hlavičkou — login obrazovka
		// a favicon musí fungovat bez tokenu.
		$route = new Route('app', 'info');
		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Token malformed']);
		$result = $this->middleware->handle($req, $route, $this->db);

		$this->assertInstanceOf(AuthContext::class, $result);
		$this->assertFalse($result->isAuthenticated);
	}

	public function testAppManifestIsExempt(): void
	{
		// Prohlížeč fetchuje <link rel="manifest"> bez Authorization hlavičky.
		$route = new Route('app', 'manifest');
		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Token malformed']);
		$result = $this->middleware->handle($req, $route, $this->db);

		$this->assertInstanceOf(AuthContext::class, $result);
		$this->assertFalse($result->isAuthenticated);
	}

	public function testAppBrandingGetIsExempt(): void
	{
		$route = new Route('app', 'brandingGet', 'icon');
		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Token malformed']);
		$result = $this->middleware->handle($req, $route, $this->db);

		$this->assertInstanceOf(AuthContext::class, $result);
		$this->assertFalse($result->isAuthenticated);
	}

	public function testAppBrandingUploadIsNotExempt(): void
	{
		$route = new Route('app', 'brandingUpload', 'icon');
		$req = $this->req('POST', '/api/v1/_app/branding/icon', ['HTTP_AUTHORIZATION' => 'Token malformed']);
		$result = $this->middleware->handle($req, $route, $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $this->getStatus($result));
	}

	public function testAppBrandingDeleteIsNotExempt(): void
	{
		$route = new Route('app', 'brandingDelete', 'icon');
		$req = $this->req('DELETE', '/api/v1/_app/branding/icon', ['HTTP_AUTHORIZATION' => 'Token malformed']);
		$result = $this->middleware->handle($req, $route, $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $this->getStatus($result));
	}

	public function testHostingServerEndpointsAreExempt(): void
	{
		// Auth klíčem shpd_hk_ si dělá HostingServerController sám — exempt
		// route propustí i request s vadnou hlavičkou.
		foreach (['reconcile', 'queue', 'confirm'] as $action) {
			$route = new Route('hostingServer', $action);
			$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Token malformed']);
			$result = $this->middleware->handle($req, $route, $this->db);

			$this->assertInstanceOf(AuthContext::class, $result);
			$this->assertFalse($result->isAuthenticated);
		}
	}

	public function testSignedDeviceEndpointsAreExempt(): void
	{
		// Podepsané volání zařízení session nenese (#177 U4) — ověřuje ho
		// DevicesController podpisem; zastaralá hlavička nesmí vadit.
		foreach (['self', 'peripherals', 'printerProfiles'] as $action) {
			$route = new Route('devices', $action);
			$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Token malformed']);
			$result = $this->middleware->handle($req, $route, $this->db);

			$this->assertInstanceOf(AuthContext::class, $result);
			$this->assertFalse($result->isAuthenticated);
		}
	}

	public function testDeviceChallengeHasOptionalAuth(): void
	{
		// Podepsané účely session nenesou (kontrakt mostu §7.2) — bez hlavičky
		// i s prázdným Bearer projde anonymní kontext a rozhodne controller.
		$route = new Route('devices', 'challenge');
		foreach ([[], ['HTTP_AUTHORIZATION' => 'Bearer '], ['HTTP_AUTHORIZATION' => 'Bearer']] as $server) {
			$anonymous = $this->middleware->handle($this->req(server: $server), $route, $this->db);
			$this->assertInstanceOf(AuthContext::class, $anonymous);
			$this->assertFalse($anonymous->isAuthenticated);
		}

		// Hlavička se ale čte: vadná nebo neplatná je 401 jako všude jinde…
		$bad = $this->middleware->handle($this->req(server: ['HTTP_AUTHORIZATION' => 'Token malformed']), $route, $this->db);
		$this->assertInstanceOf(Response::class, $bad);
		$this->assertSame(401, $bad->getStatus());

		$this->middleware->setMockSessionRow(null);
		$unknown = $this->middleware->handle($this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_st_unknown']), $route, $this->db);
		$this->assertInstanceOf(Response::class, $unknown);
		$this->assertSame(401, $unknown->getStatus());

		// …a platná session administrátora dojde až do controlleru — účel
		// `register` ji vyžaduje (prostá výjimka by ji zahodila).
		$this->middleware->setMockSessionRow([
			'id'             => 3,
			'user_id'        => 99,
			'token'          => 'shpd_st_admin',
			'expires'        => $this->futureTimestamp(),
			'user_is_admin'  => 1,
			'user_is_active' => 1,
		]);
		$admin = $this->middleware->handle($this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_st_admin']), $route, $this->db);
		$this->assertInstanceOf(AuthContext::class, $admin);
		$this->assertTrue($admin->isAuthenticated);
		$this->assertTrue($admin->isAdmin);
		$this->assertSame('session', $admin->tokenType);
	}

	public function testDeviceRegisterIsNotExempt(): void
	{
		// Registrace potřebuje session administrátora: bez hlavičky i s vadnou
		// je 401 už tady.
		$route = new Route('devices', 'register');
		foreach ([[], ['HTTP_AUTHORIZATION' => 'Bearer '], ['HTTP_AUTHORIZATION' => 'Token malformed']] as $server) {
			$result = $this->middleware->handle($this->req(server: $server), $route, $this->db);
			$this->assertInstanceOf(Response::class, $result);
			$this->assertSame(401, $result->getStatus());
		}
	}

	public function testHostingMailLookupIsExempt(): void
	{
		// Auth klíčem shpd_hk_ routeru si dělá HostingMailController sám.
		$route = new Route('hostingMail', 'lookup');
		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Token malformed']);
		$result = $this->middleware->handle($req, $route, $this->db);

		$this->assertInstanceOf(AuthContext::class, $result);
		$this->assertFalse($result->isAuthenticated);
	}

	public function testRemovedHostingAiAnalyzerLookupIsNotExempt(): void
	{
		// Registr AI analyzerů zanikl (#85 D22) — bývalá výjimka pro jeho
		// lookup je pryč, routa s vadnou hlavičkou dostane 401 jako každá jiná.
		$route = new Route('hostingAiAnalyzer', 'lookup');
		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Token malformed']);
		$result = $this->middleware->handle($req, $route, $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $this->getStatus($result));
	}

	public function testHostingAiGatewayMessagesIsExempt(): void
	{
		// Auth gateway tokenem shpd_gw_ si dělá HostingAiGatewayController
		// sám — i klient posílající navíc Authorization header musí projít.
		$route = new Route('hostingAiGateway', 'messages');
		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer whatever']);
		$result = $this->middleware->handle($req, $route, $this->db);

		$this->assertInstanceOf(AuthContext::class, $result);
		$this->assertFalse($result->isAuthenticated);
	}

	public function testOpenApiRequiresAuthWhenNotPublic(): void
	{
		$route = new Route('openapi', 'spec');
		$result = $this->middleware->handle($this->req(), $route, $this->db, openApiPublic: false);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $result->getStatus());
	}

	// --- Valid API key ---

	public function testValidApiKeyReturnsAuthenticatedContext(): void
	{
		$this->middleware->setMockApiKeyRow([
			'id'          => 7,
			'user_id'     => 42,
			'is_active'   => 1,
			'expires_at'  => null,
			'allowed_ips' => null,
		]);

		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_ak_abc123def456ghi']);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(AuthContext::class, $result);
		$this->assertTrue($result->isAuthenticated);
		$this->assertSame(42, $result->userId);
		$this->assertSame('api_key', $result->tokenType);
		$this->assertFalse($result->isAdmin);
		$this->assertTrue($this->middleware->lastUsedUpdated);
	}

	public function testApiKeyWithFutureExpiryIsValid(): void
	{
		$this->middleware->setMockApiKeyRow([
			'id'          => 1,
			'user_id'     => 5,
			'is_active'   => 1,
			'expires_at'  => $this->futureTimestamp(),
			'allowed_ips' => null,
		]);

		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_ak_abc123def456ghi']);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(AuthContext::class, $result);
		$this->assertTrue($result->isAuthenticated);
	}

	public function testExpiredApiKeyReturns401(): void
	{
		$this->middleware->setMockApiKeyRow([
			'id'          => 1,
			'user_id'     => 5,
			'is_active'   => 1,
			'expires_at'  => $this->pastTimestamp(),
			'allowed_ips' => null,
		]);

		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_ak_abc123def456ghi']);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $this->getStatus($result));
	}

	public function testInactiveApiKeyReturns401(): void
	{
		$this->middleware->setMockApiKeyRow([
			'id'          => 1,
			'user_id'     => 5,
			'is_active'   => 0,
			'expires_at'  => null,
			'allowed_ips' => null,
		]);

		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_ak_abc123def456ghi']);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $this->getStatus($result));
	}

	public function testUnknownApiKeyReturns401(): void
	{
		$this->middleware->setMockApiKeyRow(null);

		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_ak_abc123def456ghi']);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $this->getStatus($result));
		$this->assertSame('UNAUTHORIZED', $result->getPayload()['error']['code']);
	}

	public function testApiKeyIpRestrictionAllowsMatchingIp(): void
	{
		$this->middleware->setMockApiKeyRow([
			'id'          => 1,
			'user_id'     => 5,
			'is_active'   => 1,
			'expires_at'  => null,
			'allowed_ips' => json_encode(['10.0.0.1', '192.168.1.1']),
		]);

		$req = $this->req(server: [
			'HTTP_AUTHORIZATION' => 'Bearer shpd_ak_abc123def456ghi',
			'REMOTE_ADDR'        => '10.0.0.1',
		]);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(AuthContext::class, $result);
		$this->assertTrue($result->isAuthenticated);
	}

	public function testApiKeyIpRestrictionBlocksOtherIp(): void
	{
		$this->middleware->setMockApiKeyRow([
			'id'          => 1,
			'user_id'     => 5,
			'is_active'   => 1,
			'expires_at'  => null,
			'allowed_ips' => json_encode(['10.0.0.1']),
		]);

		$req = $this->req(server: [
			'HTTP_AUTHORIZATION' => 'Bearer shpd_ak_abc123def456ghi',
			'REMOTE_ADDR'        => '192.168.1.99',
		]);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $this->getStatus($result));
	}

	// --- Valid session token ---

	public function testValidSessionTokenReturnsAuthenticatedContext(): void
	{
		$this->middleware->setMockSessionRow([
			'id'             => 3,
			'user_id'        => 99,
			'token'          => 'shpd_st_sometoken',
			'expires'        => $this->futureTimestamp(),
			'user_is_admin'  => 0,
			'user_is_active' => 1,
		]);

		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_st_sometoken']);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(AuthContext::class, $result);
		$this->assertTrue($result->isAuthenticated);
		$this->assertSame(99, $result->userId);
		$this->assertSame('session', $result->tokenType);
		$this->assertSame('shpd_st_sometoken', $result->token);
		$this->assertFalse($result->isAdmin);
	}

	public function testAdminSessionSetsIsAdmin(): void
	{
		$this->middleware->setMockSessionRow([
			'id'             => 3,
			'user_id'        => 99,
			'token'          => 'shpd_st_sometoken',
			'expires'        => $this->futureTimestamp(),
			'user_is_admin'  => 1,
			'user_is_active' => 1,
		]);

		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_st_sometoken']);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(AuthContext::class, $result);
		$this->assertTrue($result->isAdmin);
	}

	public function testInactiveUserSessionReturns401(): void
	{
		// Platná session, ale účet mezitím deaktivovaný — musí být odmítnuta.
		$this->middleware->setMockSessionRow([
			'id'             => 3,
			'user_id'        => 99,
			'token'          => 'shpd_st_sometoken',
			'expires'        => $this->futureTimestamp(),
			'user_is_admin'  => 1,
			'user_is_active' => 0,
		]);

		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_st_sometoken']);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $this->getStatus($result));
	}

	public function testExpiredSessionTokenReturns401(): void
	{
		$this->middleware->setMockSessionRow([
			'id'             => 3,
			'user_id'        => 99,
			'token'          => 'shpd_st_sometoken',
			'expires'        => $this->pastTimestamp(),
			'user_is_admin'  => 0,
			'user_is_active' => 1,
		]);

		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_st_sometoken']);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $this->getStatus($result));
	}

	public function testUnknownSessionTokenReturns401(): void
	{
		$this->middleware->setMockSessionRow(null);

		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_st_unknowntoken']);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $this->getStatus($result));
	}

	// --- Unknown/invalid token prefix ---

	public function testUnknownTokenPrefixReturns401(): void
	{
		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Bearer shpd_xx_unknown']);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $this->getStatus($result));
	}

	public function testMalformedAuthorizationHeaderReturns401(): void
	{
		$req = $this->req(server: ['HTTP_AUTHORIZATION' => 'Token abc123']);
		$result = $this->middleware->handle($req, $this->route(), $this->db);

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame(401, $this->getStatus($result));
	}

	private function getStatus(Response $response): int
	{
		$ref = new \ReflectionClass($response);
		$prop = $ref->getProperty('status');
		return $prop->getValue($response);
	}
}
