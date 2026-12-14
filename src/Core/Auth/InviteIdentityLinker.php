<?php
declare(strict_types=1);

namespace Shipard\Core\Auth;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Připojení účtu poskytovatele pozvánkou (#44 D3, D9): člověk otevřel odkaz
 * pozvánky, zvolil poskytovatele a přihlásil se u něj — přihlášení s platným
 * tokenem pozvánky je souhlas. Shoda e-mailu se nevyžaduje, `email_verified`
 * také ne.
 *
 * Spálení tokenu a zápis identity jsou **jedna transakce**: token se spálí
 * jen tehdy, když identita vznikla (nebo už u téhož uživatele je). Účet
 * připojený k jinému uživateli všechno vrátí — pozvánka platí dál a jde
 * použít jinak (heslem, jiným účtem).
 *
 * Selhání = OidcException s kódem pro redirect na login obrazovku:
 * `oidc_invite_invalid` (token mezitím použitý, prošlý, nahrazený novou
 * pozvánkou, nebo uživatel už není aktivní) a `oidc_identity_taken`.
 */
class InviteIdentityLinker
{
	/**
	 * @param int $tokenId id řádku tokenu pozvánky z OIDC transakce
	 * @return int user_id uživatele, kterému se účet připojil
	 */
	public function link(
		int $tokenId,
		OidcIdentity $identity,
		OidcProviderConfig $provider,
		DataSourceConnection $db,
	): int {
		return $db->transactional(function () use ($tokenId, $identity, $provider, $db): int {
			$userId = (new AuthTokenService($db))->consumeById($tokenId, [AuthTokenService::PURPOSE_INVITE]);
			if ($userId === null) {
				throw new OidcException('oidc_invite_invalid', 'Invitation token is used, expired or replaced');
			}

			// Start připojení uživatele ověřil; mezi startem a návratem od
			// poskytovatele ho ale správce mohl deaktivovat.
			$user = $db->fetchRow('SELECT * FROM core_system_users WHERE id = %i', $userId);
			if ($user === null || !$user['is_active'] || (bool) ($user['is_system'] ?? false)) {
				throw new OidcException('oidc_invite_invalid', 'Invited user is not active');
			}

			$identities = new UserIdentities($db);
			$result = $identities->link(
				$userId,
				$provider->id,
				$identity->issuer,
				$identity->subject,
				$identity->email,
				UserIdentities::VIA_INVITE,
				$userId,
			);
			if ($result->isTakenByOther()) {
				throw new OidcException('oidc_identity_taken', 'Identity is already linked to another user');
			}

			// Člověk se účtem právě přihlásil — i když už připojený byl.
			$identities->touchLogin($result->identityId);

			return $userId;
		});
	}
}
