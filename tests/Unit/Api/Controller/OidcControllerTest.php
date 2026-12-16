<?php
declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Api\Controller\OidcController;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Core\Auth\AuthTokenService;
use Shipard\Core\Auth\GithubOauthClient;
use Shipard\Core\Auth\OidcClient;
use Shipard\Core\Auth\OidcDiscovery;
use Shipard\Core\Auth\OidcException;
use Shipard\Core\Auth\OidcIdentity;
use Shipard\Core\Auth\OidcProviderConfig;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Tests\Fixtures\Core\Auth\InMemoryAuthDb;

/** OidcClient bez HTTP — vrací předpřipravenou identitu, nebo hází. */
class StubOidcClient extends OidcClient
{
	public ?OidcIdentity $identity = null;
	public ?OidcException $failWith = null;
	public ?OidcException $failAuthorize = null;
	public array $exchangeCalls = [];

	public function __construct()
	{
		parent::__construct(new OidcDiscovery(sys_get_temp_dir() . '/shpd-oidc-test-unused'));
	}

	public function buildAuthorizeUrl(
		OidcProviderConfig $provider,
		string $state,
		string $nonce,
		string $codeChallenge,
		string $redirectUri,
	): string {
		if ($this->failAuthorize !== null) {
			throw $this->failAuthorize;
		}
		return 'https://idp.example.com/realm/authorize?' . http_build_query([
			'client_id'      => $provider->clientId,
			'state'          => $state,
			'nonce'          => $nonce,
			'code_challenge' => $codeChallenge,
			'redirect_uri'   => $redirectUri,
		]);
	}

	public function exchangeCode(
		OidcProviderConfig $provider,
		string $code,
		string $codeVerifier,
		string $redirectUri,
	): array {
		$this->exchangeCalls[] = ['code' => $code, 'verifier' => $codeVerifier, 'redirectUri' => $redirectUri];
		if ($this->failWith !== null) {
			throw $this->failWith;
		}
		return ['id_token' => 'stub-id-token'];
	}

	public function validateIdToken(OidcProviderConfig $provider, string $jwt, string $expectedNonce): OidcIdentity
	{
		if ($this->failWith !== null) {
			throw $this->failWith;
		}
		return $this->identity ?? throw new \LogicException('StubOidcClient: no identity set');
	}
}

/** GithubOauthClient bez HTTP — vrací předpřipravenou identitu, nebo hází. */
class StubGithubClient extends GithubOauthClient
{
	public ?OidcIdentity $identity = null;
	public ?OidcException $failWith = null;
	public array $fetchCalls = [];

	public function fetchIdentity(OidcProviderConfig $provider, string $code, string $redirectUri): OidcIdentity
	{
		$this->fetchCalls[] = ['code' => $code, 'redirectUri' => $redirectUri];
		if ($this->failWith !== null) {
			throw $this->failWith;
		}
		return $this->identity ?? throw new \LogicException('StubGithubClient: no identity set');
	}
}

class OidcControllerTest extends TestCase
{
	private const DS_ID = 'abcd-efgh-ijkl-mnop';

	private string $dsDir;
	private InMemoryAuthDb $db;
	private StubOidcClient $client;
	private StubGithubClient $github;
	private OidcController $controller;

	protected function setUp(): void
	{
		$this->dsDir = sys_get_temp_dir() . '/shpd-oidc-ctrl-test-' . uniqid();
		mkdir($this->dsDir . '/config', 0755, true);
		file_put_contents($this->dsDir . '/config/main.json', json_encode([
			'id'            => self::DS_ID,
			'name'          => 'Test DS',
			'database_name' => 'test_db',
			'database_user' => 'test_user',
			'created'       => '2026-01-01 00:00:00',
			'auth'          => [
				'local'     => true,
				'providers' => [
					[
						'id'            => 'test',
						'label'         => 'Test IdP',
						'issuer'        => 'https://idp.example.com/realm',
						'clientId'      => 'cid',
						'autoLinkEmail' => true,
					],
					[
						'id'            => 'github',
						'label'         => 'GitHub',
						'kind'          => 'github',
						'clientId'      => 'gh-cid',
						'autoLinkEmail' => true,
					],
				],
			],
		]));
		// clientSecret žije v secrets/ (#126 B2) — hodnoty zjevně falešné.
		mkdir($this->dsDir . '/secrets', 0700);
		file_put_contents($this->dsDir . '/secrets/oidc-test.client-secret', 'secret');
		file_put_contents($this->dsDir . '/secrets/oidc-github.client-secret', 'gh-secret');

		$this->db = InMemoryAuthDb::create();
		$this->client = new StubOidcClient();
		$this->github = new StubGithubClient();
		$this->controller = new OidcController(
			new DataSourceConfig($this->dsDir),
			pathAddressed: true,
			client: $this->client,
			github: $this->github,
		);
	}

	protected function tearDown(): void
	{
		@unlink($this->dsDir . '/config/main.json');
		@rmdir($this->dsDir . '/config');
		@unlink($this->dsDir . '/secrets/oidc-test.client-secret');
		@unlink($this->dsDir . '/secrets/oidc-github.client-secret');
		@rmdir($this->dsDir . '/secrets');
		@rmdir($this->dsDir);
	}

	private function getStatus(Response $response): int
	{
		$ref = new \ReflectionClass($response);
		return $ref->getProperty('status')->getValue($response);
	}

	/** @param array<string, string> $server přepis proměnných serveru (host, `HTTPS`) */
	private function req(string $method, string $path, array $query = [], array $body = [], array $server = []): Request
	{
		return Request::fromArray(
			$method,
			'/api/v1' . $path,
			$query,
			$body === [] ? '' : json_encode($body),
			$server + ['HTTP_HOST' => '127.0.0.1', 'REMOTE_ADDR' => '10.0.0.1'],
		);
	}

	// --- start ---

	public function testStartRedirectsToAuthorizeUrlAndStoresTransaction(): void
	{
		$response = $this->controller->start(
			$this->req('GET', '/_auth/oidc/start', ['provider' => 'test']),
			$this->db,
		);

		$this->assertSame(302, $this->getStatus($response));
		$location = $response->getHeaders()['Location'];
		$this->assertStringStartsWith('https://idp.example.com/realm/authorize?', $location);

		$this->assertCount(1, $this->db->transactions);
		$txn = array_values($this->db->transactions)[0];

		parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
		$this->assertSame($txn['state'], $params['state']);
		$this->assertSame($txn['nonce'], $params['nonce']);
		// challenge = S256(verifier)
		$expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $txn['pkce_verifier'], true)), '+/', '-_'), '=');
		$this->assertSame($expectedChallenge, $params['code_challenge']);
		// Adresování cestou: redirect URI nese /{ds-id} prefix; schéma je z požadavku.
		$this->assertSame(
			'http://127.0.0.1/' . self::DS_ID . '/api/v1/_auth/oidc/callback',
			$params['redirect_uri'],
		);
		$this->assertGreaterThan(time(), strtotime((string) $txn['expires']));
	}

	public function testStartRedirectUriFollowsRequestSchemeAndHost(): void
	{
		// #183 D2: https vstup vývojového serveru (jméno i port) → https redirect URI.
		$response = $this->controller->start(
			$this->req('GET', '/_auth/oidc/start', ['provider' => 'test'], [], [
				'HTTP_HOST' => 'dev.example.com:8443',
				'HTTPS'     => 'on',
			]),
			$this->db,
		);

		parse_str((string) parse_url($response->getHeaders()['Location'], PHP_URL_QUERY), $params);
		$this->assertSame(
			'https://dev.example.com:8443/' . self::DS_ID . '/api/v1/_auth/oidc/callback',
			$params['redirect_uri'],
		);
	}

	public function testStartWithUnknownProviderReturns404(): void
	{
		$response = $this->controller->start(
			$this->req('GET', '/_auth/oidc/start', ['provider' => 'nope']),
			$this->db,
		);

		$this->assertSame(404, $this->getStatus($response));
	}

	public function testStartDeletesExpiredTransactions(): void
	{
		$this->db->addTransaction([
			'state'   => 'old-state',
			'expires' => date('Y-m-d H:i:s', time() - 3600),
		]);

		$this->controller->start($this->req('GET', '/_auth/oidc/start', ['provider' => 'test']), $this->db);

		$states = array_column($this->db->transactions, 'state');
		$this->assertNotContains('old-state', $states);
	}

	// --- return_to (D1 — návrat do OP transakce) ---

	#[DataProvider('returnToProvider')]
	public function testIsValidReturnTo(string $value, bool $expected): void
	{
		$method = new \ReflectionMethod(OidcController::class, 'isValidReturnTo');
		$this->assertSame($expected, $method->invoke(null, $value));
	}

	public static function returnToProvider(): array
	{
		return [
			'op_auth pár'          => ['?op_auth=abc', true],
			'více párů'            => ['?op_auth=abc&x=1', true],
			'prázdné'              => ['', false],
			'cesta'                => ['/cesta', false],
			'trailing ampersand'   => ['?a=b&', false],
			'plná URL'             => ['https://evil.example/x', false],
			'fragment'             => ['?a=b#f', false],
			'procentové kódování'  => ['?a=%2F', false],
			'přes 200 znaků'       => ['?a=' . str_repeat('b', 200), false],
			'protocol-relative'    => ['//x', false],
			'bez otazníku'         => ['op_auth=abc', false],
		];
	}

	public function testStartStoresValidReturnTo(): void
	{
		$response = $this->controller->start(
			$this->req('GET', '/_auth/oidc/start', ['provider' => 'test', 'return' => '?op_auth=txn-1']),
			$this->db,
		);

		$this->assertSame(302, $this->getStatus($response));
		$txn = array_values($this->db->transactions)[0];
		$this->assertSame('?op_auth=txn-1', $txn['return_to']);
	}

	public function testStartIgnoresInvalidReturn(): void
	{
		$response = $this->controller->start(
			$this->req('GET', '/_auth/oidc/start', ['provider' => 'test', 'return' => 'https://evil.example/x']),
			$this->db,
		);

		// Start projde, transakce ale return_to nenese.
		$this->assertSame(302, $this->getStatus($response));
		$txn = array_values($this->db->transactions)[0];
		$this->assertNull($txn['return_to']);
	}

	public function testCallbackAppendsReturnToSuffix(): void
	{
		$userId = $this->db->addUser(['login' => 'jan', 'email' => 'jan@example.com', 'is_active' => 1, 'full_name' => 'Jan']);
		$this->db->addIdentity(['user_id' => $userId, 'issuer' => 'https://idp.example.com/realm', 'subject' => 'user-42']);
		$this->client->identity = new OidcIdentity('https://idp.example.com/realm', 'user-42', 'jan@example.com', true, 'Jan');

		$this->controller->start(
			$this->req('GET', '/_auth/oidc/start', ['provider' => 'test', 'return' => '?op_auth=txn-1']),
			$this->db,
		);
		$txn = array_values($this->db->transactions)[0];

		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']),
			$this->db,
		);

		$location = $response->getHeaders()['Location'];
		$this->assertStringStartsWith('http://127.0.0.1/' . self::DS_ID . '/app/?login=oidc&code=', $location);
		parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
		$this->assertSame('txn-1', $params['op_auth']);
	}

	public function testCallbackIgnoresInvalidStoredReturnTo(): void
	{
		$userId = $this->db->addUser(['login' => 'jan', 'email' => 'jan@example.com', 'is_active' => 1, 'full_name' => 'Jan']);
		$this->db->addIdentity(['user_id' => $userId, 'issuer' => 'https://idp.example.com/realm', 'subject' => 'user-42']);
		$this->client->identity = new OidcIdentity('https://idp.example.com/realm', 'user-42', 'jan@example.com', true, 'Jan');

		$txn = $this->startedTransaction();
		// Podvržený řádek (starší kód / přímý zápis) — callback musí validovat znovu.
		$this->db->transactions[$txn['id']]['return_to'] = '?redirect=x&url=https://evil';

		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']),
			$this->db,
		);

		$location = $response->getHeaders()['Location'];
		parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
		$this->assertArrayNotHasKey('redirect', $params);
		$this->assertArrayNotHasKey('url', $params);
		$this->assertArrayHasKey('code', $params);
	}

	// --- callback ---

	private function startedTransaction(): array
	{
		$this->controller->start($this->req('GET', '/_auth/oidc/start', ['provider' => 'test']), $this->db);
		return array_values($this->db->transactions)[0];
	}

	public function testCallbackSuccessCreatesSessionAndRedirectsWithHandoff(): void
	{
		$userId = $this->db->addUser(['login' => 'jan', 'email' => 'jan@example.com', 'is_active' => 1, 'full_name' => 'Jan']);
		$this->db->addIdentity(['user_id' => $userId, 'issuer' => 'https://idp.example.com/realm', 'subject' => 'user-42']);
		$this->client->identity = new OidcIdentity('https://idp.example.com/realm', 'user-42', 'jan@example.com', true, 'Jan');

		$txn = $this->startedTransaction();
		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']),
			$this->db,
		);

		$this->assertSame(302, $this->getStatus($response));
		$location = $response->getHeaders()['Location'];
		$this->assertStringStartsWith('http://127.0.0.1/' . self::DS_ID . '/app/?login=oidc&code=', $location);

		// Exchange dostal PKCE verifier z transakce.
		$this->assertSame($txn['pkce_verifier'], $this->client->exchangeCalls[0]['verifier']);

		// Session vznikla a transakce nese handoff + session token.
		$this->assertCount(1, $this->db->sessions);
		$session = array_values($this->db->sessions)[0];
		$this->assertSame($userId, $session['user_id']);
		$this->assertSame('10.0.0.1', $session['ip_address']);
		$updated = $this->db->transactions[$txn['id']];
		$this->assertNotNull($updated['handoff_code']);
		$this->assertSame($session['token'], $updated['session_token']);
	}

	public function testCallbackWithIdpErrorRedirectsDenied(): void
	{
		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['error' => 'access_denied']),
			$this->db,
		);

		$this->assertSame(302, $this->getStatus($response));
		$this->assertStringContainsString('login_error=oidc_denied', $response->getHeaders()['Location']);
	}

	public function testCallbackWithUnknownStateRedirectsInvalidState(): void
	{
		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => 'bogus', 'code' => 'x']),
			$this->db,
		);

		$this->assertStringContainsString('login_error=oidc_invalid_state', $response->getHeaders()['Location']);
	}

	public function testCallbackWithExpiredStateRedirectsInvalidState(): void
	{
		$txn = $this->startedTransaction();
		$this->db->transactions[$txn['id']]['expires'] = date('Y-m-d H:i:s', time() - 10);

		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'x']),
			$this->db,
		);

		$this->assertStringContainsString('login_error=oidc_invalid_state', $response->getHeaders()['Location']);
	}

	public function testCallbackStateReplayAfterSuccessIsRejected(): void
	{
		$userId = $this->db->addUser(['login' => 'jan', 'email' => 'jan@example.com', 'is_active' => 1, 'full_name' => 'Jan']);
		$this->db->addIdentity(['user_id' => $userId, 'issuer' => 'https://idp.example.com/realm', 'subject' => 'user-42']);
		$this->client->identity = new OidcIdentity('https://idp.example.com/realm', 'user-42', 'jan@example.com', true, 'Jan');

		$txn = $this->startedTransaction();
		$req = $this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']);

		$first = $this->controller->callback($req, $this->db);
		$this->assertStringContainsString('login=oidc', $first->getHeaders()['Location']);

		$second = $this->controller->callback($req, $this->db);
		$this->assertStringContainsString('login_error=oidc_invalid_state', $second->getHeaders()['Location']);
	}

	public function testCallbackMapperFailureRedirectsWithDomainCode(): void
	{
		$this->client->identity = new OidcIdentity('https://idp.example.com/realm', 'user-42', null, false, null);

		$txn = $this->startedTransaction();
		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']),
			$this->db,
		);

		$this->assertStringContainsString('login_error=oidc_no_account', $response->getHeaders()['Location']);
		$this->assertCount(0, $this->db->sessions);
	}

	public function testCallbackProviderFailureRedirectsProviderError(): void
	{
		$this->client->failWith = new OidcException('oidc_provider_error', 'exchange failed');

		$txn = $this->startedTransaction();
		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']),
			$this->db,
		);

		$this->assertStringContainsString('login_error=oidc_provider_error', $response->getHeaders()['Location']);
	}

	// --- github kind (D3) ---

	public function testStartWithGithubProviderUsesGithubAuthorizeUrl(): void
	{
		$response = $this->controller->start(
			$this->req('GET', '/_auth/oidc/start', ['provider' => 'github']),
			$this->db,
		);

		$this->assertSame(302, $this->getStatus($response));
		$location = $response->getHeaders()['Location'];
		$this->assertStringStartsWith('https://github.com/login/oauth/authorize?', $location);

		$txn = array_values($this->db->transactions)[0];
		parse_str((string) parse_url($location, PHP_URL_QUERY), $params);
		$this->assertSame('gh-cid', $params['client_id']);
		$this->assertSame($txn['state'], $params['state']);
		$this->assertSame('github', $txn['provider']);
		// Bez PKCE a nonce v URL — GitHub OAuth apps je nepodporují.
		$this->assertArrayNotHasKey('code_challenge', $params);
		$this->assertArrayNotHasKey('nonce', $params);
	}

	public function testGithubCallbackMapsIdentityAndIssuesHandoff(): void
	{
		$userId = $this->db->addUser(['login' => 'jan', 'email' => 'jan@example.com', 'is_active' => 1, 'full_name' => 'Jan']);
		$this->db->addIdentity(['user_id' => $userId, 'issuer' => 'https://github.com', 'subject' => '123456']);
		$this->github->identity = new OidcIdentity('https://github.com', '123456', 'jan@example.com', true, 'Jan');

		$this->controller->start($this->req('GET', '/_auth/oidc/start', ['provider' => 'github']), $this->db);
		$txn = array_values($this->db->transactions)[0];

		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'gh-code']),
			$this->db,
		);

		$this->assertSame(302, $this->getStatus($response));
		$this->assertStringStartsWith(
			'http://127.0.0.1/' . self::DS_ID . '/app/?login=oidc&code=',
			$response->getHeaders()['Location'],
		);
		$this->assertSame('gh-code', $this->github->fetchCalls[0]['code']);
		// OIDC klient se pro github vůbec nevolá.
		$this->assertSame([], $this->client->exchangeCalls);

		$session = array_values($this->db->sessions)[0];
		$this->assertSame($userId, $session['user_id']);
	}

	public function testGithubCallbackProviderFailureRedirectsProviderError(): void
	{
		$this->github->failWith = new OidcException('oidc_provider_error', 'token exchange failed');

		$this->controller->start($this->req('GET', '/_auth/oidc/start', ['provider' => 'github']), $this->db);
		$txn = array_values($this->db->transactions)[0];

		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'gh-code']),
			$this->db,
		);

		$this->assertStringContainsString('login_error=oidc_provider_error', $response->getHeaders()['Location']);
	}

	// --- exchange ---

	private function completedHandoff(): string
	{
		$userId = $this->db->addUser(['login' => 'jan', 'email' => 'jan@example.com', 'is_active' => 1, 'full_name' => 'Jan Novák']);
		$this->db->addIdentity(['user_id' => $userId, 'issuer' => 'https://idp.example.com/realm', 'subject' => 'user-42']);
		$this->client->identity = new OidcIdentity('https://idp.example.com/realm', 'user-42', 'jan@example.com', true, 'Jan Novák');

		$txn = $this->startedTransaction();
		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']),
			$this->db,
		);
		parse_str((string) parse_url($response->getHeaders()['Location'], PHP_URL_QUERY), $params);
		return (string) $params['code'];
	}

	public function testExchangeReturnsLoginEnvelopeAndDeletesTransaction(): void
	{
		$handoff = $this->completedHandoff();

		$response = $this->controller->exchange(
			$this->req('POST', '/_auth/oidc/exchange', [], ['code' => $handoff]),
			$this->db,
		);
		$payload = $response->getPayload();

		$this->assertTrue($payload['success']);
		$this->assertStringStartsWith('shpd_st_', $payload['data']['token']);
		$this->assertArrayHasKey('expires_at', $payload['data']);
		$this->assertSame('jan', $payload['data']['user']['login']);
		$this->assertSame('Jan Novák', $payload['data']['user']['full_name']);
		$this->assertCount(0, $this->db->transactions);
	}

	public function testExchangeSecondUseReturns401(): void
	{
		$handoff = $this->completedHandoff();
		$req = $this->req('POST', '/_auth/oidc/exchange', [], ['code' => $handoff]);

		$this->controller->exchange($req, $this->db);
		$second = $this->controller->exchange($req, $this->db);

		$this->assertSame(401, $this->getStatus($second));
	}

	public function testExchangeExpiredHandoffReturns401AndDeletesRow(): void
	{
		$handoff = $this->completedHandoff();
		foreach ($this->db->transactions as $id => $txn) {
			$this->db->transactions[$id]['expires'] = date('Y-m-d H:i:s', time() - 10);
		}

		$response = $this->controller->exchange(
			$this->req('POST', '/_auth/oidc/exchange', [], ['code' => $handoff]),
			$this->db,
		);

		$this->assertSame(401, $this->getStatus($response));
		$this->assertCount(0, $this->db->transactions);
	}

	public function testExchangeUnknownCodeReturns401(): void
	{
		$response = $this->controller->exchange(
			$this->req('POST', '/_auth/oidc/exchange', [], ['code' => 'bogus']),
			$this->db,
		);

		$this->assertSame(401, $this->getStatus($response));
	}

	public function testExchangeMissingCodeReturns401(): void
	{
		$response = $this->controller->exchange(
			$this->req('POST', '/_auth/oidc/exchange', [], []),
			$this->db,
		);

		$this->assertSame(401, $this->getStatus($response));
	}

	// --- připojení účtu pozvánkou (#44 D9) ---

	private function invitedUser(array $row = []): int
	{
		return $this->db->addUser($row + [
			'login' => 'novy', 'email' => 'novy@example.com', 'is_active' => 1, 'is_admin' => 0,
			'is_system' => 0, 'full_name' => 'Nový', 'password_hash' => null,
		]);
	}

	private function inviteToken(int $userId): string
	{
		return (new AuthTokenService($this->db))->issue($userId, AuthTokenService::PURPOSE_INVITE, 3600);
	}

	/** @param array<string, string> $server přepis proměnných serveru (`CONTENT_TYPE`, `HTTPS`) */
	private function linkStart(array $body, array $server = []): Response
	{
		return $this->controller->linkStart(
			$this->req('POST', '/_auth/oidc/link-start', [], $body, $server + ['CONTENT_TYPE' => 'application/json']),
			$this->db,
		);
	}

	/** Hodnota cookie vazby na prohlížeč z odpovědi `link-start`. */
	private function linkCookie(Response $start): string
	{
		$header = $start->getHeaders()['Set-Cookie'] ?? '';
		$this->assertMatchesRegularExpression('/^shpd_oidc_link=([A-Za-z0-9_-]{43});/', $header);

		return substr(explode(';', $header)[0], strlen('shpd_oidc_link='));
	}

	/**
	 * Návrat od poskytovatele pro první transakci — prohlížeč posílá cookie
	 * `$cookie` (null = žádnou).
	 */
	private function linkReturn(?string $cookie, string $code = 'authcode-1'): Response
	{
		$txn = array_values($this->db->transactions)[0];

		return $this->controller->callback(
			$this->req(
				'GET',
				'/_auth/oidc/callback',
				['state' => $txn['state'], 'code' => $code],
				[],
				$cookie === null ? [] : ['HTTP_COOKIE' => 'jina=1; shpd_oidc_link=' . $cookie],
			),
			$this->db,
		);
	}

	/** Start připojení + návrat od poskytovatele s danou identitou v témže prohlížeči. */
	private function linkCallback(string $token, OidcIdentity $identity): Response
	{
		$this->client->identity = $identity;
		$start = $this->linkStart(['token' => $token, 'provider' => 'test']);
		$this->assertSame(200, $this->getStatus($start));

		return $this->linkReturn($this->linkCookie($start));
	}

	private function tokenRow(): array
	{
		return array_values($this->db->authTokens)[0];
	}

	public function testLinkStartReturnsAuthorizeUrlAndStoresTokenId(): void
	{
		$userId = $this->invitedUser();
		$token = $this->inviteToken($userId);

		$response = $this->linkStart(['token' => $token, 'provider' => 'test']);

		$this->assertSame(200, $this->getStatus($response));
		$url = $response->getPayload()['data']['url'];
		$this->assertStringStartsWith('https://idp.example.com/realm/authorize?', $url);

		$txn = array_values($this->db->transactions)[0];
		$this->assertSame($this->tokenRow()['id'], $txn['link_token_id']);
		$this->assertSame('test', $txn['provider']);
		$this->assertNull($txn['return_to']);

		// Token se startem nespálí a jeho plaintext nikde není — ani
		// v transakci, ani v adrese na poskytovatele.
		$this->assertNull($this->tokenRow()['used_at']);
		$this->assertStringNotContainsString($token, $url);
		$this->assertStringNotContainsString($token, json_encode($txn));
	}

	public function testPlainStartCarriesNoLinkIntent(): void
	{
		$txn = $this->startedTransaction();

		$this->assertNull($txn['link_token_id']);
	}

	public function testLinkStartWithUnknownProviderReturns404(): void
	{
		$token = $this->inviteToken($this->invitedUser());

		$response = $this->linkStart(['token' => $token, 'provider' => 'nope']);

		$this->assertSame(404, $this->getStatus($response));
		$this->assertCount(0, $this->db->transactions);
	}

	public static function invalidLinkTokens(): array
	{
		return [
			'chybí'            => [null],
			'prázdný'          => [''],
			'neznámý'          => ['shpd_pt_bogus'],
			'není řetězec'     => [['x']],
		];
	}

	#[DataProvider('invalidLinkTokens')]
	public function testLinkStartWithInvalidTokenReturns400(mixed $token): void
	{
		$this->inviteToken($this->invitedUser());

		$response = $this->linkStart(['token' => $token, 'provider' => 'test']);

		$this->assertSame(400, $this->getStatus($response));
		$this->assertSame('INVALID_TOKEN', $response->getPayload()['error']['code']);
		$this->assertCount(0, $this->db->transactions);
	}

	public function testLinkStartRejectsPasswordResetToken(): void
	{
		$userId = $this->invitedUser();
		$token = (new AuthTokenService($this->db))->issue($userId, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600);

		$response = $this->linkStart(['token' => $token, 'provider' => 'test']);

		$this->assertSame(400, $this->getStatus($response));
		$this->assertSame('INVALID_TOKEN', $response->getPayload()['error']['code']);
	}

	public function testLinkStartRejectsUsedAndExpiredToken(): void
	{
		$userId = $this->invitedUser();
		$tokens = new AuthTokenService($this->db);

		$used = $this->inviteToken($userId);
		$tokens->consume($used, [AuthTokenService::PURPOSE_INVITE]);
		$this->assertSame(400, $this->getStatus($this->linkStart(['token' => $used, 'provider' => 'test'])));

		$expired = $tokens->issue($userId, AuthTokenService::PURPOSE_INVITE, -10);
		$this->assertSame(400, $this->getStatus($this->linkStart(['token' => $expired, 'provider' => 'test'])));
	}

	public static function uninvitableUsers(): array
	{
		return [
			'neaktivní' => [['is_active' => 0]],
			'systémový' => [['is_system' => 1]],
		];
	}

	#[DataProvider('uninvitableUsers')]
	public function testLinkStartRejectsInactiveOrSystemUser(array $row): void
	{
		$token = $this->inviteToken($this->invitedUser($row));

		$response = $this->linkStart(['token' => $token, 'provider' => 'test']);

		$this->assertSame(400, $this->getStatus($response));
		$this->assertSame('INVALID_TOKEN', $response->getPayload()['error']['code']);
	}

	public function testLinkStartProviderFailureReturns502AndKeepsToken(): void
	{
		$token = $this->inviteToken($this->invitedUser());
		$this->client->failAuthorize = new OidcException('oidc_provider_error', 'discovery down');

		$response = $this->linkStart(['token' => $token, 'provider' => 'test']);

		$this->assertSame(502, $this->getStatus($response));
		$this->assertSame('OIDC_PROVIDER_ERROR', $response->getPayload()['error']['code']);
		$this->assertNull($this->tokenRow()['used_at']);
	}

	public function testLinkCallbackLinksIdentityBurnsTokenAndSignsIn(): void
	{
		$userId = $this->invitedUser();
		$token = $this->inviteToken($userId);

		// E-mail u poskytovatele je jiný než v pozvánce a neověřený —
		// shoda se nevyžaduje (D3), souhlasem je token pozvánky.
		$response = $this->linkCallback(
			$token,
			new OidcIdentity('https://idp.example.com/realm', 'sub-9', 'jiny@example.org', false, 'Jiný'),
		);

		$this->assertSame(302, $this->getStatus($response));
		$this->assertStringContainsString('/app/?login=oidc&code=', $response->getHeaders()['Location']);

		$this->assertCount(1, $this->db->identities);
		$identity = array_values($this->db->identities)[0];
		$this->assertSame($userId, $identity['user_id']);
		$this->assertSame('test', $identity['provider']);
		$this->assertSame('sub-9', $identity['subject']);
		$this->assertSame('jiny@example.org', $identity['email_at_link']);
		$this->assertNotNull($identity['last_login']);

		$this->assertCount(1, $this->db->identityEvents);
		$event = array_values($this->db->identityEvents)[0];
		$this->assertSame('linked', $event['event']);
		$this->assertSame('invite', $event['via']);
		$this->assertSame($userId, $event['actor_user_id']);

		$this->assertNotNull($this->tokenRow()['used_at']);
		$this->assertCount(1, $this->db->sessions);
		$this->assertSame($userId, array_values($this->db->sessions)[0]['user_id']);
	}

	public function testLinkCallbackDoesNotUseIdentityMapping(): void
	{
		// Jiný uživatel má stejný e-mail a provider povoluje auto-link —
		// běžné přihlášení by identitu připojilo jemu. Pozvánka rozhoduje.
		$other = $this->db->addUser(['login' => 'jan', 'email' => 'jan@example.com', 'is_active' => 1, 'is_system' => 0]);
		$userId = $this->invitedUser();

		$this->linkCallback(
			$this->inviteToken($userId),
			new OidcIdentity('https://idp.example.com/realm', 'sub-9', 'jan@example.com', true, 'Jan'),
		);

		$identity = array_values($this->db->identities)[0];
		$this->assertSame($userId, $identity['user_id']);
		$this->assertNotSame($other, $identity['user_id']);
	}

	public function testLinkCallbackAlreadyLinkedToSameUserSucceeds(): void
	{
		$userId = $this->invitedUser();
		$this->db->addIdentity(['user_id' => $userId, 'issuer' => 'https://idp.example.com/realm', 'subject' => 'sub-9']);

		$response = $this->linkCallback(
			$this->inviteToken($userId),
			new OidcIdentity('https://idp.example.com/realm', 'sub-9', 'novy@example.com', true, 'Nový'),
		);

		$this->assertStringContainsString('/app/?login=oidc&code=', $response->getHeaders()['Location']);
		$this->assertCount(1, $this->db->identities);
		$this->assertCount(0, $this->db->identityEvents);
		$this->assertNotNull($this->tokenRow()['used_at']);
	}

	public function testLinkCallbackIdentityOfAnotherUserKeepsTokenValid(): void
	{
		$other = $this->db->addUser(['login' => 'jan', 'email' => 'jan@example.com', 'is_active' => 1, 'is_system' => 0]);
		$this->db->addIdentity(['user_id' => $other, 'issuer' => 'https://idp.example.com/realm', 'subject' => 'sub-9']);
		$userId = $this->invitedUser();
		$token = $this->inviteToken($userId);

		$response = $this->linkCallback(
			$token,
			new OidcIdentity('https://idp.example.com/realm', 'sub-9', 'jan@example.com', true, 'Jan'),
		);

		$this->assertStringContainsString('login_error=oidc_identity_taken', $response->getHeaders()['Location']);
		$this->assertCount(0, $this->db->sessions);
		$this->assertCount(0, $this->db->identityEvents);
		$this->assertSame($other, array_values($this->db->identities)[0]['user_id']);

		// Token zůstal nespálený — pozvánku jde použít znovu a jinak.
		$this->assertNull($this->tokenRow()['used_at']);
		$this->assertSame(
			$userId,
			(new AuthTokenService($this->db))->validate($token, [AuthTokenService::PURPOSE_INVITE]),
		);
	}

	public function testLinkCallbackWithTokenUsedMeanwhileRedirectsInviteInvalid(): void
	{
		$userId = $this->invitedUser();
		$token = $this->inviteToken($userId);
		$this->client->identity = new OidcIdentity('https://idp.example.com/realm', 'sub-9', null, false, null);
		$cookie = $this->linkCookie($this->linkStart(['token' => $token, 'provider' => 'test']));

		// Mezi startem a návratem si člověk v jiném okně nastavil heslo.
		(new AuthTokenService($this->db))->consume($token, [AuthTokenService::PURPOSE_INVITE]);

		$response = $this->linkReturn($cookie);

		$this->assertStringContainsString('login_error=oidc_invite_invalid', $response->getHeaders()['Location']);
		$this->assertCount(0, $this->db->identities);
		$this->assertCount(0, $this->db->sessions);
	}

	public function testLinkCallbackWithUserDeactivatedMeanwhileKeepsEverythingUntouched(): void
	{
		$userId = $this->invitedUser();
		$token = $this->inviteToken($userId);
		$this->client->identity = new OidcIdentity('https://idp.example.com/realm', 'sub-9', null, false, null);
		$cookie = $this->linkCookie($this->linkStart(['token' => $token, 'provider' => 'test']));

		$this->db->users[$userId]['is_active'] = 0;

		$response = $this->linkReturn($cookie);

		$this->assertStringContainsString('login_error=oidc_invite_invalid', $response->getHeaders()['Location']);
		$this->assertCount(0, $this->db->identities);
		$this->assertCount(0, $this->db->sessions);
		$this->assertNull($this->tokenRow()['used_at']);
	}

	public function testLinkCallbackProviderFailureKeepsTokenValid(): void
	{
		$userId = $this->invitedUser();
		$token = $this->inviteToken($userId);
		$cookie = $this->linkCookie($this->linkStart(['token' => $token, 'provider' => 'test']));
		$this->client->failWith = new OidcException('oidc_provider_error', 'exchange failed');

		$response = $this->linkReturn($cookie);

		$this->assertStringContainsString('login_error=oidc_provider_error', $response->getHeaders()['Location']);
		$this->assertNull($this->tokenRow()['used_at']);
		$this->assertCount(0, $this->db->identities);
	}

	public function testLinkCallbackWithGithubProvider(): void
	{
		$userId = $this->invitedUser();
		$token = $this->inviteToken($userId);
		$this->github->identity = new OidcIdentity('https://github.com', '4242', 'gh@example.org', true, 'GH');

		$start = $this->linkStart(['token' => $token, 'provider' => 'github']);
		$this->assertStringStartsWith('https://github.com/login/oauth/authorize?', $start->getPayload()['data']['url']);

		$response = $this->linkReturn($this->linkCookie($start), 'gh-code');

		$this->assertStringContainsString('/app/?login=oidc&code=', $response->getHeaders()['Location']);
		$identity = array_values($this->db->identities)[0];
		$this->assertSame($userId, $identity['user_id']);
		$this->assertSame('github', $identity['provider']);
		$this->assertNotNull($this->tokenRow()['used_at']);
	}

	// --- vazba připojení na prohlížeč (#44 D15) ---

	private const CALLBACK_PATH = '/' . self::DS_ID . '/api/v1/_auth/oidc/callback';

	public function testLinkStartSetsBindingCookieAndStoresOnlyItsFingerprint(): void
	{
		$token = $this->inviteToken($this->invitedUser());

		$start = $this->linkStart(['token' => $token, 'provider' => 'test']);

		$value = $this->linkCookie($start);
		$this->assertSame(
			'shpd_oidc_link=' . $value . '; Path=' . self::CALLBACK_PATH . '; Max-Age=600; HttpOnly; SameSite=Lax',
			$start->getHeaders()['Set-Cookie'],
			'přes http bez Secure',
		);

		$txn = array_values($this->db->transactions)[0];
		$this->assertSame(hash('sha256', $value), $txn['browser_binding']);
		$this->assertStringNotContainsString($value, json_encode($txn), 'transakce nese otisk, ne hodnotu');
		$this->assertStringNotContainsString($value, $start->getPayload()['data']['url']);
	}

	public function testLinkStartCookieIsSecureOverHttpsAndFollowsAddressing(): void
	{
		$controller = new OidcController(
			new DataSourceConfig($this->dsDir),
			pathAddressed: false,
			client: $this->client,
			github: $this->github,
		);
		$token = $this->inviteToken($this->invitedUser());

		$start = $controller->linkStart(
			$this->req('POST', '/_auth/oidc/link-start', [], ['token' => $token, 'provider' => 'test'], [
				'CONTENT_TYPE' => 'application/json; charset=utf-8', 'HTTPS' => 'on', 'HTTP_HOST' => 'firma.example.com',
			]),
			$this->db,
		);

		$this->assertStringEndsWith(
			'; Path=/api/v1/_auth/oidc/callback; Max-Age=600; HttpOnly; SameSite=Lax; Secure',
			$start->getHeaders()['Set-Cookie'],
		);
	}

	public static function nonJsonContentTypes(): array
	{
		return [
			'bez hlavičky'        => [[]],
			'formulář text/plain' => [['CONTENT_TYPE' => 'text/plain']],
			'formulář urlencoded' => [['CONTENT_TYPE' => 'application/x-www-form-urlencoded']],
		];
	}

	/** @param array<string, string> $server */
	#[DataProvider('nonJsonContentTypes')]
	public function testLinkStartAcceptsOnlyJsonBody(array $server): void
	{
		$token = $this->inviteToken($this->invitedUser());

		// Tělo je platný JSON — tak ho umí poslat i formulář z cizí stránky.
		$response = $this->controller->linkStart(
			$this->req('POST', '/_auth/oidc/link-start', [], ['token' => $token, 'provider' => 'test'], $server),
			$this->db,
		);

		$this->assertSame(415, $this->getStatus($response));
		$this->assertSame('UNSUPPORTED_MEDIA_TYPE', $response->getPayload()['error']['code']);
		$this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
		$this->assertCount(0, $this->db->transactions);
	}

	public static function foreignBrowsers(): array
	{
		return [
			'bez cookie'            => [null, false],
			'jiná cookie'           => [str_repeat('A', 43), false],
			'prázdná cookie'        => ['', false],
			'transakce bez otisku'  => [null, true],
		];
	}

	#[DataProvider('foreignBrowsers')]
	public function testLinkCallbackFromAnotherBrowserIsRefusedAndKeepsTheInvitation(?string $cookie, bool $dropBinding): void
	{
		$userId = $this->invitedUser();
		$token = $this->inviteToken($userId);
		$this->client->identity = new OidcIdentity('https://idp.example.com/realm', 'sub-9', 'obet@example.org', true, 'Oběť');
		$own = $this->linkCookie($this->linkStart(['token' => $token, 'provider' => 'test']));
		if ($dropBinding) {
			// Transakce založená kódem před D15 — i s vlastní cookie neprojde.
			$this->db->transactions[array_key_first($this->db->transactions)]['browser_binding'] = null;
			$cookie = $own;
		}

		$response = $this->linkReturn($cookie);

		$this->assertSame(302, $this->getStatus($response));
		$this->assertStringContainsString('login_error=oidc_link_browser_mismatch', $response->getHeaders()['Location']);
		$this->assertSame([], $this->client->exchangeCalls, 'poskytovatel se nevolá');
		$this->assertCount(0, $this->db->identities);
		$this->assertCount(0, $this->db->identityEvents);
		$this->assertCount(0, $this->db->sessions);
		$this->assertNull($this->tokenRow()['used_at']);
		$this->assertSame(
			'shpd_oidc_link=; Path=' . self::CALLBACK_PATH . '; Max-Age=0; HttpOnly; SameSite=Lax',
			$response->getHeaders()['Set-Cookie'],
		);

		// Pozvánka platí dál — v původním prohlížeči jde připojení dokončit.
		$this->assertSame($userId, (new AuthTokenService($this->db))->validate($token, [AuthTokenService::PURPOSE_INVITE]));
		if (!$dropBinding) {
			$retry = $this->linkReturn($own);
			$this->assertStringContainsString('/app/?login=oidc&code=', $retry->getHeaders()['Location']);
			$this->assertSame($userId, array_values($this->db->identities)[0]['user_id']);
		}
	}

	public function testLinkCallbackClearsTheCookieOnSuccessAndOnError(): void
	{
		$clear = 'shpd_oidc_link=; Path=' . self::CALLBACK_PATH . '; Max-Age=0; HttpOnly; SameSite=Lax';

		$success = $this->linkCallback(
			$this->inviteToken($this->invitedUser()),
			new OidcIdentity('https://idp.example.com/realm', 'sub-9', null, false, null),
		);
		$this->assertStringContainsString('login=oidc', $success->getHeaders()['Location']);
		$this->assertSame($clear, $success->getHeaders()['Set-Cookie']);

		// Druhá pozvánka, účet už patří prvnímu uživateli.
		$this->db->transactions = [];
		$other = $this->db->addUser(['login' => 'dalsi', 'email' => 'dalsi@example.com', 'is_active' => 1, 'is_system' => 0]);
		$error = $this->linkCallback(
			$this->inviteToken($other),
			new OidcIdentity('https://idp.example.com/realm', 'sub-9', null, false, null),
		);
		$this->assertStringContainsString('login_error=oidc_identity_taken', $error->getHeaders()['Location']);
		$this->assertSame($clear, $error->getHeaders()['Set-Cookie']);
	}

	public function testPlainSignInNeitherSetsNorReadsTheCookie(): void
	{
		$start = $this->controller->start($this->req('GET', '/_auth/oidc/start', ['provider' => 'test']), $this->db);
		$this->assertArrayNotHasKey('Set-Cookie', $start->getHeaders());

		$txn = array_values($this->db->transactions)[0];
		$this->assertNull($txn['browser_binding']);

		// Cookie rozběhnutého připojení v témže prohlížeči přihlášení nevadí
		// a callback přihlášení ji nemaže.
		$this->db->addUser(['login' => 'jan', 'email' => 'jan@example.com', 'is_active' => 1, 'is_system' => 0, 'full_name' => 'Jan']);
		$this->client->identity = new OidcIdentity('https://idp.example.com/realm', 'sub-1', 'jan@example.com', true, 'Jan');
		$response = $this->linkReturn('cizi-hodnota');

		$this->assertStringContainsString('/app/?login=oidc&code=', $response->getHeaders()['Location']);
		$this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
	}
}
