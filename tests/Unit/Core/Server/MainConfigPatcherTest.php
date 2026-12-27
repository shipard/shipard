<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Core\Server;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shipard\Core\Config\DataClass;
use Shipard\Core\Config\OperatingMode;
use Shipard\Core\Server\MainConfigPatcher;

class MainConfigPatcherTest extends TestCase
{
    /** @return array<string, mixed> */
    private function baseConfig(): array
    {
        return [
            'id' => 'aaaa-bbbb-cccc-dddd',
            'name' => 'Test DS',
            'modules' => ['install.base'],
            'database_name' => 'db',
            'database_user' => 'user',
        ];
    }

    /** @return array<string, mixed> */
    private function provider(array $overrides = []): array
    {
        return array_merge([
            'id' => 'shipard-id',
            'label' => 'Shipard',
            'issuer' => 'https://portal.example.com/api/v1/_hosting/oidc',
            'clientId' => 'aaaa-bbbb-cccc-dddd',
            'autoLinkEmail' => false,
        ], $overrides);
    }

    public function testAddsProviderAndCreatesAuthSection(): void
    {
        $result = MainConfigPatcher::mergeAuthProvider($this->baseConfig(), $this->provider());

        $this->assertSame([$this->provider()], $result['auth']['providers']);
        // Nesouvisející klíče beze změny.
        $this->assertSame('Test DS', $result['name']);
        $this->assertSame(['install.base'], $result['modules']);
        $this->assertSame('user', $result['database_user']);
    }

    public function testReplacesExistingProviderById(): void
    {
        $config = $this->baseConfig();
        $config['auth'] = [
            'local' => true,
            'providers' => [
                ['id' => 'keycloak', 'issuer' => 'https://kc.example.com'],
                // Položka z doby před migrací (#126 B1) ještě nese clientSecret.
                $this->provider(['label' => 'Old', 'clientSecret' => 'legacy-secret-fake']),
            ],
        ];

        $result = MainConfigPatcher::mergeAuthProvider($config, $this->provider(['label' => 'New']));

        $providers = $result['auth']['providers'];
        $this->assertCount(2, $providers);
        // Cizí provider i pořadí zůstávají, položka se stejným id se nahradí celá.
        $this->assertSame('keycloak', $providers[0]['id']);
        $this->assertSame('New', $providers[1]['label']);
        $this->assertArrayNotHasKey('clientSecret', $providers[1]);
        // Ostatní klíče auth sekce beze změny.
        $this->assertTrue($result['auth']['local']);
    }

    public function testAppendsNextToForeignProviders(): void
    {
        $config = $this->baseConfig();
        $config['auth'] = ['providers' => [['id' => 'keycloak']]];

        $result = MainConfigPatcher::mergeAuthProvider($config, $this->provider());

        $this->assertCount(2, $result['auth']['providers']);
        $this->assertSame('shipard-id', $result['auth']['providers'][1]['id']);
    }

    public function testDoesNotMutateInput(): void
    {
        $config = $this->baseConfig();
        $original = $config;

        MainConfigPatcher::mergeAuthProvider($config, $this->provider());

        $this->assertSame($original, $config);
    }

    public function testInvalidProviderIdThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MainConfigPatcher::mergeAuthProvider($this->baseConfig(), $this->provider(['id' => 'Bad Id!']));
    }

    public function testProviderWithClientSecretIsRejected(): void
    {
        // Pojistka #126 D1: tajemství patří do secrets/, žádný zapisovatel ho do main.json nevrátí.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('secrets/oidc-shipard-id.client-secret');
        MainConfigPatcher::mergeAuthProvider($this->baseConfig(), $this->provider(['clientSecret' => 'x']));
    }

    public function testWithDataClassSetsTheKeysAndDropsTheLegacyServerAiFlag(): void
    {
        // #126 D6 + D9/U8: tři klíče třídy; zaniklý ai.useServerConnection zmizí, ostatní klíče ai zůstávají.
        $config = ['ai' => ['other' => 1, 'useServerConnection' => true]] + $this->baseConfig();
        $original = $config;

        $result = MainConfigPatcher::withDataClass($config, DataClass::Free, 'dataset-seed cz-vat-payer', '2026-10-16T12:00:00Z');

        $this->assertSame('free', $result['dataClass']);
        $this->assertSame('dataset-seed cz-vat-payer', $result['origin']);
        $this->assertSame('2026-10-16T12:00:00Z', $result['dataClassChanged']);
        $this->assertSame(['other' => 1], $result['ai']);
        $this->assertSame('Test DS', $result['name']);
        $this->assertSame(['install.base'], $result['modules']);
        $this->assertSame($original, $config, 'vstup se nemění');
    }

    public function testWithDataClassRemovesAnEmptyAiSectionAndLeavesConfigsWithoutOneAlone(): void
    {
        $only = MainConfigPatcher::withDataClass(
            ['ai' => ['useServerConnection' => true]] + $this->baseConfig(),
            DataClass::RealCopy,
            'ds-class',
            '2026-10-16T12:00:00Z',
        );
        $this->assertSame('realCopy', $only['dataClass']);
        $this->assertArrayNotHasKey('ai', $only, 'prázdná sekce mizí');

        $none = MainConfigPatcher::withDataClass($this->baseConfig(), DataClass::Free, 'ds-create', '2026-10-16T12:00:00Z');
        $this->assertArrayNotHasKey('ai', $none);
        $this->assertSame('ds-create', $none['origin']);
    }

    public function testWithPurposeSetsOrRemovesTheKey(): void
    {
        $with = MainConfigPatcher::withPurpose($this->baseConfig(), 'Ověřování importu');
        $this->assertSame('Ověřování importu', $with['purpose']);

        $this->assertArrayNotHasKey('purpose', MainConfigPatcher::withPurpose($with, null));
        $this->assertArrayNotHasKey('purpose', MainConfigPatcher::withPurpose($with, ''));
        $this->assertArrayNotHasKey('purpose', MainConfigPatcher::withPurpose($this->baseConfig(), null));
    }

    public function testWithDatasetSetsExactlyThreeKeysOrRemovesTheKey(): void
    {
        $config = ['id' => 'x', 'dataClass' => 'free', 'origin' => 'ds-class'];
        $with = MainConfigPatcher::withDataset($config, ['name' => 'cz-vat-payer', 'hash' => 'abc', 'seededAt' => '2026-10-16T12:00:00Z', 'extra' => 1]);

        $this->assertSame(['name' => 'cz-vat-payer', 'hash' => 'abc', 'seededAt' => '2026-10-16T12:00:00Z'], $with['dataset']);
        $this->assertSame('ds-class', $with['origin'], 'na původ ani třídu nesahá');
        $this->assertArrayNotHasKey('dataset', MainConfigPatcher::withDataset($with, null));
        $this->assertSame($config, MainConfigPatcher::withDataset($config, null), 'bez klíče beze změny');
    }

    public function testNormalizePurposeTrimsAndAcceptsTheLimit(): void
    {
        $this->assertSame('Ruční zkoušení UI', MainConfigPatcher::normalizePurpose("  Ruční zkoušení UI \n"));
        $this->assertSame('', MainConfigPatcher::normalizePurpose('   '), 'prázdný = bez účelu');

        $limit = str_repeat('ě', MainConfigPatcher::PURPOSE_MAX_LENGTH);
        $this->assertSame($limit, MainConfigPatcher::normalizePurpose($limit), 'délka ve znacích, ne bajtech');
    }

    #[DataProvider('invalidPurposes')]
    public function testNormalizePurposeRejectsMultilineControlCharactersAndLength(string $raw): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MainConfigPatcher::normalizePurpose($raw);
    }

    /** @return array<string, array{string}> */
    public static function invalidPurposes(): array
    {
        return [
            'víceřádkový'     => ["první řádek\ndruhý"],
            'CR'              => ["a\rb"],
            'tabulátor'       => ["a\tb"],
            'řídicí znak'     => ["a\x01b"],
            'dlouhý'          => [str_repeat('x', MainConfigPatcher::PURPOSE_MAX_LENGTH + 1)],
            'dlouhý vícebajt' => [str_repeat('ě', MainConfigPatcher::PURPOSE_MAX_LENGTH + 1)],
        ];
    }

    // ── withModules (#170 D5) ───────────────────────────────────────────────

    public function testWithModulesKeepsOrderOtherKeysAndKeyPosition(): void
    {
        $config = [
            'id' => 'abcd-efgh-ijkl-mnop',
            'modules' => ['install.base'],
            'defaultLanguage' => 'cs',
            'auth' => ['providers' => [['id' => 'hosting']]],
        ];

        $with = MainConfigPatcher::withModules($config, ['install.base', 'facility.core', 'custacme.workOrders']);

        $this->assertSame(['install.base', 'facility.core', 'custacme.workOrders'], $with['modules']);
        $this->assertSame(['id', 'modules', 'defaultLanguage', 'auth'], array_keys($with), 'klíč modules zůstává na místě');
        unset($with['modules'], $config['modules']);
        $this->assertSame($config, $with, 'ostatní klíče beze změny');
    }

    public function testWithModulesAddsTheKeyAndReindexesTheList(): void
    {
        $with = MainConfigPatcher::withModules(['id' => 'x'], [3 => 'install.base', 7 => 'facility.core']);

        $this->assertSame(['install.base', 'facility.core'], $with['modules']);
        $this->assertSame([], MainConfigPatcher::withModules(['id' => 'x', 'modules' => ['install.base']], [])['modules']);
    }

    #[DataProvider('invalidModuleLists')]
    public function testWithModulesRejectsInvalidEntries(array $modules): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MainConfigPatcher::withModules(['id' => 'x'], $modules);
    }

    /** @return array<string, array{array<int, mixed>}> */
    public static function invalidModuleLists(): array
    {
        return [
            'číslo'            => [['install.base', 42]],
            'objekt'           => [[['id' => 'install.base']]],
            'bez tečky'        => [['installbase']],
            'podtržítko'       => [['cust_acme.reporting']],
            'prázdný řetězec'  => [['']],
            'dvakrát'          => [['install.base', 'facility.core', 'install.base']],
        ];
    }

    public function testWithTimeZoneAddsOrReplacesTheKeyAndKeepsTheRest(): void
    {
        $config = ['id' => 'abcd-efgh-ijkl-mnop', 'country' => 'cz', 'modules' => ['install.base']];

        $added = MainConfigPatcher::withTimeZone($config, 'Europe/Prague');
        $this->assertSame($config + ['timeZone' => 'Europe/Prague'], $added);

        $replaced = MainConfigPatcher::withTimeZone($added, 'Europe/Bratislava');
        $this->assertSame('Europe/Bratislava', $replaced['timeZone']);
        $this->assertSame(array_keys($added), array_keys($replaced), 'pozice klíče se nemění');
    }

    // ── režim zdroje dat (#56 D11, U3) ──────────────────────────────────────

    public function testWithOperatingModeWritesTheKeyAndTheTime(): void
    {
        $config = ['id' => 'abcd-efgh-ijkl-mnop', 'modules' => ['install.base']];

        $trial = MainConfigPatcher::withOperatingMode($config, OperatingMode::Trial, '2026-12-27T10:00:00Z');
        $this->assertSame($config + ['operatingMode' => 'trial', 'operatingModeChanged' => '2026-12-27T10:00:00Z'], $trial);

        $conversion = MainConfigPatcher::withOperatingMode($trial, OperatingMode::Conversion, '2026-12-28T10:00:00Z');
        $this->assertSame('conversion', $conversion['operatingMode']);
        $this->assertSame('2026-12-28T10:00:00Z', $conversion['operatingModeChanged']);
    }

    public function testWithOperatingModeLiveRemovesTheKeyAndKeepsTheTime(): void
    {
        $live = MainConfigPatcher::withOperatingMode(
            ['id' => 'x', 'operatingMode' => 'conversion', 'operatingModeChanged' => '2026-12-01T00:00:00Z'],
            OperatingMode::Live,
            '2026-12-27T10:00:00Z',
        );

        $this->assertArrayNotHasKey('operatingMode', $live, 'ostrý režim klíč nemá');
        $this->assertSame('2026-12-27T10:00:00Z', $live['operatingModeChanged'], 'odkdy zdroj dat ostře běží');
    }

    public function testWithOperatingModeAlwaysRemovesTheLegacyKeys(): void
    {
        $config = ['id' => 'x', 'conversion' => true, 'enableReset' => true, 'skipProvisioning' => true];

        foreach ([OperatingMode::Trial, OperatingMode::Conversion, OperatingMode::Live] as $mode) {
            $patched = MainConfigPatcher::withOperatingMode($config, $mode, '2026-12-27T10:00:00Z');
            $this->assertArrayNotHasKey('conversion', $patched);
            $this->assertArrayNotHasKey('enableReset', $patched);
            $this->assertTrue($patched['skipProvisioning'], 'import 1:1 je samostatný příznak');
            $this->assertSame($mode, OperatingMode::fromMainConfig($patched));
        }
    }

    public function testLegacyConversionKeyIsMigratedOnce(): void
    {
        $config = ['id' => 'x', 'conversion' => true, 'enableReset' => true];

        $migrated = MainConfigPatcher::withLegacyConversionMigrated($config, '2026-12-27T10:00:00Z');
        $this->assertSame(['id' => 'x', 'operatingMode' => 'conversion', 'operatingModeChanged' => '2026-12-27T10:00:00Z'], $migrated);
        $this->assertSame($migrated, MainConfigPatcher::withLegacyConversionMigrated($migrated, '2027-01-01T00:00:00Z'), 'druhý běh nic nemění');
    }

    /** @param array<string, mixed> $config */
    #[\PHPUnit\Framework\Attributes\DataProvider('notMigratedConfigs')]
    public function testLegacyMigrationLeavesEverythingElseAlone(array $config): void
    {
        $this->assertSame($config, MainConfigPatcher::withLegacyConversionMigrated($config, '2026-12-27T10:00:00Z'));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function notMigratedConfigs(): array
    {
        return [
            'bez klíčů'                    => [['id' => 'x']],
            // enableReset se na zkušební režim nepřevádí (U7).
            'jen enableReset'              => [['id' => 'x', 'enableReset' => true]],
            'conversion není přesné true'  => [['id' => 'x', 'conversion' => 'yes']],
            'nový klíč vedle starého'      => [['id' => 'x', 'operatingMode' => 'trial', 'conversion' => true]],
            'neplatný nový klíč'           => [['id' => 'x', 'operatingMode' => 'trail', 'conversion' => true]],
        ];
    }

    // ── mail.safety zdroje dat (#191 D32) ───────────────────────────────────

    public function testWithDatasetForgottenRemovesTheDatasetAndItsOrigin(): void
    {
        // #56 D11, U9: po ds-reset zdroj dat sadu nedrží.
        $config = [
            'id' => 'x',
            'dataClass' => 'free',
            'purpose' => 'Ukázka',
            'origin' => 'dataset-seed cz-vat-payer',
            'dataset' => ['name' => 'cz-vat-payer', 'hash' => 'sha256:abc', 'seededAt' => '2026-12-01T10:00:00Z'],
        ];

        $this->assertSame(
            ['id' => 'x', 'dataClass' => 'free', 'purpose' => 'Ukázka', 'origin' => 'ds-reset'],
            MainConfigPatcher::withDatasetForgotten($config),
        );
    }

    public function testWithDatasetForgottenKeepsAnotherOrigin(): void
    {
        foreach (['ds-create', 'ds-class', 'dataset-seed', 'hosting', null] as $origin) {
            $config = ['id' => 'x', 'origin' => $origin];
            $this->assertSame($config, MainConfigPatcher::withDatasetForgotten($config));
        }
        $this->assertSame(['id' => 'x'], MainConfigPatcher::withDatasetForgotten(['id' => 'x']));
        // Sada bez původu ze seedu: pole zmizí, původ zůstává.
        $this->assertSame(
            ['id' => 'x', 'origin' => 'ds-class'],
            MainConfigPatcher::withDatasetForgotten(['id' => 'x', 'origin' => 'ds-class', 'dataset' => ['name' => 'a']]),
        );
    }

    public function testWithMailSafetyKeepsTheRelay(): void
    {
        $relay = ['host' => 'smtp.example.com', 'port' => 587, 'username' => 'u'];
        $config = ['id' => 'abcd', 'mail' => ['relay' => $relay]];

        $set = MainConfigPatcher::withMailSafety($config, ['mode' => 'redirect', 'redirectTo' => 'testy@example.com']);
        $this->assertSame($relay, $set['mail']['relay']);
        $this->assertSame(['mode' => 'redirect', 'redirectTo' => 'testy@example.com'], $set['mail']['safety']);

        $this->assertSame($config, MainConfigPatcher::withMailSafety($set, null));
    }

    public function testWithMailSafetyCreatesAndRemovesTheMailSection(): void
    {
        $set = MainConfigPatcher::withMailSafety(['id' => 'abcd'], ['mode' => 'drop']);
        $this->assertSame(['id' => 'abcd', 'mail' => ['safety' => ['mode' => 'drop']]], $set);

        // Prázdná sekce `mail` se v main.json nedrží.
        $this->assertSame(['id' => 'abcd'], MainConfigPatcher::withMailSafety($set, null));
        $this->assertSame(['id' => 'abcd'], MainConfigPatcher::withMailSafety(['id' => 'abcd'], null));
    }

    public function testWithMailSafetyReplacesAMailKeyThatIsNotAnObject(): void
    {
        $this->assertSame(
            ['mail' => ['safety' => ['mode' => 'drop']]],
            MainConfigPatcher::withMailSafety(['mail' => 'broken'], ['mode' => 'drop']),
        );
        $this->assertSame([], MainConfigPatcher::withMailSafety(['mail' => 'broken'], null));
    }
}
