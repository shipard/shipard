<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\MailRouter;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Hosting\Core\MailRouter\RouterReport;
use Shipard\Module\Hosting\Core\MailRouter\RouterSnapshot;
use Shipard\Tests\Fixtures\Module\Hosting\RouterReportPayload;

class RouterSnapshotTest extends TestCase
{
    public function testEmptyRowHasNoReport(): void
    {
        $snapshot = RouterSnapshot::fromRow(['last_report' => null, 'last_report_at' => null]);

        $this->assertFalse($snapshot->hasReport());
        $this->assertNull($snapshot->ageSeconds(new \DateTimeImmutable()));
        $this->assertSame([], $snapshot->services);
    }

    public function testCorruptedJsonHasNoReport(): void
    {
        $snapshot = RouterSnapshot::fromRow(['last_report' => '{"router": ', 'last_report_at' => '2026-12-11 12:00:00']);

        $this->assertFalse($snapshot->hasReport());
    }

    public function testIncompleteJsonHasNoReport(): void
    {
        $snapshot = RouterSnapshot::fromRow([
            'last_report' => json_encode(['router' => ['version' => '1'], 'queue' => []]),
            'last_report_at' => '2026-12-11 12:00:00',
        ]);

        $this->assertFalse($snapshot->hasReport());
    }

    public function testReportWithoutTimeHasNoReport(): void
    {
        $report = RouterReport::fromArray(RouterReportPayload::valid());
        $this->assertInstanceOf(RouterReport::class, $report);

        $snapshot = RouterSnapshot::fromRow(['last_report' => json_encode($report->snapshot()), 'last_report_at' => null]);

        $this->assertFalse($snapshot->hasReport());
    }

    public function testValidSnapshot(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['services']['worker'] = 'failed';
        $payload['queue']['deadLetter'] = 2;
        $payload['queue']['oldestPendingAge'] = 120;
        $report = RouterReport::fromArray($payload);
        $this->assertInstanceOf(RouterReport::class, $report);

        $snapshot = RouterSnapshot::fromRow([
            'last_report' => json_encode($report->snapshot()),
            'last_report_at' => new \DateTime('2026-12-11 12:00:00'),
        ]);

        $this->assertTrue($snapshot->hasReport());
        $this->assertSame(300, $snapshot->ageSeconds(new \DateTimeImmutable('2026-12-11 12:05:00')));
        $this->assertSame('0.3.0', $snapshot->version);
        $this->assertSame('5efde15', $snapshot->revision);
        $this->assertSame(3, $snapshot->schemaVersion);
        $this->assertSame(['worker' => 'failed'], $snapshot->servicesDown());
        $this->assertSame(2, $snapshot->deadLetter);
        $this->assertSame(120, $snapshot->oldestPendingAge);
        $this->assertTrue($snapshot->lookupSyncConfigured);
        $this->assertSame(4, $snapshot->lookupDataSources);
        $this->assertSame(
            (new \DateTimeImmutable('2026-12-11T11:58:40Z'))->getTimestamp(),
            $snapshot->lookupLastSyncOkAt?->getTimestamp(),
        );
    }
}
