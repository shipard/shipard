<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\Alerts;

use Shipard\Module\Hosting\Core\MailRouter\RouterSnapshot;
use Shipard\Module\Hosting\Core\Texts;

/**
 * `hosting.core.router_silent` — poslední report je starší než 15 min;
 * router bez reportu se počítá od založení řádku (`created`). Jediný check,
 * který hlásí i router bez reportu — stáří snímku pro ostatní hlídá on.
 */
class RouterSilentCheck extends RouterCheck
{
    /** Report starší než tolik sekund = router mlčí (§5.3a). */
    public const int SILENT_AFTER_SEC = 900;

    public const string SEVERITY = 'error';

    protected function check(array $router, RouterSnapshot $snapshot, \DateTimeImmutable $now, Texts $t): array
    {
        $name = (string) ($router['name'] ?? '');
        if ($snapshot->hasReport()) {
            $age = (int) $snapshot->ageSeconds($now);
            if ($age <= self::SILENT_AFTER_SEC) {
                return [];
            }
            return [$this->finding(
                $router,
                self::SEVERITY,
                $t->t('alert.silent.title', 'Mail router {name} is not reporting', ['name' => $name]),
                $t->t(
                    'alert.silent.message',
                    'The last report arrived {time}, {minutes} min ago. Check the report timer on the router.',
                    ['time' => $this->displayTime($snapshot->reportedAt()), 'minutes' => self::minutes($age)],
                ),
                $t,
                context: ['ageSeconds' => $age],
            )];
        }

        $created = self::time($router['created'] ?? null);
        if ($created === null || $now->getTimestamp() - $created->getTimestamp() <= self::SILENT_AFTER_SEC) {
            return [];
        }
        return [$this->finding(
            $router,
            self::SEVERITY,
            $t->t('alert.silent.title', 'Mail router {name} is not reporting', ['name' => $name]),
            $t->t(
                'alert.silent.messageNever',
                'The router has not sent any report since it was added ({time}).',
                ['time' => $this->displayTime($created)],
            ),
            $t,
            context: ['ageSeconds' => null],
        )];
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
