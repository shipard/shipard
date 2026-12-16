<?php
declare(strict_types=1);

namespace Shipard\Core\Auth;

/**
 * Ověřená identita z validovaného `id_token`. Klíčem uživatele je vždy
 * dvojice (issuer, subject) — e-mail se u IdP může měnit.
 */
final readonly class OidcIdentity
{
	public function __construct(
		public string $issuer,
		public string $subject,
		public ?string $email,
		public bool $emailVerified,
		public ?string $name,
	) {}

	/**
	 * Podoba pro transakci čekající na potvrzení připojení (#44 D17).
	 *
	 * @return array{issuer: string, subject: string, email: ?string, emailVerified: bool, name: ?string}
	 */
	public function toArray(): array
	{
		return [
			'issuer'        => $this->issuer,
			'subject'       => $this->subject,
			'email'         => $this->email,
			'emailVerified' => $this->emailVerified,
			'name'          => $this->name,
		];
	}

	/** @param array<string, mixed> $data výstup {@see toArray()} */
	public static function fromArray(array $data): self
	{
		return new self(
			(string) $data['issuer'],
			(string) $data['subject'],
			$data['email'] ?? null,
			(bool) ($data['emailVerified'] ?? false),
			$data['name'] ?? null,
		);
	}
}
