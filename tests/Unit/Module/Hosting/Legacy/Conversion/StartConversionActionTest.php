<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy\Conversion;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\ConfigRuntime;
use Shipard\Core\Document\DocumentResult;
use Shipard\Core\Document\TableGateway;
use Shipard\Core\RecordAction\RecordActionContext;
use Shipard\Core\RecordAction\RecordActionInput;
use Shipard\Core\RecordAction\RecordActionValidationException;
use Shipard\Core\Server\ConversionRequest;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Hosting\Legacy\Conversion\OpenConversion;
use Shipard\Module\Hosting\Legacy\Conversion\StartConversionAction;
use Shipard\Module\Hosting\Legacy\LegacySystems;
use Shipard\Module\Imports\Core\Transport\Ssh\SshCommand;
use Shipard\Tests\Fixtures\Module\Hosting\ConversionFakeGateway;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryConversionDb;
use Shipard\Tests\Unit\Module\Hosting\Core\HostingConfig;

/** Akce Zahájit převod (#191 D35–D38, U6). */
class StartConversionActionTest extends TestCase
{
    use HostingConfig;

    private const string TABLE = 'hosting_legacy_data_sources';
    private const string MODULE = __DIR__ . '/../../../../../../modules/hosting/legacy';

    private InMemoryConversionDb $db;
    /** @var array<string, ConversionFakeGateway> */
    private array $gateways = [];

    protected function setUp(): void
    {
        $this->db = InMemoryConversionDb::create();
        $this->db->servers = [
            ['id' => 1, 'name' => 'Alfa', 'fqdn' => 'alfa.example.test', 'can_provision' => 1, 'provision_default' => 0, 'docState' => 40],
            ['id' => 2, 'name' => 'Beta', 'fqdn' => 'beta.example.test', 'can_provision' => 1, 'provision_default' => 1, 'docState' => 40],
            ['id' => 3, 'name' => 'Gama', 'fqdn' => 'gama.example.test', 'can_provision' => 0, 'provision_default' => 0, 'docState' => 40],
            ['id' => 4, 'name' => 'Delta', 'fqdn' => 'delta.example.test', 'can_provision' => 1, 'provision_default' => 0, 'docState' => 90],
        ];
        $this->db->users = [
            ['id' => 7, 'full_name' => 'Jana Example', 'login' => 'jana', 'email' => 'Jana@Example.com', 'is_active' => 1, 'is_system' => 0],
            ['id' => 8, 'full_name' => 'Petr Example', 'login' => 'petr', 'email' => 'petr@example.com', 'is_active' => 1, 'is_system' => 0],
            ['id' => 9, 'full_name' => 'Gone', 'login' => 'gone', 'email' => 'gone@example.com', 'is_active' => 0, 'is_system' => 0],
            ['id' => 10, 'full_name' => 'System', 'login' => 'system', 'email' => 'jana@example.com', 'is_active' => 1, 'is_system' => 1],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function systems(): array
    {
        return [
            'testSystem' => [
                'name' => 'Test system',
                'conversion' => ['connectorModule' => 'imports.testSystem', 'transport' => 'testTransport', 'remoteSetting' => 'remote'],
            ],
            'archive' => ['name' => 'Archive'],
        ];
    }

    private function context(string $language = 'cs', bool $withConfig = true): RecordActionContext
    {
        $config = $withConfig ? $this->hostingConfig($language, [
            LegacySystems::CFG_ITEM => self::systems(),
            'hosting.legacy.viewerDetailLabels' => self::repoJsonc('modules/hosting/legacy/config/viewerDetailLabels.jsonc', $language),
            'world.base.languages' => self::repoJsonc('modules/world/base/config/languages.jsonc', $language),
            'world.base.countries' => self::repoJsonc('modules/world/base/config/countries.jsonc', $language),
        ]) : $this->systemsOnlyConfig();
        return new RecordActionContext(self::TABLE, $this->db, $config, language: $language, userId: 5, isAdmin: true);
    }

    /** Konfigurace bez katalogu textů — akce mluví anglickými fallbacky. */
    private function systemsOnlyConfig(): ConfigRuntime
    {
        $items = [
            LegacySystems::CFG_ITEM => self::systems(),
            'world.base.languages' => self::repoJsonc('modules/world/base/config/languages.jsonc', 'en'),
            'world.base.countries' => self::repoJsonc('modules/world/base/config/countries.jsonc', 'en'),
        ];
        $config = $this->createMock(ConfigRuntime::class);
        $config->method('cfgItem')->willReturnCallback(static fn (string $id): mixed => $items[$id] ?? null);
        return $config;
    }

    /**
     * @param list<array{value: string, label: string}> $installModules
     */
    private function action(array $installModules = [['value' => 'install.base', 'label' => 'Base (install.base)']]): StartConversionAction
    {
        $dibi = $this->createMock(\Dibi\Connection::class);
        $dibi->method('fetchSingle')->willReturnCallback(function (mixed ...$args): mixed {
            $sql = (string) $args[0];
            if (str_contains($sql, 'core_system_settings')) {
                return (string) $args[1] === 'hosting.baseDomain' ? json_encode('example.test') : null;
            }
            if (str_contains($sql, 'core_system_users')) {
                foreach ($this->db->users as $user) {
                    if ((int) $user['id'] === (int) $args[1] && (int) $user['is_active'] === 1) {
                        return (int) $user['id'];
                    }
                }
                return null;
            }
            return null;
        });
        $dibi->method('fetchAll')->willReturn([]);

        foreach ([OpenConversion::TARGET_TABLE, self::TABLE] as $table) {
            $this->gateways[$table] = ConversionFakeGateway::create($table, $this->db, $dibi);
        }
        $gateways = $this->gateways;

        return new class($gateways, $installModules) extends StartConversionAction {
            /**
             * @param array<string, TableGateway> $testGateways
             * @param list<array{value: string, label: string}> $modules
             */
            public function __construct(private readonly array $testGateways, private readonly array $modules)
            {
            }

            protected function installModuleOptions(RecordActionContext $context): array
            {
                return $this->modules;
            }

            protected function gateway(string $table, RecordActionContext $context): TableGateway
            {
                return $this->testGateways[$table];
            }
        };
    }

    /** @return array<string, mixed> řádek starého zdroje dat */
    private function legacy(array $overrides = []): array
    {
        $id = $this->db->addLegacy($overrides + [
            'system' => 'testSystem', 'source_id' => 'ABC-123', 'name' => 'Example', 'web_id' => 'firma',
            'source_server' => 'old-1.example.test', 'admin_email' => 'jana@example.com',
        ]);
        return $this->db->legacy[$id];
    }

    /** @return array<string, mixed> hodnoty dialogu, jak je endpoint předá akci */
    private static function values(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Example', 'web_id' => 'new-firma', 'server' => 2, 'owner' => 7,
            'install_module' => 'install.base', 'language' => 'cs', 'country' => 'cz',
            'source_server' => 'old-1.example.test',
        ];
    }

    /** @return array<string, array<string, mixed>> pole dialogu podle id */
    private function fields(array $record, ?StartConversionAction $action = null, ?RecordActionContext $context = null): array
    {
        $descriptor = ($action ?? $this->action())->describe(self::TABLE, $record, $context ?? $this->context());
        $fields = [];
        foreach ($descriptor->toArray()['dialog']['fields'] as $field) {
            $fields[$field['id']] = $field;
        }
        return $fields;
    }

    // --- registrace -----------------------------------------------------

    public function testActionIsDeclaredForAdministratorsOnTheLegacyTable(): void
    {
        $actions = JsoncParser::parseFile(self::MODULE . '/module.jsonc')['recordActions'];

        $this->assertCount(1, $actions);
        $this->assertSame('startConversion', $actions[0]['id']);
        $this->assertSame(self::TABLE, $actions[0]['table']);
        $this->assertSame(StartConversionAction::class, $actions[0]['class']);
        $this->assertTrue($actions[0]['admin']);
    }

    public function testSourceServerShapeIsTheAliasOfTheTransport(): void
    {
        $this->assertSame(SshCommand::ALIAS_PATTERN, StartConversionAction::SOURCE_SERVER_PATTERN);
    }

    // --- dostupnost -----------------------------------------------------

    public function testAvailableOnlyForALiveRowOfASystemWithConversion(): void
    {
        $action = $this->action();
        $context = $this->context();

        $this->assertTrue($action->available(self::TABLE, $this->legacy(), $context));
        $this->assertFalse($action->available(self::TABLE, $this->legacy(['source_id' => 'c-1', 'docState' => 10]), $context), 'Koncept');
        $this->assertFalse($action->available(self::TABLE, $this->legacy(['source_id' => 'c-2', 'docState' => 70]), $context), 'archiv');
        $this->assertFalse($action->available(self::TABLE, $this->legacy(['source_id' => 'c-3', 'system' => 'archive']), $context), 'systém bez převodu');
        $this->assertFalse($action->available(self::TABLE, $this->legacy(['source_id' => 'c-4', 'system' => 'unknown']), $context));
    }

    public function testAvailableAgainAfterTheNewRowIsTrashed(): void
    {
        $action = $this->action();
        $target = $this->db->addDataSource(['ds_id' => 'bbbb-bbbb-bbbb-bbbb', 'name' => 'New', 'lifecycle' => 'request']);
        $record = $this->legacy(['conversion_ds' => $target]);

        $this->assertFalse($action->available(self::TABLE, $record, $this->context()), 'otevřený převod');

        $this->db->dataSources[$target]['docState'] = 90;
        $this->assertTrue($action->available(self::TABLE, $record, $this->context()));
    }

    // --- dialog ---------------------------------------------------------

    public function testDialogIsPrefilledFromTheLegacyRow(): void
    {
        $fields = $this->fields($this->legacy());

        $this->assertSame(
            ['about', 'name', 'web_id', 'server', 'owner', 'install_module', 'language', 'country', 'source_server'],
            array_keys($fields),
        );
        $this->assertSame('Example', $fields['name']['default']);
        $this->assertSame('new-firma', $fields['web_id']['default']);
        // Jen živé servery s provisioningem; výchozí je provision_default.
        $this->assertSame([1, 2], array_column($fields['server']['options'], 'value'));
        $this->assertSame(2, $fields['server']['default']);
        // Vlastník: aktivní ne-systémový uživatel se stejným e-mailem (bez ohledu na velikost písmen).
        $this->assertSame([7, 8], array_column($fields['owner']['options'], 'value'));
        $this->assertSame(7, $fields['owner']['default']);
        $this->assertSame('install.base', $fields['install_module']['default']);
        $this->assertSame(['cs', 'en'], array_column($fields['language']['options'], 'value'));
        $this->assertSame('cs', $fields['language']['default']);
        $this->assertSame('cz', $fields['country']['default']);
        $this->assertSame('old-1.example.test', $fields['source_server']['default']);
        foreach (['name', 'web_id', 'server', 'owner', 'install_module', 'language', 'country', 'source_server'] as $id) {
            $this->assertTrue($fields[$id]['required'], $id);
        }
        $this->assertStringContainsString('§5.3d', $fields['about']['text']);
    }

    public function testWebIdFallsBackToTheLowercasedSourceId(): void
    {
        $fields = $this->fields($this->legacy(['web_id' => null]));

        $this->assertSame('new-abc-123', $fields['web_id']['default']);
    }

    public function testOwnerHasNoDefaultWithSeveralOrNoMatches(): void
    {
        $this->db->users[1]['email'] = 'JANA@example.com';
        $this->assertNull($this->fields($this->legacy())['owner']['default'] ?? null, 'dvě shody');

        $this->assertNull($this->fields($this->legacy(['source_id' => 'o-2', 'admin_email' => null]))['owner']['default'] ?? null);
        $this->assertNull($this->fields($this->legacy(['source_id' => 'o-3', 'admin_email' => 'nobody@example.com']))['owner']['default'] ?? null);
    }

    public function testSeveralInstallModulesAndNoDefaultServerHaveNoDefault(): void
    {
        $this->db->servers[1]['provision_default'] = 0;
        $action = $this->action([
            ['value' => 'install.base', 'label' => 'Base'],
            ['value' => 'install.other', 'label' => 'Other'],
        ]);

        $fields = $this->fields($this->legacy(), $action);

        $this->assertNull($fields['install_module']['default'] ?? null);
        $this->assertNull($fields['server']['default'] ?? null);
    }

    public function testDialogWithoutAProvisioningServerOnlyExplains(): void
    {
        $this->db->servers = [];
        $action = $this->action();
        $record = $this->legacy();

        $fields = $this->fields($record, $action);
        $this->assertSame(['about', 'missing'], array_keys($fields));
        $this->assertStringContainsString('Žádný server nezakládá zdroje dat', $fields['missing']['text']);

        try {
            $action->execute(self::TABLE, $record, new RecordActionInput(), $this->context());
            $this->fail('Provedení bez serveru má skončit chybou formuláře');
        } catch (RecordActionValidationException $e) {
            $this->assertArrayHasKey(RecordActionValidationException::FORM, $e->fieldErrors());
        }
        $this->assertSame([], $this->db->dataSources);
    }

    public function testFallbackTextsMatchTheEnglishCatalog(): void
    {
        $record = $this->legacy();
        $action = $this->action();

        $catalog = $action->describe(self::TABLE, $record, $this->context('en'))->toArray();
        $fallback = $action->describe(self::TABLE, $record, $this->context('en', withConfig: false))->toArray();

        $this->assertSame($catalog, $fallback);

        // Hlášky provedení: chybný server a hotovo.
        foreach ([$this->context('en'), $this->context('en', withConfig: false)] as $context) {
            try {
                $action->execute(self::TABLE, $record, new RecordActionInput(self::values(['source_server' => 'a b'])), $context);
                $this->fail('expected a field error');
            } catch (RecordActionValidationException $e) {
                $messages[] = $e->fieldErrors();
            }
        }
        $this->assertSame($messages[0], $messages[1]);
    }

    // --- provedení ------------------------------------------------------

    public function testExecuteCreatesTheRequestAndLinksIt(): void
    {
        $record = $this->legacy();
        $action = $this->action();

        $result = $action->execute(self::TABLE, $record, new RecordActionInput(self::values([
            'source_server' => 'old-2',
        ])), $this->context());

        $this->assertSame(
            'Požadavek na nový zdroj dat založen, server ho převezme při dalším běhu hosting-sync.',
            $result->toArray()['message'],
        );

        $this->assertCount(1, $this->db->dataSources);
        $request = array_values($this->db->dataSources)[0];
        $this->assertSame('request', $request['lifecycle']);
        $this->assertSame('Example', $request['name']);
        $this->assertSame('new-firma', $request['web_id']);
        $this->assertSame(2, $request['server']);
        $this->assertSame(7, $request['owner']);
        $this->assertSame('install.base', $request['install_module']);
        $this->assertSame('https://new-firma.example.test', $request['url_app']);
        // Sekce převodu: druh zdroje = klíč systému, jen modul konektoru.
        $this->assertSame([
            'source' => 'testSystem-ABC-123',
            'transport' => 'testTransport',
            'settings' => ['remote' => 'old-2'],
            'modules' => ['imports.testSystem'],
        ], ConversionRequest::fromStored($request['conversion'])->toArray());

        // Vazba a změněný zdrojový server na starém zdroji dat.
        $legacy = $this->db->legacy[(int) $record['id']];
        $this->assertSame((int) $request['id'], $legacy['conversion_ds']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $legacy['conversion_started_at']);
        $this->assertSame('old-2', $legacy['source_server']);
        $this->assertSame('Example', $legacy['name']);

        // Převod je otevřený — akce už dostupná není a druhé provedení nic nezaloží.
        $this->assertFalse($action->available(self::TABLE, $legacy, $this->context()));
        try {
            $action->execute(self::TABLE, $record, new RecordActionInput(self::values(['web_id' => 'new-firma2'])), $this->context());
            $this->fail('Souběžné druhé provedení má skončit chybou');
        } catch (RecordActionValidationException $e) {
            $this->assertSame(['_form' => 'Převod tohoto zdroje dat zahájit nejde.'], $e->fieldErrors());
        }
        $this->assertCount(1, $this->db->dataSources);
    }

    public function testNewConversionAfterTrashRewritesTheLink(): void
    {
        $old = $this->db->addDataSource(['ds_id' => 'bbbb-bbbb-bbbb-bbbb', 'name' => 'Old try', 'lifecycle' => 'failed', 'docState' => 90]);
        $record = $this->legacy(['conversion_ds' => $old, 'conversion_started_at' => '2026-12-01 08:00:00']);

        $this->action()->execute(self::TABLE, $record, new RecordActionInput(self::values()), $this->context());

        $legacy = $this->db->legacy[(int) $record['id']];
        $this->assertNotSame($old, $legacy['conversion_ds']);
        $this->assertNotSame('2026-12-01 08:00:00', $legacy['conversion_started_at']);
    }

    public function testDocumentErrorsComeBackAsFieldErrors(): void
    {
        $record = $this->legacy();
        $action = $this->action();

        try {
            $action->execute(self::TABLE, $record, new RecordActionInput(self::values([
                'web_id' => 'x', 'owner' => 9,
            ])), $this->context());
            $this->fail('Neplatné web id a neaktivní vlastník mají skončit chybami polí');
        } catch (RecordActionValidationException $e) {
            $errors = $e->fieldErrors();
        }

        $this->assertSame(['web_id', 'owner'], array_keys($errors));
        $this->assertSame([], $this->db->dataSources);
        $this->assertNull($this->db->legacy[(int) $record['id']]['conversion_ds']);
    }

    public function testTakenWebIdIsAFieldError(): void
    {
        $this->db->addKey('dataSources', 99, 'webId', 'new-firma');
        $record = $this->legacy();

        try {
            $this->action()->execute(self::TABLE, $record, new RecordActionInput(self::values()), $this->context());
            $this->fail('Obsazené web id má skončit chybou pole');
        } catch (RecordActionValidationException $e) {
            $this->assertSame(['web_id'], array_keys($e->fieldErrors()));
        }
    }

    public function testInvalidSourceServerIsAFieldError(): void
    {
        $record = $this->legacy();

        foreach (['', 'a b', '-old', "old\nrm", 'old;rm', str_repeat('a', 64)] as $server) {
            try {
                $this->action()->execute(self::TABLE, $record, new RecordActionInput(self::values(['source_server' => $server])), $this->context());
                $this->fail("Server '{$server}' má skončit chybou pole");
            } catch (RecordActionValidationException $e) {
                $this->assertSame(['source_server'], array_keys($e->fieldErrors()), $server);
            }
        }
        $this->assertSame([], $this->db->dataSources);
    }

    public function testFailureOfTheLinkRollsTheRequestBack(): void
    {
        $record = $this->legacy();
        $action = $this->action();
        $this->gateways[self::TABLE]->failWith = 'link failed';

        try {
            $action->execute(self::TABLE, $record, new RecordActionInput(self::values()), $this->context());
            $this->fail('Chyba vazby má provedení zastavit');
        } catch (RecordActionValidationException $e) {
            $this->assertSame(['_form' => 'link failed'], $e->fieldErrors());
        }

        // Transakce se vrátila: požadavek ani jeho adresní klíče nezůstaly.
        $this->assertSame([], $this->db->dataSources);
        $this->assertNull($this->db->legacy[(int) $record['id']]['conversion_ds']);
    }
}
