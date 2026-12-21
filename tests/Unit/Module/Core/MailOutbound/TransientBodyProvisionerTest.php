<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\MailOutbound;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Mail\TransientBody;
use Shipard\Core\Module\ModuleProvisionContext;
use Shipard\Module\Core\MailOutbound\TransientBodyProvisioner;

/**
 * Úklid fronty při `ds-upgrade` (#220 D9): provisioner hlásí jen to, co
 * změnil — běží s každým `ds-upgrade`. Které řádky pravidlo vybere, hlídá
 * nad skutečnou databází `TransientBodyPurgeTest`.
 */
class TransientBodyProvisionerTest extends TestCase
{
    /**
     * @param list<int> $affected počty řádků po prvním a druhém UPDATE
     * @return array{0: array<string, array{created: int, existing: int}>, 1: list<array<int, mixed>>}
     */
    private function provision(array $affected): array
    {
        $db = $this->createMock(DataSourceConnection::class);
        $calls = [];
        $db->method('execute')->willReturnCallback(function (mixed ...$args) use (&$calls): void {
            $calls[] = $args;
        });
        $db->method('getAffectedRows')->willReturnOnConsecutiveCalls(...$affected);

        $report = new TransientBodyProvisioner()->provision(
            new ModuleProvisionContext($db, $this->createMock(DataSourceConfig::class), null),
        );

        return [$report, $calls];
    }

    public function testReportsPurgedAndMarkedMessages(): void
    {
        [$report, $calls] = $this->provision([3, 1]);

        $this->assertSame([
            'one-time links removed from sent mail'   => ['created' => 3, 'existing' => 0],
            'unsent mail with a one-time link marked' => ['created' => 1, 'existing' => 0],
        ], $report);

        // Odeslané zprávy `auth:…` přijdou o tělo, neodeslané dostanou příznak.
        $this->assertCount(2, $calls);
        $this->assertStringContainsString("state = 'sent'", $calls[0][0]);
        $this->assertStringContainsString('body_html = NULL', $calls[0][0]);
        $this->assertSame([TransientBody::REMOVED_TEXT, 'auth:', TransientBody::REMOVED_TEXT], array_slice($calls[0], 1));
        $this->assertStringContainsString("state <> 'sent'", $calls[1][0]);
        $this->assertStringNotContainsString('body_text', $calls[1][0]);
        $this->assertSame(['auth:'], array_slice($calls[1], 1));
    }

    public function testSecondRunReportsNothing(): void
    {
        [$report] = $this->provision([0, 0]);

        $this->assertSame([], $report);
    }

    public function testReportsOnlyWhatChanged(): void
    {
        [$report] = $this->provision([0, 2]);

        $this->assertSame(['unsent mail with a one-time link marked' => ['created' => 2, 'existing' => 0]], $report);
    }
}
