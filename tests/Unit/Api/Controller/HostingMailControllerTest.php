<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\TestCase;
use Shipard\Api\Controller\HostingMailController;
use Shipard\Api\Request;
use Shipard\Api\Response;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Module\Hosting\Core\MailRouter\MailLookupSources;
use Shipard\Module\Test\HostingKeys\FixtureLookupSource;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryHostingMailDb;
use Shipard\Tests\Fixtures\Module\Hosting\RouterReportPayload;

class HostingMailControllerTest extends TestCase
{
    private const TOKEN = 'shpd_hk_' . 'abcdefghijkl' . 'mnopqrstuvwxyz0123456789ABCDEFG';

    private DsSecretCipher $cipher;
    private InMemoryHostingMailDb $db;
    private HostingMailController $ctrl;

    protected function setUp(): void
    {
        // Fixture modul test.hostingKeys (zdroj záznamů lookupu, #191 D30).
        ModuleClassLoader::register(new ModulePathResolver([
            dirname(__DIR__, 4) . '/modules',
            dirname(__DIR__, 3) . '/Fixtures/modules',
        ]));
        $this->cipher = DsSecretCipher::fromKey(str_repeat('k', 32));
        $this->db = InMemoryHostingMailDb::create();
        $this->db->addRouter([
            'name' => 'Mail EU-1',
            'domains' => 'shipard.email,example.com',
            'api_key_prefix' => substr(substr(self::TOKEN, strlen('shpd_hk_')), 0, 12),
            'api_key_hash' => hash('sha256', self::TOKEN),
        ]);
        $this->ctrl = new HostingMailController(
            $this->createMock(DataSourceConfig::class),
            cipher: $this->cipher,
        );
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 4) . '/modules']));
    }

    /** @return array<string, TableDefinition> */
    private function tables(): array
    {
        $make = fn (string $name, int $tableId) => TableDefinition::fromArray([
            'tableId' => $tableId,
            'name' => $name,
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
            ],
        ]);
        return [
            'hosting_core_mail_routers' => $make('hosting_core_mail_routers', 434),
            'hosting_core_data_sources' => $make('hosting_core_data_sources', 431),
        ];
    }

    private function req(string|false $token = self::TOKEN, ?string $ifNoneMatch = null): Request
    {
        $server = ['HTTP_HOST' => '127.0.0.1'];
        if ($token !== false) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }
        if ($ifNoneMatch !== null) {
            $server['HTTP_IF_NONE_MATCH'] = $ifNoneMatch;
        }
        return Request::fromArray('GET', '/api/v1/_hosting/mail/lookup', [], '', $server);
    }

    private function getStatus(Response $response): int
    {
        $ref = new \ReflectionClass($response);
        return $ref->getProperty('status')->getValue($response);
    }

    /** @return array<string, array{api_url: string, api_token: string}> */
    private function dataSourcesOf(Response $resp): array
    {
        $payload = $resp->getPayload();
        return array_map(
            static fn ($e) => (array) $e,
            (array) $payload['data_sources'],
        );
    }

    // -------------------------------------------------------------------------
    // Gate + auth
    // -------------------------------------------------------------------------

    public function testMissingTablesReturns404(): void
    {
        $resp = $this->ctrl->lookup($this->req(), $this->db, []);
        $this->assertSame(404, $this->getStatus($resp));
    }

    public function testMissingTokenReturns401(): void
    {
        $resp = $this->ctrl->lookup($this->req(token: false), $this->db, $this->tables());
        $this->assertSame(401, $this->getStatus($resp));
        $this->assertSame('Router key required', $resp->getPayload()['error']['message']);
    }

    public function testInvalidTokenReturns401(): void
    {
        $resp = $this->ctrl->lookup(
            $this->req(token: 'shpd_hk_' . str_repeat('X', 43)),
            $this->db,
            $this->tables(),
        );
        $this->assertSame(401, $this->getStatus($resp));
    }

    public function testRevokedKeyReturns401(): void
    {
        $this->db->routers[1]['api_key_prefix'] = null;
        $this->db->routers[1]['api_key_hash'] = null;

        $resp = $this->ctrl->lookup($this->req(), $this->db, $this->tables());
        $this->assertSame(401, $this->getStatus($resp));
    }

    public function testArchivedRouterReturns401(): void
    {
        $this->db->routers[1]['docState'] = 90;

        $resp = $this->ctrl->lookup($this->req(), $this->db, $this->tables());
        $this->assertSame(401, $this->getStatus($resp));
    }

    // -------------------------------------------------------------------------
    // Obsah
    // -------------------------------------------------------------------------

    public function testServesOnlyActiveDataSourcesWithToken(): void
    {
        $this->db->addDataSource([
            'ds_id' => 'a3f2-b8c1-d4e7-f9a0',
            'url_app' => 'https://one.shpd.dev',
            'mail_token' => $this->cipher->encrypt('shpd_ak_' . str_repeat('1', 32)),
        ]);
        $this->db->addDataSource([
            'ds_id' => 'x9y8-w7v6-u5t4-s3r2',
            'url_app' => 'https://two.shpd.dev',
            'mail_token' => null,
        ]);
        $this->db->addDataSource([
            'ds_id' => 'aaaa-bbbb-cccc-dddd',
            'url_app' => 'https://three.shpd.dev',
            'lifecycle' => 'request',
            'mail_token' => $this->cipher->encrypt('shpd_ak_' . str_repeat('2', 32)),
        ]);
        $this->db->addDataSource([
            'ds_id' => 'eeee-ffff-gggg-hhhh',
            'url_app' => 'https://four.shpd.dev',
            'docState' => 90,
            'mail_token' => $this->cipher->encrypt('shpd_ak_' . str_repeat('3', 32)),
        ]);

        $resp = $this->ctrl->lookup($this->req(), $this->db, $this->tables());
        $this->assertSame(200, $this->getStatus($resp));

        $payload = $resp->getPayload();
        $this->assertSame(['example.com', 'shipard.email'], $payload['hosts']);

        $dataSources = $this->dataSourcesOf($resp);
        $this->assertSame(['a3f2-b8c1-d4e7-f9a0'], array_keys($dataSources));
        $this->assertSame('https://one.shpd.dev', $dataSources['a3f2-b8c1-d4e7-f9a0']['api_url']);
        // Token je v odpovědi dešifrovaný.
        $this->assertSame('shpd_ak_' . str_repeat('1', 32), $dataSources['a3f2-b8c1-d4e7-f9a0']['api_token']);
    }

    public function testWebIdAliasIsIncludedWhenSet(): void
    {
        $this->db->addDataSource([
            'ds_id' => 'a3f2-b8c1-d4e7-f9a0',
            'web_id' => 'firma-jedna',
            'url_app' => 'https://firma-jedna.shpd.dev',
            'mail_token' => $this->cipher->encrypt('shpd_ak_' . str_repeat('1', 32)),
        ]);

        $dataSources = $this->dataSourcesOf(
            $this->ctrl->lookup($this->req(), $this->db, $this->tables()),
        );

        $this->assertSame(['a3f2-b8c1-d4e7-f9a0', 'firma-jedna'], array_keys($dataSources));
        $this->assertSame($dataSources['a3f2-b8c1-d4e7-f9a0'], $dataSources['firma-jedna']);
    }

    public function testUndecryptableTokenSkipsDataSourceOnly(): void
    {
        $this->db->addDataSource([
            'ds_id' => 'a3f2-b8c1-d4e7-f9a0',
            'url_app' => 'https://one.shpd.dev',
            'mail_token' => 'not-a-valid-ciphertext',
        ]);
        $this->db->addDataSource([
            'ds_id' => 'x9y8-w7v6-u5t4-s3r2',
            'url_app' => 'https://two.shpd.dev',
            'mail_token' => $this->cipher->encrypt('shpd_ak_' . str_repeat('2', 32)),
        ]);

        $resp = $this->ctrl->lookup($this->req(), $this->db, $this->tables());
        $this->assertSame(200, $this->getStatus($resp));
        $this->assertSame(['x9y8-w7v6-u5t4-s3r2'], array_keys($this->dataSourcesOf($resp)));
    }

    public function testEmptyDataSourcesSerializeAsObject(): void
    {
        $resp = $this->ctrl->lookup($this->req(), $this->db, $this->tables());
        $this->assertSame(200, $this->getStatus($resp));
        // Prázdná mapa musí být {} (object), ne [] — mail_router parsuje dict.
        $this->assertInstanceOf(\stdClass::class, $resp->getPayload()['data_sources']);
    }

    // -------------------------------------------------------------------------
    // Zdroje záznamů lookupu (#191 D30)
    // -------------------------------------------------------------------------

    private function withSource(): HostingMailController
    {
        FixtureLookupSource::$entries = [];
        FixtureLookupSource::$fail = false;
        return new HostingMailController(
            $this->createMock(DataSourceConfig::class),
            cipher: $this->cipher,
            sources: MailLookupSources::of([new FixtureLookupSource()]),
        );
    }

    private function addOwnDataSource(): void
    {
        $this->db->addDataSource([
            'ds_id' => 'a3f2-b8c1-d4e7-f9a0',
            'web_id' => 'firma-jedna',
            'url_app' => 'https://firma-jedna.shpd.dev',
            'mail_token' => $this->cipher->encrypt('shpd_ak_' . str_repeat('1', 32)),
        ]);
    }

    public function testSourceEntriesAreAddedWithTargetAndOwnEntriesStayUnchanged(): void
    {
        $this->addOwnDataSource();
        $before = $this->ctrl->lookup($this->req(), $this->db, $this->tables());

        $ctrl = $this->withSource();
        FixtureLookupSource::$entries = [
            'stary-alias' => ['api_url' => 'https://old.example.com/x', 'api_token' => 'shpd_mr_' . str_repeat('a', 64), 'target' => 'legacy'],
            '12345678901234' => ['api_url' => 'https://old.example.com/x', 'api_token' => 'shpd_mr_' . str_repeat('a', 64), 'target' => 'legacy'],
        ];
        $resp = $ctrl->lookup($this->req(), $this->db, $this->tables());

        $this->assertSame(200, $this->getStatus($resp));
        $dataSources = $this->dataSourcesOf($resp);
        // Číselný klíč (gid starého systému) je v PHP poli int; v JSON je to řetězec.
        $this->assertSame(['12345678901234', 'a3f2-b8c1-d4e7-f9a0', 'firma-jedna', 'stary-alias'], array_map('strval', array_keys($dataSources)));
        $this->assertStringContainsString('"12345678901234":{', (string) json_encode($resp->getPayload(), JSON_UNESCAPED_SLASHES));
        $this->assertSame('legacy', $dataSources['stary-alias']['target']);
        // Záznamy vlastních zdrojů dat nenesou target (chybí = shpd) a jsou beze změny.
        $this->assertSame($this->dataSourcesOf($before)['a3f2-b8c1-d4e7-f9a0'], $dataSources['a3f2-b8c1-d4e7-f9a0']);
        $this->assertArrayNotHasKey('target', $dataSources['firma-jedna']);
        $this->assertNotSame($before->getHeaders()['ETag'], $resp->getHeaders()['ETag']);
    }

    public function testWithoutSourcesLookupAndEtagAreUnchanged(): void
    {
        $this->addOwnDataSource();
        $plain = $this->ctrl->lookup($this->req(), $this->db, $this->tables());
        $empty = (new HostingMailController(
            $this->createMock(DataSourceConfig::class),
            cipher: $this->cipher,
            sources: MailLookupSources::none(),
        ))->lookup($this->req(), $this->db, $this->tables());
        $noEntries = $this->withSource()->lookup($this->req(), $this->db, $this->tables());

        $this->assertSame($plain->getHeaders()['ETag'], $empty->getHeaders()['ETag']);
        $this->assertSame($plain->getHeaders()['ETag'], $noEntries->getHeaders()['ETag']);
    }

    public function testSourceKeyCollidingWithOwnEntryIsSkipped(): void
    {
        $this->addOwnDataSource();
        $ctrl = $this->withSource();
        FixtureLookupSource::$entries = [
            'firma-jedna' => ['api_url' => 'https://old.example.com/x', 'api_token' => 'shpd_mr_' . str_repeat('b', 64), 'target' => 'legacy'],
            'jina' => ['api_url' => 'https://old.example.com/y', 'api_token' => 'shpd_mr_' . str_repeat('c', 64), 'target' => 'legacy'],
        ];

        $dataSources = $this->dataSourcesOf($ctrl->lookup($this->req(), $this->db, $this->tables()));

        $this->assertSame(['a3f2-b8c1-d4e7-f9a0', 'firma-jedna', 'jina'], array_keys($dataSources));
        $this->assertSame('https://firma-jedna.shpd.dev', $dataSources['firma-jedna']['api_url']);
        $this->assertArrayNotHasKey('target', $dataSources['firma-jedna']);
    }

    public function testFailingSourceReturns503WithoutLookup(): void
    {
        $this->addOwnDataSource();
        $ctrl = $this->withSource();
        FixtureLookupSource::$fail = true;

        $resp = $ctrl->lookup($this->req(), $this->db, $this->tables());

        $this->assertSame(503, $this->getStatus($resp));
        $payload = $resp->getPayload();
        $this->assertSame('LOOKUP_SOURCE_FAILED', $payload['error']['code']);
        $this->assertArrayNotHasKey('data_sources', $payload);
        $this->assertStringNotContainsString('shpd_ak_', json_encode($payload));
    }

    // -------------------------------------------------------------------------
    // ETag / 304
    // -------------------------------------------------------------------------

    public function testEtagIsStableAndConditionalGetReturns304(): void
    {
        $this->db->addDataSource([
            'ds_id' => 'a3f2-b8c1-d4e7-f9a0',
            'url_app' => 'https://one.shpd.dev',
            'mail_token' => $this->cipher->encrypt('shpd_ak_' . str_repeat('1', 32)),
        ]);

        $first = $this->ctrl->lookup($this->req(), $this->db, $this->tables());
        $second = $this->ctrl->lookup($this->req(), $this->db, $this->tables());

        $etag = $first->getHeaders()['ETag'] ?? null;
        $this->assertNotNull($etag);
        $this->assertSame($etag, $second->getHeaders()['ETag'] ?? null);

        $conditional = $this->ctrl->lookup(
            $this->req(ifNoneMatch: $etag),
            $this->db,
            $this->tables(),
        );
        $this->assertSame(304, $this->getStatus($conditional));
        $this->assertNull($conditional->getPayload());
        $this->assertSame($etag, $conditional->getHeaders()['ETag'] ?? null);
    }

    public function testEtagChangesWithContent(): void
    {
        $first = $this->ctrl->lookup($this->req(), $this->db, $this->tables());
        $etagEmpty = $first->getHeaders()['ETag'];

        $this->db->addDataSource([
            'ds_id' => 'a3f2-b8c1-d4e7-f9a0',
            'url_app' => 'https://one.shpd.dev',
            'mail_token' => $this->cipher->encrypt('shpd_ak_' . str_repeat('1', 32)),
        ]);

        $second = $this->ctrl->lookup($this->req(ifNoneMatch: $etagEmpty), $this->db, $this->tables());
        $this->assertSame(200, $this->getStatus($second));
        $this->assertNotSame($etagEmpty, $second->getHeaders()['ETag']);
    }

    public function testWeakIfNoneMatchMatches(): void
    {
        $first = $this->ctrl->lookup($this->req(), $this->db, $this->tables());
        $etag = $first->getHeaders()['ETag'];

        $conditional = $this->ctrl->lookup(
            $this->req(ifNoneMatch: 'W/' . $etag),
            $this->db,
            $this->tables(),
        );
        $this->assertSame(304, $this->getStatus($conditional));
    }

    // -------------------------------------------------------------------------
    // Report (#208 D9, §5.3a)
    // -------------------------------------------------------------------------

    /** @return array<string, TableDefinition> */
    private function reportTables(): array
    {
        $make = fn (string $name, int $tableId) => TableDefinition::fromArray([
            'tableId' => $tableId,
            'name' => $name,
            'columns' => [
                ['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true],
            ],
        ]);
        return $this->tables() + [
            'hosting_core_mail_router_days' => $make('hosting_core_mail_router_days', 494),
            'hosting_core_mail_router_refusals' => $make('hosting_core_mail_router_refusals', 495),
        ];
    }

    /** @param array<mixed>|string $body */
    private function reportReq(array|string $body, string|false $token = self::TOKEN, ?int $contentLength = null): Request
    {
        $raw = is_string($body) ? $body : (string) json_encode($body);
        $server = ['HTTP_HOST' => '127.0.0.1', 'CONTENT_TYPE' => 'application/json'];
        if ($token !== false) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }
        if ($contentLength !== null) {
            $server['CONTENT_LENGTH'] = (string) $contentLength;
        }
        return Request::fromArray('POST', '/api/v1/_hosting/mail/report', [], $raw, $server);
    }

    private function report(Request $request): Response
    {
        return $this->ctrl->report($request, $this->db, $this->reportTables(), new \DateTimeImmutable('2026-12-11 13:00:00'));
    }

    private function assertNothingWritten(): void
    {
        $this->assertArrayNotHasKey('last_report_at', $this->db->routers[1]);
        $this->assertSame([], $this->db->days);
        $this->assertSame([], $this->db->refusals);
    }

    public function testReportMissingTablesReturns404(): void
    {
        $resp = $this->ctrl->report($this->reportReq(RouterReportPayload::valid()), $this->db, $this->tables());
        $this->assertSame(404, $this->getStatus($resp));
    }

    public function testReportMissingTokenReturns401(): void
    {
        $resp = $this->report($this->reportReq(RouterReportPayload::valid(), token: false));
        $this->assertSame(401, $this->getStatus($resp));
        $this->assertSame('Router key required', $resp->getPayload()['error']['message']);
        $this->assertNothingWritten();
    }

    public function testReportInvalidTokenReturns401(): void
    {
        $resp = $this->report($this->reportReq(RouterReportPayload::valid(), token: 'shpd_hk_' . str_repeat('X', 43)));
        $this->assertSame(401, $this->getStatus($resp));
        $this->assertNothingWritten();
    }

    public function testReportRevokedKeyReturns401(): void
    {
        $this->db->routers[1]['api_key_prefix'] = null;
        $this->db->routers[1]['api_key_hash'] = null;

        $resp = $this->report($this->reportReq(RouterReportPayload::valid()));
        $this->assertSame(401, $this->getStatus($resp));
        $this->assertNothingWritten();
    }

    public function testReportArchivedRouterReturns401(): void
    {
        $this->db->routers[1]['docState'] = 90;

        $resp = $this->report($this->reportReq(RouterReportPayload::valid()));
        $this->assertSame(401, $this->getStatus($resp));
        $this->assertNothingWritten();
    }

    public function testReportTooLargeByContentLengthReturns413(): void
    {
        $resp = $this->report($this->reportReq(RouterReportPayload::valid(), contentLength: HostingMailController::REPORT_MAX_BYTES + 1));
        $this->assertSame(413, $this->getStatus($resp));
        $this->assertSame('PAYLOAD_TOO_LARGE', $resp->getPayload()['error']['code']);
        $this->assertNothingWritten();
    }

    public function testReportTooLargeWithoutContentLengthReturns413(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['padding'] = str_repeat('x', HostingMailController::REPORT_MAX_BYTES);

        $resp = $this->report($this->reportReq($payload));
        $this->assertSame(413, $this->getStatus($resp));
        $this->assertNothingWritten();
    }

    public function testReportUnknownFormatReturns422(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['format'] = 'shpd.mailRouter.report.v9';

        $resp = $this->report($this->reportReq($payload));
        $this->assertSame(422, $this->getStatus($resp));
        $this->assertSame('REPORT_FORMAT_UNSUPPORTED', $resp->getPayload()['error']['code']);
        $this->assertNothingWritten();
    }

    public function testReportInvalidPayloadReturns422WithPaths(): void
    {
        $payload = RouterReportPayload::valid();
        $payload['dataSources'][0]['day'] = '2026-11-01';
        $payload['refusals'][0]['count'] = -1;

        $resp = $this->report($this->reportReq($payload));
        $this->assertSame(422, $this->getStatus($resp));
        $error = $resp->getPayload()['error'];
        $this->assertSame('VALIDATION_ERROR', $error['code']);
        $this->assertSame(['dataSources.0.day', 'refusals.0.count'], array_column($error['details'], 'path'));
        $this->assertNothingWritten();
    }

    public function testReportNonJsonBodyReturns422(): void
    {
        $resp = $this->report($this->reportReq('not json'));
        $this->assertSame(422, $this->getStatus($resp));
        $this->assertSame('VALIDATION_ERROR', $resp->getPayload()['error']['code']);
        $this->assertNothingWritten();
    }

    public function testReportIsStoredAndAnswered(): void
    {
        $this->db->addDataSource(['ds_id' => 'abcd-efgh-ijkl-mnop']);
        $payload = RouterReportPayload::valid();
        $payload['dataSources'][] = ['day' => '2026-12-11', 'key' => 'unknown-ds', 'accepted' => 1, 'delivered' => 1, 'deadLetter' => 0];

        $resp = $this->report($this->reportReq($payload));

        $this->assertSame(200, $this->getStatus($resp));
        $this->assertSame(
            ['ok' => true, 'accepted' => ['dataSources' => 1, 'refusals' => 1], 'unknownKeys' => 1],
            $resp->getPayload()['data'],
        );
        $this->assertSame('2026-12-11 13:00:00', $this->db->routers[1]['last_report_at']);
        $this->assertCount(1, $this->db->days);
        $this->assertCount(1, $this->db->refusals);
    }
}
