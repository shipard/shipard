<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Auth\AuthTokenService;
use Shipard\Core\Mail\MailSafetyResult;
use Shipard\Core\Mail\OutboxOriginListener;
use Shipard\Module\Core\System\InvitationDeliveryListener;
use Shipard\Tests\Fixtures\Core\Auth\InMemoryAuthDb;
use Symfony\Component\Mime\Email;

class InvitationDeliveryListenerTest extends TestCase
{
	private InMemoryAuthDb $db;
	private InvitationDeliveryListener $listener;
	private int $tokenId;

	protected function setUp(): void
	{
		$this->db = InMemoryAuthDb::create();
		$this->listener = new InvitationDeliveryListener($this->db);
		$this->tokenId = (new AuthTokenService($this->db))->issue(
			7,
			AuthTokenService::PURPOSE_INVITE,
			3600,
			2,
			AuthTokenService::CHANNEL_EMAIL,
		)->id;
	}

	private function at(): \DateTimeImmutable
	{
		return new \DateTimeImmutable('2026-12-21 09:30:00');
	}

	private static function safety(string $action, ?string $target = null): MailSafetyResult
	{
		return new MailSafetyResult($action, new Email(), $target);
	}

	/** @return array<string, array{string, ?MailSafetyResult, string}> */
	public static function states(): array
	{
		return [
			'odesláno bez výsledku pojistky' => [OutboxOriginListener::STATE_SENT, null, 'sent'],
			'odesláno, pojistka nezasáhla'   => [
				OutboxOriginListener::STATE_SENT, self::safety(MailSafetyResult::ACTION_NONE), 'sent',
			],
			'přesměrováno' => [
				OutboxOriginListener::STATE_SENT,
				self::safety(MailSafetyResult::ACTION_REDIRECTED, 'testy@firma.example'),
				'redirected',
			],
			'zachyceno' => [
				OutboxOriginListener::STATE_SENT, self::safety(MailSafetyResult::ACTION_DROPPED), 'dropped',
			],
			'selhalo'          => [OutboxOriginListener::STATE_FAILED, null, 'failed'],
			'zpět ve frontě'   => [OutboxOriginListener::STATE_REQUEUED, null, 'queued'],
		];
	}

	#[DataProvider('states')]
	public function testQueueResultIsWrittenToTheInvitationToken(
		string $state,
		?MailSafetyResult $safety,
		string $delivery,
	): void {
		// Výchozí stav vydaného tokenu je `queued` — ať je změna vidět.
		$this->db->authTokens[$this->tokenId]['delivery'] = 'failed';
		$this->db->authTokens[$this->tokenId]['delivery_at'] = '2026-12-20 08:00:00';

		$this->listener->outboxStateChanged(
			'auth:invitation:' . $this->tokenId,
			31,
			$state,
			$this->at(),
			$state === OutboxOriginListener::STATE_FAILED ? 'Connection refused' : null,
			$safety,
		);

		$this->assertSame($delivery, $this->db->authTokens[$this->tokenId]['delivery']);
		$this->assertSame('2026-12-21 09:30:00', $this->db->authTokens[$this->tokenId]['delivery_at']);
	}

	/** @return array<string, array{string}> */
	public static function foreignRefs(): array
	{
		return [
			'starší pozvánka podle uživatele' => ['auth:invite:%d'],
			'obnova hesla'                    => ['auth:password_reset:%d'],
			'odeslaná pošta'                  => ['sentMessage:%d'],
			'id není číslo'                   => ['auth:invitation:abc'],
			'prázdné id'                      => ['auth:invitation:'],
			'id s příponou'                   => ['auth:invitation:%d:x'],
		];
	}

	#[DataProvider('foreignRefs')]
	public function testOtherOriginsChangeNothing(string $pattern): void
	{
		$this->listener->outboxStateChanged(
			sprintf($pattern, $this->tokenId),
			31,
			OutboxOriginListener::STATE_SENT,
			$this->at(),
		);

		$this->assertSame('queued', $this->db->authTokens[$this->tokenId]['delivery']);
	}

	public function testUnknownTokenAndTokenOfAnotherPurposeAreIgnoredWithoutAnError(): void
	{
		$resetId = (new AuthTokenService($this->db))->issue(7, AuthTokenService::PURPOSE_PASSWORD_RESET, 3600)->id;

		$this->listener->outboxStateChanged('auth:invitation:9999', 31, OutboxOriginListener::STATE_SENT, $this->at());
		$this->listener->outboxStateChanged(
			'auth:invitation:' . $resetId,
			31,
			OutboxOriginListener::STATE_SENT,
			$this->at(),
		);

		$this->assertNull($this->db->authTokens[$resetId]['delivery']);
		$this->assertSame('queued', $this->db->authTokens[$this->tokenId]['delivery']);
	}

	public function testUnknownQueueStateIsIgnored(): void
	{
		$this->listener->outboxStateChanged(
			'auth:invitation:' . $this->tokenId,
			31,
			'sending',
			$this->at(),
		);

		$this->assertSame('queued', $this->db->authTokens[$this->tokenId]['delivery']);
	}
}
