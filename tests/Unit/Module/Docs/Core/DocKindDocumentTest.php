<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;
use Shipard\Core\Document\ValidationResult;
use Shipard\Module\Docs\Core\DocKindCodeGenerator;
use Shipard\Module\Docs\Core\DocKindDocument;
use Shipard\Tests\Fixtures\Core\Database\RecordCodeDb;

/** Druh dokladu (#197 D7, U3): povinná pole, typ, kód a zámek typu použitého druhu. */
class DocKindDocumentTest extends TestCase
{
    use RecordCodeDb;

    /**
     * @param list<array<string, mixed>> $kinds řádky `docs_core_kinds`
     * @param int $usage kolikrát je druh použit (doklady a řady)
     */
    private function docWith(array $kinds = [], int $usage = 0): DocKindDocument
    {
        $store = new \ArrayObject(['rows' => $kinds]);
        $doc = new class ($usage) extends DocKindDocument {
            public function __construct(private readonly int $usage)
            {
            }

            protected function usageCount(int $id): int
            {
                return $this->usage;
            }
        };
        $doc->setDb($this->recordCodeDb($store, 'doc_type'));
        $doc->setConfig(ConfigRuntimeFactory::fromItems(['docs.core.docTypes' => [
            'invno' => ['name' => 'Faktura vydaná'],
            'invni' => ['name' => 'Faktura přijatá'],
        ]]));
        return $doc;
    }

    /** @return array<string, string> sloupec → kód chyby */
    private static function errors(ValidationResult $result): array
    {
        $out = [];
        foreach ($result->toArray() as $error) {
            $out[(string) $error['column']] = (string) $error['code'];
        }
        return $out;
    }

    public function testNameAndTypeAreRequired(): void
    {
        $data = ['name' => ' ', 'doc_type' => ''];
        $this->assertSame(
            ['name' => 'required', 'doc_type' => 'required'],
            self::errors($this->docWith()->validate($data)),
        );
    }

    public function testTypeMustBeKnownDocType(): void
    {
        $data = ['name' => 'Zálohy', 'doc_type' => 'nonsense'];
        $this->assertSame(['doc_type' => 'invalid_value'], self::errors($this->docWith()->validate($data)));
    }

    public function testEmptyCodeIsFilledFromNameOnSave(): void
    {
        $doc = $this->docWith([['id' => 1, 'name' => 'Zálohy na energie', 'code' => 'zalohy-na-energie', 'docState' => 40]]);
        $data = ['name' => 'Zálohy na energie', 'doc_type' => 'invni', 'code' => ''];

        $this->assertTrue($doc->validate($data)->isValid());
        $this->assertNull($data['code'], 'prázdný řetězec do sloupce nesmí');

        $doc->beforeSave($data);
        $this->assertSame('zalohy-na-energie-2', $data['code']);
    }

    public function testFilledCodeIsKept(): void
    {
        $doc = $this->docWith();
        $data = ['name' => 'Členské příspěvky', 'doc_type' => 'invno', 'code' => 'CLEN'];

        $this->assertTrue($doc->validate($data)->isValid());
        $doc->beforeSave($data);
        $this->assertSame('CLEN', $data['code']);
    }

    public function testCodeShapeLengthAndUniqueness(): void
    {
        $doc = $this->docWith([
            ['id' => 1, 'name' => 'Zálohy', 'code' => 'zalohy', 'doc_type' => 'invni', 'docState' => 90],
        ]);

        foreach (['má mezeru', '@kod', 'a:b', '-kod', str_repeat('a', DocKindCodeGenerator::MAX_LENGTH + 1)] as $code) {
            $data = ['name' => 'Druh', 'doc_type' => 'invni', 'code' => $code];
            $this->assertSame(['code' => 'invalid_value'], self::errors($doc->validate($data)), $code);
        }
        // Obsazený je i kód druhu v koši, bez ohledu na velikost písmen.
        $duplicate = ['name' => 'Druh', 'doc_type' => 'invni', 'code' => 'ZALOHY'];
        $this->assertSame(['code' => 'duplicate'], self::errors($doc->validate($duplicate)));
    }

    public function testStoredCodeCannotBeCleared(): void
    {
        $doc = $this->docWith([['id' => 1, 'name' => 'Zálohy', 'code' => 'zalohy', 'doc_type' => 'invni', 'docState' => 40]]);
        $data = ['id' => 1, 'code' => ''];

        $this->assertSame(['code' => 'required'], self::errors($doc->validate($data)));
    }

    public function testTypeOfUsedKindCannotChange(): void
    {
        $stored = [['id' => 1, 'name' => 'Zálohy', 'code' => 'zalohy', 'doc_type' => 'invni', 'docState' => 40]];

        $used = ['id' => 1, 'doc_type' => 'invno'];
        $result = $this->docWith($stored, usage: 3)->validate($used);
        $this->assertSame(['doc_type' => 'in_use'], self::errors($result));
        $this->assertStringContainsString('3', $result->toArray()[0]['message']);

        $unused = ['id' => 1, 'doc_type' => 'invno'];
        $this->assertTrue($this->docWith($stored)->validate($unused)->isValid());

        // Částečné uložení bez typu (změna stavu) se na použití neptá.
        $partial = ['id' => 1, 'docState' => 70];
        $this->assertTrue($this->docWith($stored, usage: 3)->validate($partial)->isValid());
    }
}
