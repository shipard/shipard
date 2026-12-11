<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\Alerts;

use Shipard\Module\Hosting\Core\MailRouter\RouterSnapshot;
use Shipard\Module\Hosting\Core\Texts;

/**
 * `hosting.core.router_queue_stuck` — nejstarší čekající zpráva routeru
 * čeká déle než 30 min (`queue.oldestPendingAge` v posledním reportu).
 */
class RouterQueueStuckCheck extends RouterCheck
{
    /** Zpráva čekající déle než tolik sekund = fronta stojí (§5.3a). */
    public const int STUCK_AFTER_SEC = 1800;

    public const string SEVERITY = 'warning';

    protected function check(array $router, RouterSnapshot $snapshot, \DateTimeImmutable $now, Texts $t): array
    {
        $age = $snapshot->oldestPendingAge;
        if (!$snapshot->hasReport() || $age === null || $age <= self::STUCK_AFTER_SEC) {
            return [];
        }
        return [$this->finding(
            $router,
            self::SEVERITY,
            $t->t('alert.queueStuck.title', 'Mail queue on {name} is stuck', ['name' => (string) ($router['name'] ?? '')]),
            $t->t(
                'alert.queueStuck.message',
                'The oldest pending message has been waiting {minutes} min, pending messages: {pending}. Check the worker on the router.',
                ['minutes' => self::minutes($age), 'pending' => $snapshot->pending],
            ),
            $t,
            context: ['oldestPendingAge' => $age, 'pending' => $snapshot->pending],
        )];
    }
}
