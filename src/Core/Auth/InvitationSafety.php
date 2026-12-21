<?php

declare(strict_types=1);

namespace Shipard\Core\Auth;

use Shipard\Core\Mail\MailSafetyResult;

/**
 * Co výsledná pojistka pošty zdroje dat udělá s pozvánkou na danou adresu
 * (#220 D3) — `action` je `MailSafetyResult::ACTION_*`, u přesměrování
 * s cílem.
 */
final readonly class InvitationSafety
{
    public function __construct(
        public string $action,
        public ?string $redirectTo = null,
    ) {
    }

    /** Pozvánka dojde pozvanému beze změny. */
    public function isNone(): bool
    {
        return $this->action === MailSafetyResult::ACTION_NONE;
    }

    /** Pozvánka neodejde vůbec. */
    public function isDropped(): bool
    {
        return $this->action === MailSafetyResult::ACTION_DROPPED;
    }

    /** Pozvánka půjde na jinou adresu. */
    public function isRedirected(): bool
    {
        return $this->action === MailSafetyResult::ACTION_REDIRECTED;
    }
}
