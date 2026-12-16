<?php
declare(strict_types=1);

namespace Shipard\Core\Auth;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Mapování ověřené OIDC identity na lokálního uživatele (D10):
 *
 *   1. lookup (issuer, subject) → kontrola is_active → update last_login,
 *   2. jinak auto-link podle ověřeného e-mailu (jen autoLinkEmail provideři):
 *      právě 1 aktivní uživatel = propojit; 0 = JIT provisioning (opt-in),
 *      jinak oidc_no_account; >1 = oidc_email_ambiguous (řeší admin),
 *   3. jinak oidc_no_account.
 *
 * Selhání = OidcException s kódem pro redirect na login obrazovku.
 *
 * Identity čte a zapisuje jen přes {@see UserIdentities} (#44 D10) —
 * auto-link jde do evidence cestou `autoLink`, JIT cestou `jit`.
 */
class IdentityMapper
{
	/** @return int user_id */
	public function resolve(OidcIdentity $identity, OidcProviderConfig $provider, DataSourceConnection $db): int
	{
		$identities = new UserIdentities($db);
		$existing = $identities->findByAccount($identity->issuer, $identity->subject);

		if ($existing !== null) {
			$user = $db->fetchRow(
				'SELECT * FROM core_system_users WHERE id = %i',
				(int) $existing['user_id'],
			);
			if ($user === null || !$user['is_active']) {
				throw new OidcException('oidc_account_inactive', 'Linked user account is inactive');
			}
			$identities->touchLogin((int) $existing['id']);
			return (int) $user['id'];
		}

		if (!$provider->autoLinkEmail || !$identity->emailVerified
			|| $identity->email === null || $identity->email === '') {
			throw new OidcException('oidc_no_account', 'No linked account for this identity');
		}

		$matches = $db->fetchAll(
			'SELECT * FROM core_system_users WHERE email = %s AND is_active = 1',
			$identity->email,
		);

		if (count($matches) > 1) {
			throw new OidcException('oidc_email_ambiguous', "E-mail '{$identity->email}' matches multiple accounts");
		}

		if (count($matches) === 1) {
			$userId = (int) $matches[0]['id'];
			$this->linkIdentity($identities, $userId, $identity, $provider, UserIdentities::VIA_AUTO_LINK);
			return $userId;
		}

		if (!$provider->jitProvision) {
			throw new OidcException('oidc_no_account', 'No account matches this identity and JIT provisioning is off');
		}

		$loginTaken = $db->fetchRow(
			'SELECT id FROM core_system_users WHERE login = %s',
			$identity->email,
		);
		if ($loginTaken !== null) {
			// Login existuje, ale e-mail filtr ho nenašel (neaktivní účet nebo
			// jiný e-mail) — kolizi musí vyřešit admin.
			throw new OidcException('oidc_login_conflict', "Login '{$identity->email}' already exists");
		}

		$userId = $db->insertRow('core_system_users', [
			'login'         => $identity->email,
			'password_hash' => null,
			'full_name'     => $identity->name ?? $identity->email,
			'email'         => $identity->email,
			'is_active'     => 1,
		]);
		$this->linkIdentity($identities, $userId, $identity, $provider, UserIdentities::VIA_JIT);
		return $userId;
	}

	/**
	 * Připojí účet k uživateli, který se jím právě přihlásil — akci provedl
	 * on sám. Účet, který mezitím souběžný požadavek připojil jinému
	 * uživateli, se nepřepisuje: přihlášení se zopakuje a najde ho krok 1.
	 */
	private function linkIdentity(
		UserIdentities $identities,
		int $userId,
		OidcIdentity $identity,
		OidcProviderConfig $provider,
		string $via,
	): void {
		$result = $identities->link(
			$userId,
			$provider->id,
			$identity->issuer,
			$identity->subject,
			$identity->email,
			$via,
			$userId,
		);
		if ($result->isTakenByOther()) {
			throw new OidcException('oidc_invalid_state', 'Identity was linked to another user concurrently');
		}
		$identities->touchLogin($result->identityId);
	}
}
