<?php
declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Auth;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Auth\LastAdminLoginException;
use Shipard\Core\Auth\LinkResult;
use Shipard\Core\Auth\UserIdentities;
use Shipard\Core\Auth\UserIdentityNotFoundException;
use Shipard\Tests\Fixtures\Core\Auth\InMemoryAuthDb;

/**
 * Služba identit uživatelů (#44 D10, D11): připojení, odpojení, evidence
 * událostí a pojistka posledního správce.
 */
class UserIdentitiesTest extends TestCase
{
	private const ISSUER = 'https://idp.example.com/realm';

	private InMemoryAuthDb $db;
	private UserIdentities $identities;

	protected function setUp(): void
	{
		$this->db = InMemoryAuthDb::create();
		$this->identities = new UserIdentities($this->db);
	}

	private function user(array $overrides = []): int
	{
		return $this->db->addUser($overrides + [
			'login' => 'jan', 'email' => 'jan@example.com', 'password_hash' => null,
			'is_active' => 1, 'is_admin' => 0,
		]);
	}

	private function link(int $userId, string $subject = 'sub-1', string $via = UserIdentities::VIA_INVITE): LinkResult
	{
		return $this->identities->link($userId, 'shipard-id', self::ISSUER, $subject, 'ucet@example.com', $via, $userId);
	}

	// --- link ---

	public function testLinkCreatesIdentityAndLogsEvent(): void
	{
		$userId = $this->user();

		$result = $this->link($userId);

		$this->assertTrue($result->isLinked());
		$this->assertSame($userId, $result->userId);

		$identity = $this->db->identities[$result->identityId];
		$this->assertSame($userId, $identity['user_id']);
		$this->assertSame('shipard-id', $identity['provider']);
		$this->assertSame(self::ISSUER, $identity['issuer']);
		$this->assertSame('sub-1', $identity['subject']);
		$this->assertSame('ucet@example.com', $identity['email_at_link']);
		$this->assertNotEmpty($identity['created']);
		$this->assertNull($identity['last_login'], 'nová identita nemá poslední přihlášení — to zapisuje touchLogin()');

		$this->assertCount(1, $this->db->identityEvents);
		$event = array_values($this->db->identityEvents)[0];
		$this->assertSame([
			'user_id'       => $userId,
			'event'         => 'linked',
			'via'           => 'invite',
			'provider'      => 'shipard-id',
			'issuer'        => self::ISSUER,
			'subject'       => 'sub-1',
			'email'         => 'ucet@example.com',
			'actor_user_id' => $userId,
			'created'       => $identity['created'],
		], array_diff_key($event, ['id' => true]));
	}

	public function testLinkStoresEmptyEmailAsNull(): void
	{
		$userId = $this->user();

		$result = $this->identities->link($userId, 'github', self::ISSUER, 'sub-1', '', UserIdentities::VIA_CLI, null);

		$this->assertNull($this->db->identities[$result->identityId]['email_at_link']);
		$event = array_values($this->db->identityEvents)[0];
		$this->assertNull($event['email']);
		$this->assertNull($event['actor_user_id']);
		$this->assertSame('cli', $event['via']);
	}

	public function testLinkOfAccountAlreadyLinkedToTheSameUserWritesNothing(): void
	{
		$userId = $this->user();
		$first = $this->link($userId);

		$second = $this->link($userId);

		$this->assertTrue($second->isAlreadyLinked());
		$this->assertSame($first->identityId, $second->identityId);
		$this->assertSame($userId, $second->userId);
		$this->assertCount(1, $this->db->identities);
		$this->assertCount(1, $this->db->identityEvents, 'opakované připojení nezapisuje událost');
	}

	public function testLinkOfAccountTakenByAnotherUserWritesNothing(): void
	{
		$owner = $this->user();
		$other = $this->user(['login' => 'eva', 'email' => 'eva@example.com']);
		$first = $this->link($owner);

		$result = $this->link($other);

		$this->assertTrue($result->isTakenByOther());
		$this->assertSame($first->identityId, $result->identityId);
		$this->assertSame($owner, $result->userId, 'výsledek říká, komu účet patří');
		$this->assertCount(1, $this->db->identities);
		$this->assertSame($owner, $this->db->identities[$first->identityId]['user_id']);
		$this->assertCount(1, $this->db->identityEvents);
	}

	public function testLinkRejectsUnknownVia(): void
	{
		$userId = $this->user();

		$this->expectException(\InvalidArgumentException::class);
		$this->link($userId, via: 'magic');
	}

	public function testViaListMatchesTheCatalog(): void
	{
		$this->assertSame(
			self::catalogKeys('identityEventVia.jsonc'),
			UserIdentities::VIA,
			'UserIdentities::VIA a cfgItem core.system.identityEventVia musí nést tytéž hodnoty',
		);
		$this->assertSame(
			self::catalogKeys('identityEvents.jsonc'),
			[UserIdentities::EVENT_LINKED, UserIdentities::EVENT_UNLINKED],
		);
	}

	// --- touchLogin / čtení ---

	public function testTouchLoginSetsLastLogin(): void
	{
		$result = $this->link($this->user());

		$this->identities->touchLogin($result->identityId);

		$this->assertNotNull($this->db->identities[$result->identityId]['last_login']);
		$this->assertCount(1, $this->db->identityEvents, 'přihlášení není událost evidence');
	}

	public function testListForUserReturnsOnlyTheirIdentities(): void
	{
		$jan = $this->user();
		$eva = $this->user(['login' => 'eva', 'email' => 'eva@example.com']);
		$this->link($jan, 'sub-1');
		$this->link($jan, 'sub-2');
		$this->link($eva, 'sub-3');

		$this->assertSame(['sub-1', 'sub-2'], array_column($this->identities->listForUser($jan), 'subject'));
		$this->assertSame([], $this->identities->listForUser(999));
	}

	public function testListWithLoginsAddsLoginAndFiltersByIt(): void
	{
		$jan = $this->user();
		$eva = $this->user(['login' => 'eva', 'email' => 'eva@example.com']);
		$this->link($jan, 'sub-1');
		$this->link($eva, 'sub-3');

		$this->assertSame(['jan', 'eva'], array_column($this->identities->listWithLogins(), 'login'));
		$this->assertSame(['sub-3'], array_column($this->identities->listWithLogins('eva'), 'subject'));
	}

	// --- unlink ---

	public function testUnlinkDeletesIdentityLogsEventAndInvalidatesSessions(): void
	{
		$admin = $this->user(['login' => 'admin', 'is_admin' => 1, 'password_hash' => 'hash']);
		$userId = $this->user(['login' => 'eva', 'email' => 'eva@example.com']);
		$identityId = $this->link($userId)->identityId;
		$this->db->addSession(['user_id' => $userId, 'token' => 'shpd_st_a']);
		$this->db->addSession(['user_id' => $userId, 'token' => 'shpd_st_b']);
		$this->db->addSession(['user_id' => $admin, 'token' => 'shpd_st_admin']);

		$this->identities->unlink($identityId, UserIdentities::VIA_ADMIN, $admin);

		$this->assertSame([], $this->db->identities, 'odpojená identita se maže');
		$this->assertSame(['shpd_st_admin'], array_column($this->db->sessions, 'token'), 'relace uživatele padly, cizí zůstaly');

		$events = array_values($this->db->identityEvents);
		$this->assertCount(2, $events);
		$this->assertSame('unlinked', $events[1]['event']);
		$this->assertSame('admin', $events[1]['via']);
		$this->assertSame($userId, $events[1]['user_id']);
		$this->assertSame($admin, $events[1]['actor_user_id']);
		$this->assertSame('shipard-id', $events[1]['provider']);
		$this->assertSame(self::ISSUER, $events[1]['issuer']);
		$this->assertSame('sub-1', $events[1]['subject']);
		$this->assertSame('ucet@example.com', $events[1]['email'], 'e-mail odpojení = e-mail při připojení');
	}

	public function testUnlinkOfUnknownIdentityThrows(): void
	{
		$this->expectException(UserIdentityNotFoundException::class);
		$this->identities->unlink(123, UserIdentities::VIA_CLI, null);
	}

	// --- pojistka posledního správce (D11) ---

	public function testLastAdminWithoutPasswordCannotLoseTheOnlyIdentity(): void
	{
		$admin = $this->user(['is_admin' => 1]);
		$identityId = $this->link($admin)->identityId;
		$this->db->addSession(['user_id' => $admin, 'token' => 'shpd_st_a']);

		try {
			$this->identities->unlink($identityId, UserIdentities::VIA_ADMIN, $admin);
			$this->fail('Expected LastAdminLoginException');
		} catch (LastAdminLoginException $e) {
			$this->assertSame($admin, $e->userId);
		}

		$this->assertCount(1, $this->db->identities, 'identita zůstává');
		$this->assertCount(1, $this->db->sessions, 'relace zůstávají');
		$this->assertCount(1, $this->db->identityEvents, 'odmítnuté odpojení se nezapisuje');
	}

	public function testLastAdminWithPasswordMayUnlink(): void
	{
		$admin = $this->user(['is_admin' => 1, 'password_hash' => 'hash']);
		$identityId = $this->link($admin)->identityId;

		$this->identities->unlink($identityId, UserIdentities::VIA_ADMIN, $admin);

		$this->assertSame([], $this->db->identities);
	}

	public function testLastAdminWithAnotherIdentityMayUnlink(): void
	{
		$admin = $this->user(['is_admin' => 1]);
		$identityId = $this->link($admin, 'sub-1')->identityId;
		$this->link($admin, 'sub-2');

		$this->identities->unlink($identityId, UserIdentities::VIA_ADMIN, $admin);

		$this->assertSame(['sub-2'], array_column($this->db->identities, 'subject'));
	}

	public function testAdminWithAnotherActiveAdminMayUnlink(): void
	{
		$admin = $this->user(['is_admin' => 1]);
		$this->user(['login' => 'druhy', 'is_admin' => 1, 'password_hash' => 'hash']);
		$identityId = $this->link($admin)->identityId;

		$this->identities->unlink($identityId, UserIdentities::VIA_ADMIN, $admin);

		$this->assertSame([], $this->db->identities);
	}

	public function testInactiveAdminMayUnlink(): void
	{
		$this->user(['login' => 'aktivni', 'is_admin' => 1, 'password_hash' => 'hash']);
		$inactive = $this->user(['login' => 'byvaly', 'is_admin' => 1, 'is_active' => 0]);
		$identityId = $this->link($inactive)->identityId;

		$this->identities->unlink($identityId, UserIdentities::VIA_CLI, null);

		$this->assertSame([], $this->db->identities);
	}

	public function testNonAdminMayLoseTheOnlyIdentity(): void
	{
		$userId = $this->user();
		$identityId = $this->link($userId)->identityId;

		$this->identities->unlink($identityId, UserIdentities::VIA_CLI, null);

		$this->assertSame([], $this->db->identities);
	}

	/** @return list<string> klíče katalogu modulu core.system v pořadí souboru */
	private static function catalogKeys(string $file): array
	{
		$path = dirname(__DIR__, 4) . '/modules/core/system/config/' . $file;
		$data = \Shipard\Core\Utils\JsoncParser::parse((string) file_get_contents($path));

		return array_map('strval', array_keys($data));
	}
}
