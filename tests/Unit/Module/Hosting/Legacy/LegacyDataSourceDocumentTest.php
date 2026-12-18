<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Hosting\Legacy;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\ValidationError;
use Shipard\Core\Document\ValidationResult;
use Shipard\Core\Security\DsSecretCipher;
use Shipard\Module\Hosting\Core\AddressKeys\AddressKeyRegistry;
use Shipard\Module\Hosting\Legacy\LegacyDataSourceDocument;
use Shipard\Module\Hosting\Legacy\LegacySystems;
use Shipard\Tests\Fixtures\Module\Hosting\InMemoryAddressKeyDb;

/** Dokument starého zdroje dat (#191 D22, D29). Data jsou smyšlená. */
class LegacyDataSourceDocumentTest extends TestCase
{
    private DsSecretCipher $cipher;
    private InMemoryAddressKeyDb $registryDb;

    protected function setUp(): void
    {
        $this->cipher = DsSecretCipher::fromKey(str_repeat('k', 32));
        $this->registryDb = InMemoryAddressKeyDb::create();
        $this->registryDb->addKey('reserved', 0, 'reserved', 'www');
        $this->registryDb->addKey('dataSources', 7, 'dsId', 'abcd-efgh-ijkl-mnop');
        $this->registryDb->addKey('dataSources', 7, 'webId', 'firma');
    }

    /**
     * @param array<int, array<string, mixed>> $originals uložené řádky podle id (system, source_id, web_id, aliases, docState)
     */
    private function document(array $originals = []): LegacyDataSourceDocument
    {
        $db = $this->createMock(\Dibi\Connection::class);
        $db->method('fetchAll')->willReturnCallback(static function (mixed ...$args) use ($originals): array {
            if (!str_contains((string) $args[0], 'SELECT `system`, `source_id`, `web_id`, `aliases`, `docState`')) {
                return [];
            }
            $row = $originals[(int) $args[1]] ?? null;
            return $row === null ? [] : [$row + ['system' => 'oldShipard', 'web_id' => null, 'aliases' => null, 'docState' => 40]];
        });

        $doc = new LegacyDataSourceDocument();
        $doc->setDb($db);
        $doc->setSecretCipher($this->cipher);
        $doc->setSystems(LegacySystems::of(['oldShipard' => ['name' => 'Old', 'mail' => 'legacy']]));
        $doc->setAddressKeyRegistry(new AddressKeyRegistry($this->registryDb));
        return $doc;
    }

    /** @return array<string, mixed> */
    private static function newRow(array $override = []): array
    {
        return $override + [
            'system' => 'oldShipard',
            'source_id' => '12345678901234',
            'name' => 'Example s.r.o.',
            'web_id' => 'example',
            'aliases' => 'example-old',
            'url_app' => 'https://example.example.com',
        ];
    }

    /** @return list<string> "sloupec:kód" */
    private static function codes(ValidationResult $result): array
    {
        return array_map(static fn (ValidationError $e): string => $e->column . ':' . $e->code, $result->getErrors());
    }

    // -------------------------------------------------------------------------
    // validate — nový řádek
    // -------------------------------------------------------------------------

    public function testValidNewRowPassesAndIsNormalized(): void
    {
        $data = self::newRow(['web_id' => ' Example ', 'aliases' => ' Example-Old, example, 12345678901234 ,777, example-old']);

        $this->assertTrue($this->document()->validate($data)->isValid());
        $this->assertSame('example', $data['web_id']);
        $this->assertSame('example-old,777', $data['aliases'], 'bez duplicit a vlastních klíčů');
    }

    public function testNewRowRequiresItsFields(): void
    {
        $data = ['system' => '', 'source_id' => '', 'name' => ' ', 'url_app' => '', 'admin_email' => 'nope'];

        $this->assertSame(
            ['system:REQUIRED', 'source_id:REQUIRED', 'name:REQUIRED', 'url_app:REQUIRED', 'admin_email:INVALID'],
            self::codes($this->document()->validate($data)),
        );
    }

    public function testUnknownSystemBadSourceIdAndHttpUrlFail(): void
    {
        $data = self::newRow(['system' => 'other', 'source_id' => 'bad id!', 'url_app' => 'http://example.example.com']);

        $this->assertSame(['system:INVALID', 'source_id:INVALID', 'url_app:INVALID'], self::codes($this->document()->validate($data)));
    }

    public function testWebIdShapeAndReservedNames(): void
    {
        $doc = $this->document();
        $digits = self::newRow(['web_id' => '12345']);
        $this->assertSame(['web_id:INVALID'], self::codes($doc->validate($digits)));

        $reserved = self::newRow(['web_id' => 'www']);
        $this->assertSame(['web_id:RESERVED'], self::codes($doc->validate($reserved)));

        // Předpony převodu hlídá jen samoobsluha portálu — evidenci spravuje
        // správce hostingu (#191 D9, D18).
        $prefixed = self::newRow(['web_id' => 'old-firma']);
        $this->assertTrue($doc->validate($prefixed)->isValid());

        $empty = self::newRow(['web_id' => '  ']);
        $this->assertTrue($doc->validate($empty)->isValid());
        $this->assertNull($empty['web_id']);
    }

    public function testInvalidAndTooLongAliasesFail(): void
    {
        $doc = $this->document();
        $bad = self::newRow(['aliases' => 'ok,Bad_Alias']);
        $this->assertSame(['aliases:INVALID'], self::codes($doc->validate($bad)));

        $long = self::newRow(['aliases' => implode(',', array_map(static fn (int $i): string => 'alias-' . str_pad((string) $i, 34, '0'), range(1, 7)))]);
        $this->assertSame(['aliases:TOO_LONG'], self::codes($doc->validate($long)));
    }

    // -------------------------------------------------------------------------
    // validate — existující řádek
    // -------------------------------------------------------------------------

    public function testSystemAndSourceIdAreImmutable(): void
    {
        $doc = $this->document([5 => ['source_id' => '111']]);

        $changed = ['id' => 5, 'system' => 'archive', 'source_id' => '222', 'name' => 'Edit'];
        $this->assertSame(['system:IMMUTABLE', 'source_id:IMMUTABLE'], self::codes($doc->validate($changed)));

        $same = ['id' => 5, 'system' => 'oldShipard', 'source_id' => '111', 'name' => 'Edit'];
        $this->assertTrue($doc->validate($same)->isValid());

        $partial = ['id' => 5, 'name' => 'Edit', 'url_app' => 'https://x.example.com'];
        $this->assertTrue($doc->validate($partial)->isValid());
    }

    public function testUnchangedHistoricalWebIdPassesButChangeIsChecked(): void
    {
        $doc = $this->document([5 => ['source_id' => '111', 'web_id' => '12345']]);

        $same = ['id' => 5, 'web_id' => '12345'];
        $this->assertTrue($doc->validate($same)->isValid());

        $changed = ['id' => 5, 'web_id' => 'ab'];
        $this->assertSame(['web_id:INVALID'], self::codes($doc->validate($changed)));
    }

    // -------------------------------------------------------------------------
    // validate — kolize přes registr
    // -------------------------------------------------------------------------

    public function testCollisionsAreReportedOnTheColumnOfTheKeyKind(): void
    {
        $doc = $this->document();
        $this->registryDb->addKey('legacyDataSources', 3, 'sourceId', '12345678901234');

        $data = self::newRow(['web_id' => 'firma', 'aliases' => 'www,abcd-efgh-ijkl-mnop']);
        $result = $doc->validate($data);

        $this->assertSame(['source_id:DUPLICATE', 'web_id:DUPLICATE', 'aliases:RESERVED'], self::codes($result));
        $this->assertStringContainsString('„firma“', $result->getErrors()[1]->message);
    }

    public function testOwnKeysAreNotACollisionOnEdit(): void
    {
        $this->registryDb->addKey('legacyDataSources', 5, 'sourceId', '111');
        $this->registryDb->addKey('legacyDataSources', 5, 'webId', 'moje');
        $doc = $this->document([5 => ['source_id' => '111', 'web_id' => 'moje']]);

        $data = ['id' => 5, 'web_id' => 'moje', 'aliases' => 'moje-old'];
        $this->assertTrue($doc->validate($data)->isValid());
    }

    public function testRestoreFromTrashWithTakenKeyFailsOnFormAndTrashIsNotChecked(): void
    {
        $doc = $this->document([5 => ['source_id' => '111', 'web_id' => 'firma', 'docState' => 90]]);

        $restore = ['id' => 5, 'docState' => 40];
        $result = $doc->validate($restore);
        $this->assertSame([ValidationError::FIELD_FORM . ':key_taken'], self::codes($result));
        $this->assertStringContainsString('firma', $result->getErrors()[0]->message);

        $stayInTrash = ['id' => 5, 'name' => 'Edit v koši', 'docState' => 90];
        $this->assertTrue($doc->validate($stayInTrash)->isValid());

        $toTrash = ['id' => 5, 'web_id' => 'firma', 'docState' => 90];
        $this->assertTrue($doc->validate($toTrash)->isValid());
    }

    public function testRestoreFromTrashWithFreeKeysPasses(): void
    {
        $doc = $this->document([5 => ['source_id' => '111', 'web_id' => 'volne', 'docState' => 90]]);

        $restore = ['id' => 5, 'docState' => 40];
        $this->assertTrue($doc->validate($restore)->isValid());
    }

    // -------------------------------------------------------------------------
    // beforeSave
    // -------------------------------------------------------------------------

    public function testBeforeSaveEncryptsNewKeyAndClearsDeployment(): void
    {
        $doc = $this->document();
        $data = ['id' => 5, 'mail_token' => 'shpd_mr_' . str_repeat('a', 64), 'mail_key_deployed_at' => '2026-12-01 10:00:00'];

        $doc->beforeSave($data, ['id' => 5, 'docState' => 40]);

        $this->assertSame('shpd_mr_' . str_repeat('a', 64), $this->cipher->decrypt($data['mail_token']));
        $this->assertNull($data['mail_key_deployed_at']);
        $this->assertArrayHasKey('modified', $data);
        $this->assertArrayNotHasKey('created', $data);
    }

    public function testBeforeSaveKeepsUnchangedEncryptedKeyAndDeployment(): void
    {
        $doc = $this->document();
        $stored = $this->cipher->encrypt('shpd_mr_' . str_repeat('b', 64));
        // Přechod stavu z formuláře nese celý uložený řádek včetně šifrovaného klíče.
        $data = ['id' => 5, 'docState' => 90, 'mail_token' => $stored, 'mail_key_deployed_at' => '2026-12-01 10:00:00'];

        $doc->beforeSave($data, ['id' => 5, 'docState' => 40, 'mail_token' => $stored, 'mail_key_deployed_at' => '2026-12-01 10:00:00']);

        $this->assertSame($stored, $data['mail_token']);
        $this->assertSame('2026-12-01 10:00:00', $data['mail_key_deployed_at']);
    }

    public function testBeforeSaveDropsEmptyKeyKeepsAbsentAndStampsNewRow(): void
    {
        $doc = $this->document();

        $empty = ['id' => 5, 'mail_token' => '', 'mail_key_deployed_at' => '2026-12-01 10:00:00'];
        $doc->beforeSave($empty, ['id' => 5]);
        $this->assertArrayNotHasKey('mail_token', $empty);
        $this->assertSame('2026-12-01 10:00:00', $empty['mail_key_deployed_at']);

        $new = self::newRow(['web_id' => 'Example', 'aliases' => 'B, a ,b']);
        $doc->beforeSave($new);
        $this->assertArrayNotHasKey('mail_token', $new);
        $this->assertArrayHasKey('created', $new);
        $this->assertSame('example', $new['web_id']);
        $this->assertSame('b,a', $new['aliases']);
    }

    public function testBeforeSaveTracksTheStateTransition(): void
    {
        $doc = $this->document();
        $data = ['id' => 5, 'docState' => 40];

        $doc->beforeSave($data, ['id' => 5, 'docState' => 10]);

        $this->assertSame(['old' => 10, 'new' => 40], (new \ReflectionProperty($doc, 'stateTransition'))->getValue($doc));
    }

    // -------------------------------------------------------------------------
    // afterPersist / afterDelete
    // -------------------------------------------------------------------------

    public function testAfterPersistRegistersKeysOfTheStoredRow(): void
    {
        $doc = $this->document([5 => ['source_id' => '111', 'web_id' => 'moje', 'aliases' => 'moje-old']]);
        $this->registryDb->addKey('legacyDataSources', 5, 'alias', 'stary-alias');

        $doc->afterPersist(['id' => 5, 'name' => 'jen část sloupců']);

        $own = array_values(array_filter($this->registryDb->keyRows(), static fn (array $r): bool => $r['owner'] === 'legacyDataSources'));
        $this->assertSame([
            ['key' => '111', 'kind' => 'sourceId', 'owner' => 'legacyDataSources', 'owner_id' => 5],
            ['key' => 'moje', 'kind' => 'webId', 'owner' => 'legacyDataSources', 'owner_id' => 5],
            ['key' => 'moje-old', 'kind' => 'alias', 'owner' => 'legacyDataSources', 'owner_id' => 5],
        ], $own);
    }

    public function testAfterPersistReleasesKeysOfATrashedRowAndAfterDeleteToo(): void
    {
        $doc = $this->document([5 => ['source_id' => '111', 'docState' => 90]]);
        $this->registryDb->addKey('legacyDataSources', 5, 'sourceId', '111');
        $this->registryDb->addKey('legacyDataSources', 6, 'sourceId', '222');

        $doc->afterPersist(['id' => 5, 'docState' => 90]);
        $this->assertSame(['222'], array_column(array_filter($this->registryDb->keyRows(), static fn (array $r): bool => $r['owner'] === 'legacyDataSources'), 'key'));

        $doc->afterDelete(['id' => 6]);
        $this->assertSame([], array_filter($this->registryDb->keyRows(), static fn (array $r): bool => $r['owner'] === 'legacyDataSources'));
    }
}
