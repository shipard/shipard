<?php

declare(strict_types=1);

namespace Shipard\Core\Auth;

/**
 * Odkaz pozvánky vydaný bez e-mailu (#220 D2). `url` nese plaintext tokenu
 * — ukáže se jednou a nikam se neukládá ani neloguje.
 */
final readonly class InvitationLink
{
    /** @param string $expires Konec platnosti, místní čas zdroje dat (`Y-m-d H:i:s`). */
    public function __construct(
        #[\SensitiveParameter]
        public string $url,
        public string $expires,
    ) {
    }
}
