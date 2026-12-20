<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Dev\MiniAppDemo;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\MiniApp\MiniAppApi;
use Shipard\Core\MiniApp\MiniAppContext;
use Shipard\Core\MiniApp\MiniAppInputException;
use Shipard\Module\Dev\MiniAppDemo\ClockApi;

/**
 * Operace miniaplikace Hodiny (#184 U7): čas zdroje dat z okamžiku
 * v kontextu a zápis nanečisto s limitem velikosti těla.
 */
final class ClockApiTest extends TestCase
{
    private function ctx(string $now = '2026-07-01 14:05:09.250', string $zone = 'Europe/Prague', int $bodyLength = 0, ?DataSourceConfig $dsConfig = null): MiniAppContext
    {
        return new MiniAppContext(
            'clock',
            $this->createStub(DataSourceConnection::class),
            new \DateTimeImmutable($now, new \DateTimeZone($zone)),
            dsConfig: $dsConfig,
            bodyLength: $bodyLength,
        );
    }

    public function testOperationsReadWithGetAndWriteWithPost(): void
    {
        $api = new ClockApi();

        $this->assertInstanceOf(MiniAppApi::class, $api);
        $this->assertSame(['now' => 'GET', 'echo' => 'POST'], $api->operations());
    }

    public function testNowIsTheLocalTimeOfTheContextMoment(): void
    {
        $out = (new ClockApi())->run('now', [], $this->ctx());

        $this->assertSame('2026-07-01 14:05:09', $out['now']);
        $this->assertSame('Europe/Prague', $out['timeZone']);
        $this->assertSame(7200, $out['utcOffset']);
        // 14:05:09,250 letního času = 12:05:09,250 UTC.
        $this->assertSame(gmmktime(12, 5, 9, 7, 1, 2026) * 1000 + 250, $out['epochMs']);
        $this->assertNull($out['dataSource']);
    }

    public function testNowFollowsTheZoneOfTheMomentNotOfTheProcess(): void
    {
        $winter = (new ClockApi())->run('now', [], $this->ctx('2026-01-15 08:00:00', 'Europe/Prague'));
        $this->assertSame(3600, $winter['utcOffset']);

        $tokyo = (new ClockApi())->run('now', [], $this->ctx('2026-01-15 16:00:00', 'Asia/Tokyo'));
        $this->assertSame('2026-01-15 16:00:00', $tokyo['now']);
        $this->assertSame('Asia/Tokyo', $tokyo['timeZone']);
        // Týž okamžik: 08:00 v Praze = 16:00 v Tokiu.
        $this->assertSame($winter['epochMs'], $tokyo['epochMs']);
    }

    public function testNowNamesTheDataSource(): void
    {
        $dir = sys_get_temp_dir() . '/shpd-clock-' . bin2hex(random_bytes(4));
        mkdir($dir . '/config', 0700, true);
        file_put_contents($dir . '/config/main.json', json_encode([
            'id' => 'abcd-efgh-ijkl-mnop',
            'name' => 'Clock test',
            'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh',
            'created' => '2026-01-01 00:00:00',
            'modules' => ['install.base'],
        ]));

        try {
            $out = (new ClockApi())->run('now', [], $this->ctx(dsConfig: new DataSourceConfig($dir)));
            $this->assertSame('Clock test', $out['dataSource']);
        } finally {
            unlink($dir . '/config/main.json');
            rmdir($dir . '/config');
            rmdir($dir);
        }
    }

    public function testEchoReturnsWhatItGot(): void
    {
        $input = ['text' => 'ping', 'nested' => ['a' => 1, 'b' => [true, null]]];

        $out = (new ClockApi())->run('echo', $input, $this->ctx(bodyLength: 120));

        $this->assertSame($input, $out['echo']);
        $this->assertSame(120, $out['bodyLength']);
        $this->assertSame('2026-07-01 14:05:09', $out['receivedAt']);
    }

    public function testEchoAcceptsBodyAtTheLimit(): void
    {
        $out = (new ClockApi())->run('echo', [], $this->ctx(bodyLength: ClockApi::ECHO_MAX_BYTES));

        $this->assertSame(4096, $out['bodyLength']);
    }

    public function testEchoRejectsBodyOverTheLimit(): void
    {
        try {
            (new ClockApi())->run('echo', ['text' => 'x'], $this->ctx(bodyLength: ClockApi::ECHO_MAX_BYTES + 1));
            $this->fail('Tělo nad limit mělo skončit chybou vstupu');
        } catch (MiniAppInputException $e) {
            $this->assertSame([['field' => '_form', 'code' => 'too_large', 'message' => 'The request body is larger than 4096 bytes']], $e->details);
        }
    }

    public function testUnknownOperationIsNotSilentlyAnswered(): void
    {
        // Runner neznámou operaci odmítne dřív (404); třída sama nic nevymýšlí.
        $this->expectException(\UnhandledMatchError::class);

        (new ClockApi())->run('reset', [], $this->ctx());
    }
}
