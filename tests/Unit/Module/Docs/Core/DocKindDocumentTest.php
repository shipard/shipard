<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Tests\Fixtures\Core\Config\ConfigRuntimeFactory;
use Shipard\Core\Database\TableDefinition;
use Shipard\Core\Document\ValidationResult;
use Shipard\Core\Utils\JsoncParser;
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
    private function docWith(array $kinds = [], int $usage = 0, int $liveDocs = 0, int $liveSeries = 0): DocKindDocument
    {
        $store = new \ArrayObject(['rows' => $kinds]);
        $doc = new class ($usage, $liveDocs, $liveSeries) extends DocKindDocument {
            public function __construct(
                private readonly int $usage,
                private readonly int $liveDocs,
                private readonly int $liveSeries,
            ) {
            }

            protected function liveUsage(int $id): array
            {
                return ['docs' => $this->liveDocs, 'series' => $this->liveSeries];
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

    /** #197 U8: druh, který nese doklad nebo řada mimo koš, do koše nejde. */
    public function testUsedKindCannotGoToTrash(): void
    {
        $stored = [['id' => 1, 'name' => 'Zálohy', 'code' => 'zalohy', 'doc_type' => 'invni', 'docState' => 40]];

        // Tlačítko Smazat posílá celý uložený řádek s novým stavem,
        // uložení formuláře jen změněná pole — obojí se kontroluje.
        foreach ([['id' => 1, 'docState' => 90], ['docState' => 90] + $stored[0]] as $payload) {
            $byDoc = $payload;
            $result = $this->docWith($stored, liveDocs: 2)->validate($byDoc);
            $this->assertSame(['_form' => 'in_use'], self::errors($result));
            $this->assertStringContainsString('doklady (2) a číselné řady (0)', $result->toArray()[0]['message']);

            $bySeries = $payload;
            $result = $this->docWith($stored, liveSeries: 1)->validate($bySeries);
            $this->assertSame(['_form' => 'in_use'], self::errors($result));
            $this->assertStringContainsString('doklady (0) a číselné řady (1)', $result->toArray()[0]['message']);
        }
    }

    public function testUnusedKindGoesToTrashAndUsedKindToArchive(): void
    {
        $stored = [['id' => 1, 'name' => 'Zálohy', 'code' => 'zalohy', 'doc_type' => 'invni', 'docState' => 40]];

        $trash = ['id' => 1, 'docState' => 90];
        $this->assertTrue($this->docWith($stored)->validate($trash)->isValid());

        $archive = ['id' => 1, 'docState' => 70];
        $this->assertTrue($this->docWith($stored, liveDocs: 2, liveSeries: 1)->validate($archive)->isValid());
    }

    public function testDeletedKindIsNotCheckedAgain(): void
    {
        // Druh v koši s doklady ze starých dat: úprava v koši ani obnova se na použití neptá.
        $stored = [['id' => 1, 'name' => 'Zálohy', 'code' => 'zalohy', 'doc_type' => 'invni', 'docState' => 90]];

        $stay = ['id' => 1, 'docState' => 90, 'name' => 'Zálohy 2'];
        $this->assertTrue($this->docWith($stored, liveDocs: 2)->validate($stay)->isValid());

        $restore = ['id' => 1, 'docState' => 40];
        $this->assertTrue($this->docWith($stored, liveDocs: 2)->validate($restore)->isValid());
    }

    public function testStateTransitionsRunThroughTheDocument(): void
    {
        // Bez příznaku jde tlačítko Smazat přímým UPDATE mimo dokument
        // a kontrola použitého druhu by se nespustila.
        $path = dirname(__DIR__, 5) . '/modules/docs/core/tables/docs_core_kinds.jsonc';
        $definition = TableDefinition::fromArray(JsoncParser::parse((string) file_get_contents($path)));

        $this->assertTrue($definition->stateTransitionsRunDocumentHooks);
    }
}
