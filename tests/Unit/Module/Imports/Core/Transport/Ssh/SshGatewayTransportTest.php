<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Imports\Core\Transport\Ssh;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataSourceConfig;
use Shipard\Core\Utils\JsoncParser;
use Shipard\Module\Imports\Core\Raw\RawPaths;
use Shipard\Module\Imports\Core\Raw\SourceCode;
use Shipard\Module\Imports\Core\Transport\FetchContext;
use Shipard\Module\Imports\Core\Transport\ImportTransport;
use Shipard\Module\Imports\Core\Transport\Ssh\SshGatewayTransport;

/**
 * Přenos `sshGateway` (#185 D50, D52, task U6): co smí nést nabídka
 * konektoru a nastavení párování a co řekne kontrola spojení.
 */
class SshGatewayTransportTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../../../../..';

    private FakeGateway $gateway;
    private DataSourceConfig $config;

    protected function setUp(): void
    {
        $this->gateway = new FakeGateway();
        mkdir($this->gateway->dir . '/ds/config', 0750, true);
        file_put_contents($this->gateway->dir . '/ds/config/main.json', json_encode([
            'id' => 'abcd-efgh-ijkl-mnop', 'name' => 'Test', 'database_name' => 'abcd_efgh_ijkl_mnop',
            'database_user' => 'shpd_abcdefgh', 'created' => '2026-12-01T10:00:00+01:00',
        ]));
        $this->config = new DataSourceConfig($this->gateway->dir . '/ds');
    }

    protected function tearDown(): void
    {
        $this->gateway->remove();
    }

    private function profile(string $content): string
    {
        $file = $this->gateway->dir . '/profile-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($file, $content);
        return $file;
    }

    private function context(bool $expectsAttachments = false, string $code = 'oldShipard-11111111111111', ?string $profile = null): FetchContext
    {
        return new FetchContext(
            SourceCode::parse($code),
            ['remote' => 'old-1'],
            ['profile' => $profile ?? self::ROOT . '/tests/Fixtures/raw/profile.json'],
            $this->config,
            new RawPaths($this->config->getDataSourceDir()),
            $expectsAttachments,
        );
    }

    /** @param array<string, mixed> $override */
    private function transportAnswering(array $override = []): SshGatewayTransport
    {
        $hello = $override + [
            'protocol' => 'shpd.raw.gateway.v1',
            'gateway' => SshGatewayTransport::SHIPPED_GATEWAY,
            'packers' => SshGatewayTransport::SHIPPED_PACKERS,
            'client' => 'shpd-dev-1',
            'sources' => [
                ['code' => 'oldShipard-11111111111111', 'name' => 'Shop', 'synthetic' => false, 'hasAttachments' => false],
                ['code' => 'testSystem-1', 'name' => null, 'synthetic' => true, 'hasAttachments' => true],
            ],
        ];
        $script = $this->gateway->script('echo ' . escapeshellarg(json_encode($hello, JSON_THROW_ON_ERROR)));
        return new SshGatewayTransport($this->gateway->identity, [$script]);
    }

    public function testModuleRegistersTheTransport(): void
    {
        $module = JsoncParser::parseFile(self::ROOT . '/modules/imports/core/module.jsonc');
        $this->assertSame(
            [['id' => SshGatewayTransport::TYPE, 'class' => SshGatewayTransport::class]],
            $module['importTransports'],
        );
        // Registr staví instance bez argumentů.
        $this->assertInstanceOf(ImportTransport::class, new SshGatewayTransport());
    }

    public function testSettingsCarryOnlyTheAliasOfTheSourceServer(): void
    {
        $transport = new SshGatewayTransport();
        $this->assertSame([], $transport->checkSettings(['remote' => 'old-1']));
        $this->assertSame([], $transport->checkSettings(['remote' => 'Old_Server.example-2']));

        foreach ([
            [[], "setting 'remote' is missing"],
            [['remote' => ''], "setting 'remote' is missing"],
            [['remote' => '-oProxyCommand=id'], "setting 'remote' must be a name from the ssh config"],
            [['remote' => 'user@host'], "setting 'remote' must be a name from the ssh config"],
            [['remote' => 'a b'], "setting 'remote' must be a name from the ssh config"],
            [['remote' => "old-1\n"], "setting 'remote' must be a name from the ssh config"],
            [['remote' => 'old-1', 'port' => '22'], "unknown setting 'port'"],
        ] as [$settings, $message]) {
            $problems = $transport->checkSettings($settings);
            $this->assertCount(1, $problems, json_encode($settings));
            $this->assertStringContainsString($message, $problems[0]);
        }
    }

    public function testOfferCarriesAnExistingProfileTheGatewayAccepts(): void
    {
        $transport = new SshGatewayTransport();
        foreach ([self::ROOT . '/tests/Fixtures/raw/profile.json', self::ROOT . '/tests/Fixtures/raw/profile-redact.json', self::ROOT . '/scripts/raw-pack/profile.example.json'] as $profile) {
            $this->assertSame([], $transport->checkOffer(['profile' => (string) realpath($profile)]), $profile);
        }
        $this->assertSame([], $transport->checkOffer(['profile' => $this->profile('{}')]));
        $this->assertSame([], $transport->checkOffer(['profile' => $this->profile('{"name": "x", "configFiles": ["config/app.json"]}')]));

        foreach ([
            [[], "parameter 'profile' must be the absolute path"],
            [['profile' => 'profile.json'], "parameter 'profile' must be the absolute path"],
            [['profile' => ['x']], "parameter 'profile' must be the absolute path"],
            [['profile' => '/nonexistent/profile.json'], 'does not exist or cannot be read'],
            [['profile' => $this->gateway->dir], 'does not exist or cannot be read'],
            [['profile' => $this->profile('{broken')], 'is not a JSON object'],
            [['profile' => $this->profile('["sessions"]')], 'is not a JSON object'],
            [['profile' => $this->profile('"text"')], 'is not a JSON object'],
            [['profile' => $this->profile('{"name": "x", "database": "other", "out": "/tmp"}')], 'has keys the gateway does not accept: database, out'],
            [['profile' => $this->profile('{"name": "x", "configRoot": "/etc"}')], 'has keys the gateway does not accept: configRoot'],
            [['profile' => $this->profile('{"name": "' . str_repeat('x', SshGatewayTransport::PROFILE_MAX_BYTES) . '"}')], 'is larger than 1 MiB'],
        ] as [$params, $message]) {
            $problems = $transport->checkOffer($params);
            $this->assertCount(1, $problems, $message);
            $this->assertStringContainsString($message, $problems[0]);
        }

        $problems = $transport->checkOffer(['profile' => $this->profile('{}'), 'database' => 'x']);
        $this->assertSame(["unknown parameter 'database'"], $problems);
    }

    public function testProfileKeysAndShippedVersionsMatchTheScripts(): void
    {
        $gateway = (string) file_get_contents(self::ROOT . '/scripts/raw-pack/shpd-raw-export.py');
        $packer = (string) file_get_contents(self::ROOT . '/scripts/raw-pack/raw-pack-mysql.py');

        $this->assertSame(1, preg_match('/^GATEWAY_VERSION = "([^"]+)"$/m', $gateway, $version));
        $this->assertSame($version[1], SshGatewayTransport::SHIPPED_GATEWAY);
        $this->assertSame(1, preg_match('/^PACKER_VERSION = "([^"]+)"$/m', $packer, $version));
        $this->assertSame(['mysql' => $version[1]], SshGatewayTransport::SHIPPED_PACKERS);

        $this->assertSame(1, preg_match('/^PROFILE_KEYS = \(([^)]+)\)$/m', $gateway, $keys));
        $this->assertSame(SshGatewayTransport::PROFILE_KEYS, array_map(static fn (string $key): string => trim($key, ' "'), explode(',', $keys[1])));
        $this->assertSame(1, preg_match('/^PROFILE_MAX_BYTES = 1 << 20$/m', $gateway));
        $this->assertSame(1 << 20, SshGatewayTransport::PROFILE_MAX_BYTES);
        $this->assertStringContainsString('PROTOCOL = "shpd.raw.gateway.v1"', $gateway);
    }

    public function testCheckOfAnAllowedSourcePasses(): void
    {
        $check = $this->transportAnswering()->check($this->context());

        $this->assertSame([], $check->problems);
        $this->assertTrue($check->ok());
        $this->assertFalse($check->sourceSynthetic);
        $this->assertSame(["gateway on 'old-1': version 1.1.0, this server is its client 'shpd-dev-1'"], $check->info);

        $synthetic = $this->transportAnswering()->check($this->context(true, 'testSystem-1'));
        $this->assertTrue($synthetic->ok());
        $this->assertTrue($synthetic->sourceSynthetic);
    }

    public function testSourceThatIsNotAllowedSaysWhatToRunOnTheSourceServer(): void
    {
        $check = $this->transportAnswering()->check($this->context(false, 'oldShipard-22222222222222'));

        $this->assertSame(
            ["source oldShipard-22222222222222 is not allowed on 'old-1' for the client 'shpd-dev-1'"
                . ' — on the source server: shpd-raw-export allow oldShipard-22222222222222 shpd-dev-1'],
            $check->problems,
        );
        $this->assertNull($check->sourceSynthetic);
        $this->assertNotSame([], $check->info);
    }

    public function testSnapshotWithAttachmentsNeedsASourceThatOffersThem(): void
    {
        $check = $this->transportAnswering()->check($this->context(true));
        $this->assertCount(1, $check->problems);
        $this->assertStringContainsString("lists attachments, but the gateway on 'old-1' offers none", $check->problems[0]);
        $this->assertStringContainsString('--attachments-dir=<path>', $check->problems[0]);

        // Bez seznamu příloh to nevadí.
        $this->assertTrue($this->transportAnswering()->check($this->context(false))->ok());
    }

    public function testAnotherProtocolIsAProblemOtherVersionsOnlyInformation(): void
    {
        $check = $this->transportAnswering(['protocol' => 'shpd.raw.gateway.v2'])->check($this->context());
        $this->assertCount(1, $check->problems);
        $this->assertStringContainsString("speaks protocol 'shpd.raw.gateway.v2', this server needs 'shpd.raw.gateway.v1'", $check->problems[0]);

        $check = $this->transportAnswering(['gateway' => '0.9.0', 'packers' => ['mysql' => '0.8.0', 'pgsql' => null]])->check($this->context());
        $this->assertTrue($check->ok());
        $this->assertSame([
            "gateway on 'old-1': version 0.9.0, this server is its client 'shpd-dev-1'",
            'the gateway is version 0.9.0, this server ships 1.1.0',
            "the packer of engine 'mysql' is version 0.8.0, this server ships 1.1.0",
            "the packer of engine 'pgsql' is missing or does not answer on the source server",
        ], $check->info);
    }

    public function testProfileWithConfigFilesNeedsAGatewayThatAcceptsThem(): void
    {
        $profile = $this->profile('{"name": "x", "configFiles": ["config/app.json"]}');

        // Starší brána profil s neznámým klíčem odmítne — chyba už při kontrole spojení.
        foreach (['1.0.0', '0.9', '?', ''] as $version) {
            $check = $this->transportAnswering(['gateway' => $version])->check($this->context(false, 'testSystem-1', $profile));
            $this->assertCount(1, $check->problems, $version);
            $this->assertStringContainsString("refuses a profile with 'configFiles' (needs 1.1.0 or newer)", $check->problems[0]);
            $this->assertStringContainsString('update the gateway and the packer', $check->problems[0]);
        }
        // Stejná brána s profilem bez konfiguračních souborů projde.
        $this->assertTrue($this->transportAnswering(['gateway' => '1.0.0'])->check($this->context(false, 'testSystem-1'))->ok());
        $empty = $this->profile('{"name": "x", "configFiles": []}');
        $this->assertTrue($this->transportAnswering(['gateway' => '1.0.0'])->check($this->context(false, 'testSystem-1', $empty))->ok());

        // Zdroj bez konfigurace: snímek vznikne, soubory budou chybět.
        foreach (['1.1.0', '1.2', '2.0.0'] as $version) {
            $check = $this->transportAnswering(['gateway' => $version])->check($this->context(false, 'testSystem-1', $profile));
            $this->assertTrue($check->ok(), $version);
            $last = $check->info[count($check->info) - 1];
            $this->assertStringContainsString('will not provide these config files of the profile: config/app.json —', $last);
            $this->assertStringContainsString('--config-root=<path> --config-file=<path>', $last);
        }
    }

    public function testCheckNamesTheConfigFilesTheSourceWillNotProvide(): void
    {
        $profile = $this->profile('{"name": "x", "configFiles": ["config/app.json", "config/config.json", "config/modules.json"]}');
        $answering = fn (array $allowed): SshGatewayTransport => $this->transportAnswering(['sources' => [
            ['code' => 'testSystem-1', 'name' => null, 'synthetic' => true, 'hasAttachments' => true, 'configFiles' => $allowed],
        ]]);

        // Co smí ven, říká registr brány: výčet souborů profilu, které zdroj nepovoluje.
        $check = $answering(['config/app.json', 'other/file.json'])->check($this->context(false, 'testSystem-1', $profile));
        $this->assertTrue($check->ok());
        $this->assertCount(2, $check->info);
        $this->assertStringContainsString(
            "source testSystem-1 on 'old-1' will not provide these config files of the profile: config/config.json, config/modules.json"
            . ' — they will be recorded as missing',
            $check->info[1],
        );

        // Zdroj poskytne všechny — žádná informace navíc.
        $all = $answering(['config/modules.json', 'config/config.json', 'config/app.json'])
            ->check($this->context(false, 'testSystem-1', $profile));
        $this->assertTrue($all->ok());
        $this->assertCount(1, $all->info);

        // Profil bez konfiguračních souborů se zdroje na nic neptá.
        $this->assertCount(1, $answering([])->check($this->context(false, 'testSystem-1'))->info);
    }

    public function testConnectionFailureAndMissingIdentityAreProblemsNotExceptions(): void
    {
        $script = $this->gateway->script("echo 'ssh: connect to host old port 22: Connection refused' >&2; exit 255");
        $check = (new SshGatewayTransport($this->gateway->identity, [$script]))->check($this->context());
        $this->assertCount(1, $check->problems);
        $this->assertStringContainsString("cannot connect to 'old-1'", $check->problems[0]);

        $calls = count($this->gateway->calls());
        unlink($this->gateway->identity->configFile());
        $check = (new SshGatewayTransport($this->gateway->identity, [$script]))->check($this->context());
        $this->assertCount(1, $check->problems);
        $this->assertStringContainsString('config is missing', $check->problems[0]);
        $this->assertCount($calls, $this->gateway->calls(), 'bez identity se nikam nevolá');
    }
}
