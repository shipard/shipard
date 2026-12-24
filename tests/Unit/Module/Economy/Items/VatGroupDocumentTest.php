<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Economy\Items\VatGroupDocument;
use Shipard\Tests\Fixtures\Core\Database\RecordCodeDb;

/**
 * Daňová skupina (#223 U1, U7): kód z názvu, pevný kód základní skupiny,
 * systémový kód jen od provisioneru a koš jen pro nepoužitou vlastní
 * skupinu.
 */
class VatGroupDocumentTest extends TestCase
{
    use RecordCodeDb;

    private const BASE = ['id' => 1, 'name' => 'Základní', 'code' => 'standard', 'system_code' => 'standard', 'docState' => 40];
    private const BOOKS = ['id' => 5, 'name' => 'Knihy', 'code' => 'knihy', 'system_code' => null, 'docState' => 40];

    /**
     * Dokument nad skupinami v paměti.
     *
     * @param list<array<string, mixed>> $groups
     * @param array<int, int> $usage id skupiny → počet položek mimo koš
     */
    private function docWith(array $groups = [], array $usage = []): VatGroupDocument
    {
        $store = new \ArrayObject(['rows' => $groups]);
        $doc = new class ($usage) extends VatGroupDocument {
            /** @param array<int, int> $usage */
            public function __construct(private readonly array $usage) {}

            protected function liveUsage(int $id): int
            {
                return $this->usage[$id] ?? 0;
            }
        };
        $doc->setDb($this->recordCodeDb($store, 'name'));
        return $doc;
    }

    /** @return list<string> kódy chyb sloupce */
    private static function errors(ValidationResult $result, string $column): array
    {
        return array_values(array_map(
            static fn(array $e): string => (string) $e['code'],
            array_filter($result->toArray(), static fn(array $e): bool => $e['column'] === $column),
        ));
    }

    public function testNewGroupGetsCodeFromName(): void
    {
        $doc = $this->docWith([self::BASE]);
        $data = ['name' => 'Knihy a časopisy', 'code' => ''];

        $this->assertTrue($doc->validate($data)->isValid());
        $this->assertNull($data['code'], 'prázdný řetězec do sloupce nesmí');

        $doc->beforeSave($data);
        $this->assertSame('knihy-a-casopisy', $data['code']);
    }

    public function testGeneratedCodeAvoidsTakenCodesAndSystemCodes(): void
    {
        $doc = $this->docWith([self::BASE, self::BOOKS]);

        $books = ['name' => 'Knihy'];
        $doc->beforeSave($books);
        $this->assertSame('knihy-2', $books['code']);

        $standard = ['name' => 'Standard'];
        $doc->beforeSave($standard);
        $this->assertSame('standard-2', $standard['code'], 'kód základní skupiny je obsazený');
    }

    public function testNameIsRequired(): void
    {
        $data = ['name' => '  '];
        $this->assertSame(['required'], self::errors($this->docWith()->validate($data), 'name'));
    }

    public function testDuplicateCodeIsRefused(): void
    {
        $doc = $this->docWith([self::BASE, self::BOOKS]);

        $data = ['name' => 'Časopisy', 'code' => 'KNIHY'];
        $this->assertSame(['duplicate'], self::errors($doc->validate($data), 'code'), 'kolace nerozlišuje velikost písmen');

        $data = ['name' => 'Moje základní', 'code' => 'standard'];
        $this->assertSame(['duplicate'], self::errors($doc->validate($data), 'code'));
    }

    public function testCodeShapeIsValidated(): void
    {
        $data = ['name' => 'Knihy', 'code' => 'kni hy'];
        $this->assertSame(['invalid_value'], self::errors($this->docWith()->validate($data), 'code'));

        $data = ['name' => 'Knihy', 'code' => str_repeat('a', 26)];
        $this->assertSame(['invalid_value'], self::errors($this->docWith()->validate($data), 'code'));
    }

    public function testBaseGroupKeepsItsCode(): void
    {
        $doc = $this->docWith([self::BASE]);

        $data = ['id' => 1, 'name' => 'Základní sazba', 'code' => 'standard'];
        $this->assertTrue($doc->validate($data)->isValid(), 'název základní skupiny změnit jde');

        $data = ['id' => 1, 'code' => 'zakladni'];
        $this->assertSame(['invalid_value'], self::errors($doc->validate($data), 'code'));

        $data = ['id' => 1, 'code' => ''];
        $this->assertSame(['required'], self::errors($doc->validate($data), 'code'));
    }

    public function testSystemCodeBelongsToTheProvisioner(): void
    {
        $doc = $this->docWith([self::BASE, self::BOOKS]);

        $data = ['name' => 'Moje', 'system_code' => 'reduced'];
        $this->assertSame(['invalid_value'], self::errors($doc->validate($data), 'system_code'), 'nová skupina ho mít nesmí');

        $data = ['id' => 5, 'system_code' => 'reduced'];
        $this->assertSame(['invalid_value'], self::errors($doc->validate($data), 'system_code'), 'vlastní skupina se základní nestane');

        $data = ['id' => 1, 'system_code' => null];
        $this->assertSame(['invalid_value'], self::errors($doc->validate($data), 'system_code'), 'základní skupina jím zůstává');

        $data = ['id' => 1, 'system_code' => 'standard'];
        $this->assertTrue($doc->validate($data)->isValid(), 'stejná hodnota z formuláře není změna');

        $data = ['name' => 'Moje', 'system_code' => ''];
        $this->assertTrue($doc->validate($data)->isValid());
        $this->assertNull($data['system_code']);
    }

    public function testUsedGroupCannotBeDeletedButCanBeArchived(): void
    {
        $doc = $this->docWith([self::BOOKS], [5 => 3]);

        $delete = ['id' => 5, 'docState' => 90];
        $result = $doc->validate($delete);
        $this->assertSame(['in_use'], self::errors($result, '_form'));

        $archive = ['id' => 5, 'docState' => 80];
        $this->assertTrue($doc->validate($archive)->isValid(), 'do archivu použitá skupina smí');
    }

    public function testUnusedGroupCanBeDeleted(): void
    {
        $delete = ['id' => 5, 'docState' => 90];
        $this->assertTrue($this->docWith([self::BOOKS])->validate($delete)->isValid());
    }

    public function testBaseGroupCannotBeDeletedButCanBeArchived(): void
    {
        $doc = $this->docWith([self::BASE]);

        $delete = ['id' => 1, 'docState' => 90];
        $this->assertSame(['system_group'], self::errors($doc->validate($delete), '_form'));

        $archive = ['id' => 1, 'docState' => 80];
        $this->assertTrue($doc->validate($archive)->isValid());
    }

    public function testGroupAlreadyInTrashIsNotCheckedAgain(): void
    {
        $doc = $this->docWith([['docState' => 90] + self::BOOKS], [5 => 3]);

        $data = ['id' => 5, 'docState' => 90, 'notice' => 'x'];
        $this->assertTrue($doc->validate($data)->isValid());
    }
}
