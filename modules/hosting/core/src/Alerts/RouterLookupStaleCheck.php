<?php

declare(strict_types=1);

namespace Shipard\Module\Hosting\Core\Alerts;

use Shipard\Module\Hosting\Core\MailRouter\RouterSnapshot;
use Shipard\Module\Hosting\Core\Texts;

/**
 * `hosting.core.router_lookup_stale` — router má synchronizaci lookupu
 * nastavenou (`lookup.syncConfigured`) a poslední úspěšná je starší než
 * 1 h, nebo žádná nebyla. Měří se vůči času hostingu.
 */
class RouterLookupStaleCheck extends RouterCheck
{
    /** Synchronizace starší než tolik sekund = lookup je zastaralý (§5.3a). */
    public const int STALE_AFTER_SEC = 3600;

    public const string SEVERITY = 'warning';

    protected function check(array $router, RouterSnapshot $snapshot, \DateTimeImmutable $now, Texts $t): array
    {
        if (!$snapshot->hasReport() || !$snapshot->lookupSyncConfigured) {
            return [];
        }
        $lastSync = $snapshot->lookupLastSyncOkAt;
        if ($lastSync !== null && $now->getTimestamp() - $lastSync->getTimestamp() <= self::STALE_AFTER_SEC) {
            return [];
        }
        $title = $t->t('alert.lookupStale.title', 'Lookup on {name} is out of date', ['name' => (string) ($router['name'] ?? '')]);
        $message = $lastSync === null
            ? $t->t('alert.lookupStale.messageNever', 'The lookup has never synced successfully. New data sources do not receive mail until it syncs.')
            : $t->t(
                'alert.lookupStale.message',
                'The last successful lookup sync was {time}. New data sources do not receive mail until it syncs.',
                ['time' => $this->displayTime($lastSync)],
            );
        return [$this->finding($router, self::SEVERITY, $title, $message, $t)];
    }
}
