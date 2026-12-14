<?php

declare(strict_types=1);

namespace Shipard\Core\Auth;

/** Identita s daným id neexistuje — typicky ji mezitím odpojil někdo jiný. */
final class UserIdentityNotFoundException extends \RuntimeException
{
    public function __construct(public readonly int $identityId)
    {
        parent::__construct("User identity {$identityId} not found");
    }
}
