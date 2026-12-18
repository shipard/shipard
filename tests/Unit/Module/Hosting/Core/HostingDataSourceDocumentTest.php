<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Core\Server\ConversionRequest;
use Shipard\Core\Utils\IdGenerator;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyRegistry;
use Shipard\Module\Hosting\Core\HostingDataSourceDocument;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryAddressKeyDb;

/** Registr, který prvního kandidáta ds_id hlásí jako obsazený aliasem cizí evidence. */
class FirstCandidateTakenAddressKeyDb extends InMemoryAddressKeyDb
{
    /** @var list<string> */
    public array $asked = [];

    public function fetchAll(mixed ...$args): array
    {
        if (str_contains((string) $args[0], '`key` IN %in AND NOT')) {
            $key = ((array) $args[1])[0];
            $this->asked[] = $key;
            return count($this->asked) === 1
                ? [['key' => $key, 'kind' => 'alias', 'owner' => 'legacyDataSources', 'owner_id' => 1]]
                : [];
        }
        return parent::fetchAll(...$args);
    }
}

class HostingDataSourceDocumentTest extends TestCase
{
    private DsSecretCipher $cipher;
    private InMemoryAddressKeyDb $registryDb;

    protected function setUp(): void
    {
        $this->cipher = DsSecretCipher::fromKey(str_repeat('k', 32));
    }

    /**
     * @param array<string, mixed> $settings dekódované hodnoty core_system_settings
     * @param list<string> $takenWebIds web_id obsazené v registru jiným zdrojem dat
     * @param array<int, string> $originalWebIds web_id existujících řádků dle id
     * @param array<int, int> $originalStates docState existujících řádků dle id (chybí = 40)
     * @param array<int, string|null> $originalConversions uložená sekce převodu dle id
     */
    private function createDocument(
        array $settings = ['hosting.baseDomain' => 'shpd.dev'],
        array $activeUserIds = [7],
        array $existingDsIds = [],
        array $takenWebIds = [],
        array $originalWebIds = [],
        array $originalStates = [],
        array $originalConversions = [],
    ): HostingDataSourceDocument {
        $db = $this->createMock(\Dibi\Connection::class);
        $db->method('fetchSingle')->willReturnCallback(
            function (mixed ...$args) use ($settings, $activeUserIds, $existingDsIds): mixed {
                $sql = (string) $args[0];
                if (str_contains($sql, 'core_system_settings')) {
                    $key = (string) $args[1];
                    return array_key_exists($key, $settings) ? json_encode($settings[$key]) : null;
                }
                if (str_contains($sql, 'core_system_users')) {
                    return in_array((int) $args[1], $activeUserIds, true) ? (int) $args[1] : null;
                }
                if (str_contains($sql, 'hosting_core_data_sources')) {
                    return in_array((string) $args[1], $existingDsIds, true) ? 1 : null;
                }
                return null;
            },
        );
        // Uložený řádek pro validaci změny a obnovy z koše.
        $db->method('fetchAll')->willReturnCallback(
            function (mixed ...$args) use ($originalWebIds, $originalStates, $originalConversions): array {
                if (!str_contains((string) $args[0], 'SELECT ds_id, web_id, docState')) {
                    return [];
                }
                $id = (int) $args[1];
                if (!array_key_exists($id, $originalWebIds) && !array_key_exists($id, $originalStates)
                    && !array_key_exists($id, $originalConversions)
                ) {
                    return [];
                }
                return [[
                    'ds_id' => 'orig-' . $id . '-xxxx-xxxx',
                    'web_id' => $originalWebIds[$id] ?? null,
                    'docState' => $originalStates[$id] ?? 40,
                    'conversion' => $originalConversions[$id] ?? null,
                ]];
            },
        );

        $doc = new HostingDataSourceDocument();
        $doc->setDb($db);
        $doc->setSecretCipher($this->cipher);

        // Registr adresních klíčů (#191 D29) nad in-memory databází —
        // obsazené web_id drží zdroj dat 99.
        $this->registryDb = InMemoryAddressKeyDb::create();
        foreach ($takenWebIds as $webId) {
            $this->registryDb->addKey('dataSources', 99, 'webId', $webId);
        }
        $doc->setAddressKeyRegistry(new AddressKeyRegistry($this->registryDb));
        return $doc;
    }

    /** @return array<string, mixed> */
    private function requestData(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Nová firma',
            'web_id' => 'nova',
            'server' => 3,
            'install_module' => 'install.base',
            'language' => 'cs',
            'country' => 'cz',
            'lifecycle' => 'request',
            'owner' => 7,
        ], $overrides);
    }

    // -------------------------------------------------------------------------
    // beforeSave — generování
    // -------------------------------------------------------------------------

    public function testRequestInsertGeneratesAllDerivedFields(): void
    {
        $doc = $this->createDocument();
        $data = $this->requestData();

        $doc->beforeSave($data);

        $this->assertMatchesRegularExpression(IdGenerator::ID_PATTERN, $data['ds_id']);
        $this->assertSame('https://nova.shpd.dev', $data['url_app']);
        $this->assertSame('https://nova.shpd.dev/api/v1/_auth/oidc/callback', $data['oidc_redirect_uri']);

        // Secret je zašifrovaný a po dešifrování má formát --generate (43 znaků).
        $plain = $this->cipher->decrypt((string) $data['oidc_client_secret']);
        $this->assertSame(43, strlen($plain));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $plain);

        $this->assertNotEmpty($data['created']);
        $this->assertNotEmpty($data['modified']);
    }

    public function testRequestInsertRespectsPrefilledValues(): void
    {
        $doc = $this->createDocument();
        $data = $this->requestData([
            'ds_id' => 'aaaa-bbbb-cccc-dddd',
            'url_app' => 'https://custom.example.com',
            'oidc_redirect_uri' => 'https://custom.example.com/cb',
            'oidc_client_secret' => 'my-own-secret',
        ]);

        $doc->beforeSave($data);

        $this->assertSame('aaaa-bbbb-cccc-dddd', $data['ds_id']);
        $this->assertSame('https://custom.example.com', $data['url_app']);
        $this->assertSame('https://custom.example.com/cb', $data['oidc_redirect_uri']);
        $this->assertSame('my-own-secret', $this->cipher->decrypt((string) $data['oidc_client_secret']));
    }

    public function testGeneratedDsIdAvoidsExistingIds(): void
    {
        // Kolizi nelze deterministicky vynutit — ověřit aspoň, že se
        // generátor ptá evidence a vrátí id mimo seznam existujících.
        $doc = $this->createDocument(existingDsIds: ['xxxx-xxxx-xxxx-xxxx']);
        $data = $this->requestData();

        $doc->beforeSave($data);

        $this->assertNotSame('xxxx-xxxx-xxxx-xxxx', $data['ds_id']);
        $this->assertMatchesRegularExpression(IdGenerator::ID_PATTERN, $data['ds_id']);
    }

    public function testNonRequestInsertDoesNotGenerate(): void
    {
        $doc = $this->createDocument();
        $data = [
            'name' => 'Ruční evidence',
            'lifecycle' => 'active',
            'ds_id' => 'eeee-ffff-gggg-hhhh',
            'url_app' => 'https://old.example.com',
        ];

        $doc->beforeSave($data);

        $this->assertArrayNotHasKey('oidc_client_secret', $data);
        $this->assertArrayNotHasKey('oidc_redirect_uri', $data);
    }

    public function testUpdateDoesNotGenerate(): void
    {
        // Řádek s vyplněným ds_id (normální stav — adoptované i vzniklé
        // z requestu ho mají) editovaný ve stavu request negeneruje nic.
        $doc = $this->createDocument();
        $data = ['id' => 5, 'lifecycle' => 'request', 'name' => 'Edit'];

        $doc->beforeSave($data, ['id' => 5, 'name' => 'Old', 'ds_id' => 'aaaa-bbbb-cccc-dddd']);

        $this->assertArrayNotHasKey('ds_id', $data);
        $this->assertArrayNotHasKey('oidc_client_secret', $data);
    }

    // -------------------------------------------------------------------------
    // beforeSave — přechod existujícího řádku do request (fix 6d7ea84,
    // past z fáze 7 adopce: řádek omylem založený v jiném stavu)
    // -------------------------------------------------------------------------

    public function testTransitionToRequestWithEmptyDsIdGenerates(): void
    {
        $doc = $this->createDocument();
        $data = $this->requestData(['id' => 5]);

        $doc->beforeSave($data, ['id' => 5, 'name' => 'Nová firma', 'lifecycle' => 'draft', 'ds_id' => '']);

        $this->assertMatchesRegularExpression(IdGenerator::ID_PATTERN, $data['ds_id']);
        $this->assertNotEmpty($data['oidc_client_secret']);
        $this->assertSame('https://nova.shpd.dev', $data['url_app']);
    }

    public function testTransitionToRequestWithFilledDsIdDoesNotGenerate(): void
    {
        // Adoptovaný řádek (ds_id vždy vyplněné) přepnutý do request nesmí
        // dostat nové ds_id ani secret — přegenerování by odpojilo živý DS.
        $doc = $this->createDocument();
        $data = ['id' => 5, 'lifecycle' => 'request', 'name' => 'Adoptovaný'];

        $doc->beforeSave($data, [
            'id' => 5,
            'name' => 'Adoptovaný',
            'lifecycle' => 'active',
            'ds_id' => 'aaaa-bbbb-cccc-dddd',
            'oidc_client_secret' => 'stored-encrypted-secret',
        ]);

        $this->assertArrayNotHasKey('ds_id', $data);
        $this->assertArrayNotHasKey('oidc_client_secret', $data);
        $this->assertArrayNotHasKey('url_app', $data);
    }

    public function testEmptySecretSubmitIsRemoved(): void
    {
        $doc = $this->createDocument();
        $data = ['id' => 5, 'oidc_client_secret' => ''];

        $doc->beforeSave($data, ['id' => 5]);

        $this->assertArrayNotHasKey('oidc_client_secret', $data);
    }

    // -------------------------------------------------------------------------
    // beforeSave — mail_token (D4, stejný kontrakt jako oidc_client_secret)
    // -------------------------------------------------------------------------

    public function testMailTokenIsEncryptedOnSave(): void
    {
        $doc = $this->createDocument();
        $data = ['id' => 5, 'mail_token' => 'shpd_ak_' . str_repeat('a', 32)];

        $doc->beforeSave($data, ['id' => 5]);

        $this->assertNotSame('shpd_ak_' . str_repeat('a', 32), $data['mail_token']);
        $this->assertSame(
            'shpd_ak_' . str_repeat('a', 32),
            $this->cipher->decrypt((string) $data['mail_token']),
        );
    }

    public function testUnchangedEncryptedSecretsAreNotEncryptedAgain(): void
    {
        // Přechod stavu přes dokument (`stateTransitionsRunDocumentHooks`) nese
        // celý uložený řádek: šifrovaný token i secret zůstávají, jak jsou.
        $doc = $this->createDocument();
        $token = $this->cipher->encrypt('shpd_ak_' . str_repeat('c', 32));
        $secret = $this->cipher->encrypt('client-secret');
        $stored = ['id' => 5, 'docState' => 40, 'lifecycle' => 'active', 'ds_id' => 'aaaa-bbbb-cccc-dddd',
            'mail_token' => $token, 'oidc_client_secret' => $secret];
        $data = $stored;
        $data['docState'] = 70;

        $doc->beforeSave($data, $stored);

        $this->assertSame($token, $data['mail_token']);
        $this->assertSame($secret, $data['oidc_client_secret']);
        $this->assertSame('shpd_ak_' . str_repeat('c', 32), $this->cipher->decrypt((string) $data['mail_token']));
    }

    public function testEmptyMailTokenSubmitIsRemoved(): void
    {
        $doc = $this->createDocument();

        $data = ['id' => 5, 'mail_token' => ''];
        $doc->beforeSave($data, ['id' => 5]);
        $this->assertArrayNotHasKey('mail_token', $data);

        $data = ['id' => 5, 'mail_token' => null];
        $doc->beforeSave($data, ['id' => 5]);
        $this->assertArrayNotHasKey('mail_token', $data);
    }

    public function testAbsentMailTokenIsNotTouched(): void
    {
        $doc = $this->createDocument();
        $data = ['id' => 5, 'name' => 'Edit'];

        $doc->beforeSave($data, ['id' => 5, 'name' => 'Old']);

        $this->assertArrayNotHasKey('mail_token', $data);
    }

    // -------------------------------------------------------------------------
    // validate
    // -------------------------------------------------------------------------

    public function testValidRequestPasses(): void
    {
        $doc = $this->createDocument();
        $data = $this->requestData();

        $this->assertTrue($doc->validate($data)->isValid());
    }

    public function testRequestRequiresMandatoryFields(): void
    {
        $doc = $this->createDocument();
        $data = $this->requestData([
            'name' => '',
            'web_id' => '',
            'server' => null,
            'install_module' => '',
            'language' => '',
            'country' => '',
            'owner' => null,
        ]);

        $result = $doc->validate($data);
        $this->assertFalse($result->isValid());

        $columns = array_map(fn($e) => $e->column, $result->getErrors());
        $this->assertContains('name', $columns);
        $this->assertContains('web_id', $columns);
        $this->assertContains('server', $columns);
        $this->assertContains('install_module', $columns);
        $this->assertContains('language', $columns);
        $this->assertContains('country', $columns);
        $this->assertContains('owner', $columns);
    }

    public function testRequestRejectsInactiveOwner(): void
    {
        $doc = $this->createDocument(activeUserIds: []);
        $data = $this->requestData();

        $result = $doc->validate($data);
        $this->assertFalse($result->isValid());
        $this->assertSame('owner', $result->getErrors()[0]->column);
    }

    public function testRequestRequiresBaseDomainWhenUrlAppEmpty(): void
    {
        $doc = $this->createDocument(settings: []);
        $data = $this->requestData();

        $result = $doc->validate($data);
        $this->assertFalse($result->isValid());
        $this->assertSame(ValidationError::FIELD_FORM, $result->getErrors()[0]->column);
    }

    public function testRequestWithPrefilledUrlAppDoesNotNeedBaseDomain(): void
    {
        $doc = $this->createDocument(settings: []);
        $data = $this->requestData(['url_app' => 'https://custom.example.com']);

        $this->assertTrue($doc->validate($data)->isValid());
    }

    public function testNonRequestInsertSkipsRequestValidation(): void
    {
        $doc = $this->createDocument(settings: [], activeUserIds: []);
        $data = ['name' => 'Ruční evidence', 'lifecycle' => 'active'];

        $this->assertTrue($doc->validate($data)->isValid());
    }

    public function testUpdateSkipsRequestValidation(): void
    {
        $doc = $this->createDocument(settings: [], activeUserIds: []);
        $data = ['id' => 5, 'lifecycle' => 'request', 'name' => 'Edit'];

        $this->assertTrue($doc->validate($data)->isValid());
    }

    // -------------------------------------------------------------------------
    // validate — web_id formát, blocklist, duplicita (hosting-08 D3)
    // -------------------------------------------------------------------------

    /** @return array<string, array{string}> */
    public static function invalidWebIdProvider(): array
    {
        return [
            'příliš krátké'    => ['ab'],
            'příliš dlouhé'    => [str_repeat('a', 51)],
            'podtržítko'       => ['nova_firma'],
            'pomlčka na kraji' => ['-nova'],
            'pomlčka na konci' => ['nova-'],
            'diakritika'       => ['firmička'],
            'tečka'            => ['nova.firma'],
            'jen číslice'      => ['12345'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidWebIdProvider')]
    public function testInvalidWebIdFormatFails(string $webId): void
    {
        $doc = $this->createDocument();
        $data = $this->requestData(['web_id' => $webId]);

        $result = $doc->validate($data);
        $this->assertFalse($result->isValid());
        $this->assertSame('web_id', $result->getErrors()[0]->column);
    }

    public function testUppercaseWebIdIsNormalizedAndPasses(): void
    {
        $doc = $this->createDocument();
        $data = $this->requestData(['web_id' => '  NoVa-Firma ']);

        $this->assertTrue($doc->validate($data)->isValid());
        $this->assertSame('nova-firma', $data['web_id']);
    }

    public function testReservedWebIdFailsOnInsert(): void
    {
        $doc = $this->createDocument();
        $data = $this->requestData(['web_id' => 'home']);

        $result = $doc->validate($data);
        $this->assertFalse($result->isValid());
        $this->assertSame('RESERVED', $result->getErrors()[0]->code);
    }

    public function testReservedWebIdFailsOnChange(): void
    {
        $doc = $this->createDocument(originalWebIds: [5 => 'stara-firma']);
        $data = ['id' => 5, 'name' => 'Edit', 'web_id' => 'home'];

        $result = $doc->validate($data);
        $this->assertFalse($result->isValid());
        $this->assertSame('RESERVED', $result->getErrors()[0]->code);
    }

    public function testUnchangedWebIdPassesEvenWhenReserved(): void
    {
        // Historický řádek s dnes už rezervovanou/nevyhovující hodnotou —
        // editace beze změny web_id musí projít (PRD 5c).
        $doc = $this->createDocument(originalWebIds: [5 => 'home']);
        $data = ['id' => 5, 'name' => 'Edit', 'web_id' => 'home'];

        $this->assertTrue($doc->validate($data)->isValid());
    }

    public function testDuplicateWebIdFailsOnInsert(): void
    {
        $doc = $this->createDocument(takenWebIds: ['nova']);
        $data = $this->requestData(['web_id' => 'nova']);

        $result = $doc->validate($data);
        $this->assertFalse($result->isValid());
        $this->assertSame('DUPLICATE', $result->getErrors()[0]->code);
    }

    public function testDuplicateWebIdFailsOnChange(): void
    {
        $doc = $this->createDocument(takenWebIds: ['obsazene'], originalWebIds: [5 => 'stara-firma']);
        $data = ['id' => 5, 'name' => 'Edit', 'web_id' => 'obsazene'];

        $result = $doc->validate($data);
        $this->assertFalse($result->isValid());
        $this->assertSame('DUPLICATE', $result->getErrors()[0]->code);
    }

    // -------------------------------------------------------------------------
    // beforeSave — normalizace web_id před odvozením url_app
    // -------------------------------------------------------------------------

    public function testBeforeSaveNormalizesWebIdBeforeDerivingUrlApp(): void
    {
        $doc = $this->createDocument();
        $data = $this->requestData(['web_id' => ' NoVa ']);

        $doc->beforeSave($data);

        $this->assertSame('nova', $data['web_id']);
        $this->assertSame('https://nova.shpd.dev', $data['url_app']);
    }

    // -------------------------------------------------------------------------
    // checkWebIdRules — sdílená pravidla pro portálový check-web-id
    // -------------------------------------------------------------------------

    public function testCheckWebIdRules(): void
    {
        $this->assertNull(HostingDataSourceDocument::checkWebIdRules('nova-firma'));
        $this->assertSame('format', HostingDataSourceDocument::checkWebIdRules('ab'));
        $this->assertSame('format', HostingDataSourceDocument::checkWebIdRules('nova_firma'));
        $this->assertSame('format', HostingDataSourceDocument::checkWebIdRules('12345'));
        $this->assertSame('reserved', HostingDataSourceDocument::checkWebIdRules('www'));
        $this->assertSame('reserved', HostingDataSourceDocument::checkWebIdRules('hq'));
        // Předpony převodu dokument pustí — hlídá je jen samoobsluha portálu.
        $this->assertNull(HostingDataSourceDocument::checkWebIdRules('old-firma'));
        $this->assertNull(HostingDataSourceDocument::checkWebIdRules('new-firma'));
    }

    public function testSelfServiceWebIdRulesReserveTheConversionPrefixes(): void
    {
        $this->assertNull(HostingDataSourceDocument::checkSelfServiceWebIdRules('nova-firma'));
        $this->assertSame('reserved', HostingDataSourceDocument::checkSelfServiceWebIdRules('new-firma'));
        $this->assertSame('reserved', HostingDataSourceDocument::checkSelfServiceWebIdRules('old-firma'));
        $this->assertSame('reserved', HostingDataSourceDocument::checkSelfServiceWebIdRules('www'));
        $this->assertSame('format', HostingDataSourceDocument::checkSelfServiceWebIdRules('ab'));
    }

    /** Správce hostingu zakládá převodní zdroj dat s adresou `new-<web id>` (#191 D9, D18). */
    public function testAdminMaySaveAWebIdWithAConversionPrefix(): void
    {
        $doc = $this->createDocument();
        $data = $this->requestData(['web_id' => 'new-example']);

        $this->assertTrue($doc->validate($data)->isValid());
        $this->assertSame('new-example', $data['web_id']);

        $change = $this->createDocument(originalWebIds: [5 => 'example']);
        $edit = ['id' => 5, 'name' => 'Edit', 'web_id' => 'old-example'];
        $this->assertTrue($change->validate($edit)->isValid());
    }

    // -------------------------------------------------------------------------
    // registr adresních klíčů (#191 D29)
    // -------------------------------------------------------------------------

    public function testWebIdReservedInRegistryFailsAsReserved(): void
    {
        $doc = $this->createDocument();
        $this->registryDb->addKey('reserved', 0, 'reserved', 'doplnek');
        $data = $this->requestData(['web_id' => 'doplnek']);

        $result = $doc->validate($data);
        $this->assertFalse($result->isValid());
        $this->assertSame('RESERVED', $result->getErrors()[0]->code);
    }

    public function testWebIdHeldByAnotherOwnerFailsAsDuplicate(): void
    {
        $doc = $this->createDocument();
        $this->registryDb->addKey('legacyDataSources', 3, 'alias', 'stary-alias');
        $data = $this->requestData(['web_id' => 'stary-alias']);

        $result = $doc->validate($data);
        $this->assertSame('DUPLICATE', $result->getErrors()[0]->code);
    }

    public function testOwnKeysAreNotACollisionOnEdit(): void
    {
        $doc = $this->createDocument(originalWebIds: [5 => 'stara-firma']);
        $this->registryDb->addKey('dataSources', 5, 'webId', 'nova');
        $data = ['id' => 5, 'name' => 'Edit', 'web_id' => 'nova'];

        $this->assertTrue($doc->validate($data)->isValid());
    }

    public function testRestoreFromTrashWithTakenKeyFailsOnForm(): void
    {
        $doc = $this->createDocument(takenWebIds: ['firma'], originalWebIds: [5 => 'firma'], originalStates: [5 => 90]);
        $data = ['id' => 5, 'ds_id' => 'orig-5-xxxx-xxxx', 'web_id' => 'firma', 'docState' => 40];

        $result = $doc->validate($data);
        $this->assertFalse($result->isValid());
        $this->assertSame(ValidationError::FIELD_FORM, $result->getErrors()[0]->column);
        $this->assertSame('key_taken', $result->getErrors()[0]->code);
        $this->assertStringContainsString('firma', $result->getErrors()[0]->message);
    }

    public function testRestoreFromTrashWithFreeKeysPasses(): void
    {
        $doc = $this->createDocument(originalWebIds: [5 => 'firma'], originalStates: [5 => 90]);
        $data = ['id' => 5, 'ds_id' => 'orig-5-xxxx-xxxx', 'web_id' => 'firma', 'docState' => 40];

        $this->assertTrue($doc->validate($data)->isValid());
    }

    public function testTrashToTrashDoesNotCheckKeys(): void
    {
        $doc = $this->createDocument(takenWebIds: ['firma'], originalWebIds: [5 => 'firma'], originalStates: [5 => 90]);
        $data = ['id' => 5, 'name' => 'Edit v koši', 'web_id' => 'firma', 'docState' => 90];

        $this->assertTrue($doc->validate($data)->isValid());
    }

    public function testAfterPersistRegistersKeysOfTheSavedRow(): void
    {
        $doc = $this->createDocument(originalWebIds: [5 => 'firma']);

        $doc->afterPersist(['id' => 5, 'name' => 'jen část sloupců']);

        $this->assertSame([
            ['key' => 'firma', 'kind' => 'webId', 'owner' => 'dataSources', 'owner_id' => 5],
            ['key' => 'orig-5-xxxx-xxxx', 'kind' => 'dsId', 'owner' => 'dataSources', 'owner_id' => 5],
        ], $this->registryDb->keyRows());

        // Opakované uložení beze změny nic nepřidá; změna web_id starý klíč pustí.
        $doc->afterPersist(['id' => 5]);
        $this->assertCount(2, $this->registryDb->keys);
    }

    public function testAfterPersistReleasesKeysOfATrashedRow(): void
    {
        $doc = $this->createDocument(originalWebIds: [5 => 'firma'], originalStates: [5 => 90]);
        $this->registryDb->addKey('dataSources', 5, 'webId', 'firma');
        $this->registryDb->addKey('dataSources', 5, 'dsId', 'orig-5-xxxx-xxxx');
        $this->registryDb->addKey('dataSources', 6, 'dsId', 'jiny-6-xxxx-xxxx');

        $doc->afterPersist(['id' => 5, 'docState' => 90]);

        $this->assertSame(['jiny-6-xxxx-xxxx'], array_column($this->registryDb->keyRows(), 'key'));
    }

    public function testAfterDeleteReleasesKeys(): void
    {
        $doc = $this->createDocument();
        $this->registryDb->addKey('dataSources', 5, 'webId', 'firma');

        $doc->afterDelete(['id' => 5]);

        $this->assertSame([], $this->registryDb->keyRows());
    }

    public function testGeneratedDsIdAvoidsKeysInTheRegistry(): void
    {
        $doc = $this->createDocument();
        // První dotaz do registru hlásí kandidáta jako obsazený (alias cizí
        // evidence), druhý ho pustí — generátor vezme až druhé id.
        $registryDb = (new \ReflectionClass(FirstCandidateTakenAddressKeyDb::class))->newInstanceWithoutConstructor();
        $doc->setAddressKeyRegistry(new AddressKeyRegistry($registryDb));

        $data = $this->requestData();
        $doc->beforeSave($data);

        $this->assertCount(2, $registryDb->asked);
        $this->assertSame($registryDb->asked[1], $data['ds_id']);
        $this->assertNotSame($registryDb->asked[0], $data['ds_id']);
        $this->assertMatchesRegularExpression(IdGenerator::ID_PATTERN, $data['ds_id']);
    }

    // -------------------------------------------------------------------------
    // validate — sekce conversion (#191 D36)
    // -------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function conversion(string $remote = 'old-1'): array
    {
        return [
            'source' => 'testSystem-123456',
            'transport' => 'sshGateway',
            'settings' => ['remote' => $remote],
            'modules' => ['imports.testSystem'],
        ];
    }

    private static function conversionJson(string $remote = 'old-1'): string
    {
        return ConversionRequest::fromArray(self::conversion($remote))->toJson();
    }

    public function testNewRequestCarriesTheCanonicalConversionSection(): void
    {
        $doc = $this->createDocument();
        $section = self::conversion();
        // Jiné pořadí klíčů — ukládá se kanonický tvar.
        $data = $this->requestData(['conversion' => array_reverse($section, true)]);

        $this->assertTrue($doc->validate($data)->isValid());
        $this->assertSame(self::conversionJson(), $data['conversion']);

        $doc->beforeSave($data);
        $this->assertSame(self::conversionJson(), $data['conversion']);
    }

    public function testInvalidConversionSectionFailsOnFormWithThePath(): void
    {
        $doc = $this->createDocument();
        $section = self::conversion();
        $section['settings'] = ['remote' => "old\n1"];
        $data = $this->requestData(['conversion' => $section]);

        $errors = $doc->validate($data)->getErrors();

        $this->assertCount(1, $errors);
        $this->assertSame(ValidationError::FIELD_FORM, $errors[0]->column);
        $this->assertSame('conversion_invalid', $errors[0]->code);
        $this->assertStringContainsString('conversion.settings.remote', $errors[0]->message);
    }

    public function testConversionSectionNeedsANewRequest(): void
    {
        $doc = $this->createDocument();
        $data = $this->requestData(['lifecycle' => 'active', 'ds_id' => 'aaaa-bbbb-cccc-dddd', 'conversion' => self::conversion()]);

        $errors = $doc->validate($data)->getErrors();

        $this->assertSame(['conversion_requires_request'], array_map(static fn ($e) => $e->code, $errors));
    }

    public function testEmptyConversionOnANewRowIsStoredAsNull(): void
    {
        $doc = $this->createDocument();
        $data = $this->requestData(['conversion' => '']);

        $this->assertTrue($doc->validate($data)->isValid());
        $this->assertNull($data['conversion']);
    }

    public function testStoredConversionSectionCannotChange(): void
    {
        $doc = $this->createDocument(originalConversions: [5 => self::conversionJson()]);

        $changed = ['id' => 5, 'conversion' => self::conversion('old-2')];
        $this->assertSame(
            ['conversion_immutable'],
            array_map(static fn ($e) => $e->code, $doc->validate($changed)->getErrors()),
        );

        $removed = ['id' => 5, 'conversion' => null];
        $this->assertSame(
            ['conversion_immutable'],
            array_map(static fn ($e) => $e->code, $doc->validate($removed)->getErrors()),
        );
    }

    public function testExistingRowWithoutConversionCannotGetOne(): void
    {
        $doc = $this->createDocument(originalConversions: [5 => null]);
        $data = ['id' => 5, 'lifecycle' => 'request', 'conversion' => self::conversion()];

        $this->assertSame(
            ['conversion_immutable'],
            array_map(static fn ($e) => $e->code, $doc->validate($data)->getErrors()),
        );
    }

    public function testUnchangedStoredConversionPasses(): void
    {
        // Přechod stavu přes dokument nese celý uložený řádek — sekci jako
        // uložený JSON text; retry po chybě přepíná lifecycle zpět na request.
        $doc = $this->createDocument(originalConversions: [5 => self::conversionJson(), 6 => null]);

        $withSection = ['id' => 5, 'lifecycle' => 'request', 'conversion' => self::conversionJson()];
        $this->assertTrue($doc->validate($withSection)->isValid());
        $this->assertSame(self::conversionJson(), $withSection['conversion']);

        $asArray = ['id' => 5, 'conversion' => self::conversion()];
        $this->assertTrue($doc->validate($asArray)->isValid());

        $without = ['id' => 6, 'conversion' => null];
        $this->assertTrue($doc->validate($without)->isValid());
        $this->assertNull($without['conversion']);
    }

    public function testUpdateWithoutTheConversionKeyIsNotChecked(): void
    {
        $doc = $this->createDocument(originalConversions: [5 => self::conversionJson()]);
        $data = ['id' => 5, 'name' => 'Edit'];

        $this->assertTrue($doc->validate($data)->isValid());
        $this->assertArrayNotHasKey('conversion', $data);
    }
}
