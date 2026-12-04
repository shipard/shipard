<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Economy\Items\ItemKindDocument;

class ItemKindDocumentTest extends TestCase
{
    use ItemKindDbTrait;

    /**
     * Dokument nad druhy v paměti — kód druhu (#185 D105).
     *
     * @param list<array<string, mixed>> $kinds
     */
    private function docWith(array $kinds = []): ItemKindDocument
    {
        $doc = new ItemKindDocument();
        $doc->setDb($this->kindsDb($kinds));
        return $doc;
    }

    /** @return list<string> kódy chyb sloupce `code` */
    private static function codeErrors(\Shipard\Core\Document\ValidationResult $result): array
    {
        return array_values(array_map(
            static fn(array $e): string => (string) $e['code'],
            array_filter($result->toArray(), static fn(array $e): bool => $e['column'] === 'code'),
        ));
    }

    public function testNewKindWithoutCodeIsValidAndGetsOneOnSave(): void
    {
        $doc = $this->docWith([['id' => 1, 'name' => 'Materiál', 'code' => 'material', 'docState' => 40]]);
        $data = ['name' => 'Materiál', 'item_type' => 1, 'code' => ''];

        $this->assertTrue($doc->validate($data)->isValid());
        $this->assertNull($data['code'], 'prázdný řetězec do sloupce nesmí');

        $doc->beforeSave($data);
        $this->assertSame('material-2', $data['code']);
    }

    public function testFilledCodeIsKeptOnSave(): void
    {
        $doc = $this->docWith();
        $data = ['name' => 'Materiál', 'item_type' => 1, 'code' => 'MAT'];

        $this->assertTrue($doc->validate($data)->isValid());
        $doc->beforeSave($data);
        $this->assertSame('MAT', $data['code']);
    }

    public function testStoredKindWithoutCodeGetsOneOnPartialSave(): void
    {
        $doc = $this->docWith();
        $data = ['id' => 4, 'valid_to' => '2026-12-31'];

        $doc->beforeSave($data, ['id' => 4, 'name' => 'Konzultace IT', 'code' => null, 'system_code' => null]);
        $this->assertSame('konzultace-it', $data['code']);

        $kept = ['id' => 4, 'valid_to' => '2026-12-31'];
        $doc->beforeSave($kept, ['id' => 4, 'name' => 'Konzultace IT', 'code' => 'kit']);
        $this->assertArrayNotHasKey('code', $kept, 'vyplněný kód se nepřepisuje');
    }

    public function testCodeShapeAndLengthAreValidated(): void
    {
        $doc = $this->docWith();

        foreach (['má mezeru', '@kod', 'a:b', '-kod'] as $code) {
            $data = ['name' => 'Materiál', 'item_type' => 1, 'code' => $code];
            $this->assertSame(['invalid_value'], self::codeErrors($doc->validate($data)), $code);
        }
        $long = ['name' => 'Materiál', 'item_type' => 1, 'code' => str_repeat('a', 26)];
        $this->assertSame(['invalid_value'], self::codeErrors($doc->validate($long)));
        $fits = ['name' => 'Materiál', 'item_type' => 1, 'code' => str_repeat('a', 25)];
        $this->assertSame([], self::codeErrors($doc->validate($fits)));
    }

    public function testCodeMustBeUniqueIncludingTrashAndCase(): void
    {
        $doc = $this->docWith([
            ['id' => 1, 'name' => 'Materiál', 'code' => 'material', 'docState' => 90],
        ]);

        $data = ['name' => 'Jiný', 'item_type' => 1, 'code' => 'MATERIAL'];
        $result = $doc->validate($data);
        $this->assertSame(['duplicate'], self::codeErrors($result));
        $this->assertStringContainsString('v koši', $result->toArray()[0]['message']);

        $own = ['id' => 1, 'name' => 'Materiál', 'item_type' => 1, 'code' => 'material'];
        $this->assertSame([], self::codeErrors($doc->validate($own)));
    }

    public function testCodeOfASystemKindIsReserved(): void
    {
        $doc = $this->docWith([
            ['id' => 1, 'name' => 'Služba', 'code' => null, 'system_code' => 'service', 'docState' => 40],
        ]);

        $data = ['name' => 'Service', 'item_type' => 0, 'code' => 'service'];
        $this->assertSame(['duplicate'], self::codeErrors($doc->validate($data)));
    }

    public function testSystemKindKeepsItsSystemCode(): void
    {
        $doc = $this->docWith([
            ['id' => 1, 'name' => 'Služba', 'code' => 'service', 'system_code' => 'service', 'item_type' => 0, 'docState' => 40],
        ]);

        $changed = ['id' => 1, 'name' => 'Služba', 'item_type' => 0, 'code' => 'sluzba'];
        $this->assertSame(['invalid_value'], self::codeErrors($doc->validate($changed)));

        $same = ['id' => 1, 'name' => 'Služby', 'item_type' => 0, 'code' => 'service'];
        $this->assertSame([], self::codeErrors($doc->validate($same)));

        // Nový systémový druh (provisioner přes Document): kód ze systémového kódu.
        $new = ['name' => 'Zásoba', 'item_type' => 1, 'system_code' => 'stock'];
        $doc->beforeSave($new);
        $this->assertSame('stock', $new['code']);
    }

    public function testCodeCannotBeCleared(): void
    {
        $doc = $this->docWith([
            ['id' => 1, 'name' => 'Materiál', 'code' => 'material', 'item_type' => 1, 'docState' => 40],
            ['id' => 2, 'name' => 'Energie', 'code' => null, 'item_type' => 1, 'docState' => 40],
        ]);

        $cleared = ['id' => 1, 'name' => 'Materiál', 'item_type' => 1, 'code' => ''];
        $this->assertSame(['required'], self::codeErrors($doc->validate($cleared)));

        $never = ['id' => 2, 'name' => 'Energie', 'item_type' => 1, 'code' => ''];
        $this->assertSame([], self::codeErrors($doc->validate($never)));
    }

    private function doc(): ItemKindDocument
    {
        return new ItemKindDocument();
    }

    public function testValidateMissingNameFails(): void
    {
        $data = ['item_type' => 0];
        $result = $this->doc()->validate($data);

        $this->assertFalse($result->isValid());
        $columns = array_column($result->toArray(), 'column');
        $this->assertContains('name', $columns);
    }

    public function testValidateMissingItemTypeFails(): void
    {
        $data = ['name' => 'Konzultace'];
        $result = $this->doc()->validate($data);

        $this->assertFalse($result->isValid());
        $columns = array_column($result->toArray(), 'column');
        $this->assertContains('item_type', $columns);
    }

    public function testValidateUnknownItemTypeFails(): void
    {
        $data = ['name' => 'Konzultace', 'item_type' => 99];
        $result = $this->doc()->validate($data);

        $this->assertFalse($result->isValid());
        $errors = array_filter(
            $result->toArray(),
            static fn(array $e): bool => $e['column'] === 'item_type',
        );
        $this->assertNotEmpty($errors);
        $this->assertSame('invalid', array_values($errors)[0]['code']);
    }

    public function testValidateNewKindWithoutDbPasses(): void
    {
        $data = ['name' => 'Služba IT', 'item_type' => 0];
        $result = $this->doc()->validate($data);

        $this->assertTrue($result->isValid());
    }

    public function testValidateChangeOfItemTypeOnUsedKindIsRejected(): void
    {
        $existing = new \Dibi\Row(['item_type' => 0]);
        $usage = new \Dibi\Row(['n' => 5]);

        $db = $this->createMock(\Dibi\Connection::class);
        $db->method('fetch')->willReturnOnConsecutiveCalls($existing, $usage);

        $doc = $this->doc();
        $doc->setDb($db);

        $data = ['id' => 7, 'name' => 'Služba IT', 'item_type' => 1];
        $result = $doc->validate($data);

        $this->assertFalse($result->isValid());
        $errors = array_filter(
            $result->toArray(),
            static fn(array $e): bool => $e['column'] === 'item_type',
        );
        $this->assertNotEmpty($errors);
        $this->assertSame('in_use', array_values($errors)[0]['code']);
    }

    public function testValidateChangeOfItemTypeOnUnusedKindPasses(): void
    {
        $existing = new \Dibi\Row(['item_type' => 0]);
        $usage = new \Dibi\Row(['n' => 0]);

        $db = $this->createMock(\Dibi\Connection::class);
        $db->method('fetch')->willReturnOnConsecutiveCalls($existing, $usage);

        $doc = $this->doc();
        $doc->setDb($db);

        $data = ['id' => 7, 'name' => 'Služba IT', 'item_type' => 1];
        $result = $doc->validate($data);

        $this->assertTrue($result->isValid());
    }
}
