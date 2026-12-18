<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Api\Controller;

use PHPUnit\Framework\TestCase;
use Shipard\Api\AuthContext;
use Shipard\Api\Controller\AddonsController;
use Shipard\Api\Response;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Database\DataSourceConnection;
use Shipard\Core\Logging\ErrorLogger;
use Shipard\Core\Module\DataSourceAddons;
use Shipard\Core\Module\ModuleChange;
use Shipard\Core\Module\ModuleChangeLog;
use Shipard\Core\Module\ModuleClassLoader;
use Shipard\Core\Module\ModuleDisableCheckContext;
use Shipard\Core\Module\ModuleLoader;
use Shipard\Core\Module\ModulePathResolver;
use Shipard\Core\Module\ModulePolicy;
use Shipard\Core\Server\DataSourceUpgradeLock;
use Shipard\Tests\Fixtures\Core\Module\InMemoryModuleChangesDb;

/**
 * API stránky Doplňky (#178 D1, D4, D6, D9): oprávnění, přehled se stavy,
 * kontrola před vypnutím, spuštění změny na pozadí (podvržený spawn),
 * všechny chybové kódy a souběh.
 *
 * Moduly jsou z dočasného kořene, kontroly před vypnutím fixturové třídy
 * z `tests/Fixtures/modules/test/disableChecks`.
 */
class AddonsControllerTest extends TestCase
{
    private const int ADMIN = 7;

    private string $tmpDir;
    private string $root;
    private InMemoryModuleChangesDb $db;
    private \DateTimeImmutable $now;
    private ModuleChangeLog $log;
    private DataSourceUpgradeLock $lock;

    /** @var list<string> přímé moduly zdroje dat */
    private array $direct = ['install.base'];
    /** @var list<array{string, string, int}> zaznamenaná volání spawneru */
    private array $spawned = [];
    private bool $spawnResult = true;
    private int $addonsLoaded = 0;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/shpd-addons-ctrl-' . uniqid();
        $this->root = $this->tmpDir . '/modules';
        mkdir($this->root, 0755, true);

        $this->module('install.base', ['core.system']);
        $this->module('core.system');
        $this->module('facility.core', ['core.system'], addon: true, name: 'Facility management', nameCs: 'Správa budov', descriptionCs: 'Budovy a místnosti.');
        $this->module('facility.rooms', ['facility.core'], addon: true, name: 'Rooms', nameCs: 'Místnosti');
        $this->module('facility.broken', ['nope.missing'], addon: true);
        $this->module('facility.warned', ['core.system'], addon: true, checks: ['FixtureWarningCheck']);
        $this->module('facility.guarded', ['core.system'], addon: true, checks: ['FixtureWarningCheck', 'FixtureBlockingCheck']);

        ModuleClassLoader::register(new ModulePathResolver([
            dirname(__DIR__, 4) . '/modules',
            dirname(__DIR__, 3) . '/Fixtures/modules',
        ]));
        ErrorLogger::resetForTesting();
        ErrorLogger::setLogPath($this->tmpDir . '/shipard.log');

        $this->db = InMemoryModuleChangesDb::create();
        $this->now = new \DateTimeImmutable('2026-11-29 10:00:00');
        $this->log = new ModuleChangeLog($this->db, fn (): \DateTimeImmutable => $this->now);
        $this->lock = DataSourceUpgradeLock::forDataSource($this->tmpDir . '/ds', $this->tmpDir . '/run');
    }

    protected function tearDown(): void
    {
        ModuleClassLoader::register(new ModulePathResolver([dirname(__DIR__, 4) . '/modules']));
        ErrorLogger::resetForTesting();
        $this->rrmdir($this->tmpDir);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    /**
     * @param list<string> $dependencies
     * @param list<string> $checks
     */
    private function module(
        string $id,
        array $dependencies = [],
        bool $addon = false,
        ?string $name = null,
        ?string $nameCs = null,
        ?string $descriptionCs = null,
        array $checks = [],
        bool $restricted = false,
        ?string $offer = null,
    ): void {
        [$group, $module] = explode('.', $id);
        $dir = $this->root . '/' . $group . '/' . $module;
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/module.jsonc', json_encode(
            ['id' => $id, 'name' => $name ?? $id, 'description' => "About {$id}", 'dependencies' => $dependencies]
            + ($nameCs === null ? [] : ['name:cs' => $nameCs])
            + ($descriptionCs === null ? [] : ['description:cs' => $descriptionCs])
            + ($addon ? ['kind' => 'addon'] : [])
            + ($restricted ? ['restricted' => true] : [])
            + ($offer === null ? [] : ['offer' => $offer])
            + ($checks === [] ? [] : ['disableChecks' => array_map(
                static fn (string $class): array => ['class' => 'Shipard\\Module\\Test\\DisableChecks\\' . $class],
                $checks,
            )]),
        ));
    }

    private const string DS_ID = 'abcd-efgh-ijkl-mnop';

    /** @var array<string, list<string>> politika modulů serveru (#201) */
    private array $allow = [];

    private function controller(string $language = 'cs'): AddonsController
    {
        return new AddonsController(
            addonsFactory: function (): DataSourceAddons {
                $this->addonsLoaded++;
                $resolver = new ModulePathResolver([$this->root]);
                return new DataSourceAddons(
                    ModuleLoader::loadAllModules($resolver),
                    $this->direct,
                    $resolver,
                    ModulePolicy::fromArray(['allow' => $this->allow]),
                    self::DS_ID,
                );
            },
            changeLog: $this->log,
            lock: $this->lock,
            checkContextFactory: fn (): ModuleDisableCheckContext => new ModuleDisableCheckContext(
                $this->createMock(DataSourceConnection::class),
                $this->createMock(DataSourceConfig::class),
                null,
                $language,
            ),
            spawner: function (string $action, string $moduleId, int $changeId): bool {
                $this->spawned[] = [$action, $moduleId, $changeId];
                return $this->spawnResult;
            },
            helpLinks: static fn (string $moduleId): array => $moduleId === 'facility.rooms'
                ? [['title' => 'Místnosti', 'url' => 'https://example.test/help/mistnosti.md']]
                : [],
            userNames: static fn (array $ids): array => array_intersect_key([self::ADMIN => 'Jana Správcová'], array_flip($ids)),
            language: $language,
        );
    }

    private static function admin(): AuthContext
    {
        return new AuthContext(true, self::ADMIN, 'session', 'shpd_st_test', isAdmin: true);
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $payload = $response->getPayload();
        self::assertTrue($payload['success'], json_encode($payload));
        return $payload['data'];
    }

    /** @return array{code: string, message: string, details?: array<mixed>} */
    private static function error(Response $response, int $status, string $code): array
    {
        self::assertSame($status, $response->getStatus(), json_encode($response->getPayload()));
        $payload = $response->getPayload();
        self::assertFalse($payload['success']);
        self::assertSame($code, $payload['error']['code']);
        return $payload['error'];
    }

    /** @return array<string, array<string, mixed>> doplňky přehledu podle id */
    private function addons(string $language = 'cs'): array
    {
        return array_column(self::data($this->controller($language)->list(self::admin()))['addons'], null, 'id');
    }

    /** @return resource cizí držitel zámku zdroje dat (jiné otevření souboru) */
    private function holdLock()
    {
        if (!is_dir($this->tmpDir . '/run')) {
            mkdir($this->tmpDir . '/run', 0755, true);
        }
        $handle = fopen($this->lock->path(), 'c');
        $this->assertNotFalse($handle);
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        return $handle;
    }

    // ── oprávnění (D1) ──────────────────────────────────────────────────────

    public function testEveryEndpointRequiresASignedInAdministrator(): void
    {
        $calls = [
            'list' => static fn (AddonsController $c, AuthContext $a): Response => $c->list($a),
            'disableCheck' => static fn (AddonsController $c, AuthContext $a): Response => $c->disableCheck($a, 'facility.rooms'),
            'enable' => static fn (AddonsController $c, AuthContext $a): Response => $c->enable($a, 'facility.rooms'),
            'disable' => static fn (AddonsController $c, AuthContext $a): Response => $c->disable($a, 'facility.rooms', null),
            'finish' => static fn (AddonsController $c, AuthContext $a): Response => $c->finish($a, 'facility.rooms'),
        ];
        $refused = [
            'anonymous' => [AuthContext::anonymous(), 401, 'UNAUTHORIZED'],
            'user' => [new AuthContext(true, 3, 'session', 'shpd_st_test'), 403, 'FORBIDDEN'],
            // API klíč s příznakem administrátora — změnu modulů dělá přihlášený člověk.
            'api key' => [new AuthContext(true, self::ADMIN, 'api_key', 'key', isAdmin: true), 403, 'FORBIDDEN'],
            'admin without a user' => [new AuthContext(true, null, 'session', 'shpd_st_test', isAdmin: true), 403, 'FORBIDDEN'],
        ];

        foreach ($calls as $name => $call) {
            foreach ($refused as $who => [$auth, $status, $code]) {
                self::error($call($this->controller(), $auth), $status, $code);
            }
        }

        // Moduly se nenačítají, dokud práva neprojdou; nic se nespustilo.
        $this->assertSame(0, $this->addonsLoaded);
        $this->assertSame([], $this->spawned);
        $this->assertSame([], $this->db->rows());
    }

    // ── přehled (D2) ────────────────────────────────────────────────────────

    public function testListShowsAddonsWithStateActionsHelpAndLocalizedNames(): void
    {
        $this->direct = ['install.base', 'facility.rooms'];
        $addons = $this->addons();

        // Jen doplňky — jádro ani instalační modul ne.
        $this->assertSame(
            ['facility.broken', 'facility.core', 'facility.guarded', 'facility.rooms', 'facility.warned'],
            array_keys($addons),
        );

        $rooms = $addons['facility.rooms'];
        $this->assertSame('Místnosti', $rooms['name']);
        $this->assertSame('enabled', $rooms['state']);
        $this->assertSame(['disable'], $rooms['actions']);
        $this->assertSame([['title' => 'Místnosti', 'url' => 'https://example.test/help/mistnosti.md']], $rooms['help']);
        $this->assertNull($rooms['lastChange']);
        $this->assertArrayNotHasKey('outputTail', $rooms);

        // Aktivní jako závislost: vypnout nejde, stránka řekne, kdo ho potřebuje.
        $core = $addons['facility.core'];
        $this->assertSame('Správa budov', $core['name']);
        $this->assertSame('Budovy a místnosti.', $core['description']);
        $this->assertSame('dependency', $core['state']);
        $this->assertSame([['id' => 'facility.rooms', 'name' => 'Místnosti']], $core['requiredBy']);
        $this->assertSame([], $core['actions']);

        $this->assertSame('disabled', $addons['facility.warned']['state']);
        $this->assertSame(['enable'], $addons['facility.warned']['actions']);
        // O dostupnosti rozhoduje služba (D12): doplněk s chybějící závislostí zapnout nejde.
        $this->assertSame('disabled', $addons['facility.broken']['state']);
        $this->assertSame([], $addons['facility.broken']['actions']);

        // Jazyk uživatele (U7) s fallbackem na holé pole.
        $english = $this->addons('en');
        $this->assertSame('Rooms', $english['facility.rooms']['name']);
        $this->assertSame('About facility.core', $english['facility.core']['description']);
    }

    public function testListCarriesHistoryWithWhoAndTheEffectiveState(): void
    {
        $done = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: self::ADMIN);
        $this->log->close($done->id, ModuleChange::STATE_DONE);
        $cli = $this->log->start('facility.warned', ModuleChange::ACTION_DISABLE, ModuleChange::SOURCE_CLI, osUser: 'jana', forced: true);
        $this->log->close($cli->id, ModuleChange::STATE_FAILED, 'refused');
        // Přerušená před zápisem main.json.
        $this->log->start('facility.warned', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: 99);
        $this->now = $this->now->modify('+5 minutes');

        $data = self::data($this->controller()->list(self::admin()));

        $this->assertNull($data['change'], 'přerušená změna není běžící');
        $this->assertFalse($data['busy']);
        $this->assertTrue($data['available']);
        $this->assertSame([3, 2, 1], array_column($data['history'], 'id'));

        [$interrupted, $console, $app] = $data['history'];
        $this->assertSame('failed', $interrupted['state']);
        $this->assertTrue($interrupted['interrupted']);
        $this->assertNull($interrupted['userName'], 'neznámý uživatel jméno nemá');

        $this->assertSame('cli', $console['source']);
        $this->assertSame('jana', $console['osUser']);
        $this->assertNull($console['userName']);
        $this->assertTrue($console['forced']);
        $this->assertSame('refused', $console['message']);
        $this->assertSame('facility.warned', $console['moduleName']);

        $this->assertSame('app', $app['source']);
        $this->assertSame('Jana Správcová', $app['userName']);
        $this->assertSame('Místnosti', $app['moduleName']);
        $this->assertSame('done', $app['state']);
        $this->assertFalse($app['interrupted']);
        $this->assertSame('2026-11-29T10:00:00+00:00', $app['created']);
        $this->assertNotNull($app['finished']);

        $this->assertSame(1, $this->addons()['facility.rooms']['lastChange']['id']);
    }

    public function testRunningChangeMakesThePageBusy(): void
    {
        $change = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: self::ADMIN);

        $data = self::data($this->controller()->list(self::admin()));

        $this->assertSame($change->id, $data['change']['id']);
        $this->assertSame('running', $data['change']['state']);
        $this->assertTrue($data['busy']);
        $addons = array_column($data['addons'], null, 'id');
        $this->assertSame('running', $addons['facility.rooms']['state']);
        // Během změny se další nespouští — ani u jiných doplňků.
        foreach ($addons as $addon) {
            $this->assertSame([], $addon['actions'], $addon['id']);
        }
    }

    public function testUpgradeFromDeploymentMakesThePageBusyWithoutAChange(): void
    {
        $holder = $this->holdLock();

        $data = self::data($this->controller()->list(self::admin()));

        $this->assertNull($data['change']);
        $this->assertTrue($data['busy']);
        foreach ($data['addons'] as $addon) {
            $this->assertSame([], $addon['actions'], $addon['id']);
        }
        fclose($holder);
    }

    public function testIncompleteChangeShowsTheErrorAndOffersFinish(): void
    {
        $this->direct = ['install.base', 'facility.rooms'];
        $change = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: self::ADMIN);
        $this->log->markConfigWritten($change->id);
        $this->log->close($change->id, ModuleChange::STATE_INCOMPLETE, 'ds-upgrade failed', "SQLSTATE: boom\n");

        $rooms = $this->addons()['facility.rooms'];
        $this->assertSame('incomplete', $rooms['state']);
        $this->assertSame(['finish'], $rooms['actions']);
        $this->assertSame('ds-upgrade failed', $rooms['message']);
        $this->assertSame('SQLSTATE: boom', $rooms['outputTail']);

        // Přerušená změna po zápisu main.json je také nedokončená (U1).
        $interrupted = $this->log->start('facility.warned', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: self::ADMIN);
        $this->log->markConfigWritten($interrupted->id);
        $this->now = $this->now->modify('+2 minutes');
        $this->assertSame('incomplete', $this->addons()['facility.warned']['state']);

        // Pozdější úspěšný upgrade ji uzavřel — stránka starou chybu neukazuje (U3).
        $this->log->closeIncomplete();
        $rooms = $this->addons()['facility.rooms'];
        $this->assertSame('enabled', $rooms['state']);
        $this->assertSame(['disable'], $rooms['actions']);
        $this->assertArrayNotHasKey('message', $rooms);
        $this->assertNotNull($rooms['lastChange']['completedLater']);
    }

    public function testDataSourceWithoutTheChangesTableListsAddonsWithoutActions(): void
    {
        $this->db->tableExists = false;

        $data = self::data($this->controller()->list(self::admin()));

        $this->assertFalse($data['available']);
        $this->assertSame([], $data['history']);
        $addons = array_column($data['addons'], null, 'id');
        $this->assertSame('disabled', $addons['facility.rooms']['state']);
        $this->assertSame([], $addons['facility.rooms']['actions']);

        foreach ([
            $this->controller()->enable(self::admin(), 'facility.rooms'),
            $this->controller()->finish(self::admin(), 'facility.rooms'),
        ] as $response) {
            self::error($response, 409, 'ADDON_HISTORY_UNAVAILABLE');
        }
        $this->assertSame([], $this->spawned);
    }

    // ── zapnutí (D4) ────────────────────────────────────────────────────────

    public function testEnableCreatesTheChangeSpawnsTheProcessAndReturns202(): void
    {
        $response = $this->controller()->enable(self::admin(), 'facility.rooms');

        $this->assertSame(202, $response->getStatus());
        $change = self::data($response)['change'];
        $this->assertSame('facility.rooms', $change['module']);
        $this->assertSame('enable', $change['action']);
        $this->assertSame('running', $change['state']);
        $this->assertSame('Jana Správcová', $change['userName']);

        $this->assertSame([['enable', 'facility.rooms', $change['id']]], $this->spawned);
        $row = $this->db->row($change['id']);
        $this->assertSame(ModuleChange::SOURCE_APP, $row['source']);
        $this->assertSame(self::ADMIN, $row['user']);
        $this->assertSame(ModuleChange::STATE_RUNNING, $row['state']);
        $this->assertFalse($this->lock->isHeld(), 'zámek je po requestu volný pro proces změny');

        $log = (string) file_get_contents($this->tmpDir . '/shipard.log');
        $this->assertStringContainsString('"msg":"module change started"', $log);
        $this->assertStringContainsString('"user":7', $log);
        $this->assertStringContainsString('"module":"facility.rooms"', $log);
    }

    public function testEnableOfSomethingThatIsNotAnAddonIs404(): void
    {
        foreach (['nope.nothing', 'core.system', 'install.base'] as $id) {
            self::error($this->controller()->enable(self::admin(), $id), 404, 'ADDON_NOT_FOUND');
            self::error($this->controller()->disable(self::admin(), $id, null), 404, 'ADDON_NOT_FOUND');
            self::error($this->controller()->disableCheck(self::admin(), $id), 404, 'ADDON_NOT_FOUND');
            self::error($this->controller()->finish(self::admin(), $id), 404, 'ADDON_NOT_FOUND');
        }
        $this->assertSame([], $this->spawned);
    }

    public function testEnableRefusedByTheRulesIs422WithTheRuleCode(): void
    {
        $this->direct = ['install.base', 'facility.rooms'];

        $active = self::error($this->controller()->enable(self::admin(), 'facility.rooms'), 422, 'ADDON_RULES');
        $this->assertSame('alreadyActive', $active['details'][0]['code']);

        $broken = self::error($this->controller()->enable(self::admin(), 'facility.broken'), 422, 'ADDON_RULES');
        $this->assertSame('wouldNotResolve', $broken['details'][0]['code']);
        $this->assertSame(["Warning: module 'nope.missing' not found, skipping"], $broken['details'][0]['messages']);

        $this->assertSame([], $this->spawned);
        $this->assertSame([], $this->db->rows());
    }

    /** #201 D4, D6: omezený doplněk vidí a zapne jen zdroj dat s povolením. */
    public function testRestrictedAddonNeedsThePermissionOfTheServerPolicy(): void
    {
        $this->module('facility.limited', ['core.system'], addon: true, restricted: true);

        $this->assertArrayNotHasKey('facility.limited', $this->addons());
        $refused = self::error($this->controller()->enable(self::admin(), 'facility.limited'), 422, 'ADDON_RULES');
        $this->assertSame('notAllowed', $refused['details'][0]['code']);
        $this->assertSame([], $this->spawned);

        // Zapnutý bez povolení zůstává vidět a jde vypnout.
        $this->direct = ['install.base', 'facility.limited'];
        $this->assertSame('enabled', $this->addons()['facility.limited']['state']);
        $this->assertSame(['disable'], $this->addons()['facility.limited']['actions']);

        $this->direct = ['install.base'];
        $this->allow = ['facility.limited' => [self::DS_ID]];
        $this->assertSame(['enable'], $this->addons()['facility.limited']['actions']);
        $this->assertSame(202, $this->controller()->enable(self::admin(), 'facility.limited')->getStatus());
    }

    public function testSecondRequestWhileAChangeIsStartingGets409(): void
    {
        // Dvojí POST: první změna je založená, její proces ještě nedrží zámek.
        $this->assertSame(202, $this->controller()->enable(self::admin(), 'facility.rooms')->getStatus());

        self::error($this->controller()->enable(self::admin(), 'facility.rooms'), 409, 'ADDON_CHANGE_RUNNING');
        self::error($this->controller()->enable(self::admin(), 'facility.warned'), 409, 'ADDON_CHANGE_RUNNING');

        $this->assertCount(1, $this->spawned);
        $this->assertCount(1, $this->db->rows());
        $this->assertFalse($this->lock->isHeld());
    }

    public function testRequestDuringAnUpgradeGets409(): void
    {
        // Zámek drží proces změny nebo upgrade z nasazení.
        $holder = $this->holdLock();

        self::error($this->controller()->enable(self::admin(), 'facility.rooms'), 409, 'ADDON_CHANGE_RUNNING');
        $this->assertSame([], $this->spawned);
        $this->assertSame([], $this->db->rows());

        fclose($holder);
        $this->assertSame(202, $this->controller()->enable(self::admin(), 'facility.rooms')->getStatus());
    }

    public function testInterruptedChangeDoesNotBlockTheNextOne(): void
    {
        $this->log->start('facility.warned', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: self::ADMIN);
        $this->now = $this->now->modify('+31 seconds');

        $this->assertSame(202, $this->controller()->enable(self::admin(), 'facility.rooms')->getStatus());
    }

    public function testFailedSpawnClosesTheChangeAndReturns500(): void
    {
        $this->spawnResult = false;

        self::error($this->controller()->enable(self::admin(), 'facility.rooms'), 500, 'ADDON_SPAWN_FAILED');

        $rows = $this->db->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(ModuleChange::STATE_FAILED, $rows[0]['state']);
        $this->assertNotNull($rows[0]['finished']);
        $this->assertFalse($this->lock->isHeld());

        // Uzavřená změna další pokus neblokuje.
        $this->spawnResult = true;
        $this->assertSame(202, $this->controller()->enable(self::admin(), 'facility.rooms')->getStatus());
    }

    public function testUnusableLockFileIs500(): void
    {
        file_put_contents($this->tmpDir . '/run', '');

        self::error($this->controller()->enable(self::admin(), 'facility.rooms'), 500, 'INTERNAL_ERROR');
        $this->assertSame([], $this->spawned);
        $this->assertSame([], $this->db->rows());
    }

    // ── vypnutí (D8, D10) ───────────────────────────────────────────────────

    public function testDisableCheckReturnsFindingsModulesAndFingerprint(): void
    {
        $this->direct = ['install.base', 'facility.rooms'];
        $clean = self::data($this->controller()->disableCheck(self::admin(), 'facility.rooms'));
        $this->assertSame([], $clean['findings']);
        $this->assertFalse($clean['blocked']);
        // Moduly, které vypnutím přestanou být aktivní — i závislost.
        $this->assertSame(
            [['id' => 'facility.core', 'name' => 'Správa budov'], ['id' => 'facility.rooms', 'name' => 'Místnosti']],
            $clean['modules'],
        );

        $this->direct = ['install.base', 'facility.guarded'];
        $guarded = self::data($this->controller()->disableCheck(self::admin(), 'facility.guarded'));
        $this->assertSame([
            ['severity' => 'warning', 'message' => 'Fixture warning (cs)', 'count' => 2, 'module' => 'facility.guarded'],
            ['severity' => 'block', 'message' => 'Fixture block', 'count' => 5, 'module' => 'facility.guarded'],
        ], $guarded['findings']);
        $this->assertTrue($guarded['blocked']);
        $this->assertSame(64, strlen($guarded['fingerprint']));
        $this->assertNotSame($clean['fingerprint'], $guarded['fingerprint']);

        $this->assertSame([], $this->spawned);
        $this->assertSame([], $this->db->rows());
    }

    public function testDisableCheckRefusedByTheRulesIs422(): void
    {
        $notEnabled = self::error($this->controller()->disableCheck(self::admin(), 'facility.rooms'), 422, 'ADDON_RULES');
        $this->assertSame('notEnabled', $notEnabled['details'][0]['code']);

        $this->direct = ['install.base', 'facility.rooms'];
        $notDirect = self::error($this->controller()->disableCheck(self::admin(), 'facility.core'), 422, 'ADDON_RULES');
        $this->assertSame('notDirect', $notDirect['details'][0]['code']);
        $this->assertSame([['id' => 'facility.rooms', 'name' => 'Místnosti']], $notDirect['details'][0]['requiredBy']);

        self::error($this->controller()->disable(self::admin(), 'facility.core', null), 422, 'ADDON_RULES');
    }

    public function testDisableWithoutFindingsStartsRightAway(): void
    {
        $this->direct = ['install.base', 'facility.rooms'];

        $response = $this->controller()->disable(self::admin(), 'facility.rooms', null);

        $this->assertSame(202, $response->getStatus());
        $change = self::data($response)['change'];
        $this->assertSame('disable', $change['action']);
        $this->assertSame([['disable', 'facility.rooms', $change['id']]], $this->spawned);
        $this->assertNull($this->db->row($change['id'])['findings']);
    }

    public function testDisableWithABlockingFindingIs409AndNothingStarts(): void
    {
        $this->direct = ['install.base', 'facility.guarded'];
        $check = self::data($this->controller()->disableCheck(self::admin(), 'facility.guarded'));

        // Ani potvrzení bloku z dialogu ho v aplikaci nepřebije.
        $error = self::error(
            $this->controller()->disable(self::admin(), 'facility.guarded', ['acknowledgeWarnings' => true, 'fingerprint' => $check['fingerprint']]),
            409,
            'ADDON_DISABLE_BLOCKED',
        );
        $this->assertSame($check['findings'], $error['details']['findings']);
        $this->assertSame($check['fingerprint'], $error['details']['fingerprint']);
        $this->assertSame([], $this->spawned);
        $this->assertSame([], $this->db->rows());
    }

    public function testDisableWithWarningsNeedsTheirConfirmation(): void
    {
        $this->direct = ['install.base', 'facility.warned'];
        $check = self::data($this->controller()->disableCheck(self::admin(), 'facility.warned'));
        $this->assertFalse($check['blocked']);

        foreach ([
            'no body' => null,
            'not acknowledged' => ['fingerprint' => $check['fingerprint']],
            'acknowledged without a fingerprint' => ['acknowledgeWarnings' => true],
            'acknowledge is not true' => ['acknowledgeWarnings' => 'yes', 'fingerprint' => $check['fingerprint']],
            // Nálezy se od dialogu změnily — otisk nesedí.
            'stale fingerprint' => ['acknowledgeWarnings' => true, 'fingerprint' => str_repeat('0', 64)],
        ] as $name => $body) {
            $error = self::error($this->controller()->disable(self::admin(), 'facility.warned', $body), 409, 'ADDON_DISABLE_UNCONFIRMED');
            $this->assertSame($check['findings'], $error['details']['findings'], $name);
            $this->assertSame($check['fingerprint'], $error['details']['fingerprint'], $name);
        }
        $this->assertSame([], $this->spawned);

        $response = $this->controller()->disable(
            self::admin(),
            'facility.warned',
            ['acknowledgeWarnings' => true, 'fingerprint' => $check['fingerprint']],
        );
        $this->assertSame(202, $response->getStatus());
        $change = self::data($response)['change'];
        $this->assertSame([['disable', 'facility.warned', $change['id']]], $this->spawned);
        // Potvrzené nálezy jdou do evidence změny.
        $this->assertSame($check['findings'], json_decode((string) $this->db->row($change['id'])['findings'], true));
    }

    // ── dokončení (D6, U3) ──────────────────────────────────────────────────

    public function testFinishStartsAnUpgradeChangeForAnIncompleteAddon(): void
    {
        $this->direct = ['install.base', 'facility.rooms'];
        $failed = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: self::ADMIN);
        $this->log->markConfigWritten($failed->id);
        $this->log->close($failed->id, ModuleChange::STATE_INCOMPLETE, 'ds-upgrade failed', 'boom');

        $response = $this->controller()->finish(self::admin(), 'facility.rooms');

        $this->assertSame(202, $response->getStatus());
        $change = self::data($response)['change'];
        $this->assertSame('upgrade', $change['action']);
        $this->assertSame([['finish', 'facility.rooms', $change['id']]], $this->spawned);
        $this->assertSame(ModuleChange::ACTION_UPGRADE, $this->db->row($change['id'])['action']);
    }

    public function testFinishWithoutAnIncompleteChangeIs409(): void
    {
        self::error($this->controller()->finish(self::admin(), 'facility.rooms'), 409, 'ADDON_NOT_INCOMPLETE');

        $done = $this->log->start('facility.rooms', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_APP, user: self::ADMIN);
        $this->log->close($done->id, ModuleChange::STATE_DONE);
        self::error($this->controller()->finish(self::admin(), 'facility.rooms'), 409, 'ADDON_NOT_INCOMPLETE');

        $this->assertSame([], $this->spawned);
        $this->assertCount(1, $this->db->rows());
    }

    // ── předpoklad doplňku (#216 D1–D3) ─────────────────────────────────────

    public function testAddonWithoutItsPrerequisiteIsNotListedAndCannotBeEnabled(): void
    {
        $this->module('docs.core', ['core.system', 'docs.ledger'], name: 'Documents', nameCs: 'Doklady');
        $this->module('docs.ledger', ['core.system']);
        $this->module('sales.register', ['core.system', 'docs.core'], addon: true);

        $this->assertArrayNotHasKey('sales.register', $this->addons());

        $refused = self::error($this->controller()->enable(self::admin(), 'sales.register'), 422, 'ADDON_RULES');
        $this->assertSame('missingPrerequisite', $refused['details'][0]['code']);
        $this->assertSame([['id' => 'docs.core', 'name' => 'Doklady']], $refused['details'][0]['prerequisites']);
        $this->assertSame([], $this->spawned);
        $this->assertSame([], $this->db->rows());

        // D3: zapnutý zůstává vidět a jde vypnout.
        $this->direct = ['install.base', 'sales.register'];
        $this->assertSame('enabled', $this->addons()['sales.register']['state']);
        $this->assertSame(['disable'], $this->addons()['sales.register']['actions']);
    }

    // ── pole `offer`: doplněk spravovaný správcem serveru (#216 D5) ─────────

    public function testDisabledAddonWithOfferNoneIsNotListedAndCannotBeEnabled(): void
    {
        $this->module('facility.managed', ['core.system'], addon: true, offer: 'none');

        $addons = $this->addons();
        $this->assertArrayNotHasKey('facility.managed', $addons);
        $this->assertFalse($addons['facility.core']['managed']);

        $refused = self::error($this->controller()->enable(self::admin(), 'facility.managed'), 422, 'ADDON_RULES');
        $this->assertSame('notOffered', $refused['details'][0]['code']);
        $this->assertSame([], $this->spawned);
        $this->assertSame([], $this->db->rows());
    }

    public function testEnabledAddonWithOfferNoneIsManagedWithoutActions(): void
    {
        $this->module('facility.managed', ['core.system'], addon: true, offer: 'none');
        $this->direct = ['install.base', 'facility.managed'];

        $managed = $this->addons()['facility.managed'];
        $this->assertSame('enabled', $managed['state']);
        $this->assertTrue($managed['managed']);
        $this->assertSame([], $managed['actions']);

        foreach ([
            'disable' => fn (): Response => $this->controller()->disable(self::admin(), 'facility.managed', null),
            'disable-check' => fn (): Response => $this->controller()->disableCheck(self::admin(), 'facility.managed'),
            'finish' => fn (): Response => $this->controller()->finish(self::admin(), 'facility.managed'),
            'enable' => fn (): Response => $this->controller()->enable(self::admin(), 'facility.managed'),
        ] as $label => $call) {
            $refused = self::error($call(), 422, 'ADDON_RULES');
            $this->assertSame('notOffered', $refused['details'][0]['code'], $label);
        }
        $this->assertSame([], $this->spawned);
        $this->assertSame([], $this->db->rows());
    }

    /** Nedokončenou změnu dokončí konzole nebo další `ds-upgrade`, ne stránka. */
    public function testIncompleteChangeOfAManagedAddonOffersNoFinish(): void
    {
        $this->module('facility.managed', ['core.system'], addon: true, offer: 'none');
        $this->direct = ['install.base', 'facility.managed'];
        $change = $this->log->start('facility.managed', ModuleChange::ACTION_ENABLE, ModuleChange::SOURCE_CLI, osUser: 'root');
        $this->log->markConfigWritten($change->id);
        $this->log->close($change->id, ModuleChange::STATE_INCOMPLETE, 'ds-upgrade failed', "boom\n");

        $managed = $this->addons()['facility.managed'];
        $this->assertSame('incomplete', $managed['state']);
        $this->assertTrue($managed['managed']);
        $this->assertSame([], $managed['actions']);

        $refused = self::error($this->controller()->finish(self::admin(), 'facility.managed'), 422, 'ADDON_RULES');
        $this->assertSame('notOffered', $refused['details'][0]['code']);
        $this->assertSame([], $this->spawned);
    }
}
