<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Auth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Auth\AuthTokenService;
use Shipard\Core\Auth\InvitationException;
use Shipard\Core\Auth\Invitations;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Config\ServerConfig;
use Shipard\Core\Mail\Exception\MailValidationException;
use Shipard\Core\Mail\MailOutboxService;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Mail\MailSafetyGuard;
use Shipard\Core\Mail\OutboundMessage;
use Shipard\Core\Mail\OutboxOriginListener;
use Shipard\Module\Core\System\InvitationDeliveryListener;
use Shipard\Tests\Fixtures\Core\Auth\InMemoryAuthDb;
use Symfony\Component\Mime\Email;

/**
 * Fronta pošty pro test pozvánek: zařazení zprávu jen zachytí, pokus
 * o odeslání udělá to, co skutečná fronta po odeslání — uplatní pojistku
 * pošty zdroje dat a výsledek ohlásí posluchači pozvánek. Síť ani tabulka
 * fronty nejsou potřeba; cestu fronty samotné hlídá `MailOutboxServiceTest`.
 */
class InvitationQueue extends MailOutboxService
{
	/** @var list<OutboundMessage> */
	public array $queued = [];

	public ?MailSafetyConfig $safety = null;
	public ?OutboxOriginListener $listener = null;

	/** Zařazení selže (chybí `mail.defaultFrom`). */
	public bool $rejects = false;

	/** Pokus o odeslání se nekoná (fronta zprávu jen drží). */
	public bool $holds = false;

	/** Stav tabulky tokenů ve chvíli pokusu o odeslání — pokus běží až po transakci. */
	public ?int $tokensAtSend = null;

	public static function create(): self
	{
		/** @var self $queue */
		$queue = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		return $queue;
	}

	public function enqueue(OutboundMessage $message, ?\DateTimeImmutable $now = null): int
	{
		if ($this->rejects) {
			throw new MailValidationException("No 'from' address and no mail.defaultFrom configured");
		}
		$this->queued[] = $message;
		return count($this->queued);
	}

	public function sendNow(int $id, ?\DateTimeImmutable $now = null): void
	{
		if ($this->holds) {
			return;
		}
		$message = $this->queued[$id - 1];
		$result = MailSafetyGuard::apply((new Email())->to($message->to), $this->safety ?? MailSafetyConfig::off());
		$this->listener?->outboxStateChanged(
			(string) $message->originRef,
			$id,
			OutboxOriginListener::STATE_SENT,
			new \DateTimeImmutable('2026-12-21 09:30:00'),
			null,
			$result,
		);
	}
}

class InvitationsTest extends TestCase
{
	private const DS_ID = 'abcd-efgh-ijkl-mnop';

	private InMemoryAuthDb $db;
	private InvitationQueue $queue;
	private string $dir;
	private int $adminId;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/shpd-invitations-test-' . uniqid();
		mkdir($this->dir . '/ds/config', 0755, true);

		$this->db = InMemoryAuthDb::create();
		$this->queue = InvitationQueue::create();
		$this->queue->listener = new InvitationDeliveryListener($this->db);
		$this->adminId = $this->addUser(['login' => 'admin', 'full_name' => 'Anna Správcová', 'is_admin' => 1]);
	}

	protected function tearDown(): void
	{
		@unlink($this->dir . '/ds/config/main.json');
		@unlink($this->dir . '/server.json');
		@rmdir($this->dir . '/ds/config');
		@rmdir($this->dir . '/ds');
		@rmdir($this->dir);
	}

	/** @param array<string, mixed> $row */
	private function addUser(array $row = []): int
	{
		return $this->db->addUser($row + [
			'login' => 'novy', 'email' => 'novy@example.com', 'full_name' => 'Nový Uživatel',
			'is_active' => 1, 'is_admin' => 0, 'is_system' => 0, 'password_hash' => null,
		]);
	}

	/**
	 * @param ?array<string, mixed> $serverSafety sekce `mail.safety` produkčního serveru
	 * @param array<string, mixed> $main přídavné klíče `main.json`
	 */
	private function invitations(?array $serverSafety = null, array $main = []): Invitations
	{
		file_put_contents($this->dir . '/ds/config/main.json', json_encode($main + [
			'id'              => self::DS_ID,
			'name'            => 'Test DS',
			'database_name'   => 'test_db',
			'database_user'   => 'test_user',
			'created'         => '2026-01-01 00:00:00',
			'defaultLanguage' => 'cs',
		]));
		file_put_contents($this->dir . '/server.json', json_encode([
			'host' => 'localhost', 'port' => 3306, 'admin_user' => 'x', 'admin_password' => 'x',
			'mode' => 'production',
		] + ($serverSafety === null ? [] : ['mail' => ['safety' => $serverSafety]])));

		$dsConfig = new DataSourceConfig($this->dir . '/ds');
		$serverConfig = new ServerConfig($this->dir . '/server.json');
		$serverConfig->load();
		$this->queue->safety = MailSafetyConfig::forDataSource(MailSafetyConfig::forServer($serverConfig), $dsConfig);

		return new Invitations($this->db, $dsConfig, $serverConfig, $this->queue);
	}

	/** @return array<string, mixed> */
	private function tokenRow(int $tokenId): array
	{
		return $this->db->authTokens[$tokenId];
	}

	// --- koho lze pozvat ---

	/** @return array<string, array{?array<string, mixed>, string}> */
	public static function uninvitableUsers(): array
	{
		return [
			'neexistuje'     => [null, InvitationException::USER_NOT_FOUND],
			'neaktivní'      => [['is_active' => 0], InvitationException::USER_NOT_ACTIVE],
			'systémový'      => [['is_system' => 1], InvitationException::USER_NOT_ACTIVE],
			'bez e-mailu'    => [['email' => null], InvitationException::NO_EMAIL],
			'prázdný e-mail' => [['email' => '  '], InvitationException::NO_EMAIL],
		];
	}

	/** @param ?array<string, mixed> $row */
	#[DataProvider('uninvitableUsers')]
	public function testNeitherMailNorLinkIsIssuedForAUserWhoCannotBeInvited(?array $row, string $reason): void
	{
		$userId = $row === null ? 9999 : $this->addUser($row);
		$invitations = $this->invitations();

		foreach (['send', 'createLink'] as $method) {
			try {
				$invitations->{$method}($userId, $this->adminId, 'https://shipard.example');
				$this->fail("{$method}() should refuse the user");
			} catch (InvitationException $e) {
				$this->assertSame($reason, $e->reason);
			}
		}

		$this->assertCount(0, $this->db->authTokens);
		$this->assertCount(0, $this->queue->queued);
	}

	// --- pozvánka e-mailem ---

	public function testSendQueuesTheMailWithTheTokenIdAsItsOrigin(): void
	{
		$userId = $this->addUser();

		$delivery = $this->invitations()->send($userId, $this->adminId, 'https://shipard.example/' . self::DS_ID);

		$this->assertSame('sent', $delivery->delivery);
		$this->assertSame('novy@example.com', $delivery->email);
		$this->assertNull($delivery->redirectedTo);

		$this->assertCount(1, $this->queue->queued);
		$message = $this->queue->queued[0];
		$this->assertSame('novy@example.com', $message->to);
		$this->assertSame('core.system', $message->originModule);
		$this->assertSame('auth:invitation:' . $delivery->tokenId, $message->originRef);
		$this->assertSame(MailOutboxService::PRIORITY_HIGH, $message->priority);
		$this->assertSame($this->adminId, $message->createdBy);
		// Odkaz s tokenem ve frontě po odeslání nezůstává (#220 D5).
		$this->assertTrue($message->transientBody);
		$this->assertStringContainsString(
			'https://shipard.example/' . self::DS_ID . '/app/?auth_action=invite&token=shpd_pt_',
			(string) $message->bodyText,
		);

		$row = $this->tokenRow($delivery->tokenId);
		$this->assertSame(AuthTokenService::PURPOSE_INVITE, $row['purpose']);
		$this->assertSame($userId, $row['user_id']);
		$this->assertSame($this->adminId, $row['created_by']);
		$this->assertSame('email', $row['channel']);
		$this->assertSame('sent', $row['delivery']);
		$this->assertSame('2026-12-21 09:30:00', $row['delivery_at']);
	}

	/** @return array<string, array{?array<string, mixed>, array<string, mixed>, string, ?string}> */
	public static function safetyCases(): array
	{
		return [
			'pojistka vypnutá' => [null, [], 'sent', null],
			'přesměrování' => [
				['mode' => 'redirect', 'redirectTo' => 'testy@firma.example'], [], 'redirected', 'testy@firma.example',
			],
			'allowlist — povolená adresa' => [
				['mode' => 'allowlist', 'allow' => ['@example.com']], [], 'sent', null,
			],
			'allowlist — nepovolená adresa bez cíle' => [
				['mode' => 'allowlist', 'allow' => ['@jinde.example']], [], 'dropped', null,
			],
			'allowlist — nepovolená adresa s cílem' => [
				['mode' => 'allowlist', 'allow' => ['@jinde.example'], 'redirectTo' => 'testy@firma.example'],
				[], 'redirected', 'testy@firma.example',
			],
			'zachycení' => [['mode' => 'drop'], [], 'dropped', null],
			'pojistka zdroje dat' => [null, ['mail' => ['safety' => ['mode' => 'drop']]], 'dropped', null],
			'režim převodu' => [null, ['conversion' => true], 'dropped', null],
		];
	}

	/**
	 * @param ?array<string, mixed> $serverSafety
	 * @param array<string, mixed> $main
	 */
	#[DataProvider('safetyCases')]
	public function testDeliveryFollowsTheMailSafetyOfTheDataSource(
		?array $serverSafety,
		array $main,
		string $expected,
		?string $redirectedTo,
	): void {
		$userId = $this->addUser();

		$delivery = $this->invitations($serverSafety, $main)->send($userId, $this->adminId, 'https://shipard.example');

		$this->assertSame($expected, $delivery->delivery);
		$this->assertSame($redirectedTo, $delivery->redirectedTo);
		$this->assertSame($expected, $this->tokenRow($delivery->tokenId)['delivery']);
		// Pozvánka je platná, ať se s e-mailem stalo cokoli — předá ji odkaz.
		$this->assertSame($delivery->tokenId, $this->invitations($serverSafety, $main)->pending($userId)['id']);
	}

	/**
	 * @param ?array<string, mixed> $serverSafety
	 * @param array<string, mixed> $main
	 */
	#[DataProvider('safetyCases')]
	public function testSafetyForTellsBeforehandWhatTheQueueWillDo(
		?array $serverSafety,
		array $main,
		string $expected,
		?string $redirectedTo,
	): void {
		$this->invitations($serverSafety, $main);
		$serverConfig = new ServerConfig($this->dir . '/server.json');
		$serverConfig->load();

		$safety = Invitations::safetyFor('novy@example.com', $serverConfig, new DataSourceConfig($this->dir . '/ds'));

		$this->assertSame($expected === 'sent', $safety->isNone());
		$this->assertSame($expected === 'redirected', $safety->isRedirected());
		$this->assertSame($expected === 'dropped', $safety->isDropped());
		$this->assertSame($redirectedTo, $safety->redirectTo);
	}

	public function testMailThatStaysInTheQueueIsQueued(): void
	{
		$userId = $this->addUser();
		$this->queue->holds = true;

		$delivery = $this->invitations()->send($userId, $this->adminId, 'https://shipard.example');

		$this->assertSame('queued', $delivery->delivery);
		$this->assertSame('queued', $this->tokenRow($delivery->tokenId)['delivery']);
	}

	public function testMailThatCannotBeQueuedLeavesThePreviousInvitationValid(): void
	{
		$userId = $this->addUser();
		$invitations = $this->invitations();
		$first = $invitations->send($userId, $this->adminId, 'https://shipard.example');

		$this->queue->rejects = true;
		try {
			$invitations->send($userId, $this->adminId, 'https://shipard.example');
			$this->fail('MailValidationException expected');
		} catch (MailValidationException) {
		}

		// Vydání tokenu a zařazení zprávy jsou jedna transakce: v evidenci
		// nic nepřibylo a první pozvánka platí dál.
		$this->assertCount(1, $this->db->authTokens);
		$this->assertNull($this->tokenRow($first->tokenId)['revoked_at']);
		$this->assertSame($first->tokenId, $invitations->pending($userId)['id']);
	}

	// --- pozvánka odkazem ---

	/** @return array<string, array{string}> */
	public static function baseUrls(): array
	{
		return [
			'adresování cestou'  => ['https://shipard.example/' . self::DS_ID],
			'adresování doménou' => ['https://firma.shipard.example'],
		];
	}

	#[DataProvider('baseUrls')]
	public function testCreateLinkReturnsTheUrlAndSendsNoMail(string $baseUrl): void
	{
		$userId = $this->addUser();

		$link = $this->invitations(['mode' => 'drop'])->createLink($userId, $this->adminId, $baseUrl);

		$this->assertCount(0, $this->queue->queued);
		$this->assertStringStartsWith($baseUrl . '/app/?auth_action=invite&token=shpd_pt_', $link->url);

		$this->assertCount(1, $this->db->authTokens);
		$row = array_values($this->db->authTokens)[0];
		$this->assertSame('link', $row['channel']);
		$this->assertNull($row['delivery']);
		$this->assertSame($this->adminId, $row['created_by']);
		$this->assertSame($row['expires'], $link->expires);

		// Token z odkazu je platný token pozvánky.
		parse_str((string) parse_url($link->url, PHP_URL_QUERY), $query);
		$this->assertSame(
			$userId,
			(new AuthTokenService($this->db))->validate($query['token'], [AuthTokenService::PURPOSE_INVITE]),
		);
	}

	public function testANewInvitationReplacesThePendingOneWhateverTheChannel(): void
	{
		$userId = $this->addUser();
		$invitations = $this->invitations();

		$mail = $invitations->send($userId, $this->adminId, 'https://shipard.example');
		$invitations->createLink($userId, $this->adminId, 'https://shipard.example');

		$this->assertSame('replaced', $this->tokenRow($mail->tokenId)['revoke_reason']);
		$this->assertSame('link', $invitations->pending($userId)['channel']);
	}

	// --- zrušení a historie ---

	public function testRevokeEndsThePendingInvitation(): void
	{
		$userId = $this->addUser();
		$invitations = $this->invitations();
		$link = $invitations->createLink($userId, $this->adminId, 'https://shipard.example');
		parse_str((string) parse_url($link->url, PHP_URL_QUERY), $query);

		$this->assertTrue($invitations->revoke($userId, $this->adminId));

		$this->assertNull($invitations->pending($userId));
		$this->assertNull(
			(new AuthTokenService($this->db))->validate($query['token'], [AuthTokenService::PURPOSE_INVITE]),
		);
		$row = array_values($this->db->authTokens)[0];
		$this->assertSame('revoked', $row['revoke_reason']);
		$this->assertSame($this->adminId, $row['revoked_by']);

		$this->assertFalse($invitations->revoke($userId, $this->adminId), 'nic čekajícího');
	}

	public function testHistoryListsInvitationsWithoutTheTokenHash(): void
	{
		$userId = $this->addUser();
		$invitations = $this->invitations();
		$mail = $invitations->send($userId, $this->adminId, 'https://shipard.example');
		$link = $invitations->createLink($userId, $this->adminId, 'https://shipard.example');
		// Obnova hesla do historie pozvánek nepatří.
		(new AuthTokenService($this->db))->issue($userId, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600);

		$history = $invitations->history($userId);

		$this->assertCount(2, $history);
		$this->assertSame(['link', 'email'], array_column($history, 'channel'));
		$this->assertSame('Anna Správcová', $history[0]['created_by_name']);
		$this->assertSame('sent', $history[1]['delivery']);
		$this->assertSame('replaced', $history[1]['revoke_reason']);
		$this->assertSame($mail->tokenId, $history[1]['id']);

		$encoded = (string) json_encode($history);
		$this->assertStringNotContainsString('token_hash', $encoded);
		$this->assertStringNotContainsString('shpd_pt_', $encoded);
		foreach ($this->db->authTokens as $row) {
			$this->assertStringNotContainsString($row['token_hash'], $encoded);
		}
		$this->assertStringContainsString('shpd_pt_', $link->url);
	}
}
