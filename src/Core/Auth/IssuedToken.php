<?php

declare(strict_types=1);

namespace Shipard\Core\Auth;

/**
 * Právě vydaný jednorázový token ({@see AuthTokenService::issue()}): id
 * řádku, konec platnosti a **plaintext** — jediné místo, kde plaintext
 * existuje. Objekt se nikam neukládá ani nepředává dál než k sestavení
 * odkazu; kdo si token potřebuje pamatovat, pamatuje si `id`.
 */
final readonly class IssuedToken
{
    /** @param string $expires Konec platnosti, místní čas zdroje dat (`Y-m-d H:i:s`). */
    public function __construct(
        public int $id,
        #[\SensitiveParameter]
        public string $plaintext,
        public string $expires,
    ) {
    }
}
