<?php

declare(strict_types=1);

namespace Shipard\Core\Auth;

/**
 * Jak dopadla pozvánka e-mailem (#220 D3): stav doručení z řádku tokenu po
 * synchronním pokusu o odeslání (`AuthTokenService::DELIVERY_*`), adresa
 * pozvaného a u přesměrování adresa, na kterou pojistka pošty zprávu
 * poslala.
 */
final readonly class InvitationDelivery
{
    public function __construct(
        public int $tokenId,
        public string $delivery,
        public string $email,
        public ?string $redirectedTo = null,
    ) {
    }
}
