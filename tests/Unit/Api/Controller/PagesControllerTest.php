<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\PagesController;
use Shipard\Api\Response;
use Shipard\Core\Config\ConfigCompiler;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModuleResolver;
use Shipard\Core\Page\PageContext;
use Shipard\Core\Page\PageContract;
use Shipard\Core\Page\PageRegistry;
use Shipard\Core\Page\PageRunner;
use Shipard\Core\Viewer\Detail\DetailContent;
use Shipard\Module\Test\Pages\DemoPage;
use Shipard\Tests\Unit\Core\Module\UiExtensionFixtures;

/**
 * `GET /_ui/pages/{id}` a `…/cards/{karta}` (#194 D1–D5) nad fixturním
 * modulem `test.pages`: konfigurace se kompiluje z modulů zapnutých ve
 * zdroji dat, takže test jde celou cestou deklarace → cfgItem → registr →
 * třída stránky → kontrakt. 401 / 403 / 404, líné tělo, akce záznamu
 * s dialogem a izolace selhání třídy stránky.
 */
final class PagesControllerTest extends TestCase
{
    use UiExtensionFixtures;

    private const ROW = ['id' => 7, 'name' => 'Záznam', 'kind' => 'main', 'docState' => 10, 'contact_payment' => 1];

    private const DEMO = 'test.pages.demo';
    private const ADMIN_DEMO = 'test.pages.adminDemo';
    private const THROWING = 'test.pages.throwing';
    private const BAD_CONTENT = 'test.pages.badContent';
    private const MISSING = 'test.pages.missing';

    private int $contextBuilds = 0;

    protected function setUp(): void
    {
        $this->setUpUiExtensionFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownUiExtensionFixtures();
    }

    /** Konfigurace zdroje dat zkompilovaná z fixturních modulů — jako po `ds-upgrade`. */
    private function compiledConfig(array $modules, string $language): ConfigRuntime
    {
        $errors = [];
        $resolved = ModuleResolver::resolve(ModuleLoader::loadAllModules(self::uiFixtureResolver()), $modules, $errors);
        $this->assertSame([], $errors);

        ConfigCompiler::compile($resolved, self::uiFixtureResolver(), ['cs', 'en'], $this->uiTmpDir . '/ds/config/configuration');

        return ConfigRuntime::load($this->uiTmpDir . '/ds', $language);
    }

    /**
     * @param list<string> $modules moduly zapnuté ve zdroji dat
     * @param array<string, mixed>|null $row první záznam fixturní tabulky
     */
    private function controller(array $modules = ['test.pages'], string $language = 'cs', ?array $row = self::ROW): PagesController
    {
        $config = $this->compiledConfig($modules, $language);
        $db = $this->createStub(DataSourceConnection::class);
        $db->method('fetchRow')->willReturn($row);
        $tables = $this->uiTables($modules);
        $extensions = $this->uiExtensionsOf($modules);
        $registry = PageRegistry::fromConfig($config);

        return new PagesController(
            $registry,
            new PageRunner($registry),
            function (string $pageId) use ($db, $config, $language, $tables, $extensions): PageContext {
                $this->contextBuilds++;
                return new PageContext($pageId, $db, $config, $language, $tables, userId: 1, isAdmin: true, extensions: $extensions);
            },
        );
    }

    private static function user(): AuthContext
    {
        return new AuthContext(true, 2, 'session', 'shpd_st_test');
    }

    private static function admin(): AuthContext
    {
        return new AuthContext(true, 1, 'session', 'shpd_st_test', isAdmin: true);
    }

    private static function httpStatus(Response $response): int
    {
        return (new \ReflectionClass($response))->getProperty('status')->getValue($response);
    }

    /** @return array<string, mixed> */
    private function data(Response $response): array
    {
        $this->assertSame(200, self::httpStatus($response), (string) json_encode($response->getPayload()));
        return $response->getPayload()['data'];
    }

    private function assertError(int $status, string $code, Response $response): void
    {
        $this->assertSame($status, self::httpStatus($response));
        $this->assertSame($code, $response->getPayload()['error']['code']);
    }

    /** Zprávy záznamů logu chyb v pořadí zápisu. @return list<string> */
    private function loggedMessages(): array
    {
        return array_map(
            static fn (string $line): string => (string) (json_decode($line, true)['msg'] ?? ''),
            $this->uiLogLines(),
        );
    }

    // ── přístup ─────────────────────────────────────────────────────────────

    public function testAnonymousGets401WithoutBuildingContext(): void
    {
        $ctrl = $this->controller();

        $this->assertError(401, 'UNAUTHORIZED', $ctrl->show(AuthContext::anonymous(), self::DEMO));
        $this->assertError(401, 'UNAUTHORIZED', $ctrl->card(AuthContext::anonymous(), self::DEMO, DemoPage::CARD_TREE));
        $this->assertError(401, 'UNAUTHORIZED', $ctrl->show(AuthContext::anonymous(), 'test.pages.nope'));
        $this->assertSame(0, $this->contextBuilds);
    }

    public function testUnknownPageIs404(): void
    {
        $ctrl = $this->controller();

        $this->assertError(404, 'PAGE_NOT_FOUND', $ctrl->show(self::admin(), 'test.pages.nope'));
        $this->assertError(404, 'PAGE_NOT_FOUND', $ctrl->card(self::admin(), 'test.pages.nope', 'card'));
        $this->assertSame(0, $this->contextBuilds);
    }

    public function testPageOfAModuleThatIsNotEnabledIs404(): void
    {
        $ctrl = $this->controller(['test.uiExtensions']);

        $this->assertError(404, 'PAGE_NOT_FOUND', $ctrl->show(self::admin(), self::DEMO));
        $this->assertError(404, 'PAGE_NOT_FOUND', $ctrl->card(self::admin(), self::DEMO, DemoPage::CARD_TREE));
    }

    public function testAdminOnlyPageIs403ForANonAdmin(): void
    {
        $ctrl = $this->controller();

        $this->assertError(403, 'FORBIDDEN', $ctrl->show(self::user(), self::ADMIN_DEMO));
        $this->assertError(403, 'FORBIDDEN', $ctrl->card(self::user(), self::ADMIN_DEMO, DemoPage::CARD_TREE));
        $this->assertSame(0, $this->contextBuilds);

        $this->assertSame('Demo page', $this->data($ctrl->show(self::admin(), self::ADMIN_DEMO))['title']);
        $this->assertSame(1, $this->contextBuilds);
    }

    public function testPageWithoutAdminOnlyIsOpenToEverySignedInUser(): void
    {
        $page = $this->data($this->controller()->show(self::user(), self::DEMO));

        $this->assertSame('Demo page', $page['title']);
    }

    // ── stránka ─────────────────────────────────────────────────────────────

    public function testDemoPageHasTheWholeContract(): void
    {
        $page = $this->data($this->controller()->show(self::admin(), self::DEMO));

        $this->assertSame(
            ['title', 'subtitle', 'badges', 'actions', 'notices', 'cards', 'refreshSeconds'],
            array_keys($page),
        );
        $this->assertSame('Fixture page of the test.pages module', $page['subtitle']);
        $this->assertSame([['label' => 'Fixture', 'style' => 'info']], $page['badges']);
        $this->assertSame([['type' => 'notice', 'tone' => 'info', 'text' => 'This page exists only for tests.']], $page['notices']);
        $this->assertNull($page['refreshSeconds']);

        $this->assertSame(
            [DemoPage::CARD_BODY, DemoPage::CARD_TREE, DemoPage::CARD_MUTED, DemoPage::CARD_FAILING],
            array_column($page['cards'], 'id'),
        );
        [$withBody, $lazy, $muted, $failing] = $page['cards'];

        $this->assertTrue($withBody['open']);
        $this->assertSame('success', $withBody['tone']);
        $this->assertFalse($withBody['lazy']);
        $this->assertSame(['first', 'second'], array_column($withBody['items'], 'id'));
        $this->assertSame('table', $withBody['content']['type']);
        $this->assertSame(
            ['id' => 'open', 'kind' => 'open_page', 'target' => ['pageId' => self::DEMO]],
            $withBody['items'][0]['link'],
        );
        $this->assertSame('hint', $withBody['items'][0]['content']['type']);

        $this->assertTrue($lazy['lazy']);
        $this->assertArrayNotHasKey('items', $lazy);
        $this->assertArrayNotHasKey('content', $lazy);
        $this->assertTrue($muted['muted']);
        $this->assertSame([], $muted['items']);
        $this->assertTrue($failing['lazy']);
        $this->assertSame('warning', $failing['tone']);

        $this->assertSame([], $this->loggedMessages());
    }

    public function testRecordActionsOfThePageCarryTheirDescriptionAndDialog(): void
    {
        $page = $this->data($this->controller()->show(self::admin(), self::DEMO));

        $this->assertSame(
            [
                'test.uiExtensions.purge', 'test.uiExtensions.ping',
                'test.uiExtensions.confirmPayment', 'test.uiExtensions.uploadCertificate', 'reload',
            ],
            array_column($page['actions'], 'id'),
        );
        $byId = array_column($page['actions'], null, 'id');

        $upload = $byId['test.uiExtensions.uploadCertificate'];
        $this->assertSame('record_action', $upload['kind']);
        $this->assertSame('Fixture upload', $upload['label']);
        $this->assertSame(['table' => DemoPage::TABLE, 'recordId' => 7], $upload['target']);
        $this->assertSame('Upload certificate', $upload['dialog']['title']);
        $this->assertContains('certificate', array_column($upload['dialog']['fields'], 'id'));

        $this->assertNotNull($byId['test.uiExtensions.confirmPayment']['confirm']);
        $this->assertSame(['pageId' => self::DEMO], $byId['reload']['target']);

        // Tatáž akce záznamu je i hlavní akcí karty a položky.
        $this->assertSame($byId['test.uiExtensions.ping'], $page['cards'][0]['action']);
        $this->assertSame($byId['test.uiExtensions.ping'], $page['cards'][0]['items'][0]['action']);
    }

    public function testPageWithoutARecordHasNoRecordActions(): void
    {
        $page = $this->data($this->controller(row: null)->show(self::admin(), self::DEMO));

        $this->assertSame(['reload'], array_column($page['actions'], 'id'));
        $this->assertNull($page['cards'][0]['action']);
    }

    // ── líné tělo karty ─────────────────────────────────────────────────────

    public function testLazyCardBodyComesFromItsOwnCall(): void
    {
        $body = $this->data($this->controller()->card(self::admin(), self::DEMO, DemoPage::CARD_TREE));

        $this->assertSame(['items', 'content'], array_keys($body));
        $this->assertSame([], $body['items']);
        $this->assertSame('tree', $body['content']['type']);
        $this->assertSame([1, 2, 3, 4, 5], array_column($body['content']['rows'], 'id'));
        $this->assertSame([0, 1, 2, 1, 0], array_column($body['content']['rows'], 'depth'));
        $this->assertSame([], DetailContent::unsharedTypes($body['content']));
    }

    public function testUnknownCardIs404(): void
    {
        $ctrl = $this->controller();

        $this->assertError(404, 'PAGE_CARD_NOT_FOUND', $ctrl->card(self::admin(), self::DEMO, 'nope'));
        // Karta s tělem v odpovědi stránky líné tělo nemá.
        $this->assertError(404, 'PAGE_CARD_NOT_FOUND', $ctrl->card(self::admin(), self::DEMO, DemoPage::CARD_BODY));
        $this->assertSame([], $this->loggedMessages());
    }

    // ── izolace (D5) ────────────────────────────────────────────────────────

    public function testExceptionFromBuildGivesThePageTitleAndANotice(): void
    {
        $page = $this->data($this->controller()->show(self::admin(), self::THROWING));

        $this->assertSame(
            [
                'title' => 'Stránka s výjimkou', 'subtitle' => null, 'badges' => [], 'actions' => [],
                'notices' => [['type' => 'notice', 'tone' => 'danger', 'text' => 'The page could not be built.']],
                'cards' => [], 'refreshSeconds' => null,
            ],
            $page,
        );
        $this->assertSame(['Content page failed: ' . self::THROWING], $this->loggedMessages());
        $this->assertStringContainsString('fixture page failure', implode("\n", $this->uiLogLines()));
    }

    public function testPageTitleFollowsTheLanguageOfTheRequest(): void
    {
        $page = $this->data($this->controller(language: 'en')->show(self::admin(), self::THROWING));

        $this->assertSame('Throwing page', $page['title']);
    }

    public function testContentOutsideTheContractIsIsolatedLikeAnException(): void
    {
        $page = $this->data($this->controller()->show(self::admin(), self::BAD_CONTENT));

        $this->assertSame('Stránka mimo kontrakt', $page['title']);
        $this->assertSame([], $page['cards'], 'nic ze stránky mimo kontrakt se neposílá');
        $this->assertSame('danger', $page['notices'][0]['tone']);
        $this->assertSame(['Content page failed: ' . self::BAD_CONTENT], $this->loggedMessages());
        $this->assertStringContainsString("uses type 'attachments'", implode("\n", $this->uiLogLines()));
    }

    public function testMissingPageClassIsIsolatedToo(): void
    {
        $ctrl = $this->controller();

        $page = $this->data($ctrl->show(self::admin(), self::MISSING));
        $this->assertSame('Stránka bez třídy', $page['title']);
        $this->assertSame('danger', $page['notices'][0]['tone']);

        $body = $this->data($ctrl->card(self::admin(), self::MISSING, 'any'));
        $this->assertSame('notice', $body['content']['type']);

        $this->assertSame(
            ['Content page failed: ' . self::MISSING, 'Content page card failed: ' . self::MISSING . ' / any'],
            $this->loggedMessages(),
        );
    }

    public function testExceptionFromCardBodyGivesABodyWithASingleNotice(): void
    {
        $ctrl = $this->controller();

        $expected = [
            'items' => [],
            'content' => ['type' => 'notice', 'tone' => 'danger', 'text' => 'The card content could not be loaded.'],
        ];
        $this->assertSame($expected, $this->data($ctrl->card(self::admin(), self::DEMO, DemoPage::CARD_FAILING)));
        $this->assertSame($expected, $this->data($ctrl->card(self::admin(), self::THROWING, 'any')));
        $this->assertSame(
            [
                'Content page card failed: ' . self::DEMO . ' / ' . DemoPage::CARD_FAILING,
                'Content page card failed: ' . self::THROWING . ' / any',
            ],
            $this->loggedMessages(),
        );
    }

    public function testCardBodyOutsideTheContractIsIsolated(): void
    {
        $body = $this->data($this->controller()->card(self::admin(), self::BAD_CONTENT, 'bad'));

        $this->assertSame([], $body['items']);
        $this->assertSame('danger', $body['content']['tone']);
        $this->assertStringContainsString("kind 'open_form' is not allowed here", implode("\n", $this->uiLogLines()));
    }

    public function testFailureNoticesPassTheContractThemselves(): void
    {
        $ctrl = $this->controller();

        $page = $this->data($ctrl->show(self::admin(), self::THROWING));
        $this->assertContains($page['notices'][0]['tone'], PageContract::NOTICE_TONES);
        $body = $this->data($ctrl->card(self::admin(), self::THROWING, 'any'));
        $this->assertSame([], DetailContent::unsharedTypes($body['content']));
    }
}
