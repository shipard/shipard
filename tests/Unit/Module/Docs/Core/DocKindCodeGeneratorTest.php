<?php

declare(strict_types=1);

namespace Shipard\Tests\Unit\Module\Docs\Core;

use PHPUnit\Framework\TestCase;
use Shipard\Module\Docs\Core\DocKindCodeGenerator;
use Shipard\Tests\Fixtures\Core\Database\RecordCodeDb;

/** Kód druhu dokladu z názvu (#197 U3). */
class DocKindCodeGeneratorTest extends TestCase
{
    use RecordCodeDb;

    public function testCodeIsSlugOfTheName(): void
    {
        $this->assertSame('zalohy-na-energie', DocKindCodeGenerator::compose('Zálohy na energie', []));
        $this->assertSame('clenske-prispevky', DocKindCodeGenerator::compose('  Členské   příspěvky! ', []));
    }

    public function testTakenCodeGetsSuffix(): void
    {
        $taken = ['zalohy' => true, 'zalohy-2' => true];
        $this->assertSame('zalohy-3', DocKindCodeGenerator::compose('Zálohy', $taken));
    }

    public function testNameWithoutUsableCharacterFallsBack(): void
    {
        $this->assertSame('kind', DocKindCodeGenerator::compose('—', []));
        $this->assertSame('kind-2', DocKindCodeGenerator::compose('!!!', ['kind' => true]));
    }

    public function testLongNameIsCutToColumnLength(): void
    {
        $code = DocKindCodeGenerator::compose(str_repeat('abc ', 30), []);
        $this->assertLessThanOrEqual(DocKindCodeGenerator::MAX_LENGTH, strlen($code));
    }

    public function testGenerateSkipsCodesOfOtherKindsIncludingTrash(): void
    {
        $store = new \ArrayObject(['rows' => [
            ['id' => 1, 'name' => 'Zálohy', 'code' => 'Zalohy', 'docState' => 90],
            ['id' => 2, 'name' => 'Zálohy', 'code' => null, 'docState' => 40],
        ]]);
        $generator = new DocKindCodeGenerator($this->recordCodeDb($store, 'doc_type'));

        $this->assertSame('zalohy-2', $generator->generate(['name' => 'Zálohy']));
        // Vlastní kód existujícího druhu obsazený není.
        $this->assertSame('zalohy', $generator->generate(['id' => 1, 'name' => 'Zálohy']));
        $this->assertSame(['id' => 1, 'name' => 'Zálohy', 'deleted' => true], $generator->holder('ZALOHY', 2));
    }
}
