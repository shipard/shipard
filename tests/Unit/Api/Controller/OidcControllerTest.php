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

	// --- přihlášení v nativní aplikaci (#177 U80–U82) ---

	/** Vektor z RFC 7636, příloha B. */
	private const NATIVE_VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
	private const NATIVE_CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

	/** @param array<string, mixed> $query další parametry startu */
	private function nativeTransaction(string $provider = 'test', array $query = []): array
	{
		$this->controller->start(
			$this->req('GET', '/_auth/oidc/start', ['provider' => $provider, 'native' => self::NATIVE_CHALLENGE] + $query),
			$this->db,
		);

		return array_values($this->db->transactions)[0];
	}

	private function knownUser(string $issuer = 'https://idp.example.com/realm', string $subject = 'user-42'): int
	{
		$userId = $this->db->addUser(['login' => 'jan', 'email' => 'jan@example.com', 'is_active' => 1, 'full_name' => 'Jan Novák']);
		$this->db->addIdentity(['user_id' => $userId, 'issuer' => $issuer, 'subject' => $subject]);
		$identity = new OidcIdentity($issuer, $subject, 'jan@example.com', true, 'Jan Novák');
		$this->client->identity = $identity;
		$this->github->identity = $identity;

		return $userId;
	}

	/** Dokončené přihlášení v aplikaci → handoff kód z návratové adresy. */
	private function nativeHandoff(string $provider = 'test'): string
	{
		$txn = $this->nativeTransaction($provider);
		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']),
			$this->db,
		);
		parse_str((string) parse_url($response->getHeaders()['Location'], PHP_URL_QUERY), $params);

		return (string) $params['code'];
	}

	/** @param array<string, mixed> $body */
	private function exchange(array $body): Response
	{
		return $this->controller->exchange($this->req('POST', '/_auth/oidc/exchange', [], $body), $this->db);
	}

	public function testStartStoresTheNativeChallenge(): void
	{
		$txn = $this->nativeTransaction();

		$this->assertSame(self::NATIVE_CHALLENGE, $txn['native_challenge']);
	}

	public function testNativeStartKeepsTheProviderRedirectUri(): void
	{
		$plain = $this->controller->start($this->req('GET', '/_auth/oidc/start', ['provider' => 'test']), $this->db);
		$native = $this->controller->start(
			$this->req('GET', '/_auth/oidc/start', ['provider' => 'test', 'native' => self::NATIVE_CHALLENGE]),
			$this->db,
		);

		parse_str((string) parse_url($plain->getHeaders()['Location'], PHP_URL_QUERY), $plainParams);
		parse_str((string) parse_url($native->getHeaders()['Location'], PHP_URL_QUERY), $nativeParams);
		$this->assertSame($plainParams['redirect_uri'], $nativeParams['redirect_uri']);
		// Výzva aplikace není PKCE výzva pro poskytovatele.
		$this->assertNotSame(self::NATIVE_CHALLENGE, $nativeParams['code_challenge']);
	}

	public static function invalidNativeChallenges(): array
	{
		return [
			'prázdná'            => [''],
			'krátká'             => [substr(self::NATIVE_CHALLENGE, 1)],
			'dlouhá'             => [self::NATIVE_CHALLENGE . 'A'],
			'se zarovnáním'      => [substr(self::NATIVE_CHALLENGE, 0, 42) . '='],
			'běžné base64'       => [substr(self::NATIVE_CHALLENGE, 0, 42) . '+'],
			'konec řádku'        => [substr(self::NATIVE_CHALLENGE, 0, 42) . "\n"],
			'pole místo textu'   => [[self::NATIVE_CHALLENGE]],
		];
	}

	#[DataProvider('invalidNativeChallenges')]
	public function testStartIgnoresInvalidNativeChallenge(mixed $native): void
	{
		$response = $this->controller->start(
			$this->req('GET', '/_auth/oidc/start', ['provider' => 'test', 'native' => $native]),
			$this->db,
		);

		// Start projde jako běžné přihlášení v prohlížeči.
		$this->assertSame(302, $this->getStatus($response));
		$this->assertNull(array_values($this->db->transactions)[0]['native_challenge']);
	}

	public function testPlainStartCarriesNoNativeChallenge(): void
	{
		$this->assertNull($this->startedTransaction()['native_challenge']);
	}

	public function testNativeStartFailureReturnsToTheAppScheme(): void
	{
		$this->client->failAuthorize = new OidcException('oidc_provider_error', 'discovery failed');

		$native = $this->controller->start(
			$this->req('GET', '/_auth/oidc/start', ['provider' => 'test', 'native' => self::NATIVE_CHALLENGE]),
			$this->db,
		);
		$plain = $this->controller->start($this->req('GET', '/_auth/oidc/start', ['provider' => 'test']), $this->db);

		$this->assertSame('shipard://auth?login_error=oidc_provider_error', $native->getHeaders()['Location']);
		$this->assertSame(
			'http://127.0.0.1/' . self::DS_ID . '/app/?login_error=oidc_provider_error',
			$plain->getHeaders()['Location'],
		);
	}

	public function testNativeCallbackReturnsToTheAppSchemeWithReturnTo(): void
	{
		$userId = $this->knownUser();
		$txn = $this->nativeTransaction(query: ['return' => '?op_auth=txn-1']);

		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']),
			$this->db,
		);

		$updated = $this->db->transactions[$txn['id']];
		$this->assertSame(302, $this->getStatus($response));
		$this->assertSame(
			'shipard://auth?login=oidc&code=' . $updated['handoff_code'] . '&op_auth=txn-1',
			$response->getHeaders()['Location'],
		);
		$this->assertSame($userId, array_values($this->db->sessions)[0]['user_id']);
	}

	public function testNativeCallbackWithoutReturnToCarriesOnlyTheCode(): void
	{
		$this->knownUser();
		$handoff = $this->nativeHandoff();

		$this->assertSame($handoff, array_values($this->db->transactions)[0]['handoff_code']);
	}

	public function testNativeCallbackDropsInvalidStoredReturnTo(): void
	{
		$this->knownUser();
		$txn = $this->nativeTransaction();
		$this->db->transactions[$txn['id']]['return_to'] = '?redirect=x&url=https://evil';

		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']),
			$this->db,
		);

		$this->assertSame(
			'shipard://auth?login=oidc&code=' . $this->db->transactions[$txn['id']]['handoff_code'],
			$response->getHeaders()['Location'],
		);
	}

	public function testNativeCallbackErrorsReturnToTheAppScheme(): void
	{
		// Odmítnutí u poskytovatele.
		$txn = $this->nativeTransaction();
		$denied = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'error' => 'access_denied']),
			$this->db,
		);
		$this->assertSame('shipard://auth?login_error=oidc_denied', $denied->getHeaders()['Location']);

		// Účet, který ve zdroji dat nikdo nemá.
		$this->client->identity = new OidcIdentity('https://idp.example.com/realm', 'user-42', null, false, null);
		$noAccount = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']),
			$this->db,
		);
		$this->assertSame('shipard://auth?login_error=oidc_no_account', $noAccount->getHeaders()['Location']);

		// Selhání poskytovatele.
		$this->client->failWith = new OidcException('oidc_provider_error', 'exchange failed');
		$failed = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']),
			$this->db,
		);
		$this->assertSame('shipard://auth?login_error=oidc_provider_error', $failed->getHeaders()['Location']);

		// Propadlá transakce.
		$this->db->transactions[$txn['id']]['expires'] = date('Y-m-d H:i:s', time() - 10);
		$expired = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']),
			$this->db,
		);
		$this->assertSame('shipard://auth?login_error=oidc_invalid_state', $expired->getHeaders()['Location']);

		$this->assertCount(0, $this->db->sessions);
	}

	public function testNativeCallbackReplayReturnsToTheAppScheme(): void
	{
		$this->knownUser();
		$txn = $this->nativeTransaction();
		$req = $this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'authcode-1']);

		$this->controller->callback($req, $this->db);
		$second = $this->controller->callback($req, $this->db);

		$this->assertSame('shipard://auth?login_error=oidc_invalid_state', $second->getHeaders()['Location']);
	}

	public function testUnknownStateStaysOnTheWebAppEvenWithNativeTransactionsAround(): void
	{
		$this->nativeTransaction();

		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => 'bogus', 'code' => 'x']),
			$this->db,
		);

		$this->assertSame(
			'http://127.0.0.1/' . self::DS_ID . '/app/?login_error=oidc_invalid_state',
			$response->getHeaders()['Location'],
		);
	}

	public function testNativeExchangeWithTheVerifierReturnsLoginEnvelope(): void
	{
		$this->knownUser();
		$handoff = $this->nativeHandoff();

		$response = $this->exchange(['code' => $handoff, 'verifier' => self::NATIVE_VERIFIER]);
		$payload = $response->getPayload();

		$this->assertTrue($payload['success']);
		$this->assertStringStartsWith('shpd_st_', $payload['data']['token']);
		$this->assertSame('jan', $payload['data']['user']['login']);
		$this->assertCount(0, $this->db->transactions);
	}

	public static function wrongVerifiers(): array
	{
		return [
			'chybí'                => [[]],
			'prázdný'              => [['verifier' => '']],
			'jiný'                 => [['verifier' => str_repeat('a', 43)]],
			'výzva místo verifieru' => [['verifier' => self::NATIVE_CHALLENGE]],
			'verifier s koncem řádku' => [['verifier' => self::NATIVE_VERIFIER . "\n"]],
			'pole'                 => [['verifier' => [self::NATIVE_VERIFIER]]],
			'číslo'                => [['verifier' => 42]],
		];
	}

	/** @param array<string, mixed> $extra */
	#[DataProvider('wrongVerifiers')]
	public function testNativeExchangeWithoutMatchingVerifierIsAnInvalidCode(array $extra): void
	{
		$this->knownUser();
		$handoff = $this->nativeHandoff();

		$response = $this->exchange(['code' => $handoff] + $extra);

		$this->assertSame(401, $this->getStatus($response));
		// Stejná odpověď jako u neznámého kódu — nic neprozrazuje.
		$this->assertSame(
			$this->exchange(['code' => 'bogus'])->getPayload(),
			$response->getPayload(),
		);
		$this->assertCount(0, $this->db->transactions);
	}

	public function testNativeExchangeHasNoSecondAttempt(): void
	{
		$this->knownUser();
		$handoff = $this->nativeHandoff();

		$this->exchange(['code' => $handoff]);
		$second = $this->exchange(['code' => $handoff, 'verifier' => self::NATIVE_VERIFIER]);

		$this->assertSame(401, $this->getStatus($second));
	}

	public function testPlainExchangeIgnoresAnExtraVerifier(): void
	{
		$handoff = $this->completedHandoff();

		$response = $this->exchange(['code' => $handoff, 'verifier' => 'whatever']);

		$this->assertTrue($response->getPayload()['success']);
		$this->assertSame('jan', $response->getPayload()['data']['user']['login']);
	}

	public function testNativeSignInWithGithubProvider(): void
	{
		$userId = $this->knownUser('https://github.com', '123456');
		$txn = $this->nativeTransaction('github');

		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $txn['state'], 'code' => 'gh-code']),
			$this->db,
		);
		$location = $response->getHeaders()['Location'];
		$this->assertStringStartsWith('shipard://auth?login=oidc&code=', $location);
		parse_str((string) parse_url($location, PHP_URL_QUERY), $params);

		$this->assertSame(401, $this->getStatus($this->exchange(['code' => $params['code']])));

		// Nové přihlášení — kód z prvního pokusu propadl.
		$this->db->transactions = [];
		$handoff = $this->nativeHandoff('github');
		$payload = $this->exchange(['code' => $handoff, 'verifier' => self::NATIVE_VERIFIER])->getPayload();
		$this->assertTrue($payload['success']);
		$this->assertSame($userId, $payload['data']['user']['id']);

		$this->github->failWith = new OidcException('oidc_provider_error', 'token exchange failed');
		$this->db->transactions = [];
		$failedTxn = $this->nativeTransaction('github');
		$failed = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['state' => $failedTxn['state'], 'code' => 'gh-code']),
			$this->db,
		);
		$this->assertSame('shipard://auth?login_error=oidc_provider_error', $failed->getHeaders()['Location']);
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
		return (new AuthTokenService($this->db))->issue($userId, AuthTokenService::PURPOSE_INVITE, 3600)->plaintext;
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

	/**
	 * Volání endpointu potvrzení (`linkPending` / `linkConfirm` / `linkCancel`)
	 * s kódem první transakce; `$cookie` null = prohlížeč bez cookie.
	 *
	 * @param array<string, string> $server
	 */
	private function linkStep(string $action, ?string $cookie, mixed $code = '', array $server = ['CONTENT_TYPE' => 'application/json']): Response
	{
		if ($code === '') {
			$code = (array_values($this->db->transactions)[0] ?? [])['confirm_code'] ?? null;
		}

		return $this->controller->{$action}(
			$this->req(
				'POST',
				'/_auth/oidc/callback/' . strtolower(substr($action, 4)),
				[],
				['code' => $code],
				$server + ($cookie === null ? [] : ['HTTP_COOKIE' => 'shpd_oidc_link=' . $cookie]),
			),
			$this->db,
		);
	}

	/**
	 * Připojení dotažené až na obrazovku potvrzení.
	 *
	 * @return array{cookie: string, code: string}
	 */
	private function pendingLink(string $token, OidcIdentity $identity): array
	{
		$response = $this->linkCallback($token, $identity);
		$this->assertStringContainsString('/app/?link_confirm=', $response->getHeaders()['Location']);

		return [
			'cookie' => $this->linkCookie($response),
			'code'   => array_values($this->db->transactions)[0]['confirm_code'],
		];
	}

	private function identityOf(string $subject = 'sub-9', ?string $email = null, ?string $name = null): OidcIdentity
	{
		return new OidcIdentity('https://idp.example.com/realm', $subject, $email, false, $name);
	}

	private function assertErrorCode(int $status, string $code, Response $response): void
	{
		$this->assertSame($status, $this->getStatus($response));
		$this->assertSame($code, $response->getPayload()['error']['code']);
	}

	/** Nic se nepřipojilo: žádná identita, událost ani relace a pozvánka platí dál. */
	private function assertNothingLinked(int $identities = 0): void
	{
		$this->assertCount($identities, $this->db->identities);
		$this->assertCount(0, $this->db->identityEvents);
		$this->assertCount(0, $this->db->sessions);
		$this->assertNull($this->tokenRow()['used_at']);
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
		$token = (new AuthTokenService($this->db))->issue($userId, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600)->plaintext;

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

		$expired = $tokens->issue($userId, AuthTokenService::PURPOSE_INVITE, -10)->plaintext;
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

	public function testLinkCallbackOnlyStoresThePendingAccount(): void
	{
		$token = $this->inviteToken($this->invitedUser());

		$response = $this->linkCallback($token, $this->identityOf('sub-9', 'jiny@example.org', 'Jiný Člověk'));

		// D17: účet přihlášený v prohlížeči nemusí být účet pozvaného —
		// bez potvrzení se nic nepřipojí.
		$this->assertSame(302, $this->getStatus($response));
		$this->assertNothingLinked();

		$txn = array_values($this->db->transactions)[0];
		$this->assertSame([
			'issuer' => 'https://idp.example.com/realm', 'subject' => 'sub-9',
			'email' => 'jiny@example.org', 'emailVerified' => false, 'name' => 'Jiný Člověk',
		], json_decode($txn['pending_identity'], true), 'jen ověřená identita, žádné tokeny poskytovatele');
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $txn['confirm_code']);
		$this->assertStringEndsWith('/app/?link_confirm=' . $txn['confirm_code'], $response->getHeaders()['Location']);
		$this->assertNull($txn['handoff_code']);
		$this->assertNull($txn['session_token']);
		$this->assertEqualsWithDelta(time() + 600, strtotime($txn['expires']), 5, 'lhůta běží od callbacku');
	}

	public function testRepeatedLinkCallbackOfPendingLinkIsRefused(): void
	{
		$pending = $this->pendingLink($this->inviteToken($this->invitedUser()), $this->identityOf());

		$replay = $this->linkReturn($pending['cookie']);

		$this->assertStringContainsString('invite_error=oidc_invalid_state', $replay->getHeaders()['Location']);
		$this->assertCount(1, $this->client->exchangeCalls);
		$this->assertSame($pending['code'], array_values($this->db->transactions)[0]['confirm_code']);
	}

	public function testDeniedLinkCallbackGoesToTheInvitationScreen(): void
	{
		$cookie = $this->linkCookie($this->linkStart([
			'token' => $this->inviteToken($this->invitedUser()), 'provider' => 'test',
		]));
		$state = array_values($this->db->transactions)[0]['state'];

		$response = $this->controller->callback(
			$this->req('GET', '/_auth/oidc/callback', ['error' => 'access_denied', 'state' => $state], [], [
				'HTTP_COOKIE' => 'shpd_oidc_link=' . $cookie,
			]),
			$this->db,
		);

		$this->assertStringEndsWith('/app/?invite_error=oidc_denied', $response->getHeaders()['Location']);
		$this->assertStringStartsWith('shpd_oidc_link=;', $response->getHeaders()['Set-Cookie']);
		$this->assertNothingLinked();
	}

	public function testConfirmLinksIdentityBurnsTokenAndSignsIn(): void
	{
		$userId = $this->invitedUser();
		// E-mail u poskytovatele je jiný než v pozvánce a neověřený —
		// shoda se nevyžaduje (D2), souhlasem je potvrzení s tokenem.
		$pending = $this->pendingLink($this->inviteToken($userId), $this->identityOf('sub-9', 'jiny@example.org', 'Jiný'));

		$response = $this->linkStep('linkConfirm', $pending['cookie']);

		$this->assertSame(200, $this->getStatus($response));
		$data = $response->getPayload()['data'];
		$this->assertSame(
			['id' => $userId, 'login' => 'novy', 'full_name' => 'Nový', 'is_admin' => false, 'has_password' => false],
			$data['user'],
		);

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
		// Přijetí účtem poskytovatele se zapíše na token pozvánky (#220 D10).
		$this->assertSame('identity', $this->tokenRow()['used_via']);
		$this->assertCount(1, $this->db->sessions);
		$session = array_values($this->db->sessions)[0];
		$this->assertSame($userId, $session['user_id']);
		$this->assertSame($session['token'], $data['token']);

		// Kód je spálený i s transakcí.
		$this->assertCount(0, $this->db->transactions);
		$this->assertErrorCode(400, 'oidc_invalid_state', $this->linkStep('linkConfirm', $pending['cookie'], $pending['code']));
		$this->assertCount(1, $this->db->sessions);
	}

	public function testConfirmDoesNotUseIdentityMapping(): void
	{
		// Jiný uživatel má stejný e-mail a provider povoluje auto-link —
		// běžné přihlášení by identitu připojilo jemu. Pozvánka rozhoduje.
		$this->db->addUser(['login' => 'jan', 'email' => 'jan@example.com', 'is_active' => 1, 'is_system' => 0]);
		$userId = $this->invitedUser();
		$pending = $this->pendingLink(
			$this->inviteToken($userId),
			new OidcIdentity('https://idp.example.com/realm', 'sub-9', 'jan@example.com', true, 'Jan'),
		);

		$this->linkStep('linkConfirm', $pending['cookie']);

		$this->assertSame($userId, array_values($this->db->identities)[0]['user_id']);
	}

	public function testConfirmOfAccountAlreadyLinkedToTheSameUserSucceeds(): void
	{
		$userId = $this->invitedUser();
		$this->db->addIdentity(['user_id' => $userId, 'issuer' => 'https://idp.example.com/realm', 'subject' => 'sub-9']);
		$pending = $this->pendingLink($this->inviteToken($userId), $this->identityOf());

		$response = $this->linkStep('linkConfirm', $pending['cookie']);

		$this->assertSame(200, $this->getStatus($response));
		$this->assertCount(1, $this->db->identities);
		$this->assertCount(0, $this->db->identityEvents);
		$this->assertNotNull($this->tokenRow()['used_at']);
	}

	/** @return array<string, array{?string, bool}> */
	public static function accountEmails(): array
	{
		return [
			'shodný'                => ['novy@example.com', false],
			'jiná velikost a mezery' => [' Novy@Example.COM ', false],
			'jiný'                  => ['jiny@example.org', true],
			'chybí'                 => [null, true],
			'prázdný'               => ['', true],
		];
	}

	#[DataProvider('accountEmails')]
	public function testPendingTellsWhatWillBeLinkedAndComparesTheEmails(?string $email, bool $mismatch): void
	{
		$pending = $this->pendingLink($this->inviteToken($this->invitedUser()), $this->identityOf('sub-9', $email, 'Jméno U Poskytovatele'));

		$response = $this->linkStep('linkPending', $pending['cookie']);

		$this->assertSame(200, $this->getStatus($response));
		$this->assertSame([
			'account'       => [
				'provider' => $this->providerLabel(),
				'name'     => 'Jméno U Poskytovatele',
				'email'    => trim((string) $email) !== '' ? trim((string) $email) : null,
			],
			'user'          => ['fullName' => 'Nový', 'login' => 'novy', 'email' => 'novy@example.com'],
			'dataSource'    => ['name' => (new DataSourceConfig($this->dsDir))->getName()],
			'emailMismatch' => $mismatch,
		], $response->getPayload()['data']);
		$this->assertNothingLinked();
		$this->assertArrayNotHasKey('Set-Cookie', $response->getHeaders());
	}

	private function providerLabel(): string
	{
		return (string) (new DataSourceConfig($this->dsDir))->getAuthPolicy()->getProvider('test')?->label;
	}

	public function testCancelDropsThePendingLinkAndKeepsTheInvitation(): void
	{
		$userId = $this->invitedUser();
		$token = $this->inviteToken($userId);
		$pending = $this->pendingLink($token, $this->identityOf());

		$response = $this->linkStep('linkCancel', $pending['cookie']);

		$this->assertSame(200, $this->getStatus($response));
		$this->assertCount(0, $this->db->transactions);
		$this->assertNothingLinked();
		$this->assertErrorCode(400, 'oidc_invalid_state', $this->linkStep('linkConfirm', $pending['cookie'], $pending['code']));

		// Tutéž pozvánku jde použít znovu.
		$again = $this->pendingLink($token, $this->identityOf('sub-10'));
		$this->assertSame(200, $this->getStatus($this->linkStep('linkConfirm', $again['cookie'])));
		$this->assertSame('sub-10', array_values($this->db->identities)[0]['subject']);
	}

	/** @return array<string, array{string}> */
	public static function confirmationSteps(): array
	{
		return ['pending' => ['linkPending'], 'confirm' => ['linkConfirm'], 'cancel' => ['linkCancel']];
	}

	#[DataProvider('confirmationSteps')]
	public function testConfirmationBelongsToTheBrowserThatStartedTheLink(string $action): void
	{
		$pending = $this->pendingLink($this->inviteToken($this->invitedUser()), $this->identityOf());

		foreach ([null, '', str_repeat('A', 43)] as $cookie) {
			$this->assertErrorCode(403, 'oidc_link_browser_mismatch', $this->linkStep($action, $cookie));
		}
		$this->assertNothingLinked();

		// V původním prohlížeči jde potvrdit dál.
		$this->assertSame(200, $this->getStatus($this->linkStep('linkConfirm', $pending['cookie'])));
	}

	#[DataProvider('confirmationSteps')]
	public function testConfirmationRefusesUnknownCodeExpiredLinkAndForeignForm(string $action): void
	{
		$pending = $this->pendingLink($this->inviteToken($this->invitedUser()), $this->identityOf());

		foreach ([null, ['x'], 'bogus'] as $code) {
			$this->assertErrorCode(400, 'oidc_invalid_state', $this->linkStep($action, $pending['cookie'], $code));
		}
		$this->assertErrorCode(415, 'UNSUPPORTED_MEDIA_TYPE', $this->linkStep($action, $pending['cookie'], '', ['CONTENT_TYPE' => 'text/plain']));

		$this->db->transactions[array_key_first($this->db->transactions)]['expires'] = date('Y-m-d H:i:s', time() - 1);
		$this->assertErrorCode(400, 'oidc_invalid_state', $this->linkStep($action, $pending['cookie']));
		$this->assertNothingLinked();
	}

	#[DataProvider('confirmationSteps')]
	public function testTransactionWithoutPendingAccountCannotBeConfirmed(string $action): void
	{
		// Rozběhnuté připojení před návratem od poskytovatele kód nemá.
		$cookie = $this->linkCookie($this->linkStart([
			'token' => $this->inviteToken($this->invitedUser()), 'provider' => 'test',
		]));

		$this->assertErrorCode(400, 'oidc_invalid_state', $this->linkStep($action, $cookie, null));
		$this->assertNothingLinked();
	}

	public function testAccountLinkedToAnotherUserBeforeConfirmationIsRefused(): void
	{
		$userId = $this->invitedUser();
		$token = $this->inviteToken($userId);
		$pending = $this->pendingLink($token, $this->identityOf());

		$other = $this->db->addUser(['login' => 'jan', 'email' => 'jan@example.com', 'is_active' => 1, 'is_system' => 0]);
		$this->db->addIdentity(['user_id' => $other, 'issuer' => 'https://idp.example.com/realm', 'subject' => 'sub-9']);

		$this->assertErrorCode(409, 'oidc_identity_taken', $this->linkStep('linkPending', $pending['cookie']));
		$response = $this->linkStep('linkConfirm', $pending['cookie']);

		$this->assertErrorCode(409, 'oidc_identity_taken', $response);
		$this->assertStringStartsWith('shpd_oidc_link=;', $response->getHeaders()['Set-Cookie']);
		$this->assertNothingLinked(1);
		$this->assertSame($userId, (new AuthTokenService($this->db))->validate($token, [AuthTokenService::PURPOSE_INVITE]));
	}

	public function testInvitationUsedBeforeConfirmationIsRefused(): void
	{
		$token = $this->inviteToken($this->invitedUser());
		$pending = $this->pendingLink($token, $this->identityOf());

		(new AuthTokenService($this->db))->consume($token, [AuthTokenService::PURPOSE_INVITE]);

		$this->assertErrorCode(400, 'oidc_invite_invalid', $this->linkStep('linkConfirm', $pending['cookie']));
		$this->assertCount(0, $this->db->identities);
		$this->assertCount(0, $this->db->sessions);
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

		$this->assertStringContainsString('invite_error=oidc_identity_taken', $response->getHeaders()['Location']);
		$this->assertNull(array_values($this->db->transactions)[0]['pending_identity'], 'nic se neuložilo');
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

		$this->assertStringContainsString('invite_error=oidc_invite_invalid', $response->getHeaders()['Location']);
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

		$this->assertStringContainsString('invite_error=oidc_invite_invalid', $response->getHeaders()['Location']);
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

		$this->assertStringContainsString('invite_error=oidc_provider_error', $response->getHeaders()['Location']);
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

		$this->assertStringContainsString('/app/?link_confirm=', $response->getHeaders()['Location']);
		$this->assertSame(200, $this->getStatus($this->linkStep('linkConfirm', $this->linkCookie($response))));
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
		$this->assertStringContainsString('invite_error=oidc_link_browser_mismatch', $response->getHeaders()['Location']);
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
			$this->assertStringContainsString('/app/?link_confirm=', $retry->getHeaders()['Location']);
			$this->linkStep('linkConfirm', $own);
			$this->assertSame($userId, array_values($this->db->identities)[0]['user_id']);
		}
	}

	public function testCookieLivesUntilTheConfirmationAndErrorsClearIt(): void
	{
		$clear = 'shpd_oidc_link=; Path=' . self::CALLBACK_PATH . '; Max-Age=0; HttpOnly; SameSite=Lax';
		$this->client->identity = $this->identityOf();
		$own = $this->linkCookie($this->linkStart([
			'token' => $this->inviteToken($this->invitedUser()), 'provider' => 'test',
		]));

		// Callback tutéž hodnotu prodlouží na celou lhůtu potvrzení.
		$this->assertSame(
			'shpd_oidc_link=' . $own . '; Path=' . self::CALLBACK_PATH . '; Max-Age=600; HttpOnly; SameSite=Lax',
			$this->linkReturn($own)->getHeaders()['Set-Cookie'],
		);
		$this->assertSame($clear, $this->linkStep('linkConfirm', $own)->getHeaders()['Set-Cookie']);

		// Druhá pozvánka, účet už patří prvnímu uživateli.
		$other = $this->db->addUser(['login' => 'dalsi', 'email' => 'dalsi@example.com', 'is_active' => 1, 'is_system' => 0, 'full_name' => 'Další']);
		$token = $this->inviteToken($other);
		$error = $this->linkCallback($token, $this->identityOf());
		$this->assertStringContainsString('invite_error=oidc_identity_taken', $error->getHeaders()['Location']);
		$this->assertSame($clear, $error->getHeaders()['Set-Cookie']);

		$this->db->transactions = [];
		$pending = $this->pendingLink($token, $this->identityOf('sub-10'));
		$this->assertSame($clear, $this->linkStep('linkCancel', $pending['cookie'])->getHeaders()['Set-Cookie']);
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
