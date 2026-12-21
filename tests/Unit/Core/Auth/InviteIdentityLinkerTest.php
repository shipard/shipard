<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Auth;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Auth\AuthTokenService;
use Shipard\Core\Auth\InviteIdentityLinker;
use Shipard\Core\Auth\OidcException;
use Shipard\Core\Auth\OidcIdentity;
use Shipard\Core\Auth\OidcProviderConfig;
use Shipard\Tests\Fixtures\Core\Auth\InMemoryAuthDb;

/**
 * Připojení účtu pozvánkou a evidence pozvánek (#220 D10): spálení tokenu
 * zapíše způsob přijetí `identity`, zrušená pozvánka účet nepřipojí.
 * Tok přes OIDC callback hlídá `OidcControllerTest`.
 */
class InviteIdentityLinkerTest extends TestCase
{
	private const ISSUER = 'https://idp.example';

	private InMemoryAuthDb $db;
	private AuthTokenService $tokens;
	private InviteIdentityLinker $linker;
	private int $userId;

	protected function setUp(): void
	{
		$this->db = InMemoryAuthDb::create();
		$this->tokens = new AuthTokenService($this->db);
		$this->linker = new InviteIdentityLinker();
		$this->userId = $this->addUser('novy');
	}

	private function addUser(string $login): int
	{
		return $this->db->addUser([
			'login' => $login, 'email' => $login . '@example.com', 'full_name' => $login,
			'is_active' => 1, 'is_admin' => 0, 'is_system' => 0, 'password_hash' => null,
		]);
	}

	private function identity(string $subject = 'sub-1'): OidcIdentity
	{
		return new OidcIdentity(self::ISSUER, $subject, 'jiny@example.com', true, 'Nový');
	}

	private function provider(): OidcProviderConfig
	{
		return OidcProviderConfig::fromArray([
			'id' => 'test', 'issuer' => self::ISSUER, 'clientId' => 'cid', 'clientSecret' => 'secret',
		]);
	}

	private function invitation(): int
	{
		return $this->tokens->issue($this->userId, AuthTokenService::PURPOSE_INVITE, 3600, 1, AuthTokenService::CHANNEL_LINK)->id;
	}

	public function testLinkBurnsTheInvitationAsAcceptedByIdentity(): void
	{
		$tokenId = $this->invitation();

		$this->assertSame($this->userId, $this->linker->link($tokenId, $this->identity(), $this->provider(), $this->db));

		$row = $this->db->authTokens[$tokenId];
		$this->assertNotNull($row['used_at']);
		$this->assertSame('identity', $row['used_via']);
		$this->assertCount(1, $this->db->identities);
	}

	public function testRevokedInvitationLinksNothing(): void
	{
		$tokenId = $this->invitation();
		$this->tokens->revoke($this->userId, AuthTokenService::PURPOSE_INVITE, 1);

		foreach ([
			fn () => $this->linker->check($tokenId, $this->identity(), $this->db),
			fn () => $this->linker->link($tokenId, $this->identity(), $this->provider(), $this->db),
		] as $call) {
			try {
				$call();
				$this->fail('OidcException expected');
			} catch (OidcException $e) {
				$this->assertSame('oidc_invite_invalid', $e->errorCode);
			}
		}

		$this->assertCount(0, $this->db->identities);
		$this->assertNull($this->db->authTokens[$tokenId]['used_at']);
	}

	public function testAccountOfAnotherUserLeavesTheInvitationPendingAndUnmarked(): void
	{
		$otherId = $this->addUser('jiny');
		$this->db->addIdentity(['user_id' => $otherId, 'issuer' => self::ISSUER, 'subject' => 'sub-1']);
		$tokenId = $this->invitation();

		try {
			$this->linker->link($tokenId, $this->identity(), $this->provider(), $this->db);
			$this->fail('OidcException expected');
		} catch (OidcException $e) {
			$this->assertSame('oidc_identity_taken', $e->errorCode);
		}

		// Transakce se vrátila celá — pozvánka platí dál a přijatá není.
		$row = $this->db->authTokens[$tokenId];
		$this->assertNull($row['used_at']);
		$this->assertNull($row['used_via']);
		$this->assertSame($tokenId, $this->tokens->pending($this->userId, AuthTokenService::PURPOSE_INVITE)['id']);
	}
}
