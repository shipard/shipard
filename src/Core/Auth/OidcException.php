<?php
declare(strict_types=1);

namespace Shipard\Core\Auth;

/**
 * Doménová chyba OIDC flow. `errorCode` je stabilní kód: u přihlášení jde
 * redirectem na login obrazovku (`/app/?login_error={errorCode}`, i18n klíč
 * `login.error.{errorCode}`), u připojení pozvánkou na obrazovku pozvánky
 * (`/app/?invite_error={errorCode}`, `invite.error.{errorCode}`) a jako kód
 * chyby API z endpointů potvrzení (#44 D17):
 *
 *   oidc_denied            uživatel odmítl na straně IdP
 *   oidc_invalid_state     neznámý/expirovaný/použitý state
 *   oidc_provider_error    discovery/exchange/validace id_tokenu selhaly
 *   oidc_no_account        identita nemá účet a auto-link/JIT nejsou povolené
 *   oidc_email_ambiguous   e-mail v DS není unikátní — auto-link zakázán
 *   oidc_account_inactive  propojený uživatel je deaktivovaný
 *   oidc_login_conflict    JIT: login (= e-mail) už existuje
 *   oidc_identity_taken    připojení pozvánkou: účet už patří jinému uživateli
 *   oidc_invite_invalid    připojení pozvánkou: pozvánka už neplatí
 *   oidc_link_browser_mismatch  připojení pozvánkou: jiný prohlížeč (D15)
 */
class OidcException extends \RuntimeException
{
	public function __construct(
		public readonly string $errorCode,
		string $message,
	) {
		parent::__construct($message);
	}
}
