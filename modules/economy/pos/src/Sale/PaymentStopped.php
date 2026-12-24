<?php

declare(strict_types=1);

namespace Shipard\Module\Economy\Pos\Sale;

/**
 * Úhrada skončila uvnitř transakce jinak než zaplacením (#222 U33): výjimka
 * transakci vrátí a nese stav, který {@see SalePayment} pošle obrazovce.
 */
final class PaymentStopped extends \RuntimeException
{
    /** @param array{status: string, sale?: array<string, mixed>, details?: list<array{field: string, code: string, message: string}>} $outcome */
    public function __construct(public readonly array $outcome)
    {
        parent::__construct('Payment stopped: ' . $outcome['status']);
    }
}
