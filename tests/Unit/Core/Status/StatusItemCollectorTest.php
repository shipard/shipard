<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Status;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Status\StatusContext;
use Shipard\Core\Status\StatusItem;
use Shipard\Core\Status\StatusItemCollector;
use Shipard\Core\Status\StatusItemProvider;
use Shipard\Core\Status\StatusItemRegistry;

/**
 * Sběr položek stavového řádku (#128 D6, U3): pořadí poskytovatelů,
 * izolace výjimky, duplicitní id položky, neplatná akce, skupina `device`.
 */
final class StatusItemCollectorTest extends TestCase
{
    private string $logPath;

    protected function setUp(): void
    {
        $this->logPath = sys_get_temp_dir() . '/shpd_status_' . uniqid('', true) . '.log';
        ErrorLogger::resetForTesting();
        ErrorLogger::setLogPath($this->logPath);
    }

    protected function tearDown(): void
    {
        ErrorLogger::resetForTesting();
        if (is_file($this->logPath)) {
            unlink($this->logPath);
        }
    }

    public function testItemsFollowProviderOrder(): void
    {
        $registry = new StatusItemRegistry();
        $registry->add('b.second', 20, self::provider(fn () => [self::item('b.two')]));
        $registry->add('a.first', 10, self::provider(fn () => [self::item('a.one'), self::item('a.two')]));

        $out = (new StatusItemCollector())->collect($this->context(), $registry);

        $this->assertSame(['a.one', 'a.two', 'b.two'], array_column($out, 'id'));
        $this->assertSame(
            ['id', 'group', 'tone', 'icon', 'label', 'text', 'order', 'actions', 'progress'],
            array_keys($out[0]),
        );
        $this->assertFileDoesNotExist($this->logPath);
    }

    public function testNoProvidersGiveEmptyList(): void
    {
        $this->assertSame([], (new StatusItemCollector())->collect($this->context(), new StatusItemRegistry()));
    }

    public function testFailingProviderIsIsolated(): void
    {
        $registry = new StatusItemRegistry();
        $registry->add('a.ok', 10, self::provider(fn () => [self::item('a.one')]));
        $registry->add('b.broken', 20, self::provider(fn () => throw new \RuntimeException('boom')));
        $registry->add('c.ok', 30, self::provider(fn () => [self::item('c.one')]));

        $out = (new StatusItemCollector())->collect($this->context(), $registry);

        $this->assertSame(['a.one', 'c.one'], array_column($out, 'id'));
        $this->assertStringContainsString('Status item provider failed: b.broken', (string) file_get_contents($this->logPath));
    }

    public function testDeviceGroupDropsTheWholeProvider(): void
    {
        $registry = new StatusItemRegistry();
        $registry->add('a.device', 10, self::provider(fn () => [
            self::item('a.fine'),
            new StatusItem('a.printer', 'device', 'warning', 'plug', 'Printer', 'Printer is offline.'),
        ]));
        $registry->add('b.ok', 20, self::provider(fn () => [self::item('b.one')]));

        $out = (new StatusItemCollector())->collect($this->context(), $registry);

        $this->assertSame(['b.one'], array_column($out, 'id'));
        $this->assertStringContainsString('Status item provider failed: a.device', (string) file_get_contents($this->logPath));
    }

    public function testDuplicateItemIdKeepsTheFirst(): void
    {
        $registry = new StatusItemRegistry();
        $registry->add('a.first', 10, self::provider(fn () => [self::item('shared.id', 'First')]));
        $registry->add('b.second', 20, self::provider(fn () => [self::item('shared.id', 'Second'), self::item('b.one')]));

        $out = (new StatusItemCollector())->collect($this->context(), $registry);

        $this->assertSame(['shared.id', 'b.one'], array_column($out, 'id'));
        $this->assertSame('First', $out[0]['label']);
        $this->assertStringContainsString('Status item id is already taken', (string) file_get_contents($this->logPath));
    }

    public function testNonItemValueIsSkipped(): void
    {
        $registry = new StatusItemRegistry();
        $registry->add('a.mixed', 10, self::provider(fn () => [['id' => 'raw.array'], self::item('a.one')]));

        $out = (new StatusItemCollector())->collect($this->context(), $registry);

        $this->assertSame(['a.one'], array_column($out, 'id'));
        $this->assertStringContainsString('is not a StatusItem', (string) file_get_contents($this->logPath));
    }

    public function testOnlyNavigationActionsSurvive(): void
    {
        $viewer = ['id' => 'v', 'label' => 'Viewer', 'kind' => 'open_viewer', 'target' => ['viewerId' => 'core.mail.sent', 'recordId' => 5]];
        $panel  = ['id' => 'p', 'label' => 'Panel', 'kind' => 'open_panel', 'target' => ['panelId' => 'addons']];
        $report = ['id' => 'r', 'label' => 'Report', 'kind' => 'open_report', 'target' => ['reportId' => 'economy.vat.returnLive'], 'primary' => true];
        // Stránka modulu (#194 D4) — čtvrtý navigační druh.
        $page   = ['id' => 'g', 'label' => 'Page', 'kind' => 'open_page', 'target' => ['pageId' => 'test.pages.demo']];

        $registry = new StatusItemRegistry();
        $registry->add('a.actions', 10, self::provider(fn () => [
            new StatusItem('a.one', 'module', 'info', 'info', 'One', 'Text.', actions: [
                $viewer,
                ['id' => 'f', 'label' => 'Form', 'kind' => 'open_form', 'target' => ['table' => 'base_persons_persons', 'mode' => 'create']],
                $panel,
                ['id' => 'x', 'label' => 'No target', 'kind' => 'open_viewer', 'target' => []],
                ['id' => 'y', 'kind' => 'open_panel', 'target' => ['panelId' => 'addons']],
                'not an action',
                $report,
                $page,
                ['id' => 'z', 'label' => 'No page', 'kind' => 'open_page', 'target' => ['viewerId' => 'core.mail.sent']],
            ]),
        ]));

        $out = (new StatusItemCollector())->collect($this->context(), $registry);

        // Položka zůstává, vypadnou jen akce mimo U3; klíče mimo kontrakt se neposílají.
        $this->assertSame(['a.one'], array_column($out, 'id'));
        unset($report['primary']);
        $this->assertSame([$viewer, $panel, $report, $page], $out[0]['actions']);

        $log = (string) file_get_contents($this->logPath);
        $this->assertSame(5, substr_count($log, 'Status item action skipped'));
        $this->assertStringContainsString('action kind is not a navigation kind', $log);
        $this->assertStringContainsString('action target has no viewerId', $log);
        $this->assertStringContainsString('action target has no pageId', $log);
        $this->assertStringContainsString('action has no label', $log);
        $this->assertStringContainsString('action is not an object', $log);
    }

    private function context(): StatusContext
    {
        return new StatusContext(
            $this->createStub(DataSourceConnection::class),
            null,
            $this->createStub(DataSourceConfig::class),
            null,
            'cs',
        );
    }

    private static function item(string $id, string $label = 'Label'): StatusItem
    {
        return new StatusItem($id, StatusItem::GROUP_MODULE, StatusItem::TONE_INFO, 'info', $label, 'Text.');
    }

    /** @param \Closure(): array<mixed> $items */
    private static function provider(\Closure $items): StatusItemProvider
    {
        return new class ($items) implements StatusItemProvider {
            public function __construct(private readonly \Closure $items) {}

            public function collect(StatusContext $context): array
            {
                return ($this->items)();
            }
        };
    }
}
