<?php

declare(strict_types=1);

namespace Shipard\Module\Core\Mail\Sent;

use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Mail\MailSafetyResult;
use Shipard\Core\Mail\OutboxOriginListener;

/**
 * Propisuje výsledek transportu do odeslané zprávy (#90 D43): stav, čas
 * a počet odeslání, nebo poslední chybu. Úklid fronty tak historii nevezme.
 * U odeslané zprávy i zásah pojistky odchozí pošty (#95 D6).
 * Deklarovaný v `module.jsonc` (`mailOutboxListeners`) pro `origin_ref`
 * s prefixem `sentMessage:`; fronta ho vytváří jen se spojením.
 */
final class SentMessageOutboxListener implements OutboxOriginListener
{
    private readonly SentMessageStore $store;

    public function __construct(DataSourceConnection $db, ?SentMessageStore $store = null)
    {
        $this->store = $store ?? new SentMessageStore($db);
    }

    public function outboxStateChanged(
        string $originRef,
        int $outboxId,
        string $state,
        \DateTimeImmutable $at,
        ?string $error = null,
        ?MailSafetyResult $safety = null,
    ): void {
        $id = SentMessageStore::idFromOriginRef($originRef);
        if ($id === null) {
            return;
        }

        match ($state) {
            self::STATE_SENT     => $this->sent($id, $outboxId, $at, $safety),
            self::STATE_FAILED   => $this->store->markFailed($id, $outboxId, $error, $at),
            self::STATE_REQUEUED => $this->store->markRequeued($id, $outboxId, $at),
            default              => null,
        };
    }

    private function sent(int $id, int $outboxId, \DateTimeImmutable $at, ?MailSafetyResult $safety): void
    {
        $this->store->markSent($id, $outboxId, $at);

        $intervened = $safety !== null && $safety->intervened();
        $this->store->markSafety(
            $id,
            $outboxId,
            $intervened ? $safety->action : null,
            $intervened ? $safety->target : null,
        );
    }
}
