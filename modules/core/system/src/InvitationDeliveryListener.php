<?php

declare(strict_types=1);

namespace Shipard\Module\Core\System;

use Shipard\Core\Auth\AuthTokenService;
use Shipard\Core\Auth\Invitations;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Mail\MailSafetyResult;
use Shipard\Core\Mail\OutboxOriginListener;

/**
 * Posluchač výsledku transportu pro pozvánky e-mailem (#220 D8): zpráva
 * pozvánky nese `origin_ref` `auth:invitation:<id tokenu>` a co se s ní ve
 * frontě stalo, se zapíše na řádek tokenu — historie pozvánek tak ví, jestli
 * pozvánka odešla, šla jinam, nebo ji zachytila pojistka pošty.
 *
 * „Odesláno“ z fronty znamená i přesměrováno a zachyceno — rozlišuje to
 * výsledek pojistky. Neznámé id tokenu ani token jiného účelu nejsou chyba:
 * zápis se prostě nikam netrefí.
 */
final class InvitationDeliveryListener implements OutboxOriginListener
{
    private readonly AuthTokenService $tokens;

    public function __construct(DataSourceConnection $db)
    {
        $this->tokens = new AuthTokenService($db);
    }

    public function outboxStateChanged(
        string $originRef,
        int $outboxId,
        string $state,
        \DateTimeImmutable $at,
        ?string $error = null,
        ?MailSafetyResult $safety = null,
    ): void {
        if (!str_starts_with($originRef, Invitations::ORIGIN_REF_PREFIX)) {
            return;
        }
        $tokenId = substr($originRef, strlen(Invitations::ORIGIN_REF_PREFIX));
        if ($tokenId === '' || !ctype_digit($tokenId)) {
            return;
        }

        $delivery = match ($state) {
            self::STATE_SENT => match ($safety?->action) {
                MailSafetyResult::ACTION_REDIRECTED => AuthTokenService::DELIVERY_REDIRECTED,
                MailSafetyResult::ACTION_DROPPED    => AuthTokenService::DELIVERY_DROPPED,
                default                             => AuthTokenService::DELIVERY_SENT,
            },
            self::STATE_FAILED   => AuthTokenService::DELIVERY_FAILED,
            self::STATE_REQUEUED => AuthTokenService::DELIVERY_QUEUED,
            default              => null,
        };
        if ($delivery === null) {
            return;
        }

        $this->tokens->recordDelivery((int) $tokenId, $delivery, $at);
    }
}
