<?php
declare(strict_types=1);

namespace Shipard\Core\Auth;

/**
 * Přihlášení přes poskytovatele v nativní aplikaci (#177 U80–U82,
 * docs/native-bridge.md §3.9): tvar výzvy, ověření verifieru a návratová
 * adresa — na jednom místě.
 *
 * Webová aplikace v aplikaci vytvoří `verifier` a na start pošle jeho
 * otisk (**výzvu**, PKCE S256). Callback pak nevrací na adresu webové
 * aplikace, ale na pevné schéma, které zachytí systémové přihlašovací
 * okno, a kód z té adresy jde vyměnit jen s verifierem — kdo adresu
 * zachytí, bez něj relaci nedostane.
 */
final class NativeHandoff
{
	/** Schéma návratové adresy — pevné, nikdy z požadavku (kontrakt §3.9). */
	public const string CALLBACK_SCHEME = 'shipard';

	private const string CALLBACK_BASE = self::CALLBACK_SCHEME . '://auth';

	/** Otisk SHA-256 v base64url bez zarovnání má vždy 43 znaků. */
	private const string CHALLENGE_PATTERN = '/^[A-Za-z0-9_\-]{43}\z/';

	/** Verifier podle RFC 7636 §4.1 bez znaků, které base64url nepoužívá. */
	private const string VERIFIER_PATTERN = '/^[A-Za-z0-9_\-]{43,128}\z/';

	/** Je hodnota výzva PKCE S256 (base64url bez zarovnání, 43 znaků)? */
	public static function isValidChallenge(string $value): bool
	{
		return preg_match(self::CHALLENGE_PATTERN, $value) === 1;
	}

	/** Výzva k verifieru: base64url(SHA-256(verifier)). */
	public static function challengeOf(string $verifier): string
	{
		return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
	}

	/**
	 * Patří verifier k výzvě? Cokoli jiného než text ve tvaru verifieru
	 * neprojde — hodnota jde z těla požadavku.
	 */
	public static function matches(string $challenge, mixed $verifier): bool
	{
		return is_string($verifier)
			&& preg_match(self::VERIFIER_PATTERN, $verifier) === 1
			&& hash_equals($challenge, self::challengeOf($verifier));
	}

	/**
	 * Návratová adresa úspěchu: `shipard://auth?login=oidc&code=…` a za ní
	 * návratové parametry (`$returnTo` ve tvaru `?klíč=hodnota&…`, už
	 * ověřené volajícím; prázdný text = žádné).
	 */
	public static function successUrl(string $handoffCode, string $returnTo = ''): string
	{
		return self::CALLBACK_BASE . '?login=oidc&code=' . rawurlencode($handoffCode)
			. ($returnTo !== '' ? '&' . substr($returnTo, 1) : '');
	}

	/** Návratová adresa chyby: `shipard://auth?login_error={kód}`. */
	public static function errorUrl(string $errorCode): string
	{
		return self::CALLBACK_BASE . '?login_error=' . rawurlencode($errorCode);
	}
}
