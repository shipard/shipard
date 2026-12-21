<?php
declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Auth;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Auth\AuthTokenService;
use Shipard\Tests\Fixtures\Core\Auth\InMemoryAuthDb;

class AuthTokenServiceTest extends TestCase
{
	private InMemoryAuthDb $db;
	private AuthTokenService $service;

	protected function setUp(): void
	{
		$this->db = InMemoryAuthDb::create();
		$this->service = new AuthTokenService($this->db);
	}

	public function testIssueStoresOnlyHash(): void
	{
		$issued = $this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600);
		$plaintext = $issued->plaintext;

		$this->assertStringStartsWith('shpd_pt_', $plaintext);
		$this->assertCount(1, $this->db->authTokens);
		$this->assertSame(array_key_first($this->db->authTokens), $issued->id);
		$this->assertSame(array_values($this->db->authTokens)[0]['expires'], $issued->expires);

		$row = array_values($this->db->authTokens)[0];
		$this->assertSame(hash('sha256', $plaintext), $row['token_hash']);
		$this->assertSame(7, $row['user_id']);
		$this->assertSame('password_reset', $row['purpose']);
		$this->assertNull($row['used_at']);
		$this->assertStringNotContainsString($plaintext, json_encode($row));
	}

	public function testValidateReturnsUserIdWithoutBurningToken(): void
	{
		$token = $this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600)->plaintext;
		$purposes = [AuthTokenService::PURPOSE_PASSWORD_RESET];

		$this->assertSame(7, $this->service->validate($token, $purposes));
		$this->assertSame(7, $this->service->validate($token, $purposes));
		// Token není spálený — consume po validate projde.
		$this->assertSame(7, $this->service->consume($token, $purposes));
	}

	public function testValidateRejectsPurposeMismatch(): void
	{
		$token = $this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600)->plaintext;

		$this->assertNull($this->service->validate($token, ['nonexistent_purpose']));
	}

	public function testValidateAcceptsAnyListedPurpose(): void
	{
		$token = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600)->plaintext;
		$purposes = [AuthTokenService::PURPOSE_PASSWORD_RESET, AuthTokenService::PURPOSE_INVITE];

		$this->assertSame(7, $this->service->validate($token, $purposes));
	}

	public function testConsumeIsSingleUse(): void
	{
		$token = $this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600)->plaintext;
		$purposes = [AuthTokenService::PURPOSE_PASSWORD_RESET];

		$this->assertSame(7, $this->service->consume($token, $purposes));
		$this->assertNull($this->service->consume($token, $purposes));
		$this->assertNull($this->service->validate($token, $purposes));
	}

	public function testFindReturnsTokenIdWithoutBurning(): void
	{
		$token = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600)->plaintext;
		$purposes = [AuthTokenService::PURPOSE_INVITE];

		$found = $this->service->find($token, $purposes);

		$this->assertSame(7, $found['userId']);
		$this->assertSame(array_key_first($this->db->authTokens), $found['id']);
		$this->assertSame($found, $this->service->find($token, $purposes));
		$this->assertNull($this->service->find($token, [AuthTokenService::PURPOSE_PASSWORD_RESET]));
		$this->assertNull($this->service->find('shpd_pt_bogus', $purposes));
	}

	public function testFindByIdKeepsTheTokenAndFollowsTheSameRules(): void
	{
		$invite = [AuthTokenService::PURPOSE_INVITE];
		$token = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600)->plaintext;
		$id = $this->service->find($token, $invite)['id'];

		$this->assertSame(7, $this->service->findById($id, $invite));
		$this->assertSame(7, $this->service->findById($id, $invite), 'nespálí');
		$this->assertNull($this->service->findById($id, [AuthTokenService::PURPOSE_PASSWORD_RESET]));
		$this->assertNull($this->service->findById($id + 100, $invite));

		$this->service->consume($token, $invite);
		$this->assertNull($this->service->findById($id, $invite), 'použitý');
	}

	public function testConsumeByIdIsSingleUse(): void
	{
		$token = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600)->plaintext;
		$purposes = [AuthTokenService::PURPOSE_INVITE];
		$id = $this->service->find($token, $purposes)['id'];

		$this->assertSame(7, $this->service->consumeById($id, $purposes));
		$this->assertNull($this->service->consumeById($id, $purposes));
		$this->assertNull($this->service->consume($token, $purposes));
		$this->assertNull($this->service->find($token, $purposes));
	}

	public function testConsumeByIdRejectsOtherPurposeExpiredAndReplacedToken(): void
	{
		$invite = [AuthTokenService::PURPOSE_INVITE];

		$reset = $this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600)->plaintext;
		$resetId = $this->service->find($reset, [AuthTokenService::PURPOSE_PASSWORD_RESET])['id'];
		$this->assertNull($this->service->consumeById($resetId, $invite));

		$this->service->issue(8, AuthTokenService::PURPOSE_INVITE, -10);
		$expiredId = array_key_last($this->db->authTokens);
		$this->assertNull($this->service->consumeById($expiredId, $invite));

		// Nová pozvánka starý token zruší — jeho id už nic nespálí.
		$old = $this->service->issue(9, AuthTokenService::PURPOSE_INVITE, 3600)->plaintext;
		$oldId = $this->service->find($old, $invite)['id'];
		$this->service->issue(9, AuthTokenService::PURPOSE_INVITE, 3600);
		$this->assertNull($this->service->consumeById($oldId, $invite));
	}

	public function testExpiredTokenIsRejected(): void
	{
		$token = $this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, -60)->plaintext;
		$purposes = [AuthTokenService::PURPOSE_PASSWORD_RESET];

		$this->assertNull($this->service->validate($token, $purposes));
		$this->assertNull($this->service->consume($token, $purposes));
	}

	public function testReissueInvalidatesPreviousToken(): void
	{
		$purposes = [AuthTokenService::PURPOSE_PASSWORD_RESET];
		$first = $this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600)->plaintext;
		$second = $this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600)->plaintext;

		$this->assertNull($this->service->validate($first, $purposes));
		$this->assertSame(7, $this->service->validate($second, $purposes));
	}

	// --- evidence (#220 D10) ---

	public function testReissueRevokesThePreviousTokenInsteadOfDeletingIt(): void
	{
		$first = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600, createdBy: 2);
		$second = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600, createdBy: 3);

		$this->assertCount(2, $this->db->authTokens);
		$old = $this->db->authTokens[$first->id];
		$this->assertNotNull($old['revoked_at']);
		$this->assertSame(AuthTokenService::REASON_REPLACED, $old['revoke_reason']);
		$this->assertSame(3, $old['revoked_by']);
		$this->assertNull($old['used_at']);

		$new = $this->db->authTokens[$second->id];
		$this->assertNull($new['revoked_at']);
		$this->assertNull($new['revoke_reason']);
		$this->assertSame(3, $new['created_by']);
	}

	public function testReissueLeavesExpiredAndUsedTokensAsTheyAre(): void
	{
		$invite = [AuthTokenService::PURPOSE_INVITE];
		$expired = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, -10);
		$used = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600);
		$this->service->consume($used->plaintext, $invite, AuthTokenService::VIA_PASSWORD);

		$this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600);

		// Prošlá zůstává prošlou, přijatá přijatou — nahrazená je jen čekající.
		$this->assertNull($this->db->authTokens[$expired->id]['revoked_at']);
		$this->assertNull($this->db->authTokens[$used->id]['revoked_at']);
	}

	public function testRevokedTokenFailsEveryValidityCheck(): void
	{
		$invite = [AuthTokenService::PURPOSE_INVITE];
		$issued = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600);

		$this->assertTrue($this->service->revoke(7, AuthTokenService::PURPOSE_INVITE, 2));

		$row = $this->db->authTokens[$issued->id];
		$this->assertSame(AuthTokenService::REASON_REVOKED, $row['revoke_reason']);
		$this->assertSame(2, $row['revoked_by']);

		$this->assertNull($this->service->find($issued->plaintext, $invite));
		$this->assertNull($this->service->validate($issued->plaintext, $invite));
		$this->assertNull($this->service->findById($issued->id, $invite));
		$this->assertNull($this->service->consume($issued->plaintext, $invite));
		$this->assertNull($this->service->consumeById($issued->id, $invite));
		$this->assertNull($this->db->authTokens[$issued->id]['used_at']);
	}

	public function testRevokeTellsWhetherAnythingWasPending(): void
	{
		$this->assertFalse($this->service->revoke(7, AuthTokenService::PURPOSE_INVITE, 2), 'nic vydaného');

		$this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600);
		$this->service->issue(8, AuthTokenService::PURPOSE_INVITE, 3600);
		$this->assertFalse($this->service->revoke(7, AuthTokenService::PURPOSE_INVITE, 2), 'jiný účel a jiný uživatel');

		$used = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600);
		$this->service->consume($used->plaintext, [AuthTokenService::PURPOSE_INVITE]);
		$this->assertFalse($this->service->revoke(7, AuthTokenService::PURPOSE_INVITE, 2), 'mezitím přijatá');

		$this->service->issue(7, AuthTokenService::PURPOSE_INVITE, -10);
		$this->assertFalse($this->service->revoke(7, AuthTokenService::PURPOSE_INVITE, 2), 'prošlá');

		$this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600);
		$this->assertTrue($this->service->revoke(7, AuthTokenService::PURPOSE_INVITE, 2));
		$this->assertFalse($this->service->revoke(7, AuthTokenService::PURPOSE_INVITE, 2), 'už zrušená');
	}

	public function testConsumeStoresHowTheTokenWasUsed(): void
	{
		$invite = [AuthTokenService::PURPOSE_INVITE];

		$byPassword = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600);
		$this->service->consume($byPassword->plaintext, $invite, AuthTokenService::VIA_PASSWORD);
		$this->assertSame('password', $this->db->authTokens[$byPassword->id]['used_via']);

		$byIdentity = $this->service->issue(8, AuthTokenService::PURPOSE_INVITE, 3600);
		$this->service->consumeById($byIdentity->id, $invite, AuthTokenService::VIA_IDENTITY);
		$this->assertSame('identity', $this->db->authTokens[$byIdentity->id]['used_via']);

		$plain = $this->service->issue(9, AuthTokenService::PURPOSE_INVITE, 3600);
		$this->service->consume($plain->plaintext, $invite);
		$this->assertNull($this->db->authTokens[$plain->id]['used_via']);
	}

	public function testPruneKeepsInvitationsAndDeletesOldPasswordResets(): void
	{
		$long = -40 * 86400;
		$oldInvite = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, $long);
		$oldReset = $this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, $long);
		$recentReset = $this->service->issue(8, AuthTokenService::PURPOSE_PASSWORD_RESET, -60);

		$this->service->prune();

		$this->assertArrayHasKey($oldInvite->id, $this->db->authTokens, 'pozvánka je evidence');
		$this->assertArrayNotHasKey($oldReset->id, $this->db->authTokens);
		$this->assertArrayHasKey($recentReset->id, $this->db->authTokens, 'prošlá krátce');
	}

	public function testChannelAndDeliveryOfAnInvitation(): void
	{
		$email = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600, 2, AuthTokenService::CHANNEL_EMAIL);
		$row = $this->db->authTokens[$email->id];
		$this->assertSame('email', $row['channel']);
		$this->assertSame('queued', $row['delivery']);
		$this->assertNotNull($row['delivery_at']);
		$this->assertSame('queued', $this->service->deliveryOf($email->id));

		$at = new \DateTimeImmutable('2026-12-21 10:15:00');
		$this->service->recordDelivery($email->id, AuthTokenService::DELIVERY_DROPPED, $at);
		$this->assertSame('dropped', $this->service->deliveryOf($email->id));
		$this->assertSame('2026-12-21 10:15:00', $this->db->authTokens[$email->id]['delivery_at']);

		// Odkaz doručení nemá.
		$link = $this->service->issue(8, AuthTokenService::PURPOSE_INVITE, 3600, 2, AuthTokenService::CHANNEL_LINK);
		$this->assertSame('link', $this->db->authTokens[$link->id]['channel']);
		$this->assertNull($this->db->authTokens[$link->id]['delivery']);
		$this->assertNull($this->service->deliveryOf($link->id));
	}

	public function testRecordDeliveryIgnoresUnknownIdAndOtherPurpose(): void
	{
		$reset = $this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600);
		$at = new \DateTimeImmutable('2026-12-21 10:15:00');

		$this->service->recordDelivery($reset->id, AuthTokenService::DELIVERY_SENT, $at);
		$this->service->recordDelivery($reset->id + 100, AuthTokenService::DELIVERY_SENT, $at);

		$this->assertNull($this->db->authTokens[$reset->id]['delivery']);
		$this->assertNull($this->service->deliveryOf($reset->id));

		$this->expectException(\InvalidArgumentException::class);
		$this->service->recordDelivery($reset->id, 'delivered', $at);
	}

	public function testPendingIsTheOneValidTokenOfTheUserAndPurpose(): void
	{
		$this->assertNull($this->service->pending(7, AuthTokenService::PURPOSE_INVITE));

		$this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600, 2, AuthTokenService::CHANNEL_EMAIL);
		$current = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600, 2, AuthTokenService::CHANNEL_LINK);

		$pending = $this->service->pending(7, AuthTokenService::PURPOSE_INVITE);
		$this->assertSame($current->id, $pending['id']);
		$this->assertSame('link', $pending['channel']);
		$this->assertSame($current->expires, $pending['expires']);
		$this->assertNull($this->service->pending(7, AuthTokenService::PURPOSE_PASSWORD_RESET));
		$this->assertNull($this->service->pending(8, AuthTokenService::PURPOSE_INVITE));

		$this->service->consume($current->plaintext, [AuthTokenService::PURPOSE_INVITE]);
		$this->assertNull($this->service->pending(7, AuthTokenService::PURPOSE_INVITE));
	}

	public function testHistoryListsTokensNewestFirstWithoutTheHash(): void
	{
		$adminId = $this->db->addUser(['login' => 'admin', 'full_name' => 'Anna Správcová']);
		$first = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600, $adminId, AuthTokenService::CHANNEL_EMAIL);
		$second = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600, null, AuthTokenService::CHANNEL_LINK);
		$this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600);
		$this->service->issue(8, AuthTokenService::PURPOSE_INVITE, 3600);

		$history = $this->service->history(7, AuthTokenService::PURPOSE_INVITE);

		$this->assertSame([$second->id, $first->id], array_column($history, 'id'));
		$this->assertSame('Anna Správcová', $history[1]['created_by_name']);
		$this->assertNull($history[0]['created_by_name']);
		$this->assertSame('replaced', $history[1]['revoke_reason']);
		foreach ($history as $row) {
			$this->assertArrayNotHasKey('token_hash', $row);
			$this->assertStringNotContainsString($first->plaintext, json_encode($row));
		}
	}

	public function testReissueKeepsOtherPurposeAndOtherUser(): void
	{
		$invite = $this->service->issue(7, AuthTokenService::PURPOSE_INVITE, 3600)->plaintext;
		$otherUser = $this->service->issue(8, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600)->plaintext;
		$this->service->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600);

		$this->assertSame(7, $this->service->validate($invite, [AuthTokenService::PURPOSE_INVITE]));
		$this->assertSame(8, $this->service->validate($otherUser, [AuthTokenService::PURPOSE_PASSWORD_RESET]));
	}
}
