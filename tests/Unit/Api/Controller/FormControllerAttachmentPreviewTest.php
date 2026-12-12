<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\FormController;
use Shipard\Api\Response;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Form\FormRegistry;
use Shipard\Core\Module\ModuleDefinition;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModuleUiExtensions;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Tests\Fixtures\Core\Viewer\ViewerTexts;
use Shipard\Tests\Unit\Core\Module\UiExtensionFixtures;

/**
 * `GET /_ui/form/{table}/attachment-preview/{id}` (#202 D165, U8): skupiny
 * příloh záznamu pro panel náhledu ve formuláři — tatáž služba jako detail
 * (poskytovatelé `attachmentGroups` + vlastní přílohy), přístup k tabulce
 * jako `meta`, nenalezený záznam 404.
 */
final class FormControllerAttachmentPreviewTest extends TestCase
{
    use UiExtensionFixtures;

    private const FILE = ['id' => 101, 'name' => 'faktura.pdf', 'file_name' => 'f.pdf', 'file_size' => 2048, 'mime_type' => 'application/pdf', 'send_with_record' => 0];

    private const DOCS_CORE_MODULE = __DIR__ . '/../../../../modules/docs/core';

    protected function setUp(): void
    {
        $this->setUpUiExtensionFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownUiExtensionFixtures();
    }

    /**
     * @param array<string, mixed>|null $record řádek, který vrací SELECT záznamu
     * @param list<array<string, mixed>> $files vlastní přílohy záznamu
     */
    private function db(?array $record = ['id' => 7], array $files = []): DataSourceConnection
    {
        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturn($record);
        $db->method('fetchAll')->willReturn($files);
        return $db;
    }

    private function registry(?ModuleUiExtensions $extensions = null): FormRegistry
    {
        $registry = new FormRegistry();
        $registry->setUiExtensions($extensions ?? ModuleUiExtensions::none());
        return $registry;
    }

    /** @param list<string> $classes krátká jména fixturových poskytovatelů */
    private function providers(array $classes): ModuleUiExtensions
    {
        return ModuleUiExtensions::fromModules([ModuleDefinition::fromArray([
            'id' => 'test.uiExtensions',
            'name' => 'addon',
            'attachmentGroups' => array_map(
                static fn (string $class): array => ['table' => self::UI_TABLE, 'class' => self::UI_NAMESPACE . $class],
                $classes,
            ),
        ])]);
    }

    /**
     * Definice tabulky příloh — bez ní zdroj dat přílohy nemá (hosting)
     * a vlastní přílohy záznamu se nenačítají.
     *
     * @param array<string, TableDefinition> $tables
     * @return array<string, TableDefinition>
     */
    private static function withAttachments(array $tables): array
    {
        return ViewerTexts::tables(['core_attachments_files']) + $tables;
    }

    private function admin(): AuthContext
    {
        return new AuthContext(true, 1, 'session', null, true);
    }

    private function user(): AuthContext
    {
        return new AuthContext(true, 2, 'session', null, false);
    }

    private static function httpStatusOf(Response $response): int
    {
        return (new \ReflectionProperty($response, 'status'))->getValue($response);
    }

    public function testExistingRecordGetsProviderGroupsThenOwnAttachments(): void
    {
        $response = (new FormController())->attachmentPreview(
            self::UI_TABLE, 7, self::withAttachments($this->uiTables()), $this->db(files: [self::FILE, ['id' => 102] + self::FILE]),
            $this->registry($this->providers(['FixtureAttachmentGroups'])), null, 'cs', $this->admin(),
        );

        $this->assertSame(200, self::httpStatusOf($response));
        $groups = $response->getPayload()['data']['groups'];
        $this->assertSame(['mail', 'record'], array_column($groups, 'kind'));
        $this->assertSame(self::UI_TABLE . '/cs', $groups[0]['received_at'], 'kontext nese tabulku a jazyk požadavku');
        $this->assertSame(
            [['id' => 101, 'name' => 'faktura.pdf', 'mime_type' => 'application/pdf', 'file_size' => 2048]],
            $groups[1]['attachments'],
            'vlastní přílohy bez té, kterou poskytovatel vyloučil',
        );
    }

    public function testRecordWithoutAttachmentsGetsEmptyGroups(): void
    {
        $response = (new FormController())->attachmentPreview(
            self::UI_TABLE, 7, self::withAttachments($this->uiTables()), $this->db(), $this->registry(), null, 'en', $this->admin(),
        );

        $this->assertSame(200, self::httpStatusOf($response));
        $this->assertSame(['groups' => []], $response->getPayload()['data']);
    }

    public function testFailingProviderDoesNotBreakThePreview(): void
    {
        $response = (new FormController())->attachmentPreview(
            self::UI_TABLE, 7, self::withAttachments($this->uiTables()), $this->db(files: [self::FILE]),
            $this->registry($this->providers(['ThrowingAttachmentGroups'])), null, 'en', $this->admin(),
        );

        $this->assertSame(200, self::httpStatusOf($response));
        $this->assertSame(['record'], array_column($response->getPayload()['data']['groups'], 'kind'));
    }

    public function testDataSourceWithoutAttachmentsTableGetsOnlyProviderGroups(): void
    {
        $response = (new FormController())->attachmentPreview(
            self::UI_TABLE, 7, $this->uiTables(), $this->db(files: [self::FILE]),
            $this->registry($this->providers(['FixtureAttachmentGroups'])), null, 'cs', $this->admin(),
        );

        $this->assertSame(200, self::httpStatusOf($response));
        $this->assertSame(['mail'], array_column($response->getPayload()['data']['groups'], 'kind'));
    }

    public function testMissingRecordIs404(): void
    {
        $response = (new FormController())->attachmentPreview(
            self::UI_TABLE, 7, self::withAttachments($this->uiTables()), $this->db(record: null, files: [self::FILE]),
            $this->registry($this->providers(['FixtureAttachmentGroups'])), null, 'en', $this->admin(),
        );

        $this->assertSame(404, self::httpStatusOf($response));
        $this->assertSame('RECORD_NOT_FOUND', $response->getPayload()['error']['code']);
    }

    public function testUnknownTableIs404(): void
    {
        $response = (new FormController())->attachmentPreview(
            'no_such_table', 7, self::withAttachments($this->uiTables()), $this->db(), $this->registry(), null, 'en', $this->admin(),
        );

        $this->assertSame(404, self::httpStatusOf($response));
        $this->assertSame('TABLE_NOT_FOUND', $response->getPayload()['error']['code']);
    }

    public function testTableWithoutAccessIsRefusedBeforeAnyQuery(): void
    {
        $tables = ['hosting_core_servers' => TableDefinition::fromArray([
            'tableId' => 10,
            'name' => 'hosting_core_servers',
            'adminOnly' => true,
            'columns' => [['id' => 'id', 'name' => 'ID', 'type' => 'int', 'autoIncrement' => true, 'primaryKey' => true]],
        ])];
        $db = $this->createMock(DataSourceConnection::class);
        $db->expects($this->never())->method('fetchRow');
        $db->expects($this->never())->method('fetchAll');

        $ctrl = new FormController();
        $forUser = $ctrl->attachmentPreview('hosting_core_servers', 7, $tables, $db, $this->registry(), null, 'en', $this->user());
        $anonymous = $ctrl->attachmentPreview('hosting_core_servers', 7, $tables, $db, $this->registry(), null, 'en', null);

        $this->assertSame(403, self::httpStatusOf($forUser));
        $this->assertNotSame(200, self::httpStatusOf($anonymous));
    }

    public function testReceivedInvoiceGetsSourceMessageGroup(): void
    {
        // Skutečná deklarace modulu dokladů: formulář faktury z pošty má
        // v panelu přílohy zdrojové zprávy stejně jako detail (#202 U7).
        $extensions = ModuleUiExtensions::fromModules([ModuleLoader::loadModule(self::DOCS_CORE_MODULE)]);
        $tables = ['docs_core_heads' => TableDefinition::fromArray(
            JsoncParser::parseFile(self::DOCS_CORE_MODULE . '/tables/docs_core_heads.jsonc'),
        )];

        $db = $this->createMock(DataSourceConnection::class);
        $db->method('fetchRow')->willReturn(['id' => 7]);
        $db->method('fetchSingle')->willReturn(11);
        $db->method('fetchAll')->willReturnCallback(static function (string $sql, mixed ...$params): array {
            if (str_contains($sql, 'core_mail_incoming_messages')) {
                return [['id' => 11, 'message_id' => 'MSG-20260601-0007', 'received_at' => '2026-06-01 10:00:00', 'raw_source_attachment' => 99]];
            }
            // Přílohy zprávy (table_id 303) × vlastní přílohy dokladu.
            return (int) $params[0] === 303
                ? [['id' => 501, 'name' => 'faktura.pdf', 'file_name' => 'faktura.pdf', 'file_size' => 2048, 'mime_type' => 'application/pdf']]
                : [['id' => 301, 'name' => 'smlouva.pdf', 'file_name' => 'smlouva.pdf', 'file_size' => 10, 'mime_type' => 'application/pdf', 'send_with_record' => 0]];
        });

        $response = (new FormController())->attachmentPreview(
            'docs_core_heads', 7, self::withAttachments($tables), $db, $this->registry($extensions), null, 'cs', $this->admin(),
        );

        $this->assertSame(200, self::httpStatusOf($response));
        $groups = $response->getPayload()['data']['groups'];
        $this->assertSame(['mail', 'record'], array_column($groups, 'kind'));
        $this->assertSame('core.mail.incoming', $groups[0]['sourceViewerId']);
        $this->assertSame('260601-0007', $groups[0]['message_code_short']);
        $this->assertSame('01.06.2026', $groups[0]['received_at']);
        $this->assertSame([501], array_column($groups[0]['attachments'], 'id'));
        $this->assertSame([301], array_column($groups[1]['attachments'], 'id'));
    }
}
