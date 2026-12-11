<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\Alerts;

use Shipard\Module\Hosting\Core\MailRouter\RouterSnapshot;
use Shipard\Module\Hosting\Core\Texts;

/**
 * `hosting.core.router_dead_letter` — fronta routeru má zprávy v dead
 * letter (`queue.deadLetter` > 0 v posledním reportu).
 */
class RouterDeadLetterCheck extends RouterCheck
{
    public const string SEVERITY = 'error';

    protected function check(array $router, RouterSnapshot $snapshot, \DateTimeImmutable $now, Texts $t): array
    {
        if (!$snapshot->hasReport() || $snapshot->deadLetter <= 0) {
            return [];
        }
        return [$this->finding(
            $router,
            self::SEVERITY,
            $t->t('alert.deadLetter.title', 'Mail router {name} has undeliverable mail', ['name' => (string) ($router['name'] ?? '')]),
            $t->t(
                'alert.deadLetter.message',
                'Messages in dead letter: {count}. Review them on the router and retry or discard them.',
                ['count' => $snapshot->deadLetter],
            ),
            $t,
            context: ['deadLetter' => $snapshot->deadLetter],
        )];
    }
}
