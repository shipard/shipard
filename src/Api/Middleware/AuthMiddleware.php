<?php
declare(strict_types=1);

namespace Shipard\Api\Middleware;

use Shipard\Api\AuthContext;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Api\Route;
use Shipard\Core\Database\DataSourceConnection;

/**
 * Přihlášení v API je fail-closed: požadavek bez hlavičky `Authorization`
 * (nebo s prázdným Bearer) projde jen na routu vyjmenovanou v {@see EXEMPT}
 * / {@see OPTIONAL}; každá jiná — i nově přidaná — dostane 401. Kontroly
 * přihlášení v controllerech zůstávají jako druhá pojistka.
 *
 * Nová výjimka = rozhodnutí, řádek tady, řádek v `AuthMiddlewareTest`
 * a v `docs/auth.md`.
 */
class AuthMiddleware
{
	/**
	 * Routy bez přihlášení: hlavička `Authorization` se u nich nečte vůbec
	 * (projdou i s vadnou) a controller dostane anonymní kontext.
	 *
	 * @var array<string, list<string>> controller → akce
	 */
	private const array EXEMPT = [
		// Přihlášení teprve vzniká. `oidcLinkStart` = start připojení účtu
		// pozvánkou (#44 D9): pozvaný session nemá, oprávněním je token
		// pozvánky v těle, který ověřuje OidcController. `oidcLinkPending`,
		// `oidcLinkConfirm` a `oidcLinkCancel` = potvrzení připojení (D17):
		// oprávněním je jednorázový kód v těle a cookie vazby na prohlížeč.
		'auth' => [
			'login', 'oidcStart', 'oidcCallback', 'oidcExchange', 'oidcLinkStart',
			'oidcLinkPending', 'oidcLinkConfirm', 'oidcLinkCancel',
		],
		// Forgot/reset flow běží z definice bez přihlášení (D20).
		// `tokenInfo` = komu odkaz z e-mailu patří (#44 D18): oprávněním je
		// token v těle, ověřuje ho PasswordController.
		'password' => ['forgot', 'reset', 'tokenInfo'],
		// OIDC OP hostingu (D2): protokolové endpointy jsou z definice bez
		// tokenu; approve záměrně NE — vyžaduje Bearer session (session
		// bridge D10).
		'hostingOidc' => ['discovery', 'jwks', 'authorize', 'token'],
		// Provisioning API pro DS servery (D3): klíče shpd_hk_ jsou vázané
		// na řádek serveru, ne uživatele — validuje je HostingServerController
		// sám (AuthContext ne-uživatelské principály nenese).
		'hostingServer' => ['reconcile', 'queue', 'confirm', 'stats', 'dsUsers'],
		// Lookup a report mail-routerů (D4, #208 D9): klíče shpd_hk_ vázané
		// na řádek routeru validuje HostingMailController sám (stejný princip).
		'hostingMail' => ['lookup', 'report'],
		// AI gateway (D5): gateway tokeny shpd_gw_ validuje
		// HostingAiGatewayController sám; bez výjimky by klient posílající
		// Authorization header dostal Shipard 401 ještě před controllerem.
		'hostingAiGateway' => ['messages'],
		// Podepsaná volání zařízení (#177 U4): session nenesou, ověřuje je
		// DevicesController podpisem výzvy klíčem zařízení. `register`
		// výjimkou NENÍ (session administrátora), `challenge` je v OPTIONAL.
		'devices' => ['self', 'peripherals', 'printerProfiles'],
		// Veřejné app info + čtení brandingu — login obrazovka a favicon
		// potřebují název/ikonu bez tokenu. Web app manifest (PWA) fetchuje
		// prohlížeč sám z <link rel="manifest">, bez Authorization hlavičky.
		// Zápisové akce (brandingUpload, brandingDelete) výjimkou nejsou.
		'app' => ['info', 'manifest', 'brandingGet'],
	];

	/** Výjimka jen při zapnutém `api.openApiPublic` zdroje dat. */
	private const array EXEMPT_OPENAPI_PUBLIC = [
		'openapi' => ['spec'],
	];

	/**
	 * Routy s nepovinným přihlášením: bez hlavičky anonymní kontext,
	 * s hlavičkou se ověří jako všude jinde (vadná nebo neplatná = 401).
	 *
	 * @var array<string, list<string>> controller → akce
	 */
	private const array OPTIONAL = [
		// Výzva zařízení: podepsané účely session nenesou (kontrakt mostu
		// §7.2), ale účel `register` posílá SPA se session administrátora
		// a controller ji potřebuje vidět — prostá výjimka by ji zahodila.
		'devices' => ['challenge'],
	];

	public function handle(
		Request $request,
		Route $route,
		DataSourceConnection $db,
		bool $openApiPublic = false,
	): AuthContext|Response {
		if ($this->isExempt($route, $openApiPublic)) {
			return AuthContext::anonymous();
		}

		$header = $request->getHeader('Authorization');

		// Prázdný Bearer dojde i jako holé `Bearer` — webový server hodnotu
		// hlavičky ořezává o koncové mezery.
		if ($header === null || trim($header) === 'Bearer') {
			return $this->withoutCredentials($route);
		}

		if (!str_starts_with($header, 'Bearer ')) {
			return Response::error('UNAUTHORIZED', 'Invalid authorization header', 401);
		}

		$token = trim(substr($header, 7));

		if ($token === '') {
			return $this->withoutCredentials($route);
		}

		if (str_starts_with($token, 'shpd_ak_')) {
			return $this->handleApiKey($token, $request->getClientIp(), $db);
		}

		if (str_starts_with($token, 'shpd_st_')) {
			return $this->handleSession($token, $db);
		}

		return Response::error('UNAUTHORIZED', 'Unknown token type', 401);
	}

	/**
	 * Routy bez přihlášení jako seznam `controller.action` — pro test, který
	 * drží výčet výjimek jako výslovné očekávání, a pro dokumentaci.
	 *
	 * @return list<string>
	 */
	public static function exemptRoutes(bool $openApiPublic = false): array
	{
		return self::flatten(self::EXEMPT + ($openApiPublic ? self::EXEMPT_OPENAPI_PUBLIC : []));
	}

	/**
	 * Routy s nepovinným přihlášením jako seznam `controller.action`.
	 *
	 * @return list<string>
	 */
	public static function optionalAuthRoutes(): array
	{
		return self::flatten(self::OPTIONAL);
	}

	/**
	 * Požadavek bez přihlašovacích údajů (chybí hlavička, prázdný Bearer):
	 * anonymně jen na routu s nepovinným přihlášením, jinak 401.
	 */
	private function withoutCredentials(Route $route): AuthContext|Response
	{
		if (self::lists(self::OPTIONAL, $route)) {
			return AuthContext::anonymous();
		}
		return Response::error('UNAUTHORIZED', 'Authentication required', 401);
	}

	private function isExempt(Route $route, bool $openApiPublic): bool
	{
		return self::lists(self::EXEMPT, $route)
			|| ($openApiPublic && self::lists(self::EXEMPT_OPENAPI_PUBLIC, $route));
	}

	/** @param array<string, list<string>> $map */
	private static function lists(array $map, Route $route): bool
	{
		return in_array($route->action, $map[$route->controller] ?? [], true);
	}

	/**
	 * @param array<string, list<string>> $map
	 * @return list<string>
	 */
	private static function flatten(array $map): array
	{
		$routes = [];
		foreach ($map as $controller => $actions) {
			foreach ($actions as $action) {
				$routes[] = $controller . '.' . $action;
			}
		}
		return $routes;
	}

	private function handleApiKey(string $token, ?string $clientIp, DataSourceConnection $db): AuthContext|Response
	{
		$keyPart = substr($token, strlen('shpd_ak_'));
		$keyPrefix = substr($keyPart, 0, 12);
		$keyHash = hash('sha256', $token);

		$row = $this->lookupApiKey($keyHash, $keyPrefix, $db);

		if ($row === null) {
			return Response::error('UNAUTHORIZED', 'Invalid API key', 401);
		}

		if (!$row['is_active']) {
			return Response::error('UNAUTHORIZED', 'API key is inactive', 401);
		}

		if ($row['expires_at'] !== null && strtotime((string) $row['expires_at']) < time()) {
			return Response::error('UNAUTHORIZED', 'API key has expired', 401);
		}

		if ($row['allowed_ips'] !== null) {
			$allowedIps = json_decode((string) $row['allowed_ips'], true);
			if (is_array($allowedIps) && $clientIp !== null && !in_array($clientIp, $allowedIps, true)) {
				return Response::error('UNAUTHORIZED', 'IP address not allowed', 401);
			}
		}

		$this->updateApiKeyLastUsed((int) $row['id'], $db);

		// API klíč není vázán na uživatelskou session — systémové tabulky jsou
		// integracím zavřené vždy, provisioning jde přes CLI.
		return new AuthContext(true, (int) $row['user_id'], 'api_key', $token, isAdmin: false);
	}

	private function handleSession(string $token, DataSourceConnection $db): AuthContext|Response
	{
		$row = $this->lookupSession($token, $db);

		if ($row === null) {
			return Response::error('UNAUTHORIZED', 'Invalid session token', 401);
		}

		if (strtotime((string) $row['expires']) < time()) {
			return Response::error('UNAUTHORIZED', 'Session token has expired', 401);
		}

		// Deaktivace účtu musí zneplatnit i běžící sessions, ne jen další login.
		if (!$row['user_is_active']) {
			return Response::error('UNAUTHORIZED', 'Account is inactive', 401);
		}

		return new AuthContext(
			true,
			(int) $row['user_id'],
			'session',
			$token,
			isAdmin: (bool) $row['user_is_admin'],
		);
	}

	protected function lookupApiKey(string $keyHash, string $keyPrefix, DataSourceConnection $db): ?array
	{
		return $db->fetchRow(
			'SELECT * FROM core_system_api_keys WHERE key_prefix = %s AND key_hash = %s',
			$keyPrefix,
			$keyHash,
		);
	}

	protected function lookupSession(string $token, DataSourceConnection $db): ?array
	{
		return $db->fetchRow(
			'SELECT s.*, u.is_admin AS user_is_admin, u.is_active AS user_is_active'
			. ' FROM core_system_sessions s'
			. ' JOIN core_system_users u ON u.id = s.user_id'
			. ' WHERE s.token = %s',
			$token,
		);
	}

	protected function updateApiKeyLastUsed(int $id, DataSourceConnection $db): void
	{
		$db->execute(
			'UPDATE core_system_api_keys SET last_used_at = %s WHERE id = %i',
			date('Y-m-d H:i:s'),
			$id,
		);
	}
}
