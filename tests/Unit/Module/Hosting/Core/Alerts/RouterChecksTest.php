<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\Alerts;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Alerts\AlertFinding;
use Shipard\Module\Hosting\Core\Alerts\RouterCheck;
use Shipard\Module\Hosting\Core\Alerts\RouterDeadLetterCheck;
use Shipard\Module\Hosting\Core\Alerts\RouterLookupStaleCheck;
use Shipard\Module\Hosting\Core\Alerts\RouterQueueStuckCheck;
use Shipard\Module\Hosting\Core\Alerts\RouterServiceDownCheck;
use Shipard\Module\Hosting\Core\Alerts\RouterSilentCheck;
use Shipard\Module\Hosting\Core\MailRouter\RouterReport;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryHostingMailDb;
use Shipard\Tests\Fixtures\Module\Hosting\RouterReportPayload;
use Shipard\Tests\Unit\Module\Hosting\Core\HostingConfig;

class RouterChecksTest extends TestCase
{
    use HostingConfig;

    public const string NOW = '2026-12-11 12:00:00';

    private InMemoryHostingMailDb $db;

    protected function setUp(): void
    {
        $this->db = InMemoryHostingMailDb::create();
    }

    /** @param class-string<RouterCheck> $class @return list<AlertFinding> */
    private function run_(string $class, string $language = 'cs'): array
    {
        $args = [$this->db, $this->hostingConfig($language), $language];
        // Čas běhu pevně na NOW — každý check jako anonymní podtřída s now().
        $check = match ($class) {
            RouterSilentCheck::class => new class (...$args) extends RouterSilentCheck {
                protected function now(): \DateTimeImmutable { return new \DateTimeImmutable(RouterChecksTest::NOW); }
            },
            RouterDeadLetterCheck::class => new class (...$args) extends RouterDeadLetterCheck {
                protected function now(): \DateTimeImmutable { return new \DateTimeImmutable(RouterChecksTest::NOW); }
            },
            RouterQueueStuckCheck::class => new class (...$args) extends RouterQueueStuckCheck {
                protected function now(): \DateTimeImmutable { return new \DateTimeImmutable(RouterChecksTest::NOW); }
            },
            RouterServiceDownCheck::class => new class (...$args) extends RouterServiceDownCheck {
                protected function now(): \DateTimeImmutable { return new \DateTimeImmutable(RouterChecksTest::NOW); }
            },
            RouterLookupStaleCheck::class => new class (...$args) extends RouterLookupStaleCheck {
                protected function now(): \DateTimeImmutable { return new \DateTimeImmutable(RouterChecksTest::NOW); }
            },
        };
        return $check->run();
    }

    /** @param array<string, mixed> $mutations přepisy v reportu (tečková cesta → hodnota) */
    private function router(?int $ageSeconds = 60, array $mutations = [], int $docState = 40, string $created = '2026-12-01 08:00:00'): int
    {
        $row = ['name' => 'EU-1', 'docState' => $docState, 'created' => $created, 'last_report' => null, 'last_report_at' => null];
        if ($ageSeconds !== null) {
            $payload = RouterReportPayload::valid();
            foreach ($mutations as $path => $value) {
                $ref = &$payload;
                foreach (explode('.', $path) as $part) {
                    $ref = &$ref[$part];
                }
                $ref = $value;
                unset($ref);
            }
            $report = RouterReport::fromArray($payload);
            $this->assertInstanceOf(RouterReport::class, $report);
            $row['last_report'] = json_encode($report->snapshot());
            $row['last_report_at'] = (new \DateTimeImmutable(self::NOW))->modify('-' . $ageSeconds . ' seconds')->format('Y-m-d H:i:s');
        }
        return $this->db->addRouter($row);
    }

    /** @param list<AlertFinding> $findings @return list<string> */
    private static function keys(array $findings): array
    {
        return array_map(static fn (AlertFinding $f): string => $f->findingKey, $findings);
    }

    // --- router_silent -------------------------------------------------------

    public function testSilentAtThresholdIsQuiet(): void
    {
        $this->router(RouterSilentCheck::SILENT_AFTER_SEC);
        $this->assertSame([], $this->run_(RouterSilentCheck::class));
    }

    public function testSilentJustOverThreshold(): void
    {
        $id = $this->router(RouterSilentCheck::SILENT_AFTER_SEC + 1);

        $findings = $this->run_(RouterSilentCheck::class);

        $this->assertSame(['router:' . $id], self::keys($findings));
        $finding = $findings[0];
        $this->assertSame('error', $finding->severity);
        $this->assertSame('Mail-router EU-1 neposílá report', $finding->title);
        $this->assertSame('Poslední report přišel 11.12.2026 11:44, před 15 min. Zkontrolujte časovač reportu na routeru.', $finding->message);
        $this->assertSame(434, $finding->subjectTableId);
        $this->assertSame($id, $finding->subjectRowId);
        $this->assertSame('open_detail', $finding->actions[0]['kind']);
        $this->assertSame(['viewerId' => 'hosting.core.mailRouters', 'recordId' => $id, 'tabId' => 'state'], $finding->actions[0]['target']);
        $this->assertSame('Otevřít router', $finding->actions[0]['label']);
    }

    public function testSilentWithoutReportCountsFromCreated(): void
    {
        $this->router(null, created: '2026-12-11 11:45:00');
        $this->assertSame([], $this->run_(RouterSilentCheck::class));

        $id = $this->router(null, created: '2026-12-11 11:44:59');
        $findings = $this->run_(RouterSilentCheck::class);

        $this->assertSame(['router:' . $id], self::keys($findings));
        $this->assertSame('Router od založení (11.12.2026 11:44) neposlal žádný report.', $findings[0]->message);
    }

    public function testRouterWithoutReportTriggersOnlySilent(): void
    {
        $this->router(null);

        $this->assertCount(1, $this->run_(RouterSilentCheck::class));
        foreach ([RouterDeadLetterCheck::class, RouterQueueStuckCheck::class, RouterServiceDownCheck::class, RouterLookupStaleCheck::class] as $class) {
            $this->assertSame([], $this->run_($class), $class);
        }
    }

    public function testArchivedRouterIsNotWatched(): void
    {
        $this->router(null, ['queue.deadLetter' => 3], docState: 90);
        $this->router(5000, ['queue.deadLetter' => 3, 'services.worker' => 'failed'], docState: 90);

        foreach ([RouterSilentCheck::class, RouterDeadLetterCheck::class, RouterServiceDownCheck::class] as $class) {
            $this->assertSame([], $this->run_($class), $class);
        }
    }

    // --- router_dead_letter --------------------------------------------------

    public function testDeadLetterZeroIsQuiet(): void
    {
        $this->router(60, ['queue.deadLetter' => 0]);
        $this->assertSame([], $this->run_(RouterDeadLetterCheck::class));
    }

    public function testDeadLetterOne(): void
    {
        $id = $this->router(60, ['queue.deadLetter' => 1]);

        $findings = $this->run_(RouterDeadLetterCheck::class, 'en');

        $this->assertSame(['router:' . $id], self::keys($findings));
        $this->assertSame('error', $findings[0]->severity);
        $this->assertSame('Mail router EU-1 has undeliverable mail', $findings[0]->title);
        $this->assertStringStartsWith('Messages in dead letter: 1.', $findings[0]->message);
    }

    // --- router_queue_stuck --------------------------------------------------

    public function testQueueStuckAtThresholdIsQuiet(): void
    {
        $this->router(60, ['queue.oldestPendingAge' => RouterQueueStuckCheck::STUCK_AFTER_SEC]);
        $this->router(60, ['queue.oldestPendingAge' => null]);
        $this->assertSame([], $this->run_(RouterQueueStuckCheck::class));
    }

    public function testQueueStuckJustOverThreshold(): void
    {
        $id = $this->router(60, ['queue.oldestPendingAge' => RouterQueueStuckCheck::STUCK_AFTER_SEC + 1, 'queue.pending' => 4]);

        $findings = $this->run_(RouterQueueStuckCheck::class);

        $this->assertSame(['router:' . $id], self::keys($findings));
        $this->assertSame('warning', $findings[0]->severity);
        $this->assertStringStartsWith('Nejstarší zpráva čeká 30 min, čekajících zpráv: 4.', $findings[0]->message);
    }

    // --- router_service_down -------------------------------------------------

    public function testAllActiveServicesAreQuiet(): void
    {
        $this->router(60);
        $this->assertSame([], $this->run_(RouterServiceDownCheck::class));
    }

    public function testFindingPerDownService(): void
    {
        $id = $this->router(60, ['services.worker' => 'failed', 'services.policy' => 'inactive', 'services.custom-unit' => 'activating']);

        $findings = $this->run_(RouterServiceDownCheck::class);

        $this->assertSame(
            ['router:' . $id . ':custom-unit', 'router:' . $id . ':policy', 'router:' . $id . ':worker'],
            self::keys($findings),
        );
        $this->assertSame('Služba worker na EU-1 neběží', $findings[2]->title);
        $this->assertSame('Stav podle routeru: failed.', $findings[2]->message);
        $this->assertSame('worker', $findings[2]->context['service']);
    }

    // --- router_lookup_stale -------------------------------------------------

    public function testLookupSyncAtThresholdIsQuiet(): void
    {
        $this->router(60, ['lookup.lastSyncOkAt' => self::isoAgo(RouterLookupStaleCheck::STALE_AFTER_SEC)]);
        $this->assertSame([], $this->run_(RouterLookupStaleCheck::class));
    }

    public function testLookupSyncJustOverThreshold(): void
    {
        $id = $this->router(60, ['lookup.lastSyncOkAt' => self::isoAgo(RouterLookupStaleCheck::STALE_AFTER_SEC + 1)]);

        $findings = $this->run_(RouterLookupStaleCheck::class);

        $this->assertSame(['router:' . $id], self::keys($findings));
        $this->assertSame('warning', $findings[0]->severity);
        $this->assertStringStartsWith('Poslední úspěšná synchronizace lookupu proběhla 11.12.2026 10:59.', $findings[0]->message);
    }

    public function testLookupNeverSynced(): void
    {
        $id = $this->router(60, ['lookup.lastSyncOkAt' => null]);

        $findings = $this->run_(RouterLookupStaleCheck::class);

        $this->assertSame(['router:' . $id], self::keys($findings));
        $this->assertStringStartsWith('Lookup se ještě nikdy úspěšně nesynchronizoval.', $findings[0]->message);
    }

    public function testLookupWithoutSyncConfiguredIsQuiet(): void
    {
        $this->router(60, ['lookup.syncConfigured' => false, 'lookup.lastSyncOkAt' => null]);
        $this->assertSame([], $this->run_(RouterLookupStaleCheck::class));
    }

    private static function isoAgo(int $seconds): string
    {
        return (new \DateTimeImmutable(self::NOW))->modify('-' . $seconds . ' seconds')
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
