<?php

declare(strict_types=1);

namespace Shipard\Core\Mail;

/**
 * Posluchač výsledku transportu pro zprávy s daným `origin_ref` (#90 D43).
 * Fronta zůstává čistě transportní — kdo do ní zprávu zařadil a chce znát
 * výsledek, zaregistruje se podle prefixu `origin_ref`
 * (`MailOutboxService::addOriginListener()`).
 *
 * Volá se jen při změnách, které něco znamenají pro původce: zpráva odešla,
 * selhala natrvalo, nebo se selhaná vrátila do fronty. Mezistavy (další
 * pokus po chybě) posluchač nevidí.
 */
interface OutboxOriginListener
{
    /** Zpráva odešla. */
    public const STATE_SENT = 'sent';
    /** Zpráva selhala natrvalo (vyčerpané pokusy). */
    public const STATE_FAILED = 'failed';
    /** Selhaná zpráva se vrátila do fronty (`mail-outbox-retry`). */
    public const STATE_REQUEUED = 'requeued';

    /**
     * @param string $originRef Celý `origin_ref` řádku fronty.
     * @param string $state Jedna z `STATE_*`.
     * @param ?string $error Poslední chyba transportu (jen u `STATE_FAILED`).
     * @param ?MailSafetyResult $safety Co se zprávou udělala pojistka odchozí
     *        pošty (jen u `STATE_SENT`, #95 D6) — „odesláno“ může znamenat
     *        i přesměrováno nebo zachyceno.
     */
    public function outboxStateChanged(
        string $originRef,
        int $outboxId,
        string $state,
        \DateTimeImmutable $at,
        ?string $error = null,
        ?MailSafetyResult $safety = null,
    ): void;
}
