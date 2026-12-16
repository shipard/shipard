<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\Alerts;

use Shipard\Module\Hosting\Core\MailRouter\RouterSnapshot;
use Shipard\Module\Hosting\Core\Texts;

/**
 * `hosting.core.router_service_down` — služba ze `services` posledního
 * reportu není `active`. Nález na službu (`router:<id>:<služba>`), hlídají
 * se i jména, která hosting nezná.
 */
class RouterServiceDownCheck extends RouterCheck
{
    public const string SEVERITY = 'error';

    protected function check(array $router, RouterSnapshot $snapshot, \DateTimeImmutable $now, Texts $t): array
    {
        if (!$snapshot->hasReport()) {
            return [];
        }
        $findings = [];
        foreach ($snapshot->servicesDown() as $service => $state) {
            $findings[] = $this->finding(
                $router,
                self::SEVERITY,
                $t->t(
                    'alert.serviceDown.title',
                    'Service {service} on {name} is not running',
                    ['service' => $service, 'name' => (string) ($router['name'] ?? '')],
                ),
                $t->t('alert.serviceDown.message', 'State reported by the router: {state}.', ['state' => $state]),
                $t,
                topic: $service,
                context: ['service' => $service, 'state' => $state],
            );
        }
        return $findings;
    }
}
