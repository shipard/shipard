<?php
declare(strict_types=1);

namespace Shipard\Api\Controller;

use Shipard\Api\Request;
use Shipard\Api\RequestBaseUrl;
use Shipard\Api\Response;
use Shipard\Api\SessionService;
use Shipard\Core\Auth\GithubOauthClient;
use Shipard\Core\Auth\AuthTokenService;
use Shipard\Core\Auth\IdentityMapper;
use Shipard\Core\Auth\InviteIdentityLinker;
use Shipard\Core\Auth\NativeHandoff;
use Shipard\Core\Auth\OidcClient;
use Shipard\Core\Auth\OidcDiscovery;
use Shipard\Core\Auth\OidcException;
use Shipard\Core\Auth\OidcIdentity;
use Shipard\Core\Auth\OidcProviderConfig;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Settings\DataSourceName;

/**
 * OIDC relying party endpointy (D1, D11, D13):
 *
 *   GET  /_auth/oidc/start?provider=x  302 na authorize URL providera;
 *                                      volitelné `return=` (validovaný
 *                                      query-suffix) se uloží do transakce;
 *                                      volitelné `native=` (výzva PKCE) =
 *                                      přihlášení v nativní aplikaci
 *   GET  /_auth/oidc/callback          návrat od IdP → session + handoff kód,
 *                                      302 na /app/?login=oidc&code={handoff}
 *                                      (+ return_to suffix, např. &op_auth=…)
 *   POST /_auth/oidc/exchange          {code} → login envelope (token nikdy v URL);
 *                                      u přihlášení v aplikaci {code, verifier}
 *   POST /_auth/oidc/link-start        {token, provider} → {url}: start flow se
 *                                      záměrem připojit účet k pozvanému
 *                                      uživateli (#44 D9)
 *   POST /_auth/oidc/callback/pending  {code} → co se potvrzením připojí (D17)
 *   POST /_auth/oidc/callback/confirm  {code} → připojí účet, login envelope
 *   POST /_auth/oidc/callback/cancel   {code} → zahodí čekající připojení
 *
 * Chybové větve callbacku končí 302 na /app/?login_error={kod}, u připojení
 * pozvánkou na /app/?invite_error={kod} — kódy viz OidcException. Transakce flow žijí v core_system_auth_transactions:
 * start → callback (naplní handoff_code + session_token, expires +60 s)
 * → exchange (smaže řádek; kód je single-use).
 *
 * Přihlášení v nativní aplikaci (#177 U80–U82, docs/native-bridge.md §3.9):
 * start s parametrem `native` uloží do transakce výzvu (`native_challenge`).
 * Callback takové transakce nevrací na adresu aplikace, ale na pevné
 * `shipard://auth?login=oidc&code=…` (chyby `?login_error=…`), které zachytí
 * systémové přihlašovací okno, a `exchange` kód vymění jen s verifierem,
 * jehož otisk se výzvě rovná. Tvar výzvy, ověření i adresy drží
 * {@see NativeHandoff}. Redirect URI k poskytovateli se nemění.
 *
 * Připojení pozvánkou: transakce nese `link_token_id` (id řádku tokenu
 * pozvánky, plaintext se neukládá). Start token jen ověří a **callback účet
 * nepřipojí** (#44 D17): u poskytovatele mohl být v prohlížeči přihlášený
 * někdo jiný a tiché SSO by jeho účet připojilo bez jediné otázky. Callback
 * uloží ověřenou identitu do transakce (`pending_identity`) s jednorázovým
 * kódem (`confirm_code`, 10 minut) a pošle prohlížeč na obrazovku potvrzení.
 * Připojí až `confirm` — InviteIdentityLinker spálí token atomicky se
 * zápisem identity a odpověď rovnou přihlásí.
 *
 * Připojení je vázané na prohlížeč (#44 D15): `link-start` nastaví cookie
 * `shpd_oidc_link` s náhodnou hodnotou, transakce nese jen její otisk
 * (`browser_binding`) a callback připojení bez shodné cookie končí
 * `oidc_link_browser_mismatch` dřív, než se zavolá poskytovatel — authorize
 * URL otevřená v jiném prohlížeči tak cizí účet nepřipojí. Tutéž cookie chtějí
 * i endpointy potvrzení; leží pod cestou callbacku, aby ji dostaly. Cookie není
 * přihlašovací údaj a běžné přihlášení ji nenastavuje ani nečte.
 */
class OidcController
{
	private const int TRANSACTION_TTL_SECONDS = 600;
	private const int HANDOFF_TTL_SECONDS = 60;
	/** Cookie vazby připojení pozvánkou na prohlížeč — jediná cookie API. */
	private const string LINK_COOKIE = 'shpd_oidc_link';

	public function __construct(
		private readonly DataSourceConfig $config,
		private readonly bool $pathAddressed,
		private readonly SessionService $sessions = new SessionService(),
		private readonly IdentityMapper $mapper = new IdentityMapper(),
		private readonly ?OidcClient $client = null,
		private readonly ?GithubOauthClient $github = null,
		private readonly InviteIdentityLinker $inviteLinker = new InviteIdentityLinker(),
	) {}

	public function start(Request $request, DataSourceConnection $db): Response
	{
		$providerId = (string) ($request->getQueryParams()['provider'] ?? '');
		$provider = $this->config->getAuthPolicy()->getProvider($providerId);
		if ($provider === null) {
			return Response::error('NOT_FOUND', 'Unknown OIDC provider', 404);
		}

		$returnTo = (string) ($request->getQueryParams()['return'] ?? '');
		if ($returnTo !== '' && !self::isValidReturnTo($returnTo)) {
			ErrorLogger::warn('OIDC start: invalid return param ignored', ['provider' => $provider->id]);
			$returnTo = '';
		}

		// Přihlášení v nativní aplikaci (#177 U80): výzva PKCE. Jiný tvar se
		// ignoruje jako neplatný `return` — přihlášení pak končí v prohlížeči.
		$native = $request->getQueryParams()['native'] ?? null;
		$nativeChallenge = is_string($native) && NativeHandoff::isValidChallenge($native) ? $native : null;
		if ($native !== null && $nativeChallenge === null) {
			ErrorLogger::warn('OIDC start: invalid native param ignored', ['provider' => $provider->id]);
		}

		try {
			$url = $this->openTransaction($request, $db, $provider, $returnTo, null, null, $nativeChallenge);
		} catch (OidcException $e) {
			ErrorLogger::warn('OIDC start failed', ['provider' => $provider->id, 'error' => $e->getMessage()]);
			return $this->redirectError($request, $e->errorCode, $nativeChallenge !== null);
		}

		return Response::redirect($url);
	}

	/**
	 * Start připojení účtu pozvánkou (#44 D9). Token pozvánky se jen ověří —
	 * spálí ho až potvrzení připojení spolu se zápisem identity. Odpověď je `{url}`
	 * a SPA na ni naviguje sama: token tak nejde v URL na poskytovatele ani
	 * do logu webového serveru.
	 *
	 * Odpověď nastaví cookie vazby na prohlížeč (D15); do transakce jde jen
	 * její otisk. Tělo se bere jen jako `application/json` — formulář z cizí
	 * stránky takový požadavek bez preflightu neodešle, takže cookie
	 * a transakci s cizím tokenem nejde oběti podstrčit.
	 */
	public function linkStart(Request $request, DataSourceConnection $db): Response
	{
		if (!self::isJsonRequest($request)) {
			return Response::error('UNSUPPORTED_MEDIA_TYPE', 'Content-Type must be application/json', 415);
		}

		$body = $request->getBody() ?? [];
		$providerId = is_string($body['provider'] ?? null) ? $body['provider'] : '';
		$token = is_string($body['token'] ?? null) ? $body['token'] : '';

		$provider = $this->config->getAuthPolicy()->getProvider($providerId);
		if ($provider === null) {
			return Response::error('NOT_FOUND', 'Unknown OIDC provider', 404);
		}

		// Jen pozvánka — token resetu hesla účet připojit nesmí.
		$found = $token === '' ? null : (new AuthTokenService($db))->find($token, [AuthTokenService::PURPOSE_INVITE]);
		$user = $found === null ? null : $db->fetchRow(
			'SELECT * FROM core_system_users WHERE id = %i',
			$found['userId'],
		);
		if ($found === null || $user === null || !$user['is_active'] || (bool) ($user['is_system'] ?? false)) {
			return Response::error('INVALID_TOKEN', 'Invalid or expired token', 400);
		}

		$binding = $this->urlSafeToken(32);
		try {
			$url = $this->openTransaction($request, $db, $provider, '', $found['id'], hash('sha256', $binding));
		} catch (OidcException $e) {
			ErrorLogger::warn('OIDC link start failed', ['provider' => $provider->id, 'error' => $e->getMessage()]);
			return Response::error('OIDC_PROVIDER_ERROR', 'Identity provider is not available', 502);
		}

		return Response::success(['url' => $url])->withHeader(
			'Set-Cookie',
			$this->linkCookie($request, $binding, self::TRANSACTION_TTL_SECONDS),
		);
	}

	/**
	 * Společná část startu: založí transakci flow a vrátí authorize URL
	 * poskytovatele. `$linkTokenId` = záměr připojit účet pozvánkou,
	 * `$browserBinding` = otisk cookie, se kterou se musí vrátit callback
	 * i potvrzení, `$nativeChallenge` = přihlášení v nativní aplikaci.
	 *
	 * @throws OidcException discovery poskytovatele selhalo
	 */
	private function openTransaction(
		Request $request,
		DataSourceConnection $db,
		OidcProviderConfig $provider,
		string $returnTo,
		?int $linkTokenId,
		?string $browserBinding,
		?string $nativeChallenge = null,
	): string {
		// Oportunistický úklid — expirované transakce nikdo jiný nemaže.
		$db->execute(
			'DELETE FROM core_system_auth_transactions WHERE expires < %s',
			date('Y-m-d H:i:s'),
		);

		$state = $this->urlSafeToken(32);
		$nonce = $this->urlSafeToken(32);
		$codeVerifier = $this->urlSafeToken(48);
		$codeChallenge = $this->base64url(hash('sha256', $codeVerifier, true));

		$row = [
			'state'         => $state,
			'provider'      => $provider->id,
			'pkce_verifier' => $codeVerifier,
			'nonce'         => $nonce,
			'return_to'     => $returnTo !== '' ? $returnTo : null,
			'link_token_id' => $linkTokenId,
			'created'       => date('Y-m-d H:i:s'),
			'expires'       => date('Y-m-d H:i:s', time() + self::TRANSACTION_TTL_SECONDS),
		];
		// Jen u připojení — běžné přihlášení tak funguje i ve zdroji dat,
		// který sloupec ještě nemá (kód nasazený před `ds-upgrade`).
		if ($browserBinding !== null) {
			$row['browser_binding'] = $browserBinding;
		}
		// Totéž u přihlášení v nativní aplikaci a sloupce `native_challenge`.
		if ($nativeChallenge !== null) {
			$row['native_challenge'] = $nativeChallenge;
		}
		$db->insertRow('core_system_auth_transactions', $row);

		// github: bez PKCE a nonce (OAuth apps je nepodporují) — transakce
		// je nese dál (vygenerované, nepoužité), CSRF drží single-use state.
		return $provider->kind === 'github'
			? $this->githubClient()->buildAuthorizeUrl($provider, $state, $this->callbackUri($request))
			: $this->oidcClient()->buildAuthorizeUrl(
				$provider,
				$state,
				$nonce,
				$codeChallenge,
				$this->callbackUri($request),
			);
	}

	public function callback(Request $request, DataSourceConnection $db): Response
	{
		$state = (string) ($request->getQueryParams()['state'] ?? '');
		$txn = $state === '' ? null : $db->fetchRow(
			'SELECT * FROM core_system_auth_transactions WHERE state = %s',
			$state,
		);

		return ($txn['link_token_id'] ?? null) !== null
			? $this->linkCallback($request, $db, $txn)
			: $this->signInCallback($request, $db, $txn);
	}

	/**
	 * Návrat běžného přihlášení. Transakce s výzvou nativní aplikace vrací
	 * úspěch i chybu na `shipard://auth` (#177 U81); na adresu aplikace jde
	 * jen chyba, kdy transakce neexistuje.
	 *
	 * @param array<string, mixed>|null $txn
	 */
	private function signInCallback(Request $request, DataSourceConnection $db, ?array $txn): Response
	{
		try {
			$txn = self::openedTransaction($request, $txn);
			$provider = $this->transactionProvider($txn);
			$identity = $this->fetchIdentity($request, $provider, $txn);
			$userId = $this->mapper->resolve($identity, $provider, $db);
		} catch (OidcException $e) {
			self::logCallbackFailure($e, $txn);
			return $this->redirectError($request, $e->errorCode, self::isNative($txn));
		}

		[$sessionToken] = $this->sessions->createSession($userId, $db, $request->getClientIp());

		$handoffCode = $this->urlSafeToken(32);
		$db->execute(
			'UPDATE core_system_auth_transactions SET handoff_code = %s, session_token = %s, expires = %s WHERE id = %i',
			$handoffCode,
			$sessionToken,
			date('Y-m-d H:i:s', time() + self::HANDOFF_TTL_SECONDS),
			(int) $txn['id'],
		);

		// Defense in depth: hodnota z DB se validuje znovu — mohla vzniknout
		// starším kódem nebo přímým zápisem.
		$returnTo = (string) ($txn['return_to'] ?? '');
		if ($returnTo !== '' && !self::isValidReturnTo($returnTo)) {
			$returnTo = '';
		}

		if (self::isNative($txn)) {
			return Response::redirect(NativeHandoff::successUrl($handoffCode, $returnTo));
		}

		$redirect = $this->appUrl($request) . '?login=oidc&code=' . rawurlencode($handoffCode);
		if ($returnTo !== '') {
			$redirect .= '&' . substr($returnTo, 1);
		}

		return Response::redirect($redirect);
	}

	/**
	 * Návrat připojení pozvánkou (#44 D17): účet se **nepřipojí**, jen se
	 * uloží do transakce a prohlížeč jde na obrazovku potvrzení. Token
	 * pozvánky zůstává nespálený. Chyba cookie vazby smaže, úspěch ji
	 * prodlouží na lhůtu potvrzení — endpointy potvrzení ji potřebují.
	 *
	 * @param array<string, mixed> $txn
	 */
	private function linkCallback(Request $request, DataSourceConnection $db, array $txn): Response
	{
		try {
			$txn = self::openedTransaction($request, $txn);
			// Připojení musí doběhnout v prohlížeči, který ho začal (D15).
			// Kontrola běží před voláním poskytovatele.
			$this->assertSameBrowser($request, $txn);
			$identity = $this->fetchIdentity($request, $this->transactionProvider($txn), $txn);
			// Co by stejně neprošlo, se člověka neptá.
			$this->inviteLinker->check((int) $txn['link_token_id'], $identity, $db);
		} catch (OidcException $e) {
			self::logCallbackFailure($e, $txn);
			return Response::redirect($this->appUrl($request) . '?invite_error=' . rawurlencode($e->errorCode))
				->withHeader('Set-Cookie', $this->linkCookie($request, '', 0));
		}

		$confirmCode = $this->urlSafeToken(32);
		$db->execute(
			'UPDATE core_system_auth_transactions SET pending_identity = %s, confirm_code = %s, expires = %s WHERE id = %i',
			json_encode($identity->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			$confirmCode,
			date('Y-m-d H:i:s', time() + self::TRANSACTION_TTL_SECONDS),
			(int) $txn['id'],
		);

		return Response::redirect($this->appUrl($request) . '?link_confirm=' . rawurlencode($confirmCode))
			->withHeader('Set-Cookie', $this->linkCookie(
				$request,
				(string) $request->getCookie(self::LINK_COOKIE),
				self::TRANSACTION_TTL_SECONDS,
			));
	}

	/**
	 * Co se potvrzením připojí: účet poskytovatele, pozvaný uživatel
	 * a zdroj dat. `emailMismatch` = účet nemá e-mail, nebo jiný než pozvaný
	 * — připojit ho smí (D2), obrazovka jen varuje. Nic nezapíše.
	 */
	public function linkPending(Request $request, DataSourceConnection $db): Response
	{
		return $this->withPendingLink($request, $db, function (array $txn, OidcIdentity $identity) use ($db): Response {
			$provider = $this->transactionProvider($txn);
			$user = $this->inviteLinker->check((int) $txn['link_token_id'], $identity, $db);

			$accountEmail = trim((string) $identity->email);
			$userEmail = trim((string) ($user['email'] ?? ''));

			return Response::success([
				'account'       => [
					'provider' => $provider->label,
					'name'     => $identity->name,
					'email'    => $accountEmail !== '' ? $accountEmail : null,
				],
				'user'          => [
					'fullName' => (string) $user['full_name'],
					'login'    => (string) $user['login'],
					'email'    => $userEmail !== '' ? $userEmail : null,
				],
				'dataSource'    => ['name' => DataSourceName::of($this->config, $db)],
				'emailMismatch' => $accountEmail === '' || mb_strtolower($accountEmail) !== mb_strtolower($userEmail),
			]);
		});
	}

	/**
	 * Potvrzené připojení: identita, spálení tokenu a relace. Odpověď je
	 * rovnou login envelope — kód pro předání (`handoff`) netřeba, volání
	 * jde z aplikace a token relace se v adrese neobjeví.
	 */
	public function linkConfirm(Request $request, DataSourceConnection $db): Response
	{
		return $this->withPendingLink($request, $db, function (array $txn, OidcIdentity $identity) use ($request, $db): Response {
			// Kód je jednorázový: transakci smaže jen jedno z volání, a to
			// i tehdy, když připojení neprojde — pozvánka platí dál.
			if (!$this->deleteTransaction((int) $txn['id'], $db)) {
				throw new OidcException('oidc_invalid_state', 'Pending link is already confirmed or cancelled');
			}
			$clearCookie = $this->linkCookie($request, '', 0);

			try {
				$userId = $this->inviteLinker->link(
					(int) $txn['link_token_id'],
					$identity,
					$this->transactionProvider($txn),
					$db,
				);
			} catch (OidcException $e) {
				return self::linkError($e, $txn)->withHeader('Set-Cookie', $clearCookie);
			}

			[$sessionToken] = $this->sessions->createSession($userId, $db, $request->getClientIp());
			$envelope = $this->loginEnvelope($sessionToken, $db);

			return ($envelope === null
				? Response::error('INTERNAL_ERROR', 'Session was not created', 500)
				: Response::success($envelope)
			)->withHeader('Set-Cookie', $clearCookie);
		});
	}

	/** Zrušené připojení: transakce zmizí, pozvánka platí dál a do evidence identit se nic nepíše. */
	public function linkCancel(Request $request, DataSourceConnection $db): Response
	{
		return $this->withPendingLink($request, $db, function (array $txn) use ($request, $db): Response {
			$this->deleteTransaction((int) $txn['id'], $db);

			return Response::success(['cancelled' => true])
				->withHeader('Set-Cookie', $this->linkCookie($request, '', 0));
		});
	}

	/**
	 * Společná brána endpointů potvrzení: jen JSON (jako `link-start`), kód
	 * čekající transakce v lhůtě a cookie prohlížeče, který připojení začal.
	 * Chyba z `$action` i z brány je chyba API s kódem OIDC.
	 *
	 * @param callable(array<string, mixed>, OidcIdentity): Response $action
	 */
	private function withPendingLink(Request $request, DataSourceConnection $db, callable $action): Response
	{
		if (!self::isJsonRequest($request)) {
			return Response::error('UNSUPPORTED_MEDIA_TYPE', 'Content-Type must be application/json', 415);
		}

		$code = ($request->getBody() ?? [])['code'] ?? null;
		$txn = is_string($code) && $code !== '' ? $db->fetchRow(
			'SELECT * FROM core_system_auth_transactions WHERE confirm_code = %s',
			$code,
		) : null;

		try {
			$pending = $txn === null ? null : json_decode((string) $txn['pending_identity'], true);
			if ($txn === null || !is_array($pending) || strtotime((string) $txn['expires']) < time()) {
				throw new OidcException('oidc_invalid_state', 'No pending link for this code');
			}
			$this->assertSameBrowser($request, $txn);

			return $action($txn, OidcIdentity::fromArray($pending));
		} catch (OidcException $e) {
			return self::linkError($e, $txn);
		}
	}

	/** @param array<string, mixed>|null $txn */
	private static function linkError(OidcException $e, ?array $txn): Response
	{
		ErrorLogger::warn('OIDC link confirmation failed', [
			'provider' => $txn['provider'] ?? null, 'code' => $e->errorCode, 'error' => $e->getMessage(),
		]);

		return Response::error($e->errorCode, $e->getMessage(), match ($e->errorCode) {
			'oidc_link_browser_mismatch' => 403,
			'oidc_identity_taken'        => 409,
			default                      => 400,
		});
	}

	/** Smaže transakci; false = mezitím ji smazal někdo jiný (souběžné potvrzení). */
	private function deleteTransaction(int $id, DataSourceConnection $db): bool
	{
		$db->execute('DELETE FROM core_system_auth_transactions WHERE id = %i', $id);

		return $db->getAffectedRows() === 1;
	}

	/**
	 * Transakce, do které se smí vrátit poskytovatel: odpověď bez chyby,
	 * v lhůtě a poprvé. Vyplněný `handoff_code` nebo `confirm_code` = state
	 * replay po úspěšném callbacku.
	 *
	 * @param array<string, mixed>|null $txn
	 * @return array<string, mixed>
	 * @throws OidcException
	 */
	private static function openedTransaction(Request $request, ?array $txn): array
	{
		$query = $request->getQueryParams();
		if (isset($query['error'])) {
			throw new OidcException('oidc_denied', 'Provider returned an error');
		}
		if ($txn === null
			|| (string) ($query['code'] ?? '') === ''
			|| strtotime((string) $txn['expires']) < time()
			|| $txn['handoff_code'] !== null
			|| ($txn['confirm_code'] ?? null) !== null) {
			throw new OidcException('oidc_invalid_state', 'Unknown, expired or used transaction');
		}

		return $txn;
	}

	/**
	 * @param array<string, mixed> $txn
	 * @throws OidcException poskytovatel mezitím zmizel z konfigurace
	 */
	private function transactionProvider(array $txn): OidcProviderConfig
	{
		return $this->config->getAuthPolicy()->getProvider((string) $txn['provider'])
			?? throw new OidcException('oidc_provider_error', 'Provider is not configured any more');
	}

	/**
	 * Výměna kódu u poskytovatele za ověřenou identitu.
	 *
	 * @param array<string, mixed> $txn
	 * @throws OidcException
	 */
	private function fetchIdentity(Request $request, OidcProviderConfig $provider, array $txn): OidcIdentity
	{
		$code = (string) $request->getQueryParams()['code'];
		if ($provider->kind === 'github') {
			return $this->githubClient()->fetchIdentity($provider, $code, $this->callbackUri($request));
		}

		$client = $this->oidcClient();
		$tokens = $client->exchangeCode($provider, $code, (string) $txn['pkce_verifier'], $this->callbackUri($request));

		return $client->validateIdToken($provider, (string) $tokens['id_token'], (string) $txn['nonce']);
	}

	/**
	 * Odmítnutí u poskytovatele a propadlá transakce jsou běžný provoz,
	 * do logu jdou jen skutečné chyby.
	 *
	 * @param array<string, mixed>|null $txn
	 */
	private static function logCallbackFailure(OidcException $e, ?array $txn): void
	{
		if (!in_array($e->errorCode, ['oidc_denied', 'oidc_invalid_state'], true)) {
			ErrorLogger::warn('OIDC callback failed', [
				'provider' => $txn['provider'] ?? null, 'code' => $e->errorCode, 'error' => $e->getMessage(),
			]);
		}
	}

	public function exchange(Request $request, DataSourceConnection $db): Response
	{
		$code = (string) ($request->getBody()['code'] ?? '');
		if ($code === '') {
			return Response::error('UNAUTHORIZED', 'Invalid handoff code', 401);
		}

		$txn = $db->fetchRow(
			'SELECT * FROM core_system_auth_transactions WHERE handoff_code = %s',
			$code,
		);
		if ($txn === null) {
			return Response::error('UNAUTHORIZED', 'Invalid handoff code', 401);
		}

		// Single-use: smazat hned, i expirovaný — replay nesmí projít.
		$db->execute(
			'DELETE FROM core_system_auth_transactions WHERE id = %i',
			(int) $txn['id'],
		);

		if (strtotime((string) $txn['expires']) < time() || $txn['session_token'] === null) {
			return Response::error('UNAUTHORIZED', 'Invalid handoff code', 401);
		}

		// Přihlášení v nativní aplikaci (#177 U82): kód vymění jen ten, kdo
		// zná verifier k výzvě ze startu. Stejná odpověď jako u neplatného
		// kódu a transakce je už smazaná — druhý pokus není. U běžné
		// transakce se `verifier` nečte.
		if (self::isNative($txn)
			&& !NativeHandoff::matches((string) $txn['native_challenge'], $request->getBody()['verifier'] ?? null)) {
			return Response::error('UNAUTHORIZED', 'Invalid handoff code', 401);
		}

		$envelope = $this->loginEnvelope((string) $txn['session_token'], $db);

		return $envelope === null
			? Response::error('UNAUTHORIZED', 'Invalid handoff code', 401)
			: Response::success($envelope);
	}

	/**
	 * Stejný envelope jako /_auth/login — frontend volá authStore.setAuth().
	 *
	 * @return array<string, mixed>|null null = relace nebo uživatel neexistuje
	 */
	private function loginEnvelope(string $sessionToken, DataSourceConnection $db): ?array
	{
		$session = $db->fetchRow('SELECT * FROM core_system_sessions WHERE token = %s', $sessionToken);
		$user = $session === null ? null : $db->fetchRow(
			'SELECT * FROM core_system_users WHERE id = %i',
			(int) $session['user_id'],
		);
		if ($session === null || $user === null) {
			return null;
		}

		return [
			'token'      => $sessionToken,
			'expires_at' => date('c', strtotime((string) $session['expires'])),
			'user'       => [
				'id'           => (int) $user['id'],
				'login'        => $user['login'],
				'full_name'    => $user['full_name'],
				'is_admin'     => (bool) ($user['is_admin'] ?? false),
				'has_password' => ($user['password_hash'] ?? null) !== null,
			],
		];
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	protected function oidcClient(): OidcClient
	{
		return $this->client ?? new OidcClient(
			new OidcDiscovery($this->config->getDataSourceDir() . '/cache/oidc'),
		);
	}

	protected function githubClient(): GithubOauthClient
	{
		return $this->github ?? new GithubOauthClient();
	}

	/** Absolutní base URL požadavku — schéma z požadavku, prefix `/{ds-id}` při adresování cestou. */
	private function baseUrl(Request $request): string
	{
		return RequestBaseUrl::of($request, $this->config->getId(), $this->pathAddressed);
	}

	private function callbackUri(Request $request): string
	{
		return $this->baseUrl($request) . '/api/v1/_auth/oidc/callback';
	}

	/**
	 * Cesta callbacku, jak ji vidí prohlížeč (při adresování cestou včetně
	 * `/{ds-id}`) — `Path` cookie vazby. Odvozená z {@see callbackUri()},
	 * aby cookie a redirect URI měly jeden zdroj.
	 */
	private function callbackPath(Request $request): string
	{
		return (string) parse_url($this->callbackUri($request), PHP_URL_PATH);
	}

	/**
	 * Hlavička `Set-Cookie` cookie vazby: jen pro cestu callbacku (jiné
	 * požadavky ji nedostanou), nečitelná pro skripty, `SameSite=Lax` ji
	 * pošle i při návratu od poskytovatele (navigace nejvyšší úrovně GET).
	 * Prázdná hodnota s `$maxAge` 0 cookie maže.
	 */
	private function linkCookie(Request $request, string $value, int $maxAge): string
	{
		return self::LINK_COOKIE . '=' . $value
			. '; Path=' . $this->callbackPath($request)
			. '; Max-Age=' . $maxAge
			. '; HttpOnly; SameSite=Lax'
			. ($request->getScheme() === 'https' ? '; Secure' : '');
	}

	/**
	 * Běží požadavek v prohlížeči, který připojení začal? Transakce bez
	 * otisku (vznikla starším kódem) ani požadavek bez cookie neprojdou.
	 *
	 * @param array<string, mixed> $txn
	 * @throws OidcException `oidc_link_browser_mismatch`
	 */
	private function assertSameBrowser(Request $request, array $txn): void
	{
		$binding = $txn['browser_binding'] ?? null;
		$cookie = $request->getCookie(self::LINK_COOKIE);

		if (!is_string($binding) || $binding === ''
			|| $cookie === null || $cookie === ''
			|| !hash_equals($binding, hash('sha256', $cookie))) {
			throw new OidcException('oidc_link_browser_mismatch', 'Browser binding mismatch');
		}
	}

	private static function isJsonRequest(Request $request): bool
	{
		$type = strtolower(trim(explode(';', (string) $request->getHeader('content-type'))[0]));

		return $type === 'application/json';
	}

	private function appUrl(Request $request): string
	{
		return $this->baseUrl($request) . '/app/';
	}

	/**
	 * Návratový suffix (`?klic=hodnota&…`) pro pokračování po loginu — dnes
	 * `?op_auth={txn}` (OP flow kontinuita). Jen klíč=hodnota páry bez
	 * URL-významových znaků: žádné cesty, žádná plná URL, žádné procentové
	 * kódování — open redirect nemá kudy. Budoucí použití ať pravidlo
	 * rozšiřuje vědomě.
	 */
	private static function isValidReturnTo(string $v): bool
	{
		return strlen($v) <= 200
			&& preg_match('/^\?[A-Za-z0-9_\-]+=[A-Za-z0-9_\-]+(&[A-Za-z0-9_\-]+=[A-Za-z0-9_\-]+)*$/', $v) === 1;
	}

	/** `$native` = přihlášení v nativní aplikaci, chyba jde na `shipard://auth`. */
	private function redirectError(Request $request, string $errorCode, bool $native = false): Response
	{
		return Response::redirect($native
			? NativeHandoff::errorUrl($errorCode)
			: $this->appUrl($request) . '?login_error=' . rawurlencode($errorCode));
	}

	/**
	 * Začalo přihlášení v nativní aplikaci? Transakce ze zdroje dat, který
	 * sloupec ještě nemá, je běžná.
	 *
	 * @param array<string, mixed>|null $txn
	 */
	private static function isNative(?array $txn): bool
	{
		$challenge = $txn['native_challenge'] ?? null;

		return is_string($challenge) && $challenge !== '';
	}

	private function urlSafeToken(int $bytes): string
	{
		return $this->base64url(random_bytes($bytes));
	}

	private function base64url(string $binary): string
	{
		return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
	}
}
