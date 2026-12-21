<?php
declare(strict_types=1);

namespace Shipard\Core\Auth;

use Shipard\Core\Database\DataSourceConnection;

/**
 * Připojení účtu poskytovatele pozvánkou (#44 D3, D9): člověk otevřel odkaz
 * pozvánky, zvolil poskytovatele, přihlásil se u něj a připojení účtu
 * potvrdil (D17) — potvrzení s platným tokenem pozvánky je souhlas. Shoda
 * e-mailu se nevyžaduje, `email_verified` také ne.
 *
 * {@see check()} před potvrzením jen ověří, že by připojení prošlo, a nic
 * nezapíše. Rozhoduje až {@see link()} — mezi nimi se stav mohl změnit.
 *
 * Spálení tokenu a zápis identity jsou **jedna transakce**: token se spálí
 * jen tehdy, když identita vznikla (nebo už u téhož uživatele je). Účet
 * připojený k jinému uživateli všechno vrátí — pozvánka platí dál a jde
 * použít jinak (heslem, jiným účtem).
 *
 * Selhání = OidcException s kódem pro obrazovku pozvánky:
 * `oidc_invite_invalid` (token mezitím použitý, prošlý, nahrazený novou
 * pozvánkou, zrušený, nebo uživatel už není aktivní) a `oidc_identity_taken`.
 *
 * Spálení zapíše na token způsob přijetí `identity` (#220 D10).
 */
class InviteIdentityLinker
{
	/**
	 * Prošlo by teď připojení? Pozvánka musí pořád platit, pozvaný být
	 * aktivní a účet nesmí patřit jinému uživateli.
	 *
	 * @param int $tokenId id řádku tokenu pozvánky z OIDC transakce
	 * @return array<string, mixed> řádek pozvaného uživatele
	 * @throws OidcException `oidc_invite_invalid`, `oidc_identity_taken`
	 */
	public function check(int $tokenId, OidcIdentity $identity, DataSourceConnection $db): array
	{
		$userId = (new AuthTokenService($db))->findById($tokenId, [AuthTokenService::PURPOSE_INVITE]);
		if ($userId === null) {
			throw self::invalidInvitation();
		}
		$user = self::activeUser($userId, $db);

		$linked = (new UserIdentities($db))->findByAccount($identity->issuer, $identity->subject);
		if ($linked !== null && (int) $linked['user_id'] !== $userId) {
			throw self::identityTaken();
		}

		return $user;
	}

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
			$userId = (new AuthTokenService($db))->consumeById(
				$tokenId,
				[AuthTokenService::PURPOSE_INVITE],
				AuthTokenService::VIA_IDENTITY,
			);
			if ($userId === null) {
				throw self::invalidInvitation();
			}

			// Start připojení uživatele ověřil; mezi startem a potvrzením
			// ho ale správce mohl deaktivovat.
			self::activeUser($userId, $db);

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
				throw self::identityTaken();
			}

			// Člověk se účtem právě přihlásil — i když už připojený byl.
			$identities->touchLogin($result->identityId);

			return $userId;
		});
	}

	/** @return array<string, mixed> */
	private static function activeUser(int $userId, DataSourceConnection $db): array
	{
		$user = $db->fetchRow('SELECT * FROM core_system_users WHERE id = %i', $userId);
		if ($user === null || !$user['is_active'] || (bool) ($user['is_system'] ?? false)) {
			throw new OidcException('oidc_invite_invalid', 'Invited user is not active');
		}

		return $user;
	}

	private static function invalidInvitation(): OidcException
	{
		return new OidcException('oidc_invite_invalid', 'Invitation token is used, expired or replaced');
	}

	private static function identityTaken(): OidcException
	{
		return new OidcException('oidc_identity_taken', 'Identity is already linked to another user');
	}
}
