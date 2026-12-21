<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Core\Auth;

use Shipard\Core\Mail\Exception\MailValidationException;
use Shipard\Core\Mail\MailOutboxService;
use Shipard\Core\Mail\MailSafetyConfig;
use Shipard\Core\Mail\MailSafetyGuard;
use Shipard\Core\Mail\OutboundMessage;
use Shipard\Core\Mail\OutboxOriginListener;
use Symfony\Component\Mime\Email;

/**
 * Fronta pošty pro testy pozvánek (služba i akce záznamu): zařazení zprávu jen zachytí, pokus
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
