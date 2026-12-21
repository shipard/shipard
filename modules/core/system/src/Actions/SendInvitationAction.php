<?php

declare(strict_types=1);

namespace Shipard\Module\Core\System\Actions;

use Shipard\Core\Auth\AuthTokenService;
use Shipard\Core\Auth\InvitationException;
use Shipard\Core\Auth\Invitations;
use Shipard\Core\Mail\Exception\MailValidationException;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionDescriptor;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionResult;
use Shipard\Core\RecordAction\RecordActionValidationException;

/**
 * Akce **Poslat pozvánku** v detailu uživatele (#220 D3, D6): pozvánka
 * e-mailem přes `Invitations::send()`.
 *
 * Akce zná výslednou pojistku odchozí pošty zdroje dat: když s adresou
 * uživatele něco udělá, řekne to předem potvrzením (pozvánka nedorazí /
 * půjde jinam) a výsledek pak říká, co se stalo doopravdy — podle stavu
 * doručení, který na pozvánku zapsala fronta pošty. Pojistku neobchází
 * (D1); pod ní pozvánku předá akce Vytvořit odkaz pozvánky.
 */
class SendInvitationAction extends InvitationAction
{
    public function available(string $table, array $record, RecordActionContext $context): bool
    {
        return self::invitable($record, $context);
    }

    public function describe(string $table, array $record, RecordActionContext $context): RecordActionDescriptor
    {
        return new RecordActionDescriptor(
            self::text($context, 'invitation.send.label', 'Send invitation'),
            confirm: $this->safetyWarning($record, $context),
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
            $delivery = $this->invitations($context)->send((int) $record['id'], $context->userId, $baseUrl);
        } catch (InvitationException $e) {
            throw self::refused($e, $context);
        } catch (MailValidationException) {
            throw RecordActionValidationException::form(self::text(
                $context,
                'invitation.send.mailNotConfigured',
                'Outbound mail is not set up on this data source, the invitation cannot be sent. You can create an invitation link instead.',
            ));
        }

        return match ($delivery->delivery) {
            AuthTokenService::DELIVERY_SENT => RecordActionResult::success(self::text(
                $context,
                'invitation.send.sent',
                'The invitation has been sent to {email}.',
                ['email' => $delivery->email],
            )),
            AuthTokenService::DELIVERY_REDIRECTED => RecordActionResult::info(self::text(
                $context,
                'invitation.send.redirected',
                'The mail safety redirected the invitation to {address}.',
                ['address' => (string) $delivery->redirectedTo],
            )),
            AuthTokenService::DELIVERY_DROPPED => RecordActionResult::warning(self::text(
                $context,
                'invitation.send.dropped',
                'The mail safety held the invitation back, it will not reach the user. Use Create invitation link.',
            )),
            default => RecordActionResult::info(self::text(
                $context,
                'invitation.send.queued',
                'The invitation is waiting in the outbound mail queue.',
            )),
        };
    }

    /**
     * Text potvrzení, když pojistka pošty s pozvánkou na adresu uživatele
     * něco udělá; bez zásahu pojistky akce potvrzení nemá.
     *
     * @param array<string, mixed> $record
     */
    private function safetyWarning(array $record, RecordActionContext $context): ?string
    {
        if ($context->dsConfig === null) {
            return null;
        }

        $safety = Invitations::safetyFor((string) ($record['email'] ?? ''), $context->serverConfig, $context->dsConfig);
        if ($safety->isDropped()) {
            return self::text(
                $context,
                'invitation.send.confirmDropped',
                'The mail safety on this data source holds mail back. The invitation will not reach the user. You can create a link with Create invitation link and hand it over another way.',
            );
        }
        if ($safety->isRedirected()) {
            return self::text(
                $context,
                'invitation.send.confirmRedirected',
                'The mail safety will redirect the invitation to {address}.',
                ['address' => (string) $safety->redirectTo],
            );
        }

        return null;
    }
}
