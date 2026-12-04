<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Economy\Items;

use PHPUnit\Framework\TestCase;
use Shipard\Core\Database\RecordCode;
use Shipard\Module\Economy\Items\ItemKindCodeGenerator;

/** Pravidla kódu druhu položky (#185 D105, U1). */
class ItemKindCodeGeneratorTest extends TestCase
{
    use ItemKindDbTrait;

    public function testNameIsFoldedToAsciiLowercaseWithDashes(): void
    {
        $this->assertSame('konzultace-it', ItemKindCodeGenerator::compose('Konzultace IT', []));
        $this->assertSame('zlutoucky-kun', ItemKindCodeGenerator::compose('  Žluťoučký   kůň ', []));
        $this->assertSame('sluzby-ostatni', ItemKindCodeGenerator::compose('Služby – ostatní', []));
        $this->assertSame('material-50', ItemKindCodeGenerator::compose('Materiál (50 %)', []));
    }

    public function testTakenCodeGetsSuffix(): void
    {
        $this->assertSame('material-2', ItemKindCodeGenerator::compose('Materiál', ['material' => true]));
        $this->assertSame('material-3', ItemKindCodeGenerator::compose('Materiál', ['material' => true, 'material-2' => true]));
    }

    public function testNameWithoutUsableCharacterGetsFallback(): void
    {
        $this->assertSame('kind', ItemKindCodeGenerator::compose('', []));
        $this->assertSame('kind', ItemKindCodeGenerator::compose(' — ', []));
        $this->assertSame('kind-2', ItemKindCodeGenerator::compose('***', ['kind' => true]));
    }

    public function testCodeFitsTheColumnAndTheShape(): void
    {
        $code = ItemKindCodeGenerator::compose('Velmi dlouhý název druhu položky pro test délky', []);

        $this->assertLessThanOrEqual(ItemKindCodeGenerator::MAX_LENGTH, strlen($code));
        $this->assertTrue(RecordCode::isValid($code));

        $numbered = ItemKindCodeGenerator::compose('Velmi dlouhý název druhu položky pro test délky', [RecordCode::key($code) => true]);
        $this->assertLessThanOrEqual(ItemKindCodeGenerator::MAX_LENGTH, strlen($numbered));
        $this->assertStringEndsWith('-2', $numbered);
    }

    public function testSystemKindHasItsSystemCode(): void
    {
        // I když kód drží jiný řádek — systémový druh jiný kód mít nesmí.
        $generator = new ItemKindCodeGenerator($this->kindsDb([
            ['id' => 1, 'name' => 'Service', 'code' => 'service', 'docState' => 40],
        ]));

        $this->assertSame('service', $generator->generate(['id' => 2, 'name' => 'Služba', 'system_code' => 'service']));
        $this->assertSame('stock', $generator->generate(['name' => 'Cokoli', 'system_code' => 'stock']));
    }

    public function testCodeHeldByAnotherKindIncludingTrashIsTaken(): void
    {
        $generator = new ItemKindCodeGenerator($this->kindsDb([
            ['id' => 1, 'name' => 'Materiál', 'code' => 'material', 'docState' => 90],
        ]));

        $this->assertSame('material-2', $generator->generate(['name' => 'Materiál']));
        $this->assertSame('material', $generator->generate(['id' => 1, 'name' => 'Materiál']), 'vlastní kód obsazený není');
        $this->assertSame(['id' => 1, 'name' => 'Materiál', 'deleted' => true], $generator->holder('MATERIAL'));
        $this->assertNull($generator->holder('material', 1));
    }

    public function testSystemCodeOfAnotherKindIsTakenEvenBeforeItHasTheCode(): void
    {
        $generator = new ItemKindCodeGenerator($this->kindsDb([
            ['id' => 5, 'name' => 'Služba', 'code' => null, 'system_code' => 'service', 'docState' => 40],
        ]));

        $this->assertSame('service-2', $generator->generate(['id' => 3, 'name' => 'Service']));
        $this->assertSame(['id' => 5, 'name' => 'Služba'], $generator->systemHolder('service'));
        $this->assertNull($generator->systemHolder('service', 5));
    }

    public function testAlsoTakenCodesAreSkipped(): void
    {
        $generator = new ItemKindCodeGenerator($this->kindsDb());

        $this->assertSame('material-2', $generator->generate(['name' => 'Materiál'], ['material' => true]));
    }
}
