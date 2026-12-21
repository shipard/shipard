<?php

declare(strict_types=1);

namespace Shipard\Module\Core\System\Actions;

use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;

/**
 * Akce **Zrušit pozvánku** v detailu uživatele (#220 D4, D6): čekající
 * pozvánka přestane platit (`Invitations::revoke()`), odkaz z e-mailu ani
 * předaný odkaz pak nejde použít. Pozvánka zůstává v evidenci jako Zrušená.
 *
 * Jen u uživatele s čekající platnou pozvánkou — i neaktivního (pozvánku
 * jde zrušit i účtu, který mezitím někdo vypnul).
 */
class RevokeInvitationAction extends InvitationAction
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        $userId = (int) ($record['id'] ?? 0);

        return $userId > 0 && $this->invitations($context)?->pending($userId) !== null;
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return new RecordActionDescriptor(
            self::text($context, 'invitation.revoke.label', 'Revoke invitation'),
            RecordActionDescriptor::DANGER,
            confirm: self::text(
                $context,
                'invitation.revoke.confirm',
                'The invitation will stop working. Neither the link from the e-mail nor a link handed over can be used any more.',
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        // Mezi vykreslením detailu a provedením ji pozvaný přijal, nebo
        // prošla — není co rušit.
        if (!$this->invitations($context)?->revoke((int) ($record['id'] ?? 0), $context->userId)) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'invitation.revoke.nothing',
                'The user has no pending invitation any more.',
            ));
        }

        return RecordActionResult::success(self::text(
            $context,
            'invitation.revoke.done',
            'The invitation has been revoked.',
        ));
    }
}
