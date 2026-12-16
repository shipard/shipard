<?php

declare(strict_types=1);

namespace Shipard\Tests\Fixtures\Module\Hosting;

/**
 * Ukázkový report mail-routeru z kontraktu docs/hosting.md §5.3a — výchozí
 * bod testů reportu; test si upraví jen to, co ověřuje.
 */
final class RouterReportPayload
{
    /** @return array<string, mixed> */
    public static function valid(): array
    {
        return [
            'format' => 'shpd.mailRouter.report.v1',
            'generatedAt' => '2026-12-11T12:00:03Z',
            'router' => ['version' => '0.3.0', 'revision' => '5efde15', 'schemaVersion' => 3],
            'services' => [
                'policy' => 'active', 'receiver' => 'active', 'worker' => 'active',
                'lookup-sync.timer' => 'active', 'prune.timer' => 'active',
            ],
            'queue' => [
                'pending' => 0, 'inFlight' => 0, 'inFlightStale' => 0, 'deadLetter' => 0,
                'oldestPendingAge' => null,
            ],
            'lookup' => [
                'valid' => true, 'hosts' => 1, 'dataSources' => 4, 'syncConfigured' => true,
                'lastSyncOkAt' => '2026-12-11T11:58:40Z', 'changedAt' => '2026-12-10T08:12:00Z',
            ],
            'window' => ['from' => '2026-12-05', 'to' => '2026-12-11'],
            'dataSources' => [
                ['day' => '2026-12-11', 'key' => 'abcd-efgh-ijkl-mnop', 'accepted' => 12, 'delivered' => 12, 'deadLetter' => 0],
            ],
            'refusals' => [
                ['day' => '2026-12-11', 'verdict' => 'reject', 'reason' => 'unknown_domain', 'count' => 31],
            ],
        ];
    }
}
