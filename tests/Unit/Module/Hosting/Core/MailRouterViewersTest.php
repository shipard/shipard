<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\I18n\ConfigLocalizer;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Core\Viewer\TableViewer;
use Shipard\Module\Hosting\Core\DataSourcesViewer;
use Shipard\Module\Hosting\Core\MailRouter\RouterReport;
use Shipard\Module\Hosting\Core\MailRouter\RouterReportStore;
use Shipard\Module\Hosting\Core\MailRoutersViewer;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryHostingMailDb;
use Shipard\Tests\Fixtures\Module\Hosting\RouterReportPayload;

/**
 * Report mail-routeru v detailu routeru a zdroje dat (#208 U22): štítek
 * stáří v řádku, tab Stav s reportem i bez, tab Příjem, tab Pošta.
 */
class MailRouterViewersTest extends TestCase
{
    use HostingConfig;

    private const NOW = '2026-12-11 12:00:00';

    private InMemoryHostingMailDb $db;
    private int $router;
    private int $ds;

    protected function setUp(): void
    {
        $this->db = InMemoryHostingMailDb::create();
        $this->router = $this->db->addRouter(['name' => 'EU-1', 'created' => '2026-12-01 08:00:00', 'note' => null]);
        $this->ds = $this->db->addDataSource(['ds_id' => 'abcd-efgh-ijkl-mnop', 'name' => 'Firma']);
    }

    /** @return array<string, TableDefinition> */
    private static function tables(): array
    {
        $out = [];
        foreach (['hosting_core_mail_routers', 'hosting_core_mail_router_days', 'hosting_core_mail_router_refusals', 'hosting_core_data_sources'] as $table) {
            $def = ConfigLocalizer::localize(
                JsoncParser::parseFile(dirname(__DIR__, 5) . '/modules/hosting/core/tables/' . $table . '.jsonc'),
                'cs',
            );
            $out[$table] = TableDefinition::fromArray($def + ['name' => $table]);
        }
        return $out;
    }

    /**
     * @template T of TableViewer
     * @param class-string<T> $class
     * @return T
     */
    private function viewer(string $class, string $table): TableViewer
    {
        $viewer = match ($class) {
            MailRoutersViewer::class => new class ($this->db, $table) extends MailRoutersViewer {
                protected function now(): \DateTimeImmutable { return new \DateTimeImmutable(MailRouterViewersTest::NOW_PUBLIC); }
            },
            DataSourcesViewer::class => new class ($this->db, $table) extends DataSourcesViewer {
                protected function now(): \DateTimeImmutable { return new \DateTimeImmutable(MailRouterViewersTest::NOW_PUBLIC); }
            },
        };
        $viewer->setConfig($this->hostingConfig());
        $viewer->setLanguage('cs');
        $viewer->setTables(self::tables());
        return $viewer;
    }

    public const string NOW_PUBLIC = self::NOW;

    /** @param array<string, mixed> $payload */
    private function report(array $payload, string $at): void
    {
        $report = RouterReport::fromArray($payload);
        $this->assertInstanceOf(RouterReport::class, $report);
        (new RouterReportStore($this->db))->save($this->router, $report, new \DateTimeImmutable($at));
    }

    /** @return array<string, array<string, mixed>> taby podle id */
    private function tabs(TableViewer $viewer, array $record): array
    {
        $method = new \ReflectionMethod($viewer, 'detailTabs');
        $tabs = [];
        foreach ($method->invoke($viewer, $record) as $tab) {
            $tabs[$tab['id']] = $tab;
        }
        return $tabs;
    }

    /** @param array<string, mixed> $content @return list<string> */
    private static function texts(array $content): array
    {
        $out = [];
        array_walk_recursive($content, static function (mixed $v) use (&$out): void {
            if (is_string($v)) {
                $out[] = $v;
            }
        });
        return $out;
    }

    private function routerRecord(): array
    {
        return $this->db->routers[$this->router] + ['last_report_at' => null, 'last_report' => null];
    }

    public function testRowTagFreshStaleAndMissing(): void
    {
        $viewer = $this->viewer(MailRoutersViewer::class, 'hosting_core_mail_routers');
        $base = ['id' => 1, 'name' => 'EU-1', 'domains' => 'a.cz', 'api_key_prefix' => 'x', 'docState' => 40];

        $fresh = $viewer->renderRow($base + ['last_report_at' => '2026-12-11 11:45:00'])['t2'];
        $stale = $viewer->renderRow($base + ['last_report_at' => '2026-12-11 11:44:59'])['t2'];
        $never = $viewer->renderRow($base + ['last_report_at' => null])['t2'];

        $this->assertContains(['text' => 'report před 15 min', 'class' => 'success'], $fresh);
        $this->assertContains(['text' => 'report před 15 min', 'class' => 'warning'], $stale);
        $this->assertContains(['text' => 'bez reportu', 'class' => 'warning'], $never);
    }

    public function testStateTabWithoutReport(): void
    {
        $tabs = $this->tabs($this->viewer(MailRoutersViewer::class, 'hosting_core_mail_routers'), $this->routerRecord());

        $this->assertSame(['overview', 'state', 'intake'], array_keys($tabs));
        $this->assertSame('Stav', $tabs['state']['label']);
        $this->assertSame(
            ['type' => 'notice', 'tone' => 'info', 'text' => 'Router zatím neposlal report.'],
            $tabs['state']['content'],
        );
        $this->assertSame('Příjem', $tabs['intake']['label']);
        $this->assertContains('Router za posledních 7 dní nenahlásil žádnou poštu pro zdroje dat.', self::texts($tabs['intake']['content']));
    }

    public function testStateTabWithReport(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['services']['worker'] = 'failed';
        $payload['queue']['deadLetter'] = 2;
        $this->report($payload, '2026-12-11 11:55:00');

        $tabs = $this->tabs($this->viewer(MailRoutersViewer::class, 'hosting_core_mail_routers'), $this->routerRecord());
        $content = $tabs['state']['content'];

        $this->assertSame('composite', $content['type']);
        $types = array_column($content['blocks'], 'type');
        $this->assertSame(['properties', 'heading', 'table'], $types, 'čerstvý report bez hlášky o stáří');
        $texts = self::texts($content);
        $this->assertContains('11.12.2026 11:55 (před 5 min)', $texts);
        $this->assertContains('0.3.0', $texts);
        $this->assertContains('5efde15', $texts);
        $services = $content['blocks'][2]['rows'];
        $worker = array_values(array_filter($services, static fn (array $r): bool => $r['service'] === 'worker'))[0];
        $this->assertSame(['service' => 'worker', 'state' => 'failed', '_class' => 'error'], $worker);
    }

    public function testStateTabWarnsAboutStaleReport(): void
    {
        $this->report(RouterReportPayload::valid(), '2026-12-11 11:00:00');

        $tabs = $this->tabs($this->viewer(MailRoutersViewer::class, 'hosting_core_mail_routers'), $this->routerRecord());

        $first = $tabs['state']['content']['blocks'][0];
        $this->assertSame('notice', $first['type']);
        $this->assertSame('warning', $first['tone']);
    }

    public function testIntakeTab(): void
    {
        $this->report(RouterReportPayload::valid(), '2026-12-11 11:55:00');

        $tabs = $this->tabs($this->viewer(MailRoutersViewer::class, 'hosting_core_mail_routers'), $this->routerRecord());
        $blocks = $tabs['intake']['content']['blocks'];

        $this->assertSame(['heading', 'table', 'heading', 'table', 'hint'], array_column($blocks, 'type'));
        $this->assertSame('Přijato', $blocks[1]['columns'][2]['label']);
        $this->assertSame(
            [['day' => '11.12.2026', 'dataSource' => 'Firma', 'accepted' => '12', 'delivered' => '12', 'deadLetter' => '0']],
            $blocks[1]['rows'],
        );
        $this->assertSame(
            [['day' => '11.12.2026', 'verdict' => 'Odmítnuto', 'reason' => 'unknown_domain', 'count' => '31']],
            $blocks[3]['rows'],
        );
    }

    public function testDataSourceMailTab(): void
    {
        $this->report(RouterReportPayload::valid(), '2026-12-11 11:55:00');
        $other = $this->db->addRouter(['name' => 'EU-2']);
        $payload = RouterReportPayload::valid();
        $payload['dataSources'][0]['accepted'] = 3;
        $payload['dataSources'][0]['delivered'] = 2;
        $payload['dataSources'][0]['deadLetter'] = 1;
        $report = RouterReport::fromArray($payload);
        $this->assertInstanceOf(RouterReport::class, $report);
        (new RouterReportStore($this->db))->save($other, $report, new \DateTimeImmutable('2026-12-11 11:56:00'));

        $viewer = $this->viewer(DataSourcesViewer::class, 'hosting_core_data_sources');
        $tabs = $this->tabs($viewer, $this->db->dataSources[$this->ds] + ['url_app' => '', 'lifecycle' => 'active']);

        $this->assertSame('Pošta', $tabs['mail']['label']);
        $table = $tabs['mail']['content']['blocks'][0];
        $this->assertSame(
            [['day' => '11.12.2026', 'accepted' => '15', 'delivered' => '14', 'deadLetter' => '1', '_class' => 'error']],
            $table['rows'],
        );
    }

    public function testDataSourceMailTabEmpty(): void
    {
        $viewer = $this->viewer(DataSourcesViewer::class, 'hosting_core_data_sources');
        $tabs = $this->tabs($viewer, $this->db->dataSources[$this->ds] + ['url_app' => '', 'lifecycle' => 'active']);

        $this->assertSame('empty', $tabs['mail']['content']['type']);
    }

    public function testDataSourceOverviewShowsTheConversionSection(): void
    {
        // Sekce převodu požadavku (#191 D36) — skupina Převod v Přehledu.
        $viewer = $this->viewer(DataSourcesViewer::class, 'hosting_core_data_sources');
        $record = $this->db->dataSources[$this->ds] + ['url_app' => '', 'lifecycle' => 'request'];

        $plain = $this->tabs($viewer, $record)['overview']['content']['groups'];
        $this->assertNotContains('Převod', array_column($plain, 'title'));

        $record['conversion'] = '{"source":"testSystem-123456","transport":"sshGateway",'
            . '"settings":{"remote":"old-1"},"modules":["imports.testSystem"]}';
        $groups = $this->tabs($viewer, $record)['overview']['content']['groups'];
        $group = $groups[array_search('Převod', array_column($groups, 'title'), true)];

        $this->assertSame([
            ['label' => 'Zdroj převodu', 'value' => 'testSystem-123456'],
            ['label' => 'Přenos', 'value' => 'sshGateway'],
            ['label' => 'Nastavení přenosu', 'value' => 'remote = old-1'],
            ['label' => 'Zapínané moduly', 'value' => 'imports.testSystem'],
        ], $group['items']);
    }
}
