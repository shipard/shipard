<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\MailRouter;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Hosting\Core\MailRouter\RouterReport;
use Shipard\Module\Hosting\Core\MailRouter\RouterReportStore;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryHostingMailDb;
use Shipard\Tests\Fixtures\Module\Hosting\RouterReportPayload;

class RouterReportStoreTest extends TestCase
{
    private InMemoryHostingMailDb $db;
    private int $router;
    private int $otherRouter;
    private int $ds;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->db = InMemoryHostingMailDb::create();
        $this->router = $this->db->addRouter(['name' => 'EU-1']);
        $this->otherRouter = $this->db->addRouter(['name' => 'EU-2']);
        $this->ds = $this->db->addDataSource(['ds_id' => 'abcd-efgh-ijkl-mnop', 'web_id' => 'firma']);
        $this->now = new \DateTimeImmutable('2026-12-11 13:00:00', new \DateTimeZone('UTC'));
    }

    /** @param array<string, mixed> $payload */
    private function save(array $payload, ?int $router = null): \Shipard\Module\Hosting\Core\MailRouter\RouterReportSaved
    {
        $report = RouterReport::fromArray($payload);
        $this->assertInstanceOf(RouterReport::class, $report);
        return (new RouterReportStore($this->db))->save($router ?? $this->router, $report, $this->now);
    }

    public function testSaveWritesSnapshotAndRows(): void
    {
        $saved = $this->save(RouterReportPayload::valid());

        $this->assertSame(['ok' => true, 'accepted' => ['dataSources' => 1, 'refusals' => 1], 'unknownKeys' => 0], $saved->toResponse());
        $this->assertSame('2026-12-11 13:00:00', $this->db->routers[$this->router]['last_report_at']);
        $snapshot = json_decode((string) $this->db->routers[$this->router]['last_report'], true);
        $this->assertSame('2026-12-11T12:00:03Z', $snapshot['generatedAt']);
        $this->assertSame(
            [['router' => $this->router, 'data_source' => $this->ds, 'day' => '2026-12-11', 'accepted' => 12, 'delivered' => 12, 'dead_letter' => 0]],
            $this->db->dayRows(),
        );
        $this->assertSame(
            [['router' => $this->router, 'day' => '2026-12-11', 'verdict' => 'reject', 'reason' => 'unknown_domain', 'count' => 31]],
            $this->db->refusalRows(),
        );
        $this->assertSame(1, $this->db->commits);
    }

    public function testSameReportTwiceIsIdempotent(): void
    {
        $this->save(RouterReportPayload::valid());
        $days = $this->db->dayRows();
        $refusals = $this->db->refusalRows();

        $this->save(RouterReportPayload::valid());

        $this->assertSame($days, $this->db->dayRows());
        $this->assertSame($refusals, $this->db->refusalRows());
    }

    public function testDayMissingFromReportHasZeros(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['dataSources'][] = ['day' => '2026-12-10', 'key' => 'abcd-efgh-ijkl-mnop', 'accepted' => 5, 'delivered' => 5, 'deadLetter' => 0];
        $this->save($payload);
        $this->assertCount(2, $this->db->dayRows());

        $this->save(RouterReportPayload::valid());

        $this->assertSame(['2026-12-11'], array_column($this->db->dayRows(), 'day'));
    }

    public function testDaysOutsideWindowStay(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['window'] = ['from' => '2026-12-01', 'to' => '2026-12-11'];
        $payload['dataSources'][] = ['day' => '2026-12-02', 'key' => 'abcd-efgh-ijkl-mnop', 'accepted' => 7, 'delivered' => 7, 'deadLetter' => 0];
        $payload['refusals'][] = ['day' => '2026-12-02', 'verdict' => 'defer', 'reason' => 'error', 'count' => 1];
        $this->save($payload);

        $this->save(RouterReportPayload::valid());

        $this->assertSame(['2026-12-02', '2026-12-11'], array_column($this->db->dayRows(), 'day'));
        $this->assertSame(['2026-12-02', '2026-12-11'], array_column($this->db->refusalRows(), 'day'));
    }

    public function testDsIdAndWebIdOfSameDataSourceAreSummed(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['dataSources'][] = ['day' => '2026-12-11', 'key' => 'firma', 'accepted' => 3, 'delivered' => 1, 'deadLetter' => 2];

        $saved = $this->save($payload);

        $this->assertSame(1, $saved->dataSources);
        $this->assertSame(
            [['router' => $this->router, 'data_source' => $this->ds, 'day' => '2026-12-11', 'accepted' => 15, 'delivered' => 13, 'dead_letter' => 2]],
            $this->db->dayRows(),
        );
    }

    public function testArchivedDataSourceStillCounts(): void
    {
        $archived = $this->db->addDataSource(['ds_id' => 'zzzz-yyyy-xxxx-wwww', 'lifecycle' => 'suspended', 'docState' => 9800]);
        $payload = RouterReportPayload::valid();
        $payload['dataSources'][] = ['day' => '2026-12-11', 'key' => 'zzzz-yyyy-xxxx-wwww', 'accepted' => 1, 'delivered' => 1, 'deadLetter' => 0];

        $this->save($payload);

        $this->assertContains($archived, array_column($this->db->dayRows(), 'data_source'));
    }

    /** Koš klíče v registru uvolní (#191 D29) — řádek reportu je od té chvíle neznámý. */
    public function testTrashedDataSourceKeysAreUnknown(): void
    {
        $this->db->addDataSource(['ds_id' => 'zzzz-yyyy-xxxx-wwww', 'docState' => 90]);
        $payload = RouterReportPayload::valid();
        $payload['dataSources'][] = ['day' => '2026-12-11', 'key' => 'zzzz-yyyy-xxxx-wwww', 'accepted' => 1, 'delivered' => 1, 'deadLetter' => 0];

        $saved = $this->save($payload);

        $this->assertSame(1, $saved->unknownKeys);
        $this->assertCount(1, $this->db->dayRows());
    }

    /** Klíč jiného vlastníka (doplněk cizí evidence) je známý — bez řádku a bez započtení. */
    public function testForeignOwnerKeyIsKnownButNotCounted(): void
    {
        $this->db->foreignKeys['stary-alias'] = 'legacyDataSources';
        $payload = RouterReportPayload::valid();
        $payload['dataSources'][] = ['day' => '2026-12-11', 'key' => 'stary-alias', 'accepted' => 5, 'delivered' => 5, 'deadLetter' => 0];

        $saved = $this->save($payload);

        $this->assertSame(0, $saved->unknownKeys);
        $this->assertSame(1, $saved->dataSources);
        $this->assertSame([12], array_column($this->db->dayRows(), 'accepted'));
    }

    public function testUnknownKeysAreSkippedAndCounted(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['dataSources'][] = ['day' => '2026-12-11', 'key' => 'nobody', 'accepted' => 3, 'delivered' => 3, 'deadLetter' => 0];
        $payload['dataSources'][] = ['day' => '2026-12-10', 'key' => 'nobody', 'accepted' => 1, 'delivered' => 1, 'deadLetter' => 0];
        $payload['dataSources'][] = ['day' => '2026-12-10', 'key' => 'ghost', 'accepted' => 1, 'delivered' => 1, 'deadLetter' => 0];

        $saved = $this->save($payload);

        $this->assertSame(2, $saved->unknownKeys);
        $this->assertCount(1, $this->db->dayRows());
    }

    public function testZeroRowsAreNotStored(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['dataSources'][0] = ['day' => '2026-12-11', 'key' => 'abcd-efgh-ijkl-mnop', 'accepted' => 0, 'delivered' => 0, 'deadLetter' => 0];
        $payload['refusals'][0]['count'] = 0;

        $saved = $this->save($payload);

        $this->assertSame(0, $saved->dataSources);
        $this->assertSame(0, $saved->refusals);
        $this->assertSame([], $this->db->dayRows());
        $this->assertSame([], $this->db->refusalRows());
    }

    public function testRetentionRemovesOnlyOwnOldRows(): void
    {
        foreach ([$this->router, $this->otherRouter] as $router) {
            $this->db->insertRow('hosting_core_mail_router_days', ['router' => $router, 'data_source' => $this->ds, 'day' => '2026-09-11', 'accepted' => 1, 'delivered' => 1, 'dead_letter' => 0]);
            $this->db->insertRow('hosting_core_mail_router_days', ['router' => $router, 'data_source' => $this->ds, 'day' => '2026-09-12', 'accepted' => 1, 'delivered' => 1, 'dead_letter' => 0]);
            $this->db->insertRow('hosting_core_mail_router_refusals', ['router' => $router, 'day' => '2026-09-10', 'verdict' => 'reject', 'reason' => 'malformed', 'count' => 1]);
        }

        $this->save(RouterReportPayload::valid());

        $own = array_filter($this->db->dayRows(), fn (array $r): bool => $r['router'] === $this->router);
        $other = array_filter($this->db->dayRows(), fn (array $r): bool => $r['router'] === $this->otherRouter);
        // 11. 12. − 90 dní = 12. 9.: starší den zmizí, 12. 9. zůstává.
        $this->assertSame(['2026-09-12', '2026-12-11'], array_values(array_column($own, 'day')));
        $this->assertSame(['2026-09-11', '2026-09-12'], array_values(array_column($other, 'day')));
        $ownRefusals = array_filter($this->db->refusalRows(), fn (array $r): bool => $r['router'] === $this->router);
        $this->assertSame(['2026-12-11'], array_values(array_column($ownRefusals, 'day')));
        $this->assertCount(2, $this->db->refusalRows());
    }

    public function testFailureRollsBackEverything(): void
    {
        $this->save(RouterReportPayload::valid());
        $routerBefore = $this->db->routers[$this->router];
        $daysBefore = $this->db->dayRows();
        $this->db->failInsertInto = 'hosting_core_mail_router_refusals';

        $payload = RouterReportPayload::valid();
        $payload['dataSources'][0]['accepted'] = 99;
        $this->now = $this->now->modify('+5 minutes');
        try {
            $this->save($payload);
            $this->fail('Expected exception');
        } catch (\RuntimeException) {
        }

        $this->assertSame(1, $this->db->rollbacks);
        $this->assertSame($routerBefore, $this->db->routers[$this->router]);
        $this->assertSame($daysBefore, $this->db->dayRows());
    }
}
