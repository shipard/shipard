<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core\MailRouter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Module\Hosting\Core\MailRouter\RouterReport;
use Shipard\Module\Hosting\Core\MailRouter\RouterReportFindings;
use Shipard\Tests\Fixtures\Module\Hosting\RouterReportPayload;

class RouterReportTest extends TestCase
{
    public function testValidReport(): void
    {
        $report = RouterReport::fromArray(RouterReportPayload::valid());

        $this->assertInstanceOf(RouterReport::class, $report);
        $this->assertSame('2026-12-05', $report->windowFrom);
        $this->assertSame('2026-12-11', $report->windowTo);
        $this->assertSame(['abcd-efgh-ijkl-mnop'], $report->dataSourceKeys());
        $this->assertSame(
            [['day' => '2026-12-11', 'verdict' => 'reject', 'reason' => 'unknown_domain', 'count' => 31]],
            $report->refusals,
        );
        $snapshot = $report->snapshot();
        $this->assertSame(['generatedAt', 'router', 'services', 'queue', 'lookup'], array_keys($snapshot));
        $this->assertSame('5efde15', $snapshot['router']['revision']);
        $this->assertNull($snapshot['queue']['oldestPendingAge']);
    }

    public function testUnknownServiceNamesPass(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['services']['future-unit.service'] = 'inactive';

        $report = RouterReport::fromArray($payload);

        $this->assertInstanceOf(RouterReport::class, $report);
        $this->assertSame('inactive', $report->snapshot()['services']['future-unit.service']);
    }

    public function testUnknownKeysAreDroppedFromSnapshot(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['queue']['lastRecipient'] = 'someone@example.com';
        $payload['extra'] = ['messageId' => '<x@y>'];

        $report = RouterReport::fromArray($payload);

        $this->assertInstanceOf(RouterReport::class, $report);
        $json = json_encode($report->snapshot());
        $this->assertStringNotContainsString('example.com', (string) $json);
        $this->assertStringNotContainsString('messageId', (string) $json);
    }

    public function testDuplicateRowsAreSummed(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['dataSources'][] = ['day' => '2026-12-11', 'key' => 'abcd-efgh-ijkl-mnop', 'accepted' => 3, 'delivered' => 2, 'deadLetter' => 1];
        $payload['refusals'][] = ['day' => '2026-12-11', 'verdict' => 'reject', 'reason' => 'unknown_domain', 'count' => 4];

        $report = RouterReport::fromArray($payload);

        $this->assertInstanceOf(RouterReport::class, $report);
        $this->assertSame(
            [['day' => '2026-12-11', 'key' => 'abcd-efgh-ijkl-mnop', 'accepted' => 15, 'delivered' => 14, 'deadLetter' => 1]],
            $report->dataSources,
        );
        $this->assertSame(35, $report->refusals[0]['count']);
    }

    public function testUnknownFormatIsUnsupported(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['format'] = 'shpd.mailRouter.report.v2';

        $result = RouterReport::fromArray($payload);

        $this->assertInstanceOf(RouterReportFindings::class, $result);
        $this->assertTrue($result->formatUnsupported);
        $this->assertSame(['format'], $result->paths());
    }

    public function testMissingFormatIsValidationFinding(): void
    {
        $payload = RouterReportPayload::valid();
        unset($payload['format']);

        $result = RouterReport::fromArray($payload);

        $this->assertInstanceOf(RouterReportFindings::class, $result);
        $this->assertFalse($result->formatUnsupported);
        $this->assertSame(['format'], $result->paths());
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $mutate */
    #[DataProvider('invalidCases')]
    public function testInvalidReport(\Closure $mutate, string $path, string $code): void
    {
        $result = RouterReport::fromArray($mutate(RouterReportPayload::valid()));

        $this->assertInstanceOf(RouterReportFindings::class, $result);
        $this->assertFalse($result->formatUnsupported);
        $this->assertContains($path, $result->paths());
        $codes = array_column(array_filter($result->findings, static fn (array $f): bool => $f['path'] === $path), 'code');
        $this->assertContains($code, $codes);
    }

    /** @return iterable<string, array{\Closure, string, string}> */
    public static function invalidCases(): iterable
    {
        yield 'window over 14 days' => [static function (array $p): array {
            $p['window'] = ['from' => '2026-11-27', 'to' => '2026-12-11'];
            return $p;
        }, 'window', 'tooLong'];
        yield 'window of 15 days' => [static function (array $p): array {
            $p['window'] = ['from' => '2026-11-28', 'to' => '2026-12-12'];
            return $p;
        }, 'window', 'tooLong'];
        yield 'from after to' => [static function (array $p): array {
            $p['window'] = ['from' => '2026-12-11', 'to' => '2026-12-05'];
            return $p;
        }, 'window', 'order'];
        yield 'invalid window date' => [static function (array $p): array {
            $p['window']['from'] = '2026-02-30';
            return $p;
        }, 'window.from', 'format'];
        yield 'day outside window' => [static function (array $p): array {
            $p['dataSources'][0]['day'] = '2026-12-04';
            return $p;
        }, 'dataSources.0.day', 'outOfWindow'];
        yield 'refusal day outside window' => [static function (array $p): array {
            $p['refusals'][0]['day'] = '2026-12-12';
            return $p;
        }, 'refusals.0.day', 'outOfWindow'];
        yield 'negative count' => [static function (array $p): array {
            $p['dataSources'][0]['accepted'] = -1;
            return $p;
        }, 'dataSources.0.accepted', 'range'];
        yield 'float count' => [static function (array $p): array {
            $p['refusals'][0]['count'] = 1.5;
            return $p;
        }, 'refusals.0.count', 'range'];
        yield 'negative queue' => [static function (array $p): array {
            $p['queue']['deadLetter'] = -3;
            return $p;
        }, 'queue.deadLetter', 'range'];
        yield 'bad verdict' => [static function (array $p): array {
            $p['refusals'][0]['verdict'] = 'drop';
            return $p;
        }, 'refusals.0.verdict', 'format'];
        yield 'long reason' => [static function (array $p): array {
            $p['refusals'][0]['reason'] = str_repeat('a', 41);
            return $p;
        }, 'refusals.0.reason', 'format'];
        yield 'reason with uppercase' => [static function (array $p): array {
            $p['refusals'][0]['reason'] = 'Unknown';
            return $p;
        }, 'refusals.0.reason', 'format'];
        yield 'key with address' => [static function (array $p): array {
            $p['dataSources'][0]['key'] = 'user@example.com';
            return $p;
        }, 'dataSources.0.key', 'format'];
        yield 'missing queue' => [static function (array $p): array {
            unset($p['queue']);
            return $p;
        }, 'queue', 'required'];
        yield 'missing lookup' => [static function (array $p): array {
            unset($p['lookup']);
            return $p;
        }, 'lookup', 'required'];
        yield 'missing dataSources' => [static function (array $p): array {
            unset($p['dataSources']);
            return $p;
        }, 'dataSources', 'required'];
        yield 'missing refusals' => [static function (array $p): array {
            unset($p['refusals']);
            return $p;
        }, 'refusals', 'required'];
        yield 'missing window' => [static function (array $p): array {
            unset($p['window']);
            return $p;
        }, 'window', 'required'];
        yield 'services as list' => [static function (array $p): array {
            $p['services'] = ['policy', 'worker'];
            return $p;
        }, 'services', 'type'];
        yield 'bad service state' => [static function (array $p): array {
            $p['services']['worker'] = 42;
            return $p;
        }, 'services.worker', 'format'];
        yield 'bad generatedAt' => [static function (array $p): array {
            $p['generatedAt'] = '11. 12. 2026';
            return $p;
        }, 'generatedAt', 'format'];
        yield 'lookup valid not bool' => [static function (array $p): array {
            $p['lookup']['valid'] = 'yes';
            return $p;
        }, 'lookup.valid', 'type'];
        yield 'row not object' => [static function (array $p): array {
            $p['dataSources'][] = 'abcd';
            return $p;
        }, 'dataSources.1', 'type'];
    }

    public function testFourteenDayWindowIsAccepted(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['window'] = ['from' => '2026-11-28', 'to' => '2026-12-11'];

        $this->assertInstanceOf(RouterReport::class, RouterReport::fromArray($payload));
    }
}
