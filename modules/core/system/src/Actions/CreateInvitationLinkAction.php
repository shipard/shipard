<?php

declare(strict_types=1);

namespace Shipard\Module\Core\System\Actions;

use Shipard\Core\Auth\InvitationException;
use Shipard\Core\I18n\DisplayDate;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;

/**
 * Akce **Vytvořit odkaz pozvánky** v detailu uživatele (#220 D2, D6):
 * vydá pozvánku jako odkaz (`Invitations::createLink()`), mail neposílá.
 * Dostupná vždy, ne jen pod pojistkou pošty.
 *
 * Odkaz nese token v čitelné podobě a **ukáže se jednou** — v okně
 * výsledku akce (obsah výsledku, blok `code` s tlačítkem Kopírovat).
 * Nikam se neukládá a do logu nejde; ztracený odkaz nahradí nová
 * pozvánka. Předchozí čekající pozvánku nová ruší, proto akce žádá
 * potvrzení.
 */
class CreateInvitationLinkAction extends InvitationAction
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return self::invitable($record, $context);
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return new RecordActionDescriptor(
            self::text($context, 'invitation.link.label', 'Create invitation link'),
            confirm: self::text(
                $context,
                'invitation.link.confirm',
                'A new invitation link will be created; the previous pending invitation will stop working.',
            ),
        );
    }

    public function execute(
        string $table,
        array $record,
        RecordActionInput $input,
        RecordActionContext $context,
    ): RecordActionResult {
        $baseUrl = self::baseUrl($context);

        try {
            $link = $this->invitations($context)->createLink((int) $record['id'], $context->userId, $baseUrl);
        } catch (InvitationException $e) {
            throw self::refused($e, $context);
        }

        return RecordActionResult::success(self::text(
            $context,
            'invitation.link.created',
            'The invitation link has been created.',
        ))->withContent([
            ['type' => 'code', 'text' => $link->url, 'copy' => true],
            [
                'type' => 'notice',
                'tone' => 'warning',
                'text' => self::text(
                    $context,
                    'invitation.link.notice',
                    'The link is valid until {date} and can be used once. Whoever has it gets access to the account — send it only to the user. The link will not be shown anywhere again.',
                    ['date' => (string) DisplayDate::dateTime($link->expires, $context->language)],
                ),
            ],
        ]);
    }
}
