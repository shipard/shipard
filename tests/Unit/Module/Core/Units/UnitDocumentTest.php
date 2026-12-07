<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Core\Units;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Core\Units\UnitDocument;

class UnitDocumentTest extends TestCase
{
    use UnitDbTrait;

    private const UNIT = ['name' => 'Běžný metr', 'shortcut' => 'bm', 'quantity' => 'length'];

    private function doc(): UnitDocument
    {
        return new UnitDocument();
    }

    /**
     * Dokument nad jednotkami v paměti — kód jednotky (#185 D138).
     *
     * @param list<array<string, mixed>> $units
     */
    private function docWith(array $units = []): UnitDocument
    {
        $doc = new UnitDocument();
        $doc->setDb($this->unitsDb($units));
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

    public function testNewUnitWithoutCodeIsValidAndGetsOneOnSave(): void
    {
        $doc = $this->docWith([['id' => 1, 'name' => 'Běžný metr', 'shortcut' => 'bm', 'code' => 'bm', 'docState' => 40]]);
        $data = self::UNIT + ['code' => ''];

        $this->assertTrue($doc->validate($data)->isValid());
        $this->assertNull($data['code'], 'prázdný řetězec do sloupce nesmí');

        $doc->beforeSave($data);
        $this->assertSame('bm-2', $data['code']);
    }

    public function testFilledCodeIsKeptOnSave(): void
    {
        $doc = $this->docWith();
        $data = self::UNIT + ['code' => 'BM'];

        $this->assertTrue($doc->validate($data)->isValid());
        $doc->beforeSave($data);
        $this->assertSame('BM', $data['code']);
    }

    public function testStoredUnitWithoutCodeGetsOneOnPartialSave(): void
    {
        $doc = $this->docWith();
        $data = ['id' => 4, 'coefficient' => 2];

        $doc->beforeSave($data, ['id' => 4, 'name' => 'Paleta', 'shortcut' => 'pal.', 'code' => null, 'system_code' => null]);
        $this->assertSame('pal', $data['code']);

        $kept = ['id' => 4, 'coefficient' => 2];
        $doc->beforeSave($kept, ['id' => 4, 'name' => 'Paleta', 'shortcut' => 'pal.', 'code' => 'p']);
        $this->assertArrayNotHasKey('code', $kept, 'vyplněný kód se nepřepisuje');
    }

    public function testCodeShapeAndLengthAreValidated(): void
    {
        $doc = $this->docWith();

        foreach (['má mezeru', '@kod', 'a:b', '-kod', 'm²'] as $code) {
            $data = self::UNIT + ['code' => $code];
            $this->assertSame(['invalid_value'], self::codeErrors($doc->validate($data)), $code);
        }
        $long = self::UNIT + ['code' => str_repeat('a', 26)];
        $this->assertSame(['invalid_value'], self::codeErrors($doc->validate($long)));
        $fits = self::UNIT + ['code' => str_repeat('a', 25)];
        $this->assertSame([], self::codeErrors($doc->validate($fits)));
    }

    public function testCodeMustBeUniqueIncludingTrashAndCase(): void
    {
        $doc = $this->docWith([
            ['id' => 1, 'name' => 'Běžný metr', 'shortcut' => 'bm', 'code' => 'bm', 'docState' => 90],
        ]);

        $data = ['name' => 'Jiná', 'shortcut' => 'x', 'quantity' => 'other', 'code' => 'BM'];
        $result = $doc->validate($data);
        $this->assertSame(['duplicate'], self::codeErrors($result));
        $this->assertStringContainsString('v koši', $result->toArray()[0]['message']);

        $own = ['id' => 1] + self::UNIT + ['code' => 'bm'];
        $this->assertSame([], self::codeErrors($doc->validate($own)));
    }

    public function testCodeOfASystemUnitIsReserved(): void
    {
        $doc = $this->docWith([
            ['id' => 1, 'name' => 'Kilogram', 'shortcut' => 'kg', 'code' => null, 'system_code' => 'kg', 'docState' => 40],
        ]);

        $data = ['name' => 'Kilo', 'shortcut' => 'kilo', 'quantity' => 'weight', 'code' => 'kg'];
        $this->assertSame(['duplicate'], self::codeErrors($doc->validate($data)));
    }

    public function testSystemUnitKeepsItsSystemCode(): void
    {
        $doc = $this->docWith([
            ['id' => 1, 'name' => 'Kus', 'shortcut' => 'ks', 'code' => 'pcs', 'system_code' => 'pcs', 'quantity' => 'count', 'docState' => 40],
        ]);

        $changed = ['id' => 1, 'name' => 'Kus', 'shortcut' => 'ks', 'quantity' => 'count', 'code' => 'ks'];
        $this->assertSame(['invalid_value'], self::codeErrors($doc->validate($changed)));

        $same = ['id' => 1, 'name' => 'Kusy', 'shortcut' => 'ks', 'quantity' => 'count', 'code' => 'pcs'];
        $this->assertSame([], self::codeErrors($doc->validate($same)));

        // Nová systémová jednotka přes Document: kód ze systémového kódu.
        $new = ['name' => 'Hodina', 'shortcut' => 'hod', 'quantity' => 'time', 'system_code' => 'hr'];
        $doc->beforeSave($new);
        $this->assertSame('hr', $new['code']);
    }

    public function testCodeCannotBeCleared(): void
    {
        $doc = $this->docWith([
            ['id' => 1, 'name' => 'Běžný metr', 'shortcut' => 'bm', 'code' => 'bm', 'docState' => 40],
            ['id' => 2, 'name' => 'Paleta', 'shortcut' => 'pal', 'code' => null, 'docState' => 40],
        ]);

        $cleared = ['id' => 1] + self::UNIT + ['code' => ''];
        $this->assertSame(['required'], self::codeErrors($doc->validate($cleared)));

        $never = ['id' => 2, 'name' => 'Paleta', 'shortcut' => 'pal', 'quantity' => 'count', 'code' => ''];
        $this->assertSame([], self::codeErrors($doc->validate($never)));
    }

    public function testWithoutDatabaseTheCodeIsNeitherGeneratedNorChecked(): void
    {
        $data = self::UNIT + ['code' => 'bm'];
        $this->assertTrue($this->doc()->validate($data)->isValid());

        $empty = self::UNIT;
        $this->doc()->beforeSave($empty);
        $this->assertArrayNotHasKey('code', $empty);
    }

    public function testValidateMissingNameFails(): void
    {
        $data = ['shortcut' => 'kg', 'quantity' => 'weight'];
        $result = $this->doc()->validate($data);

        $this->assertFalse($result->isValid());
        $columns = array_column($result->toArray(), 'column');
        $this->assertContains('name', $columns);
    }

    public function testValidateMissingShortcutFails(): void
    {
        $data = ['name' => 'Kilogram', 'quantity' => 'weight'];
        $result = $this->doc()->validate($data);

        $this->assertFalse($result->isValid());
        $columns = array_column($result->toArray(), 'column');
        $this->assertContains('shortcut', $columns);
    }

    public function testValidateMissingQuantityFails(): void
    {
        $data = ['name' => 'Kilogram', 'shortcut' => 'kg'];
        $result = $this->doc()->validate($data);

        $this->assertFalse($result->isValid());
        $columns = array_column($result->toArray(), 'column');
        $this->assertContains('quantity', $columns);
    }

    public function testValidateUnknownQuantityFails(): void
    {
        $data = ['name' => 'X', 'shortcut' => 'x', 'quantity' => 'mass'];
        $result = $this->doc()->validate($data);

        $this->assertFalse($result->isValid());
        $errors = array_filter(
            $result->toArray(),
            static fn(array $e): bool => $e['column'] === 'quantity',
        );
        $this->assertNotEmpty($errors);
        $first = array_values($errors)[0];
        $this->assertSame('invalid', $first['code']);
    }

    public function testValidateNegativeCoefficientFails(): void
    {
        $data = [
            'name' => 'Kilogram',
            'shortcut' => 'kg',
            'quantity' => 'weight',
            'coefficient' => -1,
        ];
        $result = $this->doc()->validate($data);

        $this->assertFalse($result->isValid());
        $columns = array_column($result->toArray(), 'column');
        $this->assertContains('coefficient', $columns);
    }

    public function testValidateZeroCoefficientFails(): void
    {
        $data = [
            'name' => 'X', 'shortcut' => 'x', 'quantity' => 'weight',
            'coefficient' => 0,
        ];
        $result = $this->doc()->validate($data);

        $this->assertFalse($result->isValid());
        $columns = array_column($result->toArray(), 'column');
        $this->assertContains('coefficient', $columns);
    }

    public function testValidateNullCoefficientPasses(): void
    {
        $data = [
            'name' => 'Hodina',
            'shortcut' => 'hod',
            'quantity' => 'time',
            'coefficient' => null,
        ];
        $result = $this->doc()->validate($data);

        $this->assertTrue($result->isValid());
    }

    public function testValidateAllRequiredOk(): void
    {
        $data = [
            'name' => 'Kilogram',
            'shortcut' => 'kg',
            'quantity' => 'weight',
            'coefficient' => 1,
            'is_base' => true,
        ];
        $result = $this->doc()->validate($data);

        $this->assertTrue($result->isValid());
    }
}
