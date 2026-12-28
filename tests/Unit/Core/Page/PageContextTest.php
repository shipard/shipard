<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Page;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Page\PageContext;
use Shipard\Core\Page\PageContract;
use Shipard\Core\Page\PageResult;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;
use Shipard\Tests\Unit\Core\Module\UiExtensionFixtures;

/**
 * Kontext stránky modulu (#194 D1, D4): akce záznamu jsou tytéž položky,
 * které dostává detail (`RecordActions::forDetail()`) — s uživatelem
 * stránky, bez akcí `admin` pro ne-správce a bez akcí, které spadly.
 */
final class PageContextTest extends TestCase
{
    use UiExtensionFixtures;

    private const ROW = ['id' => 7, 'name' => 'Záznam', 'kind' => 'main', 'docState' => 10, 'contact_payment' => 1];

    protected function setUp(): void
    {
        $this->setUpUiExtensionFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownUiExtensionFixtures();
    }

    public function testChoiceCellIsOfferedOnlyToTheUserWhoMayRunTheAction(): void
    {
        $lookup = ['table' => 'test_targets'];
        $args = [self::UI_TABLE, 7, 'test.uiExtensions.ping', 'target', $lookup];

        $cell = $this->context(isAdmin: false)->choiceCell(...$args);
        $this->assertSame('test.uiExtensions.ping', $cell['choice']['action']['id']);
        $this->assertSame(['table' => self::UI_TABLE, 'recordId' => 7], $cell['choice']['action']['target']);

        // Akce jen pro správce, zdroj dat jen ke čtení, stránka bez rozšíření.
        $this->assertNull($this->context(isAdmin: false)->choiceCell(self::UI_TABLE, 7, 'test.uiExtensions.purge', 'target', $lookup));
        $this->assertNull($this->context(isAdmin: true, readOnly: true)->choiceCell(...$args));
        $this->assertNull($this->context(isAdmin: true, withExtensions: false)->choiceCell(...$args));
    }

    private function context(bool $isAdmin, bool $withExtensions = true, bool $readOnly = false): PageContext
    {
        return new PageContext(
            pageId: 'test.pages.demo',
            db: $this->createMock(DataSourceConnection::class),
            language: 'cs',
            tables: $this->uiTables(),
            userId: 1,
            isAdmin: $isAdmin,
            extensions: $withExtensions ? $this->uiExtensionsOf() : null,
            readOnly: $readOnly,
        );
    }

    public function testRecordActionsAreTheDetailActionsOfTheRecord(): void
    {
        $actions = $this->context(isAdmin: true)->recordActions(self::UI_TABLE, self::ROW, 7);

        $this->assertSame(
            [
                'test.uiExtensions.purge', 'test.uiExtensions.ping',
                'test.uiExtensions.confirmPayment', 'test.uiExtensions.uploadCertificate',
            ],
            array_column($actions, 'id'),
        );
        foreach ($actions as $action) {
            $this->assertSame('record_action', $action['kind']);
            $this->assertSame(['table' => self::UI_TABLE, 'recordId' => 7], $action['target']);
            $this->assertIsString($action['label']);
        }
        $this->assertSame([], $this->uiExtensionFailures());
    }

    public function testRecordActionsPassThePageContract(): void
    {
        $actions = $this->context(isAdmin: true)->recordActions(self::UI_TABLE, self::ROW, 7);

        $page = PageContract::result(new PageResult(title: 'Demo', actions: $actions));

        $this->assertSame($actions, $page['actions']);
    }

    public function testAdminActionIsNotOfferedToANonAdmin(): void
    {
        $ids = array_column($this->context(isAdmin: false)->recordActions(self::UI_TABLE, self::ROW, 7), 'id');

        $this->assertNotContains('test.uiExtensions.purge', $ids);
        $this->assertContains('test.uiExtensions.ping', $ids);
    }

    public function testWithoutExtensionsOrForATableWithoutActionsThereAreNone(): void
    {
        $this->assertSame([], $this->context(isAdmin: true, withExtensions: false)->recordActions(self::UI_TABLE, self::ROW, 7));
        $this->assertSame([], $this->context(isAdmin: true)->recordActions('test_other_table', self::ROW, 7));
    }

    public function testHasTableAndTexts(): void
    {
        $ctx = new PageContext(
            pageId: 'test.pages.demo',
            db: $this->createMock(DataSourceConnection::class),
            config: ConfigRuntimeFactory::fromItems(['test.pages.texts' => ['hello' => ['text' => 'Ahoj, {name}']]]),
            language: 'cs',
            tables: $this->uiTables(),
        );

        $this->assertTrue($ctx->hasTable(self::UI_TABLE));
        $this->assertFalse($ctx->hasTable('test_other_table'));
        $this->assertSame('Ahoj, světe', $ctx->texts('test.pages.texts')->t('hello', 'Hello, {name}', ['name' => 'světe']));
        $this->assertSame('Fallback', $ctx->texts('test.pages.missing')->t('hello', 'Fallback'));
    }
}
