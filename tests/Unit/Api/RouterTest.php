<?php
declare(strict_types=1);

namespace Shipard\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use Shipard\Api\Response;
use Shipard\Api\Route;
use Shipard\Api\Router;

class RouterTest extends TestCase
{
	private Router $router;

	protected function setUp(): void
	{
		$this->router = new Router();
	}

	private function assertRoute(Route $route, string $controller, string $action, ?string $table = null, ?int $id = null): void
	{
		$this->assertSame($controller, $route->controller);
		$this->assertSame($action, $route->action);
		$this->assertSame($table, $route->table);
		$this->assertSame($id, $route->id);
	}

	// Meta endpoints
	public function testMetaTables(): void
	{
		$result = $this->router->resolve('/api/v1/_meta/tables', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'meta', 'tables');
	}

	public function testMetaTablesSingle(): void
	{
		$result = $this->router->resolve('/api/v1/_meta/tables/core_system_users', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'meta', 'table', 'core_system_users');
	}

	// Section badges (UI shells Fáze 3)
	public function testSectionBadgesGet(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/section-badges', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'dashboard', 'sectionBadges');
	}

	public function testSectionBadgesPostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/section-badges', 'POST');
		$this->assertInstanceOf(Response::class, $result);
	}

	// Vystavit opravný doklad (#92 D6, task B U8)
	public function testDocsCorrectivePost(): void
	{
		$result = $this->router->resolve('/api/v1/_docs/corrective', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'docs', 'corrective');
	}

	public function testDocsCorrectiveGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_docs/corrective', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	// Akce záznamu s obsluhou v modulu (#172 D12)
	public function testRecordActionPost(): void
	{
		$result = $this->router->resolve(
			'/api/v1/_ui/record-action/docs_core_heads/42/economy.salesRegistration.uploadCertificate',
			'POST',
		);

		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'recordAction', 'run', 'docs_core_heads', 42);
		$this->assertSame('economy.salesRegistration.uploadCertificate', $result->key);
	}

	// Jeden řádek gridu (#225 D9)
	public function testViewerSingleGridRow(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/viewer/imports.core.mapEntries/rows/15', 'GET');

		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'viewer', 'row', 'imports.core.mapEntries', 15);

		$zero = $this->router->resolve('/api/v1/_ui/viewer/imports.core.mapEntries/rows/0', 'GET');
		$this->assertInstanceOf(Response::class, $zero);

		$rows = $this->router->resolve('/api/v1/_ui/viewer/imports.core.mapEntries/rows', 'GET');
		$this->assertRoute($rows, 'viewer', 'rows', 'imports.core.mapEntries');
	}

	// Popis dialogu živé akce (#225 D1)
	public function testRecordActionDescribePost(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/record-action/docs_core_heads/42/docs.core.run/describe', 'POST');

		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'recordAction', 'describe', 'docs_core_heads', 42);
		$this->assertSame('docs.core.run', $result->key);

		$get = $this->router->resolve('/api/v1/_ui/record-action/docs_core_heads/42/docs.core.run/describe', 'GET');
		$this->assertInstanceOf(Response::class, $get);
		$this->assertSame('METHOD_NOT_ALLOWED', $get->getPayload()['error']['code']);

		$other = $this->router->resolve('/api/v1/_ui/record-action/docs_core_heads/42/docs.core.run/other', 'POST');
		$this->assertInstanceOf(Response::class, $other);
		$this->assertSame('NOT_FOUND', $other->getPayload()['error']['code']);
	}

	public function testRecordActionOtherMethodsNotAllowed(): void
	{
		foreach (['GET', 'PUT', 'DELETE'] as $method) {
			$result = $this->router->resolve('/api/v1/_ui/record-action/docs_core_heads/42/docs.core.run', $method);
			$this->assertInstanceOf(Response::class, $result);
			$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code'], $method);
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('malformedRecordActionPaths')]
	public function testMalformedRecordActionPathIsNotFound(string $path): void
	{
		$result = $this->router->resolve('/api/v1/_ui/record-action/' . $path, 'POST');

		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	/** @return array<string, array{string}> */
	public static function malformedRecordActionPaths(): array
	{
		return [
			'bez akce'                => ['docs_core_heads/42'],
			'segment navíc'           => ['docs_core_heads/42/docs.core.run/extra'],
			'id není číslo'           => ['docs_core_heads/abc/docs.core.run'],
			'nulové id'               => ['docs_core_heads/0/docs.core.run'],
			'tabulka s tečkou'        => ['docs.core/42/docs.core.run'],
			'tabulka velkým písmenem' => ['Docs_core_heads/42/docs.core.run'],
			'akce bez modulu'         => ['docs_core_heads/42/run'],
			'akce jen se skupinou'    => ['docs_core_heads/42/docs.run'],
			'akce se čtyřmi segmenty' => ['docs_core_heads/42/docs.core.sub.run'],
			'akce s pomlčkou'         => ['docs_core_heads/42/docs.core.run-now'],
			'prázdná akce'            => ['docs_core_heads/42/'],
		];
	}

	// Panel „O zdroji dat" (Issue #41)
	public function testDsAboutGet(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/ds-about', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'dsAbout', 'about');
	}

	public function testDsAboutPostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/ds-about', 'POST');
		$this->assertInstanceOf(Response::class, $result);
	}

	// Přehled firmy (#120)
	public function testOverviewGet(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/overview', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'overview', 'index');
	}

	public function testOverviewPostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/overview', 'POST');
		$this->assertInstanceOf(Response::class, $result);
	}

	// Položky stavového řádku (#128 D6)
	public function testStatusItemsGet(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/status-items', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'statusItems', 'index');
	}

	public function testStatusItemsPostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/status-items', 'POST');
		$this->assertInstanceOf(Response::class, $result);
	}

	// Miniaplikace (#184 U4, U5)
	public function testMiniAppsListGet(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/mini-apps', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'miniApps', 'index');

		$result = $this->router->resolve('/api/v1/_ui/mini-apps', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testMiniAppOperationReadAndWriteAreTwoActions(): void
	{
		// ReadOnlyPolicy je klíčovaná akcí — čtení a zápis proto nesmí
		// sdílet jednu.
		$read = $this->router->resolve('/api/v1/_ui/mini-apps/clock/op/now', 'GET');
		$this->assertInstanceOf(Route::class, $read);
		$this->assertRoute($read, 'miniApps', 'read');
		$this->assertSame('clock', $read->key);
		$this->assertSame('now', $read->subKey);

		$write = $this->router->resolve('/api/v1/_ui/mini-apps/clock/op/echo', 'POST');
		$this->assertInstanceOf(Route::class, $write);
		$this->assertRoute($write, 'miniApps', 'write');
		$this->assertSame('clock', $write->key);
		$this->assertSame('echo', $write->subKey);

		foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
			$result = $this->router->resolve('/api/v1/_ui/mini-apps/clock/op/now', $method);
			$this->assertInstanceOf(Response::class, $result, $method);
			$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
		}
	}

	public function testMiniAppWithMalformedPathIsNotFound(): void
	{
		foreach ([
			'/_ui/mini-apps/',
			'/_ui/mini-apps/clock',
			'/_ui/mini-apps/clock/op',
			'/_ui/mini-apps/clock/op/',
			'/_ui/mini-apps/clock/now',
			'/_ui/mini-apps/clock/ops/now',
			'/_ui/mini-apps/Clock/op/now',
			'/_ui/mini-apps/dev.clock/op/now',
			'/_ui/mini-apps/clock/op/a%20b',
			'/_ui/mini-apps/clock/op/.hidden',
			'/_ui/mini-apps/clock/op/now/more',
		] as $path) {
			$result = $this->router->resolve('/api/v1' . $path, 'GET');
			$this->assertInstanceOf(Response::class, $result, $path);
			$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code'], $path);
		}
	}

	// Stránky modulů (#194 D1, D3)
	public function testModulePageGet(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/pages/imports.core.conversion', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'pages', 'show');
		$this->assertSame('imports.core.conversion', $result->key);
		$this->assertNull($result->subKey);
	}

	public function testModulePageCardGet(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/pages/imports.core.conversion/cards/step.chart-2', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'pages', 'card');
		$this->assertSame('imports.core.conversion', $result->key);
		$this->assertSame('step.chart-2', $result->subKey);
	}

	public function testModulePageIsReadOnly(): void
	{
		foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
			foreach (['/_ui/pages/imports.core.conversion', '/_ui/pages/imports.core.conversion/cards/setup'] as $path) {
				$result = $this->router->resolve('/api/v1' . $path, $method);
				$this->assertInstanceOf(Response::class, $result, "{$method} {$path}");
				$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
			}
		}
	}

	public function testModulePageWithMalformedPathIsNotFound(): void
	{
		foreach ([
			'/_ui/pages/',
			'/_ui/pages/conversion',
			'/_ui/pages/imports.core',
			'/_ui/pages/Imports.core.conversion',
			'/_ui/pages/imports.core.conversion.extra',
			'/_ui/pages/imports.core.conversion/cards',
			'/_ui/pages/imports.core.conversion/cards/',
			'/_ui/pages/imports.core.conversion/items/setup',
			'/_ui/pages/imports.core.conversion/cards/.hidden',
			'/_ui/pages/imports.core.conversion/cards/a%20b',
			'/_ui/pages/imports.core.conversion/cards/setup/more',
		] as $path) {
			$result = $this->router->resolve('/api/v1' . $path, 'GET');
			$this->assertInstanceOf(Response::class, $result, $path);
			$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code'], $path);
		}
	}

	// Settings pages
	public function testSettingsPageGet(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/settings/page/appSettings', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'settings', 'page', 'appSettings');
	}

	public function testSettingsPageSave(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/settings/page/appSettings', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'settings', 'savePage', 'appSettings');
	}

	public function testSettingsPageDeleteNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/settings/page/appSettings', 'DELETE');
		$this->assertInstanceOf(Response::class, $result);
	}

	public function testSettingsPageEmptyIdNotFound(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/settings/page/', 'GET');
		$this->assertInstanceOf(Response::class, $result);
	}

	// App info + branding
	public function testAppInfo(): void
	{
		$result = $this->router->resolve('/api/v1/_app/info', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'app', 'info');
	}

	public function testAppInfoPostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_app/info', 'POST');
		$this->assertInstanceOf(Response::class, $result);
	}

	public function testAppManifest(): void
	{
		$result = $this->router->resolve('/api/v1/_app/manifest', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'app', 'manifest');
	}

	public function testAppManifestPostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_app/manifest', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testAppBrandingActionsPerMethod(): void
	{
		$get = $this->router->resolve('/api/v1/_app/branding/icon', 'GET');
		$this->assertInstanceOf(Route::class, $get);
		$this->assertRoute($get, 'app', 'brandingGet', 'icon');

		$post = $this->router->resolve('/api/v1/_app/branding/companyLogo', 'POST');
		$this->assertInstanceOf(Route::class, $post);
		$this->assertRoute($post, 'app', 'brandingUpload', 'companyLogo');

		$delete = $this->router->resolve('/api/v1/_app/branding/icon', 'DELETE');
		$this->assertInstanceOf(Route::class, $delete);
		$this->assertRoute($delete, 'app', 'brandingDelete', 'icon');
	}

	public function testAppBrandingNestedPathNotFound(): void
	{
		$result = $this->router->resolve('/api/v1/_app/branding/icon/extra', 'GET');
		$this->assertInstanceOf(Response::class, $result);
	}

	// OpenAPI
	public function testOpenApiSpec(): void
	{
		$result = $this->router->resolve('/api/v1/_openapi.json', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'openapi', 'spec');
	}

	// Auth endpoints
	public function testAuthLogin(): void
	{
		$result = $this->router->resolve('/api/v1/_auth/login', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'auth', 'login');
	}

	public function testAuthRefresh(): void
	{
		$result = $this->router->resolve('/api/v1/_auth/refresh', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'auth', 'refresh');
	}

	public function testAuthLogout(): void
	{
		$result = $this->router->resolve('/api/v1/_auth/logout', 'DELETE');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'auth', 'logout');
	}

	public function testOidcStart(): void
	{
		$result = $this->router->resolve('/api/v1/_auth/oidc/start', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'auth', 'oidcStart');
	}

	public function testOidcCallback(): void
	{
		$result = $this->router->resolve('/api/v1/_auth/oidc/callback', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'auth', 'oidcCallback');
	}

	public function testOidcExchange(): void
	{
		$result = $this->router->resolve('/api/v1/_auth/oidc/exchange', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'auth', 'oidcExchange');
	}

	public function testOidcLinkStart(): void
	{
		$result = $this->router->resolve('/api/v1/_auth/oidc/link-start', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'auth', 'oidcLinkStart');
	}

	public function testOidcLinkConfirmation(): void
	{
		foreach (['pending' => 'oidcLinkPending', 'confirm' => 'oidcLinkConfirm', 'cancel' => 'oidcLinkCancel'] as $path => $action) {
			$result = $this->router->resolve('/api/v1/_auth/oidc/callback/' . $path, 'POST');
			$this->assertInstanceOf(Route::class, $result);
			$this->assertRoute($result, 'auth', $action);

			$get = $this->router->resolve('/api/v1/_auth/oidc/callback/' . $path, 'GET');
			$this->assertInstanceOf(Response::class, $get);
			$this->assertSame('METHOD_NOT_ALLOWED', $get->getPayload()['error']['code']);
		}
	}

	public function testTokenInfo(): void
	{
		$result = $this->router->resolve('/api/v1/_auth/token-info', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'password', 'tokenInfo');

		// Token patří do těla — GET s tokenem v URL neexistuje.
		$get = $this->router->resolve('/api/v1/_auth/token-info', 'GET');
		$this->assertInstanceOf(Response::class, $get);
		$this->assertSame('METHOD_NOT_ALLOWED', $get->getPayload()['error']['code']);
	}

	public function testMethodNotAllowedOnOidcRoutes(): void
	{
		foreach ([['/_auth/oidc/start', 'POST'], ['/_auth/oidc/callback', 'POST'], ['/_auth/oidc/exchange', 'GET'], ['/_auth/oidc/link-start', 'GET']] as [$path, $method]) {
			$result = $this->router->resolve('/api/v1' . $path, $method);
			$this->assertInstanceOf(Response::class, $result);
			$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
		}
	}

	// CRUD list & create
	public function testCrudList(): void
	{
		$result = $this->router->resolve('/api/v1/economy_docs_heads', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'crud', 'list', 'economy_docs_heads');
	}

	public function testCrudCreate(): void
	{
		$result = $this->router->resolve('/api/v1/economy_docs_heads', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'crud', 'create', 'economy_docs_heads');
	}

	// CRUD with id
	public function testCrudShow(): void
	{
		$result = $this->router->resolve('/api/v1/core_system_users/42', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'crud', 'show', 'core_system_users', 42);
	}

	public function testCrudUpdate(): void
	{
		$result = $this->router->resolve('/api/v1/core_system_users/5', 'PUT');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'crud', 'update', 'core_system_users', 5);
	}

	public function testCrudPatch(): void
	{
		$result = $this->router->resolve('/api/v1/core_system_users/5', 'PATCH');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'crud', 'patch', 'core_system_users', 5);
	}

	public function testCrudDelete(): void
	{
		$result = $this->router->resolve('/api/v1/core_system_users/5', 'DELETE');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'crud', 'delete', 'core_system_users', 5);
	}

	// Special endpoints not treated as generic table
	public function testMetaNotTreatedAsTable(): void
	{
		$result = $this->router->resolve('/api/v1/_meta/tables', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertSame('meta', $result->controller);
	}

	// Error cases
	public function testUnknownPath(): void
	{
		$result = $this->router->resolve('/unknown', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$payload = $result->getPayload();
		$this->assertFalse($payload['success']);
		$this->assertSame('NOT_FOUND', $payload['error']['code']);
	}

	public function testMethodNotAllowedOnAuthLogin(): void
	{
		$result = $this->router->resolve('/api/v1/_auth/login', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$payload = $result->getPayload();
		$this->assertSame('METHOD_NOT_ALLOWED', $payload['error']['code']);
	}

	public function testNonNumericIdReturns404(): void
	{
		$result = $this->router->resolve('/api/v1/users/abc', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$payload = $result->getPayload();
		$this->assertSame('NOT_FOUND', $payload['error']['code']);
	}

	public function testZeroIdReturns404(): void
	{
		$result = $this->router->resolve('/api/v1/users/0', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testMethodNotAllowedOnCrudList(): void
	{
		$result = $this->router->resolve('/api/v1/some_table', 'DELETE');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testMethodNotAllowedOnOpenApi(): void
	{
		$result = $this->router->resolve('/api/v1/_openapi.json', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testTableNamePreserved(): void
	{
		$result = $this->router->resolve('/api/v1/economy_codebooks_warehouses', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertSame('economy_codebooks_warehouses', $result->table);
	}

	public function testDocStateOptions(): void
	{
		$result = $this->router->resolve('/api/v1/base_persons_persons/42/doc-state-options', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'crud', 'docStateOptions', 'base_persons_persons', 42);
	}

	public function testDocStateOptionsMethodNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/base_persons_persons/42/doc-state-options', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testUnknownSubResource(): void
	{
		$result = $this->router->resolve('/api/v1/users/5/unknown-action', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	// Form routes

	public function testFormMetaNew(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/core_system_users/meta', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'form', 'meta', 'core_system_users');
	}

	public function testFormMetaWithId(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/base_persons_persons/meta/42', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'form', 'meta', 'base_persons_persons', 42);
	}

	public function testFormAttachmentPreview(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/attachment-preview/42', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'form', 'attachmentPreview', 'docs_core_heads', 42);
	}

	public function testFormAttachmentPreviewIsGetOnly(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/attachment-preview/42', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testFormAttachmentPreviewNeedsRecordId(): void
	{
		foreach (['attachment-preview', 'attachment-preview/0', 'attachment-preview/abc', 'attachment-preview/42/extra'] as $path) {
			$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/' . $path, 'GET');
			$this->assertInstanceOf(Response::class, $result, $path);
			$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code'], $path);
		}
	}

	public function testFormSubtable(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/subtable/rows/42', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'form', 'subtable', 'docs_core_heads', 42);
		$this->assertSame('rows', $result->key);
	}

	public function testFormSubtableWrongMethod(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/subtable/rows/42', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testFormSubtableRejectsInvalidParentId(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/subtable/rows/0', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testFormSubtableRejectsInvalidTabId(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/subtable/ro-ws/1', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testFormSubtableMove(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/subtable/rows/42/move', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'form', 'subtableMove', 'docs_core_heads', 42);
		$this->assertSame('rows', $result->key);
	}

	public function testFormSubtableMoveRequiresPost(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/subtable/rows/42/move', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testFormSubtableDelete(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/subtable/rows/42/delete', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'form', 'subtableDelete', 'docs_core_heads', 42);
		$this->assertSame('rows', $result->key);
	}

	public function testFormSubtableDeleteRequiresPost(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/subtable/rows/42/delete', 'DELETE');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testFormSubtableUnknownTailIsNotFound(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/subtable/rows/42/swap', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testFormSubtableWithoutParentIdIsNotFound(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/docs_core_heads/subtable/rows', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testFormSaveCreate(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/core_system_users/save', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'form', 'save', 'core_system_users');
	}

	public function testFormSaveUpdate(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/core_system_users/save/5', 'PUT');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'form', 'save', 'core_system_users', 5);
	}

	public function testFormRecalculate(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/core_system_users/recalculate', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'form', 'recalculate', 'core_system_users');
	}

	public function testFormMetaMethodNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/core_system_users/meta', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testFormSaveGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/core_system_users/save', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testFormSaveUpdatePostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/core_system_users/save/5', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testFormRecalculateGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/core_system_users/recalculate', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testFormMetaInvalidId(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/core_system_users/meta/0', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testFormUnknownAction(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/form/core_system_users/unknown', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	// Attachment routes

	public function testAttachmentUpload(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments/upload', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'attachment', 'upload');
	}

	public function testAttachmentUploadMethodNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments/upload', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testAttachmentList(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'attachment', 'list');
	}

	public function testAttachmentListWithTrailingSlash(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments/', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'attachment', 'list');
	}

	public function testAttachmentListMethodNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testAttachmentDownload(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments/42/download', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'attachment', 'download', null, 42);
	}

	public function testAttachmentDownloadMethodNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments/42/download', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testAttachmentThumbnail(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments/42/thumbnail', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'attachment', 'thumbnail', null, 42);
	}

	public function testAttachmentPatch(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments/42', 'PATCH');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'attachment', 'patch', null, 42);
	}

	public function testAttachmentDelete(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments/42', 'DELETE');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'attachment', 'delete', null, 42);
	}

	public function testAttachmentRestore(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments/42/restore', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'attachment', 'restore', null, 42);
	}

	public function testAttachmentRestoreMethodNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments/42/restore', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testAttachmentUnknownAction(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments/42/unknown', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testAttachmentZeroIdReturns404(): void
	{
		$result = $this->router->resolve('/api/v1/_attachments/0/download', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	// Mail routes

	public function testSentMessageResend(): void
	{
		$result = $this->router->resolve('/api/v1/_sent-messages/42/resend', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'sentMessages', 'resend', null, 42);

		foreach ([
			['/api/v1/_sent-messages/42/resend', 'GET', 'METHOD_NOT_ALLOWED'],
			['/api/v1/_sent-messages/0/resend', 'POST', 'NOT_FOUND'],
			['/api/v1/_sent-messages/42', 'POST', 'NOT_FOUND'],
		] as [$path, $method, $code]) {
			$result = $this->router->resolve($path, $method);
			$this->assertInstanceOf(Response::class, $result);
			$this->assertSame($code, $result->getPayload()['error']['code']);
		}
	}

	public function testSentMessageImport(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/sent/import', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'sentMessages', 'import', null, null);

		$result = $this->router->resolve('/api/v1/_mail/sent/import', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testMailSenderAddresses(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/sender-addresses', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'mail', 'senderAddresses');

		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_mail/sender-addresses', 'POST'));
	}

	public function testMailIncomingPost(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/incoming', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'mail', 'receiveIncoming');
	}

	public function testMailIncomingGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/incoming', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	// Hosting portal routes (D10)

	public function testHostingPortalMyDatasourcesGet(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/portal/my-datasources', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingPortal', 'myDatasources');
	}

	public function testHostingPortalMyDatasourcesPostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/portal/my-datasources', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	// Hosting portal self-service routes (hosting-08 D4)

	public function testHostingPortalCreateMetaGet(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/portal/create-meta', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingPortal', 'createMeta');
	}

	public function testHostingPortalCheckWebIdGet(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/portal/check-web-id', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingPortal', 'checkWebId');
	}

	public function testHostingPortalCreateDatasourcePost(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/portal/create-datasource', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingPortal', 'createDatasource');
	}

	public function testHostingPortalCreateDatasourceGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/portal/create-datasource', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	// Hosting OIDC OP routes (D2)

	public function testHostingOidcDiscoveryGet(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/oidc/.well-known/openid-configuration', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingOidc', 'discovery');
	}

	public function testHostingOidcJwksGet(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/oidc/jwks', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingOidc', 'jwks');
	}

	public function testHostingOidcAuthorizeGet(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/oidc/authorize', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingOidc', 'authorize');
	}

	public function testHostingOidcApprovePost(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/oidc/approve', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingOidc', 'approve');
	}

	public function testHostingOidcTokenPost(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/oidc/token', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingOidc', 'token');
	}

	public function testHostingOidcTokenGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/oidc/token', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testHostingOidcUnknownPathIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/oidc/unknown', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	// Zařízení ↔ server (#177, docs/native-bridge.md §7.2)

	public function testDevicesRoutes(): void
	{
		foreach ([
			['/api/v1/_devices/challenge', 'POST', 'challenge'],
			['/api/v1/_devices/register', 'POST', 'register'],
			['/api/v1/_devices/self', 'GET', 'self'],
			['/api/v1/_devices/self/peripherals', 'PUT', 'peripherals'],
			['/api/v1/_devices/printer-profiles', 'GET', 'printerProfiles'],
		] as [$path, $method, $action]) {
			$result = $this->router->resolve($path, $method);
			$this->assertInstanceOf(Route::class, $result, $path);
			$this->assertRoute($result, 'devices', $action);
		}
	}

	public function testDevicesRoutesRejectOtherMethods(): void
	{
		foreach ([
			['/api/v1/_devices/challenge', 'GET'],
			['/api/v1/_devices/self', 'POST'],
			['/api/v1/_devices/self/peripherals', 'GET'],
			['/api/v1/_devices/self/peripherals', 'POST'],
			['/api/v1/_devices/printer-profiles', 'POST'],
		] as [$path, $method]) {
			$result = $this->router->resolve($path, $method);
			$this->assertInstanceOf(Response::class, $result, "{$method} {$path}");
			$this->assertSame(405, $result->getStatus(), "{$method} {$path}");
		}
	}

	public function testUnknownDevicesPathIsNotFoundInsteadOfCrud(): void
	{
		// Bez vlastní větve by `/_devices` skončilo jako CRUD nad tabulkou `_devices`
		// a starý endpoint se session (`/_devices/{deviceId}/peripherals`) nesmí existovat (D32).
		foreach (['/api/v1/_devices', '/api/v1/_devices/0b9f6c1e-52a4-4f0e-9a43-6f2d1c7e8a10/peripherals', '/api/v1/_devices/printer-profiles/escpos-80-cp852', '/api/v1/_devices/print-jobs'] as $path) {
			$result = $this->router->resolve($path, 'GET');
			$this->assertInstanceOf(Response::class, $result, $path);
			$this->assertSame(404, $result->getStatus(), $path);
		}
	}

	// Doplňky zdroje dat (#178 D1, D4)

	public function testAddonsRoutes(): void
	{
		$list = $this->router->resolve('/api/v1/_ui/addons', 'GET');
		$this->assertInstanceOf(Route::class, $list);
		$this->assertRoute($list, 'addons', 'list');
		$this->assertNull($list->key);

		foreach ([
			['disable-check', 'GET', 'disableCheck'],
			['enable', 'POST', 'enable'],
			['disable', 'POST', 'disable'],
			['finish', 'POST', 'finish'],
		] as [$segment, $method, $action]) {
			$route = $this->router->resolve("/api/v1/_ui/addons/facility.buildings/{$segment}", $method);
			$this->assertInstanceOf(Route::class, $route, $segment);
			$this->assertRoute($route, 'addons', $action);
			$this->assertSame('facility.buildings', $route->key, $segment);
		}

		// ID modulu s velkými písmeny v části modulu.
		$camel = $this->router->resolve('/api/v1/_ui/addons/economy.salesRegistration/enable', 'POST');
		$this->assertInstanceOf(Route::class, $camel);
		$this->assertSame('economy.salesRegistration', $camel->key);
	}

	public function testAddonsRoutesRejectOtherMethodsAndPaths(): void
	{
		foreach ([
			['/api/v1/_ui/addons', 'POST'],
			['/api/v1/_ui/addons/facility.buildings/disable-check', 'POST'],
			['/api/v1/_ui/addons/facility.buildings/enable', 'GET'],
			['/api/v1/_ui/addons/facility.buildings/disable', 'GET'],
			['/api/v1/_ui/addons/facility.buildings/finish', 'DELETE'],
		] as [$path, $method]) {
			$result = $this->router->resolve($path, $method);
			$this->assertInstanceOf(Response::class, $result, "{$method} {$path}");
			$this->assertSame(405, $result->getStatus(), "{$method} {$path}");
		}

		foreach ([
			'/api/v1/_ui/addons/',
			'/api/v1/_ui/addons/facility.buildings',
			'/api/v1/_ui/addons/facility.buildings/upgrade',
			'/api/v1/_ui/addons/facility.buildings/enable/now',
			'/api/v1/_ui/addons/buildings/enable',
			'/api/v1/_ui/addons/Facility.buildings/enable',
			'/api/v1/_ui/addons/facility.buildings.extra/enable',
		] as $path) {
			$result = $this->router->resolve($path, 'POST');
			$this->assertInstanceOf(Response::class, $result, $path);
			$this->assertSame(404, $result->getStatus(), $path);
		}
	}

	// Tiskové úlohy (#177 task 4b)

	public function testPrintJobsRoutes(): void
	{
		$jobId = '0b9f6c1e-52a4-4f0e-9a43-6f2d1c7e8a10';

		$create = $this->router->resolve('/api/v1/_print-jobs', 'POST');
		$this->assertInstanceOf(Route::class, $create);
		$this->assertRoute($create, 'printJobs', 'create');
		$this->assertNull($create->key);

		$get = $this->router->resolve("/api/v1/_print-jobs/{$jobId}", 'GET');
		$this->assertInstanceOf(Route::class, $get);
		$this->assertRoute($get, 'printJobs', 'get');
		$this->assertSame($jobId, $get->key);

		$result = $this->router->resolve("/api/v1/_print-jobs/{$jobId}/result", 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'printJobs', 'result');
		$this->assertSame($jobId, $result->key);
	}

	public function testPrintJobsRoutesRejectOtherMethodsAndPaths(): void
	{
		$jobId = '0b9f6c1e-52a4-4f0e-9a43-6f2d1c7e8a10';

		foreach ([
			['/api/v1/_print-jobs', 'GET'],
			["/api/v1/_print-jobs/{$jobId}", 'POST'],
			["/api/v1/_print-jobs/{$jobId}", 'DELETE'],
			["/api/v1/_print-jobs/{$jobId}/result", 'GET'],
		] as [$path, $method]) {
			$result = $this->router->resolve($path, $method);
			$this->assertInstanceOf(Response::class, $result, "{$method} {$path}");
			$this->assertSame(405, $result->getStatus(), "{$method} {$path}");
		}

		// Bez vlastní větve by cesta skončila jako CRUD nad tabulkou `_print-jobs`.
		foreach (['/api/v1/_print-jobs/', '/api/v1/_print-jobs/42', "/api/v1/_print-jobs/{$jobId}/data", "/api/v1/_print-jobs/{$jobId}/result/x"] as $path) {
			$result = $this->router->resolve($path, 'GET');
			$this->assertInstanceOf(Response::class, $result, $path);
			$this->assertSame(404, $result->getStatus(), $path);
		}
	}

	// Hosting server provisioning routes (D3)

	public function testHostingServerReconcilePost(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/server/reconcile', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingServer', 'reconcile');
	}

	public function testHostingServerQueueGet(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/server/queue', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingServer', 'queue');
	}

	public function testHostingServerConfirmPost(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/server/confirm', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingServer', 'confirm');
	}

	public function testHostingPortalLeaveDatasourcePost(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/portal/leave-datasource', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingPortal', 'leaveDatasource');

		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_hosting/portal/leave-datasource', 'GET'));
	}

	public function testHostingServerDsUsersPost(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/server/ds-users', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingServer', 'dsUsers');

		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_hosting/server/ds-users', 'GET'));
	}

	public function testHostingServerQueuePostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/server/queue', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testHostingServerUnknownPathIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/server/unknown', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	// Hosting mail lookup route (D4)

	public function testHostingMailLookupGet(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/mail/lookup', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingMail', 'lookup');
	}

	public function testHostingMailLookupPostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/mail/lookup', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testHostingMailReportPost(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/mail/report', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingMail', 'report');
	}

	public function testHostingMailReportGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/mail/report', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testHostingMailUnknownPathIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/mail/unknown', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	// Lookup registru AI analyzerů zanikl (#85 D22) — cesta je 404, ne 405.

	public function testRemovedHostingAiAnalyzerLookupReturns404(): void
	{
		foreach (['GET', 'POST'] as $method) {
			$result = $this->router->resolve('/api/v1/_hosting/ai-analyzer/lookup', $method);
			$this->assertInstanceOf(Response::class, $result);
			$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code'], $method);
		}
	}

	// AI gateway route (D5)

	public function testHostingAiGatewayMessagesPost(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/ai-gw/v1/messages', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'hostingAiGateway', 'messages');
	}

	public function testHostingAiGatewayMessagesGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_hosting/ai-gw/v1/messages', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testHostingAiGatewayUnknownPathIs404(): void
	{
		foreach (['/api/v1/_hosting/ai-gw/v1/complete', '/api/v1/_hosting/ai-gw/admin'] as $path) {
			$result = $this->router->resolve($path, 'POST');
			$this->assertInstanceOf(Response::class, $result);
			$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
		}
	}

	// Pull protokol analyzeru /_mail/analysis/* zanikl (#85 D20) — každá
	// z bývalých cest je 404, ne 405 (routa neexistuje, metoda je jedno).

	/** @return list<array{0: string, 1: string}> */
	public static function removedAnalysisRoutes(): array
	{
		return [
			['/api/v1/_mail/analysis/queue', 'GET'],
			['/api/v1/_mail/analysis/12345/claim', 'POST'],
			['/api/v1/_mail/analysis/42/payload', 'GET'],
			['/api/v1/_mail/analysis/42/attachments/7/content', 'GET'],
			['/api/v1/_mail/analysis/42/result', 'POST'],
			['/api/v1/_mail/analysis/42/failed', 'POST'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('removedAnalysisRoutes')]
	public function testRemovedAnalysisProtocolRoutesReturn404(string $path, string $method): void
	{
		$result = $this->router->resolve($path, $method);
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testMailMessagesReanalyzePost(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/42/reanalyze', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertSame('analysis', $result->controller);
		$this->assertSame('reanalyze', $result->action);
		$this->assertSame(42, $result->id);
	}

	public function testMailMessagesReanalyzeGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/42/reanalyze', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	// Message-centrické akce (tasks/mail-message-centric.md) — apply/unapply/
	// reject/preview žijí nad zprávou; /_mail/extracted-documents/* zaniklo.

	public function testMailMessagesApplyPost(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/55/apply', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertSame('analysis', $result->controller);
		$this->assertSame('applyMessage', $result->action);
		$this->assertSame(55, $result->id);
	}

	public function testMailMessagesUnapplyPost(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/55/unapply', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertSame('analysis', $result->controller);
		$this->assertSame('unapplyMessage', $result->action);
		$this->assertSame(55, $result->id);
	}

	public function testMailMessagesRejectPost(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/55/reject', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertSame('rejectMessage', $result->action);
		$this->assertSame(55, $result->id);
	}

	public function testMailMessagesDecisionsPost(): void
	{
		// Průběžné ukládání rozhodnutí z review modalu (#76).
		$result = $this->router->resolve('/api/v1/_mail/messages/55/decisions', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertSame('analysis', $result->controller);
		$this->assertSame('saveDecisions', $result->action);
		$this->assertSame(55, $result->id);
	}

	public function testMailMessagesDecisionsGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/55/decisions', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testMailMessagesPreviewGet(): void
	{
		// Preview je read-only → GET (na rozdíl od ostatních akcí).
		$result = $this->router->resolve('/api/v1/_mail/messages/55/preview', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertSame('analysis', $result->controller);
		$this->assertSame('previewMessage', $result->action);
		$this->assertSame(55, $result->id);
	}

	public function testMailMessagesPreviewPostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/55/preview', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testMailMessagesApplyGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/55/apply', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testMailMessagesUnknownActionReturns404(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/55/whatever', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testMailMessagesZeroNdxReturns404(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/0/apply', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	// Ruční nahrání z dashboardu (tasks/mail-dashboard-upload.md) — literál
	// 'upload' před parsováním {ndx}.

	public function testMailMessagesUploadPost(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/upload', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertSame('mail', $result->controller);
		$this->assertSame('uploadMessages', $result->action);
	}

	public function testMailMessagesUploadGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/upload', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	// Archivovat vše / Vrátit v sekci Ostatní (tasks/mail-other-attention.md D5).

	public function testMailMessagesArchiveInformationalPost(): void
	{
		$result = $this->router->resolve('/api/v1/_mail/messages/archive-informational', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertSame('mail', $result->controller);
		$this->assertSame('archiveInformational', $result->action);

		$result = $this->router->resolve('/api/v1/_mail/messages/restore-archived', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertSame('mail', $result->controller);
		$this->assertSame('restoreArchived', $result->action);
	}

	public function testMailMessagesArchiveInformationalGetNotAllowed(): void
	{
		foreach (['archive-informational', 'restore-archived'] as $literal) {
			$result = $this->router->resolve('/api/v1/_mail/messages/' . $literal, 'GET');
			$this->assertInstanceOf(Response::class, $result);
			$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
		}
	}

	public function testExtractedDocumentsRoutesAreGone(): void
	{
		// Tabulka core_mail_extracted_documents zanikla — celý podstrom je 404.
		foreach ([
			['/api/v1/_mail/extracted-documents/55/apply', 'POST'],
			['/api/v1/_mail/extracted-documents/55/reject', 'POST'],
			['/api/v1/_mail/extracted-documents/55/preview', 'POST'],
			['/api/v1/_mail/extracted-documents/55/preview', 'GET'],
		] as [$path, $method]) {
			$result = $this->router->resolve($path, $method);
			$this->assertInstanceOf(Response::class, $result);
			$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code'], "expected 404 for {$method} {$path}");
		}
	}

	// Exchange endpoints
	public function testExchangeValidate(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/docs/document/validate', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'exchange', 'validate');
	}

	public function testExchangePreview(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/docs/document/preview', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'exchange', 'preview');
	}

	public function testExchangeInterpret(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/docs/document/interpret', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'exchange', 'interpret');

		// Jen POST; interpretace jiných formátů (osoby, položky) neexistuje.
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_exchange/docs/document/interpret', 'GET'));
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_exchange/persons/person/interpret', 'POST'));
	}

	public function testExchangeApply(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/docs/document/apply', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'exchange', 'apply');
	}

	public function testExchangeGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/docs/document/apply', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testExchangeUnknownActionIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/docs/document/explode', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testPersonExchangeValidate(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/persons/person/validate', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'exchange', 'person:validate');
	}

	public function testPersonExchangePreview(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/persons/person/preview', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'exchange', 'person:preview');
	}

	public function testPersonExchangeApply(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/persons/person/apply', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'exchange', 'person:apply');
	}

	public function testPersonExchangeGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/persons/person/apply', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testPersonExchangeUnknownActionIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/persons/person/explode', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testUsersExchangeRoutesShareExchangeDispatcher(): void
	{
		foreach (['validate', 'apply'] as $action) {
			$result = $this->router->resolve("/api/v1/_exchange/users/user/{$action}", 'POST');
			$this->assertInstanceOf(Route::class, $result);
			$this->assertSame('exchange', $result->controller);
			$this->assertSame("user:{$action}", $result->action);
		}
	}

	public function testUsersExchangeHasNoPreviewAndIsPostOnly(): void
	{
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_exchange/users/user/preview', 'POST'));
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_exchange/users/user/apply', 'GET'));
	}

	public function testAssetsExchangeRoutesShareExchangeDispatcher(): void
	{
		foreach (['validate', 'apply'] as $action) {
			$result = $this->router->resolve("/api/v1/_exchange/assets/asset/{$action}", 'POST');
			$this->assertInstanceOf(Route::class, $result);
			$this->assertSame('exchange', $result->controller);
			$this->assertSame("asset:{$action}", $result->action);
		}
		$links = $this->router->resolve('/api/v1/_exchange/assets/doc-links/apply', 'POST');
		$this->assertInstanceOf(Route::class, $links);
		$this->assertSame('docLinks:apply', $links->action);
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_exchange/assets/asset/preview', 'POST'));
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_exchange/assets/asset/apply', 'GET'));
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_exchange/assets/explode', 'POST'));
	}

	public function testWorkOrdersExchangeRoutesShareExchangeDispatcher(): void
	{
		foreach (['validate', 'apply'] as $action) {
			$result = $this->router->resolve("/api/v1/_exchange/workOrders/workOrder/{$action}", 'POST');
			$this->assertInstanceOf(Route::class, $result);
			$this->assertSame('exchange', $result->controller);
			$this->assertSame("workOrder:{$action}", $result->action);
		}
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_exchange/workOrders/workOrder/preview', 'POST'));
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_exchange/workOrders/workOrder/apply', 'GET'));
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_exchange/workOrders/explode', 'POST'));
	}

	public function testItemExchangeValidate(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/items/item/validate', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'exchange', 'item:validate');
	}

	public function testItemExchangePreview(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/items/item/preview', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'exchange', 'item:preview');
	}

	public function testItemExchangeApply(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/items/item/apply', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'exchange', 'item:apply');
	}

	public function testItemExchangeGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/items/item/apply', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testItemExchangeUnknownActionIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_exchange/items/item/explode', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	// Lookup routes

	public function testLookupSearch(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/lookup/base_persons_persons/search', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'lookup', 'search', 'base_persons_persons');
	}

	public function testLookupResolve(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/lookup/base_persons_persons/resolve', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'lookup', 'resolve', 'base_persons_persons');
	}

	public function testLookupCreateDefaults(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/lookup/economy_assets_assets/create-defaults', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'lookup', 'createDefaults', 'economy_assets_assets');
	}

	public function testLookupCreateDefaultsGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/lookup/economy_assets_assets/create-defaults', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testLookupSearchPostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/lookup/base_persons_persons/search', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testLookupUnknownActionIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/lookup/base_persons_persons/explode', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testLookupMissingActionIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/lookup/base_persons_persons', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testLookupExtraSegmentIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_ui/lookup/foo/search/extra', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	// Alerts endpoints

	public function testAlertsRegistry(): void
	{
		$result = $this->router->resolve('/api/v1/_alerts/registry', 'GET');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'alerts', 'registry');
	}

	public function testAlertsRegistryPostNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_alerts/registry', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testAlertsRunDue(): void
	{
		$result = $this->router->resolve('/api/v1/_alerts/run-due', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'alerts', 'runDue');
	}

	public function testAlertsRunDueGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_alerts/run-due', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testAlertsRunCheck(): void
	{
		$result = $this->router->resolve('/api/v1/_alerts/checks/base.persons.missing_own_person/run', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'alerts', 'runCheck', 'base.persons.missing_own_person');
	}

	public function testAlertsRunCheckBadIdIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_alerts/checks/BadCAPS/run', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testAlertsSnooze(): void
	{
		$result = $this->router->resolve('/api/v1/_alerts/alerts/42/snooze', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'alerts', 'snooze', null, 42);
	}

	public function testAlertsDismiss(): void
	{
		$result = $this->router->resolve('/api/v1/_alerts/alerts/7/dismiss', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'alerts', 'dismiss', null, 7);
	}

	public function testAlertsUnsnooze(): void
	{
		$result = $this->router->resolve('/api/v1/_alerts/alerts/3/unsnooze', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'alerts', 'unsnooze', null, 3);
	}

	public function testTaskCommentRoutes(): void
	{
		$add = $this->router->resolve('/api/v1/_tasks/tasks/14/comments', 'POST');
		$this->assertInstanceOf(Route::class, $add);
		$this->assertRoute($add, 'tasks', 'addComment', null, 14);

		$edit = $this->router->resolve('/api/v1/_tasks/comments/51', 'PATCH');
		$this->assertInstanceOf(Route::class, $edit);
		$this->assertRoute($edit, 'tasks', 'editComment', null, 51);
	}

	public function testTaskCommentRoutesRejectOtherMethodsAndPaths(): void
	{
		foreach ([
			['/api/v1/_tasks/tasks/14/comments', 'GET', 'METHOD_NOT_ALLOWED'],
			['/api/v1/_tasks/comments/51', 'POST', 'METHOD_NOT_ALLOWED'],
			['/api/v1/_tasks/comments/51', 'DELETE', 'METHOD_NOT_ALLOWED'],
			['/api/v1/_tasks/tasks/0/comments', 'POST', 'NOT_FOUND'],
			['/api/v1/_tasks/tasks/14', 'POST', 'NOT_FOUND'],
			['/api/v1/_tasks/comments/abc', 'PATCH', 'NOT_FOUND'],
		] as [$path, $method, $code]) {
			$result = $this->router->resolve($path, $method);
			$this->assertInstanceOf(Response::class, $result, "{$method} {$path}");
			$this->assertSame($code, $result->getPayload()['error']['code'], "{$method} {$path}");
		}
	}

	public function testAlertsUnknownActionIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_alerts/alerts/3/explode', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	public function testAlertsRunCheckGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_alerts/checks/x.y/run', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	// Accbal endpoints

	public function testAccbalMatch(): void
	{
		$result = $this->router->resolve('/api/v1/_accbal/match', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'accbal', 'match');
	}

	public function testAccbalMatchGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_accbal/match', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testAccbalUnknownSubpathIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_accbal/unmatch', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	// Bank
	public function testBankImportStatementRoute(): void
	{
		$result = $this->router->resolve('/api/v1/_bank/import-statement', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'bank', 'importStatement');
	}

	public function testBankImportStatementGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_bank/import-statement', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	// Registry (Spisovna)
	public function testRegistryFromMessageRoute(): void
	{
		$result = $this->router->resolve('/api/v1/_registry/from-message/42', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'registry', 'fromMessage', null, 42);
	}

	public function testRegistryExtractTextRoute(): void
	{
		$result = $this->router->resolve('/api/v1/_registry/documents/17/extract-text', 'POST');
		$this->assertInstanceOf(Route::class, $result);
		$this->assertRoute($result, 'registry', 'extractText', null, 17);
	}

	public function testRegistryExtractTextGetNotAllowed(): void
	{
		$result = $this->router->resolve('/api/v1/_registry/documents/17/extract-text', 'GET');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('METHOD_NOT_ALLOWED', $result->getPayload()['error']['code']);
	}

	public function testRegistryUnknownSubpathIs404(): void
	{
		$result = $this->router->resolve('/api/v1/_registry/documents/17/reindex', 'POST');
		$this->assertInstanceOf(Response::class, $result);
		$this->assertSame('NOT_FOUND', $result->getPayload()['error']['code']);
	}

	// Majetek — odpisy za období (docs/assets.md D33)
	public function testAssetsDepreciationRunRoutes(): void
	{
		$options = $this->router->resolve('/api/v1/_assets/depreciation-run/options', 'GET');
		$this->assertInstanceOf(Route::class, $options);
		$this->assertRoute($options, 'assets', 'depreciationRunOptions');

		$preview = $this->router->resolve('/api/v1/_assets/depreciation-run/preview', 'GET');
		$this->assertInstanceOf(Route::class, $preview);
		$this->assertRoute($preview, 'assets', 'depreciationRunPreview');

		$run = $this->router->resolve('/api/v1/_assets/depreciation-run', 'POST');
		$this->assertInstanceOf(Route::class, $run);
		$this->assertRoute($run, 'assets', 'depreciationRun');

		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_assets/depreciation-run', 'GET'));
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_assets/depreciation-run/preview', 'POST'));
	}

	// Majetek — odpisy a zaúčtování za období (docs/assets.md D50–D55)
	public function testAssetsPostingRoutes(): void
	{
		$preview = $this->router->resolve('/api/v1/_assets/posting/preview', 'GET');
		$this->assertInstanceOf(Route::class, $preview);
		$this->assertRoute($preview, 'assets', 'postingPreview');

		$post = $this->router->resolve('/api/v1/_assets/posting', 'POST');
		$this->assertInstanceOf(Route::class, $post);
		$this->assertRoute($post, 'assets', 'posting');

		$cancel = $this->router->resolve('/api/v1/_assets/posting/cancel', 'POST');
		$this->assertInstanceOf(Route::class, $cancel);
		$this->assertRoute($cancel, 'assets', 'postingCancel');

		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_assets/posting', 'GET'));
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_assets/posting/cancel', 'GET'));
		$this->assertInstanceOf(Response::class, $this->router->resolve('/api/v1/_assets/posting/preview', 'POST'));
	}
}
